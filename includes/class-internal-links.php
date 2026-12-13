<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fail-closed bridge between MARR's integrated decision layer and
 * Internal Links Manager (wordpress.org slug: seo-automated-link-building).
 *
 * The upstream plugin does not document a public write API. Therefore this
 * class never assumes DB compatibility across releases. The DB adapter is
 * pinned to one upstream version and requires runtime schema, engine and
 * post-write front-end verification before a change is accepted.
 */
final class Internal_Links {
	const SUPPORTED_ILM_VERSION = '3.1.1';
	const ADAPTER_VERSION = 'ilm-3.1.1-db-verified-v1';
	const TABLE_SUFFIX = 'seo_automated_link_building';
	const COMPAT_OPTION = 'marr_internal_links_compat';
	const LOCK_OPTION = 'marr_internal_links_lock';
	const OBSERVATION_MAX_AGE = 6 * HOUR_IN_SECONDS;

	public static function enabled() {
		return Decision::enabled() && (bool) Settings::get( 'internal_links_observation_enabled', 0 );
	}

	public static function auto_apply_enabled() {
		return self::enabled() && (bool) Settings::get( 'internal_links_auto_apply_enabled', 0 );
	}

	public static function compatibility() {
		$value = get_option( self::COMPAT_OPTION, array() );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Read-only compatibility check for new-article planning. It does not create,
	 * update or apply an ILM rule and it does not enable observation/automatic apply.
	 */
	public static function read_only_status() {
		$current = self::probe_compatibility();
		$ok = ! empty( $current['read_ready'] )
			&& hash_equals( self::SUPPORTED_ILM_VERSION, (string) ( $current['version'] ?? '' ) )
			&& ! empty( $current['schema_fingerprint'] );
		return array(
			'ok' => $ok,
			'detail' => $ok
				? 'Internal Links Manager ' . (string) $current['version'] . '・読取互換・自動適用なし'
				: 'Internal Links Manager読取互換を確認できません: ' . (string) ( $current['reason'] ?? 'unknown' ),
			'current' => $current,
			'observation_enabled' => (bool) Settings::get( 'internal_links_observation_enabled', 0 ),
			'automatic_apply_enabled' => (bool) Settings::get( 'internal_links_auto_apply_enabled', 0 ),
		);
	}


	/**
	 * Portable new-article link context. New drafts use normal WordPress links
	 * chosen from the synchronized public corpus, so Internal Links Manager is
	 * never a prerequisite. If the optional integration is present and readable,
	 * its state is exposed only as diagnostics; it is not bound into the run's
	 * safety identity and it is never auto-applied by new-article generation.
	 */
	public static function new_article_context() {
		$current = self::probe_compatibility();
		$integration_ready = ! empty( $current['read_ready'] )
			&& hash_equals( self::SUPPORTED_ILM_VERSION, (string) ( $current['version'] ?? '' ) )
			&& ! empty( $current['schema_fingerprint'] );
		return array(
			'ok' => true,
			'mode' => 'marr_core',
			'policy_version' => 'new-article-links-v1',
			'detail' => $integration_ready
				? 'WordPress標準の内部リンクを使用します。Internal Links Managerは読取可能ですが、この新規記事実行では自動適用しません。'
				: 'WordPress標準の内部リンクを使用します。Internal Links Managerは不要です。',
			'integration' => array(
				'available' => $integration_ready,
				'adapter_version' => $integration_ready ? self::ADAPTER_VERSION : '',
				'version' => $integration_ready ? (string) ( $current['version'] ?? '' ) : '',
				'reason' => $integration_ready ? '' : (string) ( $current['reason'] ?? 'not_available' ),
			),
			'automatic_apply_for_this_execution' => false,
		);
	}


	public static function confirm_dry_run() {
		$guard = DB::operational_guard();
		if ( is_wp_error( $guard ) ) { return $guard; }
		$owner = wp_generate_uuid4();
		if ( ! DB::acquire_named_lock( self::LOCK_OPTION, $owner, 120 ) ) {
			return new \WP_Error( 'marr_internal_links_locked', '別の内部リンク観測・変更処理が進行中です。' );
		}
		try {
			$current = self::probe_compatibility();
			$stored = self::compatibility();
			$identity_matches = ! empty( $current['write_ready'] )
				&& ! empty( $stored['write_ready'] )
				&& hash_equals( self::ADAPTER_VERSION, (string) ( $stored['adapter_version'] ?? '' ) )
				&& hash_equals( self::SUPPORTED_ILM_VERSION, (string) ( $current['version'] ?? '' ) )
				&& hash_equals( (string) ( $stored['ilm_version'] ?? '' ), (string) ( $current['version'] ?? '' ) )
				&& hash_equals( (string) ( $stored['schema_fingerprint'] ?? '' ), (string) ( $current['schema_fingerprint'] ?? '' ) )
				&& hash_equals( (string) ( $stored['settings_fingerprint'] ?? '' ), (string) ( $current['settings_fingerprint'] ?? '' ) )
				&& hash_equals( (string) ( $stored['plugin_db_version'] ?? '' ), (string) ( $current['plugin_db_version'] ?? '' ) );
			if ( ! $identity_matches ) {
				return new \WP_Error( 'marr_internal_links_confirm_identity_changed', 'dry-run時と現在でInternal Links Managerのバージョン・DBスキーマ・設定が一致しないため、確認済みにできません。' );
			}
			if ( (int) ( $stored['observation_count_same_fingerprint'] ?? 0 ) < 2 || (int) ( $stored['auto_eligible_count'] ?? 0 ) < 1 ) {
				return new \WP_Error( 'marr_internal_links_confirm_insufficient_observation', '同一互換状態で2回以上dry-runし、低リスク候補を実サイトで確認してから確認済みにしてください。' );
			}
			$stored['dry_run_confirmed'] = true;
			$stored['human_confirmed_at'] = DB::now_mysql();
			$stored['human_confirmed_user_id'] = get_current_user_id();
			if ( ! DB::write_state_option_verified( self::COMPAT_OPTION, $stored ) ) {
				return new \WP_Error( 'marr_internal_links_confirm_state_failed', 'dry-run確認状態を保存・読み戻し確認できませんでした。' );
			}
			DB::event( 0, 'info', 'internal_links_dry_run_confirmed', 'Internal Links Managerのdry-run結果を管理者が明示確認しました。', array( 'ilm_version' => (string) $current['version'], 'schema_fingerprint' => (string) $current['schema_fingerprint'], 'settings_fingerprint' => (string) $current['settings_fingerprint'], 'observation_count' => (int) $stored['observation_count_same_fingerprint'] ) );
			return $stored;
		} finally {
			DB::release_named_lock( self::LOCK_OPTION, $owner );
		}
	}

	public static function preflight_status() {
		$current = self::probe_compatibility();
		$stored  = self::compatibility();
		$matching_dry_run = ! empty( $stored['dry_run_confirmed'] )
			&& ! empty( $current['write_ready'] )
			&& hash_equals( self::ADAPTER_VERSION, (string) ( $stored['adapter_version'] ?? '' ) )
			&& hash_equals( (string) ( $stored['ilm_version'] ?? '' ), (string) ( $current['version'] ?? '' ) )
			&& hash_equals( (string) ( $stored['schema_fingerprint'] ?? '' ), (string) ( $current['schema_fingerprint'] ?? '' ) )
			&& hash_equals( (string) ( $stored['settings_fingerprint'] ?? '' ), (string) ( $current['settings_fingerprint'] ?? '' ) )
			&& hash_equals( (string) ( $stored['plugin_db_version'] ?? '' ), (string) ( $current['plugin_db_version'] ?? '' ) );
		return array(
			'ok' => $matching_dry_run,
			'detail' => $matching_dry_run
				? 'Internal Links Manager ' . (string) $current['version'] . '・dry-run済み・DBスキーマ一致'
				: '自動適用停止: version=' . (string) ( $current['version'] ?? '不明' ) . ' / reason=' . (string) ( $current['reason'] ?? '不明' ) . ' / dry-run=' . ( ! empty( $stored['dry_run_confirmed'] ) ? '済' : '未確認' ),
			'current' => $current,
			'stored' => $stored,
		);
	}

	public static function recent( $limit = 30 ) {
		global $wpdb;
		return $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', DB::table( 'internal_links' ), max( 1, min( 100, (int) $limit ) ) ),
			ARRAY_A
		);
	}

	/**
	 * Cheap scheduler gate for the expensive internal-link observation.
	 *
	 * Five-minute Cron remains a heartbeat. A full observation is required
	 * immediately when the integrated decision snapshot or relevant MARR link
	 * settings change, and otherwise at most once every six hours so upstream
	 * ILM/plugin/schema drift is still re-probed periodically.
	 */
	private static function observation_input_fingerprint() {
		$status = Decision::status();
		if ( empty( $status['complete'] ) || empty( $status['date_key'] ) || empty( $status['input_fingerprint'] ) ) {
			return '';
		}
		$payload = array(
			'policy' => 'internal-links-observation-v2',
			'adapter_version' => self::ADAPTER_VERSION,
			'decision_date_key' => (string) $status['date_key'],
			'decision_created_at' => (string) ( $status['created_at'] ?? '' ),
			'decision_input_fingerprint' => (string) $status['input_fingerprint'],
			'settings' => array(
				'internal_links_recent_days' => (int) Settings::get( 'internal_links_recent_days', 14 ),
				'internal_links_url_inspection_enabled' => (int) Settings::get( 'internal_links_url_inspection_enabled', 1 ),
				'internal_links_inspection_per_run' => (int) Settings::get( 'internal_links_inspection_per_run', 3 ),
				'internal_links_min_confidence' => (string) Settings::get( 'internal_links_min_confidence', '0.850' ),
			),
		);
		$encoded = wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return is_string( $encoded ) && $encoded !== '' ? hash( 'sha256', $encoded ) : '';
	}

	private static function observation_due() {
		$fingerprint = self::observation_input_fingerprint();
		if ( '' === $fingerprint ) {
			return new \WP_Error( 'marr_internal_links_observation_fingerprint_failed', '内部リンク観測の入力状態を固定できないため、重い観測処理を開始しません。' );
		}
		$stored = self::compatibility();
		$observed_at = (string) ( $stored['observed_at'] ?? '' );
		$stored_fingerprint = (string) ( $stored['observation_input_fingerprint'] ?? '' );
		if ( '' === $observed_at || '' === $stored_fingerprint ) {
			return array( 'due' => true, 'reason' => 'no_previous_observation', 'fingerprint' => $fingerprint, 'age_seconds' => null );
		}
		if ( ! hash_equals( $stored_fingerprint, $fingerprint ) ) {
			return array( 'due' => true, 'reason' => 'inputs_changed', 'fingerprint' => $fingerprint, 'age_seconds' => null );
		}
		$observed_ts = strtotime( $observed_at . ' UTC' );
		if ( false === $observed_ts ) {
			return array( 'due' => true, 'reason' => 'invalid_observed_at', 'fingerprint' => $fingerprint, 'age_seconds' => null );
		}
		$age = max( 0, time() - $observed_ts );
		if ( $age >= self::OBSERVATION_MAX_AGE ) {
			return array( 'due' => true, 'reason' => 'periodic_reprobe', 'fingerprint' => $fingerprint, 'age_seconds' => $age );
		}
		return array(
			'due' => false,
			'reason' => 'cached_inputs_unchanged',
			'fingerprint' => $fingerprint,
			'age_seconds' => $age,
			'next_due_in_seconds' => max( 0, self::OBSERVATION_MAX_AGE - $age ),
		);
	}

	/**
	 * Observation/dry-run. This may read ILM metadata and Google URL Inspection,
	 * but it never mutates an ILM rule.
	 */
	public static function observe() {
		$guard = DB::operational_guard();
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		if ( ! Decision::enabled() ) {
			return new \WP_Error( 'marr_internal_links_decision_disabled', '統合意思決定がOFFのため、内部リンク候補を作りません。' );
		}
		$fresh = Decision::freshness();
		if ( empty( $fresh['fresh'] ) ) {
			return new \WP_Error( 'marr_internal_links_decision_stale', '統合意思決定が最新ではないため、内部リンク候補を作りません。先に意思決定を更新してください。' );
		}

		$owner = wp_generate_uuid4();
		if ( ! DB::acquire_named_lock( self::LOCK_OPTION, $owner, 180 ) ) {
			return new \WP_Error( 'marr_internal_links_locked', '別の内部リンク観測・変更処理が進行中です。' );
		}
		try {
			$compat = self::probe_compatibility();
			$previous_state = self::compatibility();
			$incomplete = self::incomplete_operation_status();
			if ( is_wp_error( $incomplete ) ) { return $incomplete; }
			if ( ! empty( $incomplete['count'] ) ) {
				return new \WP_Error( 'marr_internal_links_incomplete_requires_recovery', '以前の内部リンク変更が検証途中で残っています。新しい観測を始めず、所有済みルールの復旧またはロールバックを先に確認してください。', $incomplete );
			}
			$audits = Internal_Audit::all();
			if ( is_wp_error( $audits ) ) { return $audits; }
			$targets = self::candidate_targets( $audits );
			$inspection_budget = (int) Settings::get( 'internal_links_inspection_per_run', 3 );
			$proposal_count = 0;
			$auto_eligible_count = 0;
			$blocked_count = 0;

			foreach ( $targets as $target ) {
				$target_id = (int) $target['post_id'];
				$audit = isset( $audits[ $target_id ] ) && is_array( $audits[ $target_id ] ) ? $audits[ $target_id ] : array();
				$inspection = self::inspection_gate( $target_id, $audit, $inspection_budget );
				if ( ! empty( $inspection['block'] ) ) {
					self::record_blocked_target( $target, $inspection );
					++$blocked_count;
					continue;
				}

				$sources = Corpus::overlap_records( $target_id, 15 );
				foreach ( $sources as $source ) {
					$proposal = self::build_proposal( $target, $source, $audit, $inspection, $compat );
					if ( ! is_array( $proposal ) ) {
						continue;
					}
					$stored = self::store_proposal( $proposal );
					if ( is_wp_error( $stored ) ) {
						DB::event( 0, 'warning', 'internal_link_proposal_write_failed', $stored->get_error_message(), array( 'target_post_id' => $target_id, 'source_post_id' => (int) $source['post_id'] ) );
						continue;
					}
					++$proposal_count;
					if ( ! empty( $proposal['auto_eligible'] ) ) {
						++$auto_eligible_count;
					}
					// One best source per target per observation keeps proposals sparse.
					break;
				}
			}

			$same_fingerprint = is_array( $previous_state )
				&& hash_equals( self::ADAPTER_VERSION, (string) ( $previous_state['adapter_version'] ?? '' ) )
				&& hash_equals( (string) ( $previous_state['ilm_version'] ?? '' ), (string) ( $compat['version'] ?? '' ) )
				&& hash_equals( (string) ( $previous_state['schema_fingerprint'] ?? '' ), (string) ( $compat['schema_fingerprint'] ?? '' ) )
				&& hash_equals( (string) ( $previous_state['settings_fingerprint'] ?? '' ), (string) ( $compat['settings_fingerprint'] ?? '' ) )
				&& hash_equals( (string) ( $previous_state['plugin_db_version'] ?? '' ), (string) ( $compat['plugin_db_version'] ?? '' ) );
			$observation_count = $same_fingerprint ? (int) ( $previous_state['observation_count_same_fingerprint'] ?? 0 ) + 1 : 1;
			$preserve_confirmation = $same_fingerprint && ! empty( $previous_state['dry_run_confirmed'] ) && ! empty( $previous_state['human_confirmed_at'] );
			$observation_input_fingerprint = self::observation_input_fingerprint();
			if ( '' === $observation_input_fingerprint ) {
				return new \WP_Error( 'marr_internal_links_observation_fingerprint_failed_after_observe', '内部リンク観測後の入力状態を固定できないため、観測完了として保存しません。' );
			}
			$state = array(
				'observed_at'        => DB::now_mysql(),
				'observation_input_fingerprint' => $observation_input_fingerprint,
				'adapter_version'    => self::ADAPTER_VERSION,
				'ilm_plugin_file'    => (string) ( $compat['plugin_file'] ?? '' ),
				'ilm_version'        => (string) ( $compat['version'] ?? '' ),
				'schema_fingerprint' => (string) ( $compat['schema_fingerprint'] ?? '' ),
				'settings_fingerprint' => (string) ( $compat['settings_fingerprint'] ?? '' ),
				'plugin_db_version'  => (string) ( $compat['plugin_db_version'] ?? '' ),
				'write_ready'        => ! empty( $compat['write_ready'] ),
				'dry_run_confirmed'  => $preserve_confirmation,
				'human_confirmed_at' => $preserve_confirmation ? (string) $previous_state['human_confirmed_at'] : '',
				'human_confirmed_user_id' => $preserve_confirmation ? (int) ( $previous_state['human_confirmed_user_id'] ?? 0 ) : 0,
				'observation_count_same_fingerprint' => $observation_count,
				'compat_reason'      => (string) ( $compat['reason'] ?? '' ),
				'proposal_count'     => $proposal_count,
				'auto_eligible_count'=> $auto_eligible_count,
				'blocked_count'      => $blocked_count,
			);
			if ( ! DB::write_state_option_verified( self::COMPAT_OPTION, $state ) ) {
				return new \WP_Error( 'marr_internal_links_compat_state_failed', 'Internal Links Manager互換状態を保存・読み戻し確認できませんでした。' );
			}
			DB::event( 0, 'info', 'internal_links_observed', '内部リンク候補のdry-run観測を完了しました。', $state );
			return $state;
		} finally {
			if ( ! DB::release_named_lock( self::LOCK_OPTION, $owner ) ) {
				DB::event( 0, 'warning', 'internal_links_lock_release_failed', '内部リンク処理ロックを正常に解放できませんでした。TTL失効まで次の処理を停止します。' );
			}
		}
	}

	/**
	 * Called by the scheduler after Decision refresh. Observation is always first;
	 * automatic writes remain separately disabled by default.
	 */
	public static function tick() {
		if ( ! self::enabled() ) {
			return array( 'status' => 'disabled' );
		}
		$due = self::observation_due();
		if ( is_wp_error( $due ) ) {
			return $due;
		}
		if ( ! empty( $due['due'] ) ) {
			$observed = self::observe();
			if ( is_wp_error( $observed ) ) {
				return $observed;
			}
			$observation_status = 'observed';
		} else {
			$observed = self::compatibility();
			$observed['cached'] = true;
			$observed['cache_reason'] = (string) ( $due['reason'] ?? 'cached_inputs_unchanged' );
			$observed['age_seconds'] = (int) ( $due['age_seconds'] ?? 0 );
			$observed['next_due_in_seconds'] = (int) ( $due['next_due_in_seconds'] ?? 0 );
			$observation_status = 'observation_cached';
		}
		if ( ! self::auto_apply_enabled() ) {
			return array( 'status' => $observation_status, 'observation' => $observed );
		}
		if ( 'observation_cached' === $observation_status && (int) ( $observed['auto_eligible_count'] ?? 0 ) < 1 ) {
			return array( 'status' => 'observation_cached', 'applied' => array(), 'observation' => $observed );
		}
		$limit = max( 1, min( 3, (int) Settings::get( 'internal_links_per_run_limit', 1 ) ) );
		$applied = array();
		for ( $i = 0; $i < $limit; ++$i ) {
			$result = self::apply_next( 0, true );
			if ( is_wp_error( $result ) ) {
				if ( in_array( $result->get_error_code(), array( 'marr_internal_links_none', 'marr_internal_links_daily_cap' ), true ) ) {
					break;
				}
				return $result;
			}
			$applied[] = $result;
		}
		return array( 'status' => empty( $applied ) ? $observation_status : 'internal_links_applied', 'applied' => $applied, 'observation' => $observed );
	}

	/**
	 * Apply one proposal. $automatic=false is the explicit human/admin path.
	 */

	/** Read-only detection used by Free/common code; never repairs automatically. */
	public static function incomplete_operation_status() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,status,ilm_rule_id FROM %i WHERE status IN ('validating','rollback_validating') ORDER BY id ASC LIMIT 20", DB::table( 'internal_links' ) ), ARRAY_A );
		if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
			return new \WP_Error( 'marr_internal_links_recovery_state_unreadable', '検証途中の内部リンク変更有無を読み取れないため、0件と推測しません。' );
		}
		return array(
			'count' => count( $rows ),
			'items' => array_values( array_map( static function ( $row ) {
				return array( 'id'=>(int)($row['id']??0), 'status'=>sanitize_key((string)($row['status']??'')), 'owned_rule'=>(int)($row['ilm_rule_id']??0)>0 );
			}, $rows ) ),
			'write_performed' => false,
		);
	}

	public static function apply_next( $proposal_id = 0, $automatic = false ) {
		$surface = $automatic ? 'cron' : 'admin_post';
		$gate = Entitlement_Resolver::gate( 'internal_link.execute', $surface );
		if ( is_wp_error( $gate ) ) { return $gate; }
		if ( ! class_exists( __NAMESPACE__ . '\\Internal_Links_Executor', false ) ) {
			return new \WP_Error( 'marr_internal_links_executor_missing', '内部リンクの書き込み実装はこのパッケージに含まれていません。' );
		}
		return Internal_Links_Executor::apply_next( $proposal_id, $automatic );
	}

	public static function rollback( $proposal_id ) {
		$capability_gate = Entitlement_Resolver::gate( 'internal_link.rollback', 'admin_post', array( 'existing_resource'=>true ) );
		if ( is_wp_error( $capability_gate ) ) { return $capability_gate; }
		return \MARR\Rebuild\Database\RunSession::execute( static function () use ( $proposal_id ) { return self::rollback_on_owned_session( $proposal_id ); } );
	}

	private static function rollback_on_owned_session( $proposal_id ) {
		global $wpdb;
		$guard = DB::operational_guard();
		if ( is_wp_error( $guard ) ) { return $guard; }
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 1', DB::table( 'internal_links' ), (int) $proposal_id ), ARRAY_A );
		if ( ! is_array( $row ) || 'applied' !== (string) $row['status'] || (int) $row['ilm_rule_id'] < 1 ) {
			return new \WP_Error( 'marr_internal_links_rollback_invalid', 'ロールバック対象として確定したAI編集部作成ルールではありません。' );
		}
		$owner = wp_generate_uuid4();
		if ( ! DB::acquire_named_lock( self::LOCK_OPTION, $owner, 180 ) ) {
			return new \WP_Error( 'marr_internal_links_locked', '別の内部リンク観測・変更処理が進行中です。' );
		}
		$result = null;
		try {
			$lease = DB::named_lock_token( self::LOCK_OPTION, $owner );
			if ( ! is_array( $lease ) ) { $result = self::rollback_uncertain(); return $result; }
			$compat = self::probe_compatibility();
			if ( empty( $compat['write_ready'] ) ) {
				return new \WP_Error( 'marr_internal_links_rollback_compat', '現在のInternal Links Manager互換状態を安全に確認できないため、ロールバックを実行しません。' );
			}
			$result = self::rollback_uncertain();
			$result = self::delete_owned_rule_on_owned_session( $row, $compat, 'human_rollback', $lease );
			return $result;
		} finally {
			$data = is_wp_error( $result ) ? $result->get_error_data() : null;
			if ( \MARR\Rebuild\Database\RunSession::isCurrent() && ( ! is_array( $data ) || empty( $data['state_uncertain'] ) ) ) { DB::release_named_lock( self::LOCK_OPTION, $owner ); }
		}
	}

	private static function candidate_targets( array $audits ) {
		$targets = array();
		$recent_days = max( 1, min( 45, (int) Settings::get( 'internal_links_recent_days', 14 ) ) );
		$recent_cutoff = time() - $recent_days * DAY_IN_SECONDS;
		foreach ( Decision::recent( 300 ) as $decision ) {
			$post_id = (int) ( $decision['post_id'] ?? 0 );
			$post = get_post( $post_id );
			if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || 'post' !== $post->post_type ) {
				continue;
			}
			$audit = isset( $audits[ $post_id ] ) ? $audits[ $post_id ] : array();
			$inbound = self::inbound_source_count( $audit );
			$published = $post->post_date_gmt && '0000-00-00 00:00:00' !== $post->post_date_gmt ? strtotime( $post->post_date_gmt . ' UTC' ) : 0;
			$is_recent = $published > 0 && $published >= $recent_cutoff;
			$decision_action = (string) ( $decision['action'] ?? 'hold' );
			if ( ! in_array( $decision_action, array( 'hold', 'improve_internal_links' ), true ) ) {
				continue;
			}
			$reason = '';
			if ( 'improve_internal_links' === $decision_action ) {
				$reason = 'integrated_decision';
			} elseif ( 0 === $inbound ) {
				$reason = 'orphan_article';
			} elseif ( $is_recent && $inbound <= 1 ) {
				$reason = 'recent_article_low_inbound';
			}
			if ( '' === $reason ) {
				continue;
			}
			$targets[] = array(
				'post_id'       => $post_id,
				'decision'      => $decision,
				'audit'         => $audit,
				'candidate_reason' => $reason,
				'published_at'  => $post->post_date_gmt,
			);
		}
		usort( $targets, static function ( $a, $b ) {
			$ap = (float) ( $a['decision']['priority_score'] ?? 0 );
			$bp = (float) ( $b['decision']['priority_score'] ?? 0 );
			return $ap === $bp ? 0 : ( $ap < $bp ? 1 : -1 );
		} );
		return $targets;
	}

	public static function inspection_gate( $post_id, array $audit, &$budget, $force_refresh = false ) {
		$base = array( 'checked' => false, 'block' => false, 'indexed' => null, 'reason' => 'not_checked', 'technical_ok' => null );
		if ( ! Settings::get( 'internal_links_url_inspection_enabled', 1 ) ) {
			return $base;
		}
		$site_url = trim( (string) Settings::get( 'gsc_site_url', '' ) );
		$url = get_permalink( (int) $post_id );
		if ( '' === $site_url || ! is_string( $url ) || '' === $url ) {
			return $base;
		}
		$cache_key = 'marr_url_inspect_' . (int) $post_id . '_' . substr( hash( 'sha256', $site_url . '|' . $url ), 0, 16 );
		$cached = get_transient( $cache_key );
		if ( ! $force_refresh && is_array( $cached ) ) {
			return $cached;
		}
		if ( $force_refresh ) { delete_transient( $cache_key ); }
		if ( $budget < 1 ) {
			return $base;
		}
		--$budget;
		$result = Google::url_inspect( $url, $site_url );
		if ( is_wp_error( $result ) ) {
			$base['reason'] = 'inspection_error:' . $result->get_error_code();
			set_transient( $cache_key, $base, HOUR_IN_SECONDS );
			return $base;
		}
		$status = isset( $result['indexStatusResult'] ) && is_array( $result['indexStatusResult'] ) ? $result['indexStatusResult'] : array();
		$verdict = strtoupper( (string) ( $status['verdict'] ?? '' ) );
		$robots  = strtoupper( (string) ( $status['robotsTxtState'] ?? '' ) );
		$indexing= strtoupper( (string) ( $status['indexingState'] ?? '' ) );
		$fetch   = strtoupper( (string) ( $status['pageFetchState'] ?? '' ) );
		$coverage= strtolower( (string) ( $status['coverageState'] ?? '' ) );
		$technical_ok = ( '' === $robots || 'ALLOWED' === $robots || 'ROBOTS_TXT_STATE_UNSPECIFIED' === $robots )
			&& ( '' === $indexing || 'INDEXING_ALLOWED' === $indexing || 'INDEXING_STATE_UNSPECIFIED' === $indexing )
			&& ( '' === $fetch || 'SUCCESSFUL' === $fetch || 'PAGE_FETCH_STATE_UNSPECIFIED' === $fetch );
		// For an unindexed URL, absence/unspecified fields are not positive evidence.
		// Automatic treatment as an internal-link candidate requires explicit safe states.
		$technical_evidence_sufficient = 'ALLOWED' === $robots
			&& 'INDEXING_ALLOWED' === $indexing
			&& 'SUCCESSFUL' === $fetch;
		$bad_coverage_terms = array( 'soft 404', 'not found', 'blocked', 'redirect error', 'server error', 'unauthorized', 'forbidden' );
		foreach ( $bad_coverage_terms as $term ) {
			if ( false !== strpos( $coverage, $term ) ) {
				$technical_ok = false;
				break;
			}
		}
		$user_canonical = self::normalize_url( (string) ( $status['userCanonical'] ?? '' ) );
		$google_canonical = self::normalize_url( (string) ( $status['googleCanonical'] ?? '' ) );
		$expected = self::normalize_url( $url );
		if ( $user_canonical !== '' && $user_canonical !== $expected ) {
			$technical_ok = false;
		}
		if ( $google_canonical !== '' && $google_canonical !== $expected ) {
			$technical_ok = false;
		}
		$indexed = 'PASS' === $verdict;
		$is_unindexed = in_array( $verdict, array( 'NEUTRAL', 'FAIL' ), true );
		$inbound = self::inbound_source_count( $audit );
		$content_risk = self::target_content_risk( $audit );
		$unindexed_link_plausible = $is_unindexed
			&& $technical_ok
			&& $technical_evidence_sufficient
			&& $inbound <= 1
			&& empty( $content_risk['block'] );
		$gate = array(
			'checked'      => true,
			'block'        => $is_unindexed && ! $unindexed_link_plausible,
			'indexed'      => $indexed,
			'is_unindexed' => $is_unindexed,
			'technical_ok' => $technical_ok,
			'technical_evidence_sufficient' => $technical_evidence_sufficient,
			'content_risk' => $content_risk,
			'reason'       => $is_unindexed ? ( $unindexed_link_plausible ? 'unindexed_internal_link_shortage_plausible' : 'unindexed_other_problem_or_not_link_shortage' ) : ( $indexed ? 'indexed' : 'inspection_unspecified' ),
			'verdict'      => $verdict,
			'coverage_state'=> (string) ( $status['coverageState'] ?? '' ),
			'robots_state' => $robots,
			'indexing_state'=> $indexing,
			'fetch_state'  => $fetch,
			'user_canonical'=> (string) ( $status['userCanonical'] ?? '' ),
			'google_canonical'=> (string) ( $status['googleCanonical'] ?? '' ),
			'referring_urls_count' => isset( $status['referringUrls'] ) && is_array( $status['referringUrls'] ) ? count( $status['referringUrls'] ) : 0,
			'last_crawl_time' => (string) ( $status['lastCrawlTime'] ?? '' ),
		);
		set_transient( $cache_key, $gate, 7 * DAY_IN_SECONDS );
		return $gate;
	}

	private static function build_proposal( array $target, array $source, array $audit, array $inspection, array $compat ) {
		$target_id = (int) $target['post_id'];
		$source_id = (int) ( $source['post_id'] ?? 0 );
		if ( $target_id < 1 || $source_id < 1 || $target_id === $source_id ) {
			return null;
		}
		$target_post = get_post( $target_id );
		$source_post = get_post( $source_id );
		if ( ! $target_post instanceof \WP_Post || ! $source_post instanceof \WP_Post || 'publish' !== $source_post->post_status ) {
			return null;
		}
		$target_url = get_permalink( $target_id );
		$source_url = get_permalink( $source_id );
		if ( ! is_string( $target_url ) || ! is_string( $source_url ) ) {
			return null;
		}
		if ( self::source_has_manual_link_to( $source, $target_url ) ) {
			return null;
		}
		$source_value = self::source_value_risk( $source_id );
		if ( ! empty( $source_value['block'] ) ) {
			return null;
		}

		$decision = isset( $target['decision'] ) && is_array( $target['decision'] ) ? $target['decision'] : array();
		$target_content_risk = self::target_content_risk( $audit );
		if ( ! empty( $inspection['is_unindexed'] ) && 'improve_internal_links' !== (string) ( $decision['action'] ?? '' ) ) {
			return null;
		}
		$cannibal = self::cannibalization_risk( $target_id, $source_id, (float) ( $source['_overlap_score'] ?? 0 ) );
		if ( ! empty( $cannibal['block'] ) ) {
			return null;
		}
		$anchor_data = self::natural_anchor( $target_post, $source_post );
		if ( empty( $anchor_data['anchor'] ) ) {
			return null;
		}
		$anchor = (string) $anchor_data['anchor'];
		$existing = ! empty( $compat['read_ready'] ) ? self::existing_rule_matches( $compat, $anchor, $target_id, $target_url ) : array( 'duplicate' => false, 'unknown' => true );
		if ( ! empty( $existing['duplicate'] ) ) {
			return null;
		}

		$confidence = (float) ( $decision['confidence'] ?? 0 );
		$overlap = (float) ( $source['_overlap_score'] ?? 0 );
		$confidence = min( 0.99, max( 0.0, $confidence + min( 0.10, $overlap * 0.4 ) ) );
		$reasons = array(
			'candidate_reason' => (string) ( $target['candidate_reason'] ?? '' ),
			'integrated_action'=> (string) ( $decision['action'] ?? 'hold' ),
			'internal_score'   => (float) ( $decision['internal_score'] ?? 0 ),
			'inbound_source_count' => self::inbound_source_count( $audit ),
			'inbound_link_count' => (int) ( $audit['internal_inbound'] ?? 0 ),
			'source_overlap'   => $overlap,
			'anchor_site_occurrences_excluding_target' => (int) ( $anchor_data['site_occurrences_excluding_target'] ?? 0 ),
			'anchor_target_occurrences' => (int) ( $anchor_data['target_occurrences'] ?? 0 ),
			'anchor_extended_surface_occurrences' => (int) ( $anchor_data['extended_surface_occurrences'] ?? 0 ),
			'anchor_source_occurrences' => (int) ( $anchor_data['source_occurrences'] ?? 0 ),
			'inspection'       => $inspection,
			'cannibalization'  => $cannibal,
			'source_value_risk' => $source_value,
			'target_content_risk' => $target_content_risk,
			'existing_rule_check' => $existing,
		);
		$min_conf = (float) Settings::get( 'internal_links_min_confidence', 0.85 );
		$inspection_required = (bool) Settings::get( 'internal_links_url_inspection_enabled', 1 );
		$inspection_safe = ! $inspection_required || ( ! empty( $inspection['checked'] ) && ( ! empty( $inspection['indexed'] ) || ( ! empty( $inspection['is_unindexed'] ) && ! empty( $inspection['technical_ok'] ) && ! empty( $inspection['technical_evidence_sufficient'] ) && 'unindexed_internal_link_shortage_plausible' === (string) ( $inspection['reason'] ?? '' ) ) ) );
		$auto_eligible = 'improve_internal_links' === (string) ( $decision['action'] ?? '' )
			&& $confidence >= $min_conf
			&& $inspection_safe
			&& ! empty( $compat['write_ready'] )
			&& empty( $inspection['block'] )
			&& empty( $target_content_risk['block'] )
			&& (int) ( $anchor_data['site_occurrences_excluding_target'] ?? 0 ) === 1
			&& (int) ( $anchor_data['target_occurrences'] ?? 0 ) === 0
			&& (int) ( $anchor_data['extended_surface_occurrences'] ?? 0 ) === 0
			&& (int) ( $anchor_data['source_occurrences'] ?? 0 ) === 1
			&& empty( $existing['unknown'] );

		$reason_json = wp_json_encode( $reasons, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $reason_json ) ) { return null; }
		$key = hash( 'sha256', self::ADAPTER_VERSION . '|' . $target_id . '|' . $source_id . '|' . self::normalize_anchor( $anchor ) . '|' . self::normalize_url( $target_url ) );
		return array(
			'proposal_key' => $key,
			'date_key' => DB::site_date_key(),
			'target_post_id' => $target_id,
			'source_post_id' => $source_id,
			'decision_id' => (int) ( $decision['id'] ?? 0 ),
			'status' => 'proposed',
			'anchor_text' => $anchor,
			'target_url' => $target_url,
			'source_url' => $source_url,
			'confidence' => round( $confidence, 3 ),
			'auto_eligible' => $auto_eligible ? 1 : 0,
			'reason_json' => $reason_json,
			'adapter_version' => self::ADAPTER_VERSION,
			'ilm_version' => (string) ( $compat['version'] ?? '' ),
			'schema_fingerprint' => (string) ( $compat['schema_fingerprint'] ?? '' ),
			'settings_fingerprint' => (string) ( $compat['settings_fingerprint'] ?? '' ),
			'plugin_db_version' => (string) ( $compat['plugin_db_version'] ?? '' ),
		);
	}

	private static function store_proposal( array $proposal ) {
		global $wpdb;
		$table = DB::table( 'internal_links' );
		$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT id,status FROM %i WHERE proposal_key = %s LIMIT 1', $table, $proposal['proposal_key'] ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			return new \WP_Error( 'marr_internal_link_proposal_read_failed', __( '内部リンク候補の保存状態を読み取れないため、保存を停止しました。データベースの状態を確認してください。', 'editorial-task-advisor' ) );
		}
		if ( is_array( $existing ) ) {
			if ( in_array( (string) $existing['status'], array( 'applied', 'rolled_back' ), true ) ) {
				return (int) $existing['id'];
			}
			$data = $proposal;
			unset( $data['proposal_key'], $data['date_key'], $data['status'] );
			$ok = $wpdb->update( $table, $data, array( 'id' => (int) $existing['id'] ) );
			return false === $ok ? new \WP_Error( 'marr_internal_link_proposal_update', '内部リンク候補を更新できませんでした。' ) : (int) $existing['id'];
		}
		$proposal['created_at'] = DB::now_mysql();
		$ok = $wpdb->insert( $table, $proposal );
		return false === $ok ? new \WP_Error( 'marr_internal_link_proposal_insert', '内部リンク候補を保存できませんでした。' ) : (int) $wpdb->insert_id;
	}

	private static function record_blocked_target( array $target, array $inspection ) {
		DB::event( 0, 'info', 'internal_link_target_blocked', '未インデックス記事の原因候補が内部リンク不足だけとは確認できないため、内部リンク施策から除外しました。', array( 'target_post_id' => (int) $target['post_id'], 'inspection' => $inspection ) );
	}


	/** Executor recovery receives the exact lease it already owns. */
	public static function delete_owned_rule( array $row, array $compat, $reason, array $lease = array() ) {
		return \MARR\Rebuild\Database\RunSession::execute( static function () use ( $row, $compat, $reason, $lease ) { return self::delete_owned_rule_on_owned_session( $row, $compat, $reason, $lease ); } );
	}

	private static function rollback_uncertain() {
		return new \WP_Error( 'marr_internal_links_rollback_uncertain', '内部リンク取消しの状態を確定できません。同じ操作を繰り返さず、ルールと履歴を確認してください。', array( 'state_uncertain' => true, 'do_not_retry' => true ) );
	}

	private static function rollback_lease_current( array $lease, $services ) {
		if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() || empty( $lease['owner'] ) || empty( $lease['fence'] ) ) { return false; }
		$current = $services->named_lock_token( self::LOCK_OPTION, (string) $lease['owner'] );
		return is_array( $current ) && (string) $current['owner'] === (string) $lease['owner'] && (int) $current['fence'] === (int) $lease['fence'] && (int) $current['expires_at'] >= time();
	}

	private static function rollback_marker( array &$state ) {
		if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() ) { $state['uncertain'] = true; return false; }
		$db = $state['db'];
		if ( false === $db->query( $db->prepare( 'RELEASE SAVEPOINT %i', $state['marker'] ) ) || '' !== $db->last_error ) { $state['uncertain'] = true; return false; }
		$state['marker_open'] = false;
		if ( false === $db->query( $db->prepare( 'SAVEPOINT %i', $state['marker'] ) ) || '' !== $db->last_error ) { $state['uncertain'] = true; return false; }
		$state['marker_open'] = true;
		return true;
	}

	/** Only the two short deletion/journal phases use this private boundary. */
	private static function rollback_transaction( array $lease, callable $write ) {
		global $wpdb;
		if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() ) { return self::rollback_uncertain(); }
		$services = \MARR\Rebuild\Database\Services::wordpress();
		if ( ! self::rollback_lease_current( $lease, $services ) ) { return self::rollback_uncertain(); }
		$state = array( 'db' => $wpdb, 'marker' => 'marr_ilm_' . str_replace( '-', '', wp_generate_uuid4() ), 'open' => false, 'marker_open' => false, 'uncertain' => false, 'commit_sent' => false );
		$result = null;
		try {
			$result = ( static function () use ( $write, $lease, $services, &$state ) {
				$db = $state['db'];
				if ( false === $db->query( 'START TRANSACTION' ) || '' !== $db->last_error ) { $state['uncertain'] = true; return self::rollback_uncertain(); }
				$state['open'] = true;
				if ( false === $db->query( $db->prepare( 'SAVEPOINT %i', $state['marker'] ) ) || '' !== $db->last_error ) { throw new \RuntimeException( 'Rollback marker missing.' ); }
				$state['marker_open'] = true;
				$locked = $db->get_row( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s FOR UPDATE', $db->options, self::LOCK_OPTION ), ARRAY_A );
				if ( '' !== $db->last_error || ! is_array( $locked ) || ! self::rollback_lease_current( $lease, $services ) ) { return new \WP_Error( 'marr_internal_links_rollback_lease', '取消しロックの現在の所有関係を固定できません。' ); }
				if ( ! self::rollback_engine( $db->options, $db ) ) { return new \WP_Error( 'marr_internal_links_rollback_engine', '取消しロックを一緒に保護できるDB形式ではありません。' ); }
				$result = call_user_func_array( $write, array( &$state ) );
				if ( is_wp_error( $result ) ) { return $result; }
				if ( ! self::rollback_marker( $state ) || ! self::rollback_lease_current( $lease, $services ) ) { $state['uncertain'] = true; return self::rollback_uncertain(); }
				if ( false === $db->query( $db->prepare( 'RELEASE SAVEPOINT %i', $state['marker'] ) ) || '' !== $db->last_error ) { $state['uncertain'] = true; return self::rollback_uncertain(); }
				$state['marker_open'] = false;
				$state['commit_sent'] = true;
				if ( false === $db->query( 'COMMIT' ) || '' !== $db->last_error ) { $state['uncertain'] = true; return self::rollback_uncertain(); }
				$state['open'] = false;
				return \MARR\Rebuild\Database\RunSession::isCurrent() ? $result : self::rollback_uncertain();
			} )();
		} catch ( \Throwable $failure ) {
			if ( $state['commit_sent'] ) { $state['uncertain'] = true; }
			$result = new \WP_Error( 'marr_internal_links_rollback_write_failed', '取消しの保存中にエラーが発生したため、今回の処理を停止します。' );
		} finally {
			if ( $state['open'] && ! $state['uncertain'] ) {
				try {
					if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() || ! $state['marker_open']
						|| false === $state['db']->query( $state['db']->prepare( 'ROLLBACK TO SAVEPOINT %i', $state['marker'] ) ) || '' !== $state['db']->last_error
						|| false === $state['db']->query( 'ROLLBACK' ) || '' !== $state['db']->last_error || ! \MARR\Rebuild\Database\RunSession::isCurrent() ) { $state['uncertain'] = true; }
				} catch ( \Throwable $rollback_failure ) { $state['uncertain'] = true; }
			}
		}
		return $state['uncertain'] ? self::rollback_uncertain() : $result;
	}

	private static function rollback_engine( $table, $db ) {
		$engine = $db->get_row( $db->prepare( 'SHOW TABLE STATUS LIKE %s', $db->esc_like( $table ) ), ARRAY_A );
		return '' === $db->last_error && is_array( $engine ) && $table === (string) $engine['Name'] && 'innodb' === strtolower( (string) ( $engine['Engine'] ?? '' ) );
	}

	private static function delete_owned_rule_on_owned_session( array $row, array $compat, $reason, array $lease ) {
		global $wpdb;
		if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() ) { return self::rollback_uncertain(); }
		$services = \MARR\Rebuild\Database\Services::wordpress();
		$rule_id = (int) ( $row['ilm_rule_id'] ?? 0 );
		$proposal_id = (int) ( $row['id'] ?? 0 );
		if ( $proposal_id < 1 || $rule_id < 1 || ! in_array( (string) ( $row['status'] ?? '' ), array( 'applied', 'validating', 'rollback_validating' ), true ) ) {
			return new \WP_Error( 'marr_internal_links_delete_not_owned', 'AI編集部が作成したと確認できるルールではないため削除しません。' );
		}
		$table = (string) ( $compat['table'] ?? '' );
		$pk = (string) ( $compat['map']['primary_key'] ?? '' );
		if ( $table !== $wpdb->prefix . self::TABLE_SUFFIX || ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/D', $pk ) || empty( $compat['write_ready'] ) ) {
			return new \WP_Error( 'marr_internal_links_rollback_compat', '取消し対象のテーブルと識別列を確認できません。' );
		}
		$rollback = self::rollback_transaction( $lease, static function ( array &$state ) use ( $row, $compat, $reason, $table, $pk, $rule_id, $proposal_id ) {
			$db = $state['db'];
			$current_proposal = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 1 FOR UPDATE', DB::table( 'internal_links' ), $proposal_id ), ARRAY_A );
			if ( '' !== $db->last_error || ! is_array( $current_proposal ) || $current_proposal !== $row ) { return new \WP_Error( 'marr_internal_links_rollback_proposal_changed', '取消し対象の現在の記録が変わったため削除しません。' ); }
			$current = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE %i = %d LIMIT 1 FOR UPDATE', $table, $pk, $rule_id ), ARRAY_A );
			if ( '' !== $db->last_error ) { return new \WP_Error( 'marr_internal_links_delete_current_read_failed', '削除対象ルールの現在状態を読み取れないため停止します。' ); }
			$metadata = self::read_ilm_schema_metadata( $table );
			if ( ! self::rollback_engine( DB::table( 'internal_links' ), $db ) || ! is_array( $metadata ) || $table !== (string) ( $metadata['status']['Name'] ?? '' ) || 'innodb' !== strtolower( (string) ( $metadata['status']['Engine'] ?? '' ) )
				|| ! isset( $compat['columns'] ) || $metadata['columns'] !== $compat['columns'] || self::map_ilm_columns( $metadata['columns'] ) !== $compat['map'] ) { return new \WP_Error( 'marr_internal_links_rollback_engine_or_schema', 'ルールと取消し記録を一緒に復元できる現在のDB形式・列を確認できません。' ); }
			if ( is_array( $current ) ) {
				$after = json_decode( (string) ( $row['after_json'] ?? '' ), true );
				$signature = is_array( $after ) ? ( $after['row_signature'] ?? null ) : null;
				if ( ! is_string( $signature ) || ! preg_match( '/^[a-f0-9]{64}$/D', $signature )
					|| ! hash_equals( $signature, self::safe_row_signature( $current ) )
					|| ! self::written_rule_matches( $current, $compat, $row ) ) {
					return new \WP_Error( 'marr_internal_links_delete_signature_mismatch', '対象ルールの保存時の状態を確認できないか、その後に変更されているため削除しません。' );
				}
			}
			if ( ! self::rollback_marker( $state ) ) { return self::rollback_uncertain(); }
			if ( is_array( $current ) ) {
				$deleted = $db->query( $db->prepare( 'DELETE FROM %i WHERE %i = %d', $table, $pk, $rule_id ) );
				if ( ! self::rollback_marker( $state ) ) { return self::rollback_uncertain(); }
				if ( 1 !== (int) $deleted ) { return new \WP_Error( 'marr_internal_links_delete_failed', 'ルールを一意に削除できないため今回の処理を戻します。' ); }
			}
			$remaining = $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM %i WHERE %i = %d', $table, $pk, $rule_id ) );
			if ( '' !== $db->last_error || null === $remaining || 0 !== (int) $remaining ) { return new \WP_Error( 'marr_internal_links_delete_readback_failed', 'ルールの不在を読み戻し確認できません。' ); }
			$now = DB::now_mysql();
			$rollback = array( 'operation_id' => wp_generate_uuid4(), 'reason' => (string) $reason, 'rule_id' => $rule_id, 'db_absence_verified' => true, 'frontend_absence_verified' => false, 'rolled_back_at' => $now );
			$json = wp_json_encode( $rollback, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			if ( ! is_string( $json ) ) { return new \WP_Error( 'marr_internal_links_rollback_json_encode', '取消し記録をJSON化できないため削除を確定しません。' ); }
			if ( ! self::rollback_marker( $state ) ) { return self::rollback_uncertain(); }
			$updated = $db->update( DB::table( 'internal_links' ), array( 'status' => 'rollback_validating', 'rolled_back_at' => $now, 'rollback_json' => $json ), array( 'id' => $proposal_id, 'ilm_rule_id' => $rule_id, 'status' => $row['status'] ) );
			if ( ! self::rollback_marker( $state ) ) { return self::rollback_uncertain(); }
			if ( false === $updated || ! in_array( (int) $updated, 'rollback_validating' === (string) $row['status'] ? array( 0, 1 ) : array( 1 ), true ) ) { return new \WP_Error( 'marr_internal_links_rollback_log_failed', '取消し記録を保存できないため削除を確定しません。' ); }
			$audit = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 1 FOR UPDATE', DB::table( 'internal_links' ), $proposal_id ), ARRAY_A );
			if ( '' !== $db->last_error || ! is_array( $audit ) || 'rollback_validating' !== (string) $audit['status'] || (int) $audit['ilm_rule_id'] !== $rule_id || $now !== (string) $audit['rolled_back_at'] || $json !== (string) $audit['rollback_json'] ) { return new \WP_Error( 'marr_internal_links_rollback_log_failed', '取消し記録を読み戻し確認できません。' ); }
			return array( 'rollback' => $rollback, 'journal_json' => $json );
		} );
		if ( is_wp_error( $rollback ) ) { return $rollback; }
		if ( ! self::rollback_lease_current( $lease, $services ) ) { return self::rollback_uncertain(); }
		$absence = self::verify_frontend_rule_absent( (string) ( $row['source_url'] ?? '' ), $rule_id, (string) ( $row['anchor_text'] ?? '' ), (string) ( $row['target_url'] ?? '' ) );
		if ( ! self::rollback_lease_current( $lease, $services ) ) { return self::rollback_uncertain(); }
		if ( is_wp_error( $absence ) ) {
			DB::event( 0, 'error', 'internal_link_rollback_frontend_not_clean', 'DB上ではルールを削除しましたが、実ページの不在を確認できません。履歴とキャッシュを確認してください。', array( 'proposal_id' => $proposal_id, 'rule_id' => $rule_id ) );
			return $absence;
		}
		$final_rollback = $rollback['rollback'];
		$final_rollback['frontend_absence_verified'] = true;
		$final_rollback['frontend_verification'] = $absence;
		$final_json = wp_json_encode( $final_rollback, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $final_json ) ) { return new \WP_Error( 'marr_internal_links_rollback_final_json_encode', '最終取消し記録をJSON化できません。' ); }
		$final = self::rollback_transaction( $lease, static function ( array &$state ) use ( $proposal_id, $rule_id, $rollback, $final_json ) {
			$db = $state['db'];
			$audit = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 1 FOR UPDATE', DB::table( 'internal_links' ), $proposal_id ), ARRAY_A );
			if ( '' !== $db->last_error || ! is_array( $audit ) || ! self::rollback_engine( DB::table( 'internal_links' ), $db ) || 'rollback_validating' !== (string) $audit['status'] || (int) $audit['ilm_rule_id'] !== $rule_id || $rollback['rollback']['rolled_back_at'] !== (string) $audit['rolled_back_at'] || $rollback['journal_json'] !== (string) $audit['rollback_json'] ) { return new \WP_Error( 'marr_internal_links_rollback_final_log_failed', '別の取消し記録へ変化したため古い表示確認結果を反映しません。' ); }
			if ( ! self::rollback_marker( $state ) ) { return self::rollback_uncertain(); }
			$updated = $db->update( DB::table( 'internal_links' ), array( 'status' => 'rolled_back', 'rollback_json' => $final_json ), array( 'id' => $proposal_id, 'ilm_rule_id' => $rule_id, 'status' => 'rollback_validating', 'rolled_back_at' => $rollback['rollback']['rolled_back_at'], 'rollback_json' => $rollback['journal_json'] ) );
			if ( ! self::rollback_marker( $state ) ) { return self::rollback_uncertain(); }
			if ( 1 !== (int) $updated ) { return new \WP_Error( 'marr_internal_links_rollback_final_log_failed', '最終取消し記録を一意に保存できません。' ); }
			return true;
		} );
		if ( is_wp_error( $final ) ) { return $final; }
		DB::event( 0, 'info', 'internal_link_rolled_back', 'AI編集部が作成したルールだけを削除し、DB・実ページで不在を確認しました。', $final_rollback );
		return $final_rollback;
	}

	public static function verify_frontend_rule( $source_url, $rule_id, $anchor, $target_url ) {
		$url = add_query_arg( 'marr_ilm_verify', rawurlencode( wp_generate_uuid4() ), $source_url );
		$response = wp_safe_remote_get( $url, array( 'timeout' => 20, 'redirection' => 0, 'headers' => array( 'Cache-Control' => 'no-cache', 'Pragma' => 'no-cache' ) ) );
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'marr_internal_links_loopback_transport', $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return new \WP_Error( 'marr_internal_links_loopback_http', '実ページ確認がHTTP ' . $code . ' でした。' );
		}
		$html = (string) wp_remote_retrieve_body( $response );
		if ( ! self::frontend_rule_tag_matches( $html, $rule_id, $anchor, $target_url ) ) {
			return new \WP_Error( 'marr_internal_links_rule_render_mismatch', '同一リンク要素上でInternal Links ManagerのルールID・対象URL・アンカーを一致確認できません。' );
		}
		return array( 'http_status' => $code, 'same_anchor_tag_verified' => true, 'rule_marker_verified' => true, 'anchor_target_verified' => true );
	}

	private static function verify_frontend_rule_absent( $source_url, $rule_id, $anchor, $target_url ) {
		if ( '' === trim( (string) $source_url ) ) {
			return new \WP_Error( 'marr_internal_links_rollback_source_missing', 'ロールバック後の実ページ確認URLがありません。' );
		}
		$url = add_query_arg( 'marr_ilm_rollback_verify', rawurlencode( wp_generate_uuid4() ), $source_url );
		$response = wp_safe_remote_get( $url, array( 'timeout' => 20, 'redirection' => 0, 'headers' => array( 'Cache-Control' => 'no-cache', 'Pragma' => 'no-cache' ) ) );
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'marr_internal_links_rollback_loopback_transport', $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return new \WP_Error( 'marr_internal_links_rollback_loopback_http', 'ロールバック後の実ページ確認がHTTP ' . $code . ' でした。' );
		}
		$html = (string) wp_remote_retrieve_body( $response );
		if ( self::frontend_rule_id_present( $html, $rule_id ) ) {
			return new \WP_Error( 'marr_internal_links_rollback_rule_still_rendered', '削除したInternal Links ManagerルールIDが実ページに残っています。プラグインまたはページキャッシュの確認が必要です。' );
		}
		if ( '' !== $target_url && '' !== $anchor && self::frontend_anchor_target_present( $html, $anchor, $target_url ) ) {
			return new \WP_Error( 'marr_internal_links_rollback_anchor_still_rendered', '削除対象と同じURL・アンカーのリンクが実ページに残っています。手動リンクかキャッシュかを人間が確認してください。' );
		}
		return array( 'http_status' => $code, 'rule_marker_absent' => true, 'anchor_target_absent' => true );
	}

	private static function frontend_rule_tag_matches( $html, $rule_id, $anchor, $target_url ) {
		$rule_id = (int) $rule_id;
		$expected_anchor = self::normalize_anchor( $anchor );
		$expected_url = self::normalize_url( $target_url );
		if ( $rule_id < 1 || '' === $expected_anchor || '' === $expected_url ) { return false; }
		foreach ( self::frontend_anchor_tags( $html ) as $tag ) {
			if ( ! self::anchor_tag_has_rule_id( $tag, $rule_id ) ) { continue; }
			$signature = self::anchor_tag_signature( $tag );
			if ( '' === $signature['url'] || '' === $signature['anchor'] ) { continue; }
			if ( hash_equals( $expected_url, $signature['url'] ) && hash_equals( $expected_anchor, $signature['anchor'] ) ) { return true; }
		}
		return false;
	}

	private static function frontend_rule_id_present( $html, $rule_id ) {
		$rule_id = (int) $rule_id;
		if ( $rule_id < 1 ) { return false; }
		foreach ( self::frontend_anchor_tags( $html ) as $tag ) {
			if ( self::anchor_tag_has_rule_id( $tag, $rule_id ) ) { return true; }
		}
		return false;
	}

	private static function frontend_anchor_target_present( $html, $anchor, $target_url ) {
		$expected_anchor = self::normalize_anchor( $anchor );
		$expected_url = self::normalize_url( $target_url );
		if ( '' === $expected_anchor || '' === $expected_url ) { return false; }
		foreach ( self::frontend_anchor_tags( $html ) as $tag ) {
			$signature = self::anchor_tag_signature( $tag );
			if ( '' !== $signature['url'] && '' !== $signature['anchor'] && hash_equals( $expected_url, $signature['url'] ) && hash_equals( $expected_anchor, $signature['anchor'] ) ) { return true; }
		}
		return false;
	}

	private static function frontend_anchor_tags( $html ) {
		$matches = array();
		preg_match_all( '/<a\b[^>]*>.*?<\/a>/isu', (string) $html, $matches );
		return isset( $matches[0] ) && is_array( $matches[0] ) ? $matches[0] : array();
	}

	private static function anchor_tag_has_rule_id( $tag, $rule_id ) {
		$attrs = array();
		preg_match_all( '/\bdata-internallinksmanager[^=\s>]*\s*=\s*(["\'])(.*?)\1/isu', (string) $tag, $attrs, PREG_SET_ORDER );
		foreach ( is_array( $attrs ) ? $attrs : array() as $attr ) {
			if ( isset( $attr[2] ) && (int) trim( html_entity_decode( (string) $attr[2], ENT_QUOTES, 'UTF-8' ) ) === (int) $rule_id ) { return true; }
		}
		return false;
	}

	private static function anchor_tag_signature( $tag ) {
		$href = '';
		if ( preg_match( '/\bhref\s*=\s*(["\'])(.*?)\1/isu', (string) $tag, $match ) ) {
			$href = html_entity_decode( (string) ( $match[2] ?? '' ), ENT_QUOTES, 'UTF-8' );
		}
		$inner = '';
		if ( preg_match( '/<a\b[^>]*>(.*?)<\/a>/isu', (string) $tag, $match ) ) {
			$inner = (string) ( $match[1] ?? '' );
		}
		return array( 'url' => self::normalize_url( $href ), 'anchor' => self::normalize_anchor( wp_strip_all_tags( $inner ) ) );
	}

	public static function probe_compatibility() {
		global $wpdb;
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		$plugin_file = '';
		$plugin_data = array();
		foreach ( is_array( $plugins ) ? $plugins : array() as $file => $data ) {
			$name = isset( $data['Name'] ) ? (string) $data['Name'] : '';
			if ( 0 === strpos( (string) $file, 'seo-automated-link-building/' ) || false !== stripos( $name, 'Internal Links Manager' ) ) {
				$plugin_file = (string) $file;
				$plugin_data = is_array( $data ) ? $data : array();
				break;
			}
		}
		if ( '' === $plugin_file ) {
			return array( 'version' => '', 'plugin_file' => '', 'read_ready' => false, 'write_ready' => false, 'reason' => 'plugin_not_found', 'schema_fingerprint' => '', 'map' => array() );
		}
		$active = function_exists( 'is_plugin_active' ) && is_plugin_active( $plugin_file );
		if ( function_exists( 'is_plugin_active_for_network' ) && is_plugin_active_for_network( $plugin_file ) ) {
			$active = true;
		}
		$version = trim( (string) ( $plugin_data['Version'] ?? '' ) );
		if ( ! $active ) {
			return array( 'version' => $version, 'plugin_file' => $plugin_file, 'read_ready' => false, 'write_ready' => false, 'reason' => 'plugin_inactive', 'schema_fingerprint' => '', 'map' => array() );
		}
		if ( ! hash_equals( self::SUPPORTED_ILM_VERSION, $version ) ) {
			return array( 'version' => $version, 'plugin_file' => $plugin_file, 'read_ready' => false, 'write_ready' => false, 'reason' => 'unsupported_version', 'schema_fingerprint' => '', 'settings_fingerprint' => '', 'plugin_db_version' => '', 'map' => array() );
		}
		$plugin_settings = get_option( 'seo-automated-link-building_settings', null );
		$plugin_db_version = trim( (string) get_option( 'seo-automated-link-building_db_version', '' ) );
		$runtime_options_present = null !== $plugin_settings && '' !== $plugin_db_version;
		$settings_fingerprint = hash( 'sha256', maybe_serialize( $plugin_settings ) );
		$table = $wpdb->prefix . self::TABLE_SUFFIX;
		$pattern = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $table ) : addcslashes( $table, '_%\\' );
		$found = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $pattern ) );
		if ( ! hash_equals( $table, $found ) ) {
			return array( 'version' => $version, 'plugin_file' => $plugin_file, 'table' => $table, 'read_ready' => false, 'write_ready' => false, 'reason' => 'expected_table_missing', 'schema_fingerprint' => '', 'settings_fingerprint' => $settings_fingerprint, 'plugin_db_version' => $plugin_db_version, 'map' => array() );
		}
		$metadata = self::read_ilm_schema_metadata( $table );
		if ( false === $metadata ) {
			return array( 'version' => $version, 'plugin_file' => $plugin_file, 'table' => $table, 'read_ready' => false, 'write_ready' => false, 'reason' => 'schema_unreadable', 'schema_fingerprint' => '', 'settings_fingerprint' => $settings_fingerprint, 'plugin_db_version' => $plugin_db_version, 'map' => array() );
		}
		$columns = $metadata['columns'];
		$indexes = $metadata['indexes'];
		$status = $metadata['status'];
		$engine = strtolower( trim( (string) ( $status['Engine'] ?? '' ) ) );
		$fingerprint_payload = array();
		foreach ( $columns as $column ) {
			$fingerprint_payload[] = array(
				'Field' => (string) ( $column['Field'] ?? '' ), 'Type' => (string) ( $column['Type'] ?? '' ), 'Null' => (string) ( $column['Null'] ?? '' ), 'Key' => (string) ( $column['Key'] ?? '' ), 'Default' => $column['Default'] ?? null, 'Extra' => (string) ( $column['Extra'] ?? '' ),
			);
		}
		foreach ( is_array( $indexes ) ? $indexes : array() as $index ) {
			$fingerprint_payload[] = array( 'index' => (string) ( $index['Key_name'] ?? '' ), 'column' => (string) ( $index['Column_name'] ?? '' ), 'non_unique' => (int) ( $index['Non_unique'] ?? 1 ) );
		}
		$schema_fingerprint = hash( 'sha256', wp_json_encode( $fingerprint_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		$map = self::map_ilm_columns( $columns );
		$read_ready = ! empty( $map['primary_key'] ) && ! empty( $map['anchor'] ) && ( ! empty( $map['target_url'] ) || ! empty( $map['target_post_id'] ) );
		$semantic_types_safe = self::ilm_known_semantics_safely_mapped( $columns, $map );
		// A per-rule link cap is mandatory for automatic writes. If 3.1.1's live schema
		// cannot expose it as a numeric field, observation remains available but writes stop.
		$write_semantics_ready = $semantic_types_safe && ! empty( $map['max_links'] );
		$write_ready = $read_ready && $runtime_options_present && 'innodb' === $engine && $write_semantics_ready && self::required_columns_supported( $columns, $map );
		$reason = $write_ready ? 'compatible' : ( ! $runtime_options_present ? 'plugin_runtime_options_missing' : ( 'innodb' !== $engine ? 'external_table_not_innodb' : ( ! $semantic_types_safe ? 'known_semantic_column_type_mismatch' : ( empty( $map['max_links'] ) ? 'link_limit_column_not_safely_mapped' : ( $read_ready ? 'required_columns_not_safely_mapped' : 'required_semantic_columns_not_mapped' ) ) ) ) );
		return array(
			'version' => $version, 'plugin_file' => $plugin_file, 'table' => $table, 'engine' => $engine,
			'read_ready' => $read_ready, 'write_ready' => $write_ready, 'reason' => $reason,
			'schema_fingerprint' => $schema_fingerprint, 'settings_fingerprint' => $settings_fingerprint, 'plugin_db_version' => $plugin_db_version, 'map' => $map, 'columns' => $columns,
		);
	}

	private static function read_ilm_schema_metadata( $table ) {
		global $wpdb;
		$columns = $wpdb->get_results( $wpdb->prepare( 'SHOW FULL COLUMNS FROM %i', $table ), ARRAY_A );
		if ( ! is_array( $columns ) || empty( $columns ) || ! empty( $wpdb->last_error ) ) { return false; }
		$indexes = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A );
		if ( ! is_array( $indexes ) || ! empty( $wpdb->last_error ) ) { return false; }
		$pattern = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $table ) : addcslashes( $table, '_%\\' );
		$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $pattern ), ARRAY_A );
		if ( ! is_array( $status ) || ! empty( $wpdb->last_error ) ) { return false; }
		return array( 'columns' => $columns, 'indexes' => $indexes, 'status' => $status );
	}

	private static function map_ilm_columns( array $columns ) {
		$meta = array();
		$pk = '';
		foreach ( $columns as $column ) {
			$name = (string) ( $column['Field'] ?? '' );
			if ( '' === $name ) { continue; }
			$meta[ strtolower( $name ) ] = $column;
			if ( false !== stripos( (string) ( $column['Extra'] ?? '' ), 'auto_increment' )
				&& self::ilm_column_type_supported( $column, 'numeric' ) ) {
				$pk = $name;
			}
		}
		$pick = static function ( array $aliases, $kind ) use ( $meta ) {
			foreach ( $aliases as $alias ) {
				$key = strtolower( $alias );
				if ( ! isset( $meta[ $key ] ) || ! self::ilm_column_type_supported( $meta[ $key ], $kind ) ) {
					continue;
				}
				return (string) ( $meta[ $key ]['Field'] ?? '' );
			}
			return '';
		};
		return array(
			'primary_key' => $pk,
			'anchor' => $pick( array( 'keywords', 'keyword', 'anchor_text', 'anchor' ), 'string' ),
			'target_url' => $pick( array( 'custom_url', 'target_url', 'link_url', 'url', 'href' ), 'string' ),
			// `page` is intentionally accepted only when its SQL type proves it is numeric.
			'target_post_id' => $pick( array( 'page_id', 'target_post_id', 'post_id', 'page' ), 'numeric' ),
			'use_custom_url' => $pick( array( 'use_custom_url', 'custom_url_enabled', 'is_custom_url' ), 'numeric' ),
			'internal_title' => $pick( array( 'internal_title', 'name' ), 'string' ),
			'link_title' => $pick( array( 'link_title', 'title_attribute', 'title' ), 'string' ),
			'max_links' => $pick( array( 'number_of_links', 'max_links', 'links_per_page' ), 'numeric' ),
			'case_sensitive' => $pick( array( 'case_sensitive' ), 'numeric' ),
			'priority' => $pick( array( 'priority' ), 'numeric' ),
			'nofollow' => $pick( array( 'nofollow', 'no_follow' ), 'numeric' ),
			'follow' => $pick( array( 'follow', 'dofollow' ), 'numeric' ),
			'new_tab' => $pick( array( 'new_tab', 'open_new_tab' ), 'numeric' ),
			'partial_replacement' => $pick( array( 'partial_replacement', 'partial_replace' ), 'numeric' ),
			'active' => $pick( array( 'active' ), 'numeric' ),
			'created_at' => $pick( array( 'created_at', 'created' ), 'datetime' ),
			'updated_at' => $pick( array( 'updated_at', 'modified_at', 'updated' ), 'datetime' ),
		);
	}

	private static function ilm_column_type_supported( array $column, $kind ) {
		$type = strtolower( trim( (string) ( $column['Type'] ?? '' ) ) );
		if ( '' === $type ) { return false; }
		switch ( (string) $kind ) {
			case 'numeric':
				return (bool) preg_match( '/^(?:tinyint|smallint|mediumint|int|integer|bigint|decimal|numeric|float|double|real|bit|bool|boolean)\b/i', $type );
			case 'datetime':
				return (bool) preg_match( '/^(?:date|datetime|timestamp)\b/i', $type );
			case 'string':
				return (bool) preg_match( '/^(?:tinytext|text|mediumtext|longtext|char|varchar|tinyblob|blob|mediumblob|longblob)\b/i', $type );
			default:
				return false;
		}
	}

	private static function ilm_known_semantics_safely_mapped( array $columns, array $map ) {
		$families = array(
			'target_post_id' => array( 'page_id', 'target_post_id', 'post_id', 'page' ),
			'use_custom_url' => array( 'use_custom_url', 'custom_url_enabled', 'is_custom_url' ),
			'max_links' => array( 'number_of_links', 'max_links', 'links_per_page' ),
			'case_sensitive' => array( 'case_sensitive' ),
			'priority' => array( 'priority' ),
			'nofollow' => array( 'nofollow', 'no_follow' ),
			'follow' => array( 'follow', 'dofollow' ),
			'new_tab' => array( 'new_tab', 'open_new_tab' ),
			'partial_replacement' => array( 'partial_replacement', 'partial_replace' ),
			'active' => array( 'active' ),
		);
		$present = array();
		foreach ( $columns as $column ) {
			$present[ strtolower( (string) ( $column['Field'] ?? '' ) ) ] = true;
		}
		foreach ( $families as $semantic => $aliases ) {
			$alias_present = false;
			foreach ( $aliases as $alias ) {
				if ( isset( $present[ strtolower( $alias ) ] ) ) { $alias_present = true; break; }
			}
			if ( $alias_present && empty( $map[ $semantic ] ) ) {
				return false;
			}
		}
		return true;
	}

	private static function required_columns_supported( array $columns, array $map ) {
		$supported = array_values( array_filter( $map ) );
		foreach ( $columns as $column ) {
			$name = (string) ( $column['Field'] ?? '' );
			$extra = strtolower( (string) ( $column['Extra'] ?? '' ) );
			$nullable = 'YES' === strtoupper( (string) ( $column['Null'] ?? 'NO' ) );
			$has_default = array_key_exists( 'Default', $column ) && null !== $column['Default'];
			if ( false !== strpos( $extra, 'auto_increment' ) || $nullable || $has_default ) {
				continue;
			}
			if ( ! in_array( $name, $supported, true ) ) {
				return false;
			}
		}
		return true;
	}


	public static function existing_rule_matches( array $compat, $anchor, $target_post_id, $target_url ) {
		global $wpdb;
		if ( empty( $compat['read_ready'] ) ) {
			return array( 'duplicate' => false, 'unknown' => true, 'anchor_count' => 0, 'target_count' => 0 );
		}
		$table = $compat['table'];
		$map = $compat['map'];
		$columns = array( $map['primary_key'], $map['anchor'] );
		if ( ! empty( $map['target_url'] ) ) { $columns[] = $map['target_url']; }
		if ( ! empty( $map['target_post_id'] ) ) { $columns[] = $map['target_post_id']; }
		$columns = array_values( array_unique( array_filter( $columns ) ) );
		if ( empty( $columns ) ) {
			return array( 'duplicate' => false, 'unknown' => true, 'anchor_count' => 0, 'target_count' => 0 );
		}
		$rule_count_raw = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		if ( '' !== $wpdb->last_error || null === $rule_count_raw ) {
			return array( 'duplicate' => false, 'unknown' => true, 'anchor_count' => 0, 'target_count' => 0, 'reason' => 'rule_count_unreadable' );
		}
		$rule_count = (int) $rule_count_raw;
		if ( $rule_count < 0 || $rule_count > 5000 ) {
			return array( 'duplicate' => false, 'unknown' => true, 'anchor_count' => 0, 'target_count' => 0, 'reason' => 'rule_count_out_of_safe_bounds' );
		}
		// The compatibility map contributes at most four distinct identifiers.
		switch ( count( $columns ) ) {
			case 1:
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %i FROM %i LIMIT %d', $columns[0], $table, 5001 ), ARRAY_A );
				break;
			case 2:
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %i, %i FROM %i LIMIT %d', $columns[0], $columns[1], $table, 5001 ), ARRAY_A );
				break;
			case 3:
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %i, %i, %i FROM %i LIMIT %d', $columns[0], $columns[1], $columns[2], $table, 5001 ), ARRAY_A );
				break;
			default:
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %i, %i, %i, %i FROM %i LIMIT %d', $columns[0], $columns[1], $columns[2], $columns[3], $table, 5001 ), ARRAY_A );
		}
		// The source may grow after COUNT; never normalize a truncated rule set.
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) || count( $rows ) > 5000 ) {
			return array( 'duplicate' => false, 'unknown' => true, 'anchor_count' => 0, 'target_count' => 0 );
		}
		$anchor_count = 0;
		$target_count = 0;
		$normalized_anchor = self::normalize_anchor( (string) $anchor );
		$normalized_target = self::normalize_url( (string) $target_url );
		foreach ( $rows as $rule ) {
			$anchors = self::rule_anchors( $rule[ $map['anchor'] ] ?? '' );
			foreach ( $anchors as $rule_anchor ) {
				if ( '' !== $normalized_anchor && hash_equals( $normalized_anchor, self::normalize_anchor( $rule_anchor ) ) ) {
					++$anchor_count;
					break;
				}
			}
			$target_match = false;
			if ( ! empty( $map['target_url'] ) && isset( $rule[ $map['target_url'] ] ) ) {
				$rule_url = self::normalize_url( (string) $rule[ $map['target_url'] ] );
				$target_match = '' !== $normalized_target && '' !== $rule_url && hash_equals( $normalized_target, $rule_url );
			}
			if ( ! $target_match && ! empty( $map['target_post_id'] ) && isset( $rule[ $map['target_post_id'] ] ) ) {
				$target_match = (int) $rule[ $map['target_post_id'] ] === (int) $target_post_id;
			}
			if ( $target_match ) { ++$target_count; }
		}
		return array( 'duplicate' => $anchor_count > 0 || $target_count > 0, 'unknown' => false, 'anchor_count' => $anchor_count, 'target_count' => $target_count );
	}

	private static function rule_anchors( $value ) {
		$value = maybe_unserialize( $value );
		if ( is_array( $value ) ) {
			$flat = array();
			array_walk_recursive( $value, static function ( $item ) use ( &$flat ) {
				if ( is_scalar( $item ) ) { $flat[] = trim( (string) $item ); }
			} );
			return array_values( array_filter( array_unique( $flat ), 'strlen' ) );
		}
		$value = trim( (string) $value );
		if ( '' === $value ) { return array(); }
		$parts = preg_split( '/[;,\r\n]+/u', $value );
		if ( ! is_array( $parts ) ) { return array( $value ); }
		return array_values( array_filter( array_unique( array_map( 'trim', $parts ) ), 'strlen' ) );
	}

	/** Match the executor's saved row signature without requiring Premium code. */
	private static function safe_row_signature( array $row ) {
		$copy = array();
		foreach ( $row as $key => $value ) {
			$key_l = strtolower( (string) $key );
			if ( preg_match( '/(?:^|_)(?:api_?key|access_?token|refresh_?token|token|secret|password|private_?key)(?:$|_)/i', $key_l ) ) { continue; }
			$copy[ $key ] = is_scalar( $value ) || null === $value ? $value : '[non-scalar]';
		}
		return hash( 'sha256', wp_json_encode( $copy, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}

	public static function written_rule_matches( $written, array $compat, array $row ) {
		if ( ! is_array( $written ) ) { return false; }
		$map = $compat['map'];
		if ( ! isset( $written[ $map['anchor'] ] ) ) { return false; }
		$expected_anchor = self::normalize_anchor( (string) $row['anchor_text'] );
		$anchor_match = false;
		foreach ( self::rule_anchors( $written[ $map['anchor'] ] ) as $written_anchor ) {
			if ( '' !== $expected_anchor && hash_equals( $expected_anchor, self::normalize_anchor( $written_anchor ) ) ) { $anchor_match = true; break; }
		}
		if ( ! $anchor_match ) { return false; }
		$target_match = false;
		if ( ! empty( $map['target_url'] ) && isset( $written[ $map['target_url'] ] ) ) {
			$target_match = self::normalize_url( (string) $written[ $map['target_url'] ] ) === self::normalize_url( (string) $row['target_url'] );
		}
		if ( ! $target_match && ! empty( $map['target_post_id'] ) && isset( $written[ $map['target_post_id'] ] ) ) {
			$target_match = (int) $written[ $map['target_post_id'] ] === (int) $row['target_post_id'];
		}
		return $target_match;
	}

	public static function natural_anchor( \WP_Post $target_post, \WP_Post $source_post, $required_anchor = '' ) {
		$paragraphs = self::safe_paragraphs( parse_blocks( (string) $source_post->post_content ) );
		if ( empty( $paragraphs ) ) {
			return array( 'anchor' => '' );
		}
		$candidates = $required_anchor !== '' ? array( (string) $required_anchor ) : self::anchor_candidates( (string) $target_post->post_title );
		foreach ( $candidates as $candidate ) {
			$candidate = trim( (string) $candidate );
			if ( ! self::anchor_allowed( $candidate ) ) { continue; }
			$source_occurrences = 0;
			$safe_hits = 0;
			foreach ( $paragraphs as $paragraph ) {
				$count = self::substr_count_utf8( $paragraph, $candidate );
				$source_occurrences += $count;
				if ( $count > 0 ) { $safe_hits += $count; }
			}
			if ( 1 !== $safe_hits ) { continue; }
			// Reject the same phrase if it appears elsewhere in source content,
			// including headings/CTA/manual-link regions excluded above.
			if ( 1 !== self::substr_count_utf8( wp_strip_all_tags( (string) $source_post->post_content ), $candidate ) ) { continue; }
			$target_occurrences = self::substr_count_utf8( wp_strip_all_tags( (string) $target_post->post_content ), $candidate );
			$extended_surface_occurrences = self::extended_surface_occurrences( $candidate );
			$site_occurrences = 0;
			foreach ( Corpus::active_records( 'post' ) as $record ) {
				$id = (int) $record['post_id'];
				if ( $id === (int) $target_post->ID ) { continue; }
				$site_occurrences += self::substr_count_utf8( (string) $record['plain_text'], $candidate );
				if ( $site_occurrences > 1 ) { break; }
			}
			if ( 1 !== $site_occurrences ) { continue; }
			return array( 'anchor' => $candidate, 'source_occurrences' => $source_occurrences, 'site_occurrences_excluding_target' => $site_occurrences, 'target_occurrences' => $target_occurrences, 'extended_surface_occurrences' => $extended_surface_occurrences );
		}
		return array( 'anchor' => '' );
	}

	private static function extended_surface_occurrences( $anchor ) {
		global $wpdb;
		static $cache = array();
		$key = hash( 'sha256', (string) $anchor );
		if ( isset( $cache[ $key ] ) ) { return (int) $cache[ $key ]; }
		$anchor = trim( (string) $anchor );
		if ( '' === $anchor ) { return 0; }
		$count = 0;

		// Internal Links Manager Pro can process excerpts, category descriptions and ACF.
		// Treat any occurrence on these wider WordPress surfaces as unsafe for automatic
		// application. Observation/proposal mode remains available.
		$post_types = get_post_types( array( 'public' => true ), 'names' );
		$post_types = is_array( $post_types ) ? array_values( array_diff( $post_types, array( 'attachment' ) ) ) : array( 'post', 'page' );
		$ids = get_posts( array(
			'post_type' => $post_types,
			'post_status' => 'publish',
			'numberposts' => -1,
			'fields' => 'ids',
			'orderby' => 'ID',
			'order' => 'ASC',
			'suppress_filters' => false,
			'no_found_rows' => true,
		) );
		if ( '' !== (string) $wpdb->last_error ) {
			$cache[ $key ] = 1;
			return 1;
		}
		foreach ( is_array( $ids ) ? $ids : array() as $post_id ) {
			$post = get_post( (int) $post_id );
			if ( ! $post instanceof \WP_Post ) { continue; }
			$count += self::substr_count_utf8( wp_strip_all_tags( (string) $post->post_excerpt ), $anchor );
			if ( 'post' !== $post->post_type ) {
				$count += self::substr_count_utf8( wp_strip_all_tags( (string) $post->post_content ), $anchor );
			}
			if ( $count > 0 ) { break; }
		}

		if ( 0 === $count ) {
			$taxonomies = get_taxonomies( array( 'public' => true ), 'names' );
			if ( is_array( $taxonomies ) && ! empty( $taxonomies ) ) {
				$terms = get_terms( array( 'taxonomy' => array_values( $taxonomies ), 'hide_empty' => false, 'fields' => 'all' ) );
				if ( is_wp_error( $terms ) ) {
					// An unreadable wider surface is unsafe: block automatic insertion.
					$cache[ $key ] = 1;
					return 1;
				}
				foreach ( $terms as $term ) {
					$count += self::substr_count_utf8( wp_strip_all_tags( (string) ( $term->description ?? '' ) ), $anchor );
					if ( $count > 0 ) { break; }
				}
			}
		}

		if ( 0 === $count ) {
			$like = '%' . $wpdb->esc_like( $anchor ) . '%';
			// ACF field values live in postmeta. This is intentionally conservative:
			// any matching published-content metadata prevents automatic application.
			$meta_count = $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_status = 'publish' AND pm.meta_value LIKE %s LIMIT 1",
				$like
			) );
			if ( null === $meta_count ) {
				$cache[ $key ] = 1;
				return 1;
			}
			$count = (int) $meta_count;
		}
		$cache[ $key ] = $count;
		return (int) $count;
	}

	private static function safe_paragraphs( array $blocks, $ancestor_blocked = false ) {
		$out = array();
		$blocked_needles = array( 'heading', 'button', 'buttons', 'shortcode', 'embed', 'query', 'post-', 'balloon', 'faq', 'cta', 'advert', 'affiliate', 'banner', 'postlist', 'post-list', 'linkbox', 'related', 'cap_box', 'blog_parts' );
		foreach ( $blocks as $block ) {
			$name = strtolower( (string) ( $block['blockName'] ?? '' ) );
			$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? wp_json_encode( $block['attrs'] ) : '';
			$html = (string) ( $block['innerHTML'] ?? '' );
			$surface = strtolower( $name . ' ' . $attrs . ' ' . substr( $html, 0, 300 ) );
			$blocked = $ancestor_blocked;
			foreach ( $blocked_needles as $needle ) {
				if ( false !== strpos( $surface, $needle ) ) { $blocked = true; break; }
			}
			$is_paragraph = 'core/paragraph' === $name || ( '' === $name && preg_match( '/^\s*<p\b/iu', $html ) );
			if ( $is_paragraph && ! $blocked && false === stripos( $html, '<a' ) && false === stripos( $html, '<button' ) ) {
				$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );
				$text = preg_replace( '/[\p{Z}\s]+/u', ' ', $text );
				$text = trim( (string) $text );
				if ( self::str_len( $text ) >= 20 ) { $out[] = $text; }
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$out = array_merge( $out, self::safe_paragraphs( $block['innerBlocks'], $blocked ) );
			}
		}
		return $out;
	}

	private static function anchor_candidates( $title ) {
		$raw = html_entity_decode( wp_strip_all_tags( (string) $title ), ENT_QUOTES, 'UTF-8' );
		$raw = preg_replace( '/【[^】]*】|\[[^\]]*\]|\([^\)]*\)|（[^）]*）/u', ' ', $raw );
		$raw = preg_replace( '/[\p{Z}\s]+/u', ' ', (string) $raw );
		$raw = trim( (string) $raw, " \t\n\r\0\x0B、。・：:！？!?｜|／/「」『』\"'" );
		if ( '' === $raw ) { return array(); }

		$candidates = array( $raw );
		// Headline separators usually preserve a complete topic phrase on each side.
		$chunks = preg_split( '~[：:｜|／/]~u', $raw );
		foreach ( is_array( $chunks ) ? $chunks : array() as $chunk ) {
			$chunk = trim( (string) $chunk, " \t\n\r\0\x0B、。・：:！？!?｜|／/「」『』\"'" );
			if ( '' !== $chunk ) { $candidates[] = $chunk; }
		}

		// Remove list/count and explanation suffixes only at natural title boundaries.
		$derived = array();
		foreach ( $candidates as $candidate ) {
			$derived[] = preg_replace( '/\s*[0-9０-９]+\s*(?:選|つ|個|パターン|ポイント)(?:.*)$/u', '', $candidate );
			$derived[] = preg_replace( '/(?:の)?(?:特徴|心理|理由|原因|対処法|方法|メリット|デメリット|影響|効果)(?:\s*[0-9０-９]+\s*選)?(?:を)?(?:徹底|完全|わかりやすく)?(?:解説)?$/u', '', $candidate );
			$derived[] = preg_replace( '/(?:を)?(?:徹底|完全|わかりやすく)?解説$/u', '', $candidate );
		}
		$candidates = array_merge( $candidates, $derived );

		$out = array();
		foreach ( $candidates as $candidate ) {
			$candidate = preg_replace( '/[\p{Z}\s]+/u', ' ', (string) $candidate );
			$candidate = trim( (string) $candidate, " \t\n\r\0\x0B、。・：:！？!?｜|／/「」『』\"'" );
			if ( self::anchor_allowed( $candidate ) ) { $out[] = $candidate; }
		}
		return array_values( array_unique( $out ) );
	}

	private static function anchor_allowed( $anchor ) {
		$anchor = trim( (string) $anchor );
		$len = self::str_len( $anchor );
		if ( $len < 5 || $len > 36 || preg_match( '~https?://|www\.~i', $anchor ) ) { return false; }
		if ( preg_match( '/^[\p{P}\p{S}\s]+$/u', $anchor ) ) { return false; }
		$generic_default = array( 'こちら', '詳しくはこちら', '詳しく', 'おすすめ', '理由', '方法', '内部リンク', 'here', 'learn more', 'read more', 'recommended', 'reason', 'method', 'internal link' );
		$generic = function_exists( 'apply_filters' ) ? apply_filters( 'marr_internal_link_generic_anchors', $generic_default ) : $generic_default;
		if ( in_array( self::lower_text( $anchor ), array_map( array( __CLASS__, 'lower_text' ), is_array( $generic ) ? $generic : array() ), true ) ) { return false; }
		$cta_default = array( '申し込', '無料相談', '公式サイト', '今すぐ', 'チェック', '購入', 'クリック', 'buy now', 'sign up', 'free consultation', 'official site', 'click here' );
		$cta_terms = function_exists( 'apply_filters' ) ? apply_filters( 'marr_internal_link_cta_terms', $cta_default ) : $cta_default;
		foreach ( $cta_terms as $term ) { if ( false !== strpos( $anchor, $term ) ) { return false; } }
		return true;
	}

	public static function source_has_manual_link_to( array $source_record, $target_url ) {
		$links = json_decode( (string) ( $source_record['outbound_links_json'] ?? '' ), true );
		$target = self::normalize_url( $target_url );
		foreach ( is_array( $links ) ? $links : array() as $url ) {
			if ( self::normalize_url( $url ) === $target ) { return true; }
		}
		return false;
	}

	public static function cannibalization_risk( $target_id, $source_id, $overlap ) {
		$target = Decision::latest( $target_id );
		$source = Decision::latest( $source_id );
		foreach ( array( $target, $source ) as $decision ) {
			if ( is_array( $decision ) && 'consolidate' === (string) ( $decision['action'] ?? '' ) ) {
				return array( 'block' => true, 'reason' => 'consolidation_recommended', 'overlap' => (float) $overlap );
			}
		}
		$target_shared = self::shared_query_count( $target );
		$source_shared = self::shared_query_count( $source );
		if ( (float) $overlap >= 0.25 && max( $target_shared, $source_shared ) >= 2 ) {
			return array( 'block' => true, 'reason' => 'high_overlap_with_shared_queries', 'overlap' => (float) $overlap, 'target_shared_queries' => $target_shared, 'source_shared_queries' => $source_shared );
		}
		return array( 'block' => false, 'reason' => 'no_material_cannibal_signal', 'overlap' => (float) $overlap, 'target_shared_queries' => $target_shared, 'source_shared_queries' => $source_shared );
	}

	private static function shared_query_count( $decision ) {
		if ( ! is_array( $decision ) ) { return 0; }
		$metrics = json_decode( (string) ( $decision['metrics_json'] ?? '' ), true );
		return is_array( $metrics ) ? (int) ( $metrics['gsc']['queries']['shared_query_count'] ?? 0 ) : 0;
	}

	public static function pair_overlap( $target_id, $source_id ) {
		foreach ( Corpus::overlap_records( $target_id, 30 ) as $row ) {
			if ( (int) $row['post_id'] === (int) $source_id ) { return (float) ( $row['_overlap_score'] ?? 0 ); }
		}
		return 0.0;
	}


	public static function inbound_source_count( array $audit ) {
		return array_key_exists( 'internal_inbound_sources', $audit )
			? max( 0, (int) $audit['internal_inbound_sources'] )
			: max( 0, (int) ( $audit['internal_inbound'] ?? 0 ) );
	}

	public static function target_content_risk( array $audit ) {
		$reasons = array();
		$char_count = (int) ( $audit['char_count'] ?? 0 );
		if ( ! empty( $audit['heading_issue'] ) ) { $reasons[] = 'heading_structure_issue'; }
		if ( ! empty( $audit['self_links'] ) ) { $reasons[] = 'existing_self_link_issue'; }
		if ( ! empty( $audit['removed_link_targets'] ) ) { $reasons[] = 'broken_internal_link_issue'; }
		$top_overlap = isset( $audit['top_overlap'] ) && is_array( $audit['top_overlap'] ) ? (float) ( $audit['top_overlap']['score'] ?? 0 ) : 0.0;
		if ( $top_overlap >= 0.25 ) { $reasons[] = 'material_content_overlap'; }
		return array( 'block' => ! empty( $reasons ), 'reasons' => $reasons, 'char_count' => $char_count, 'top_overlap' => $top_overlap );
	}

	public static function source_value_risk( $post_id ) {
		$decision = Decision::latest_checked( (int) $post_id );
		if ( is_wp_error( $decision ) ) {
			return array( 'block' => true, 'reason' => 'source_decision_unreadable' );
		}
		if ( ! is_array( $decision ) ) {
			return array( 'block' => true, 'reason' => 'source_decision_missing' );
		}
		$action = (string) ( $decision['action'] ?? '' );
		$metrics = json_decode( (string) ( $decision['metrics_json'] ?? '' ), true );
		$revenue = is_array( $metrics ) && isset( $metrics['revenue'] ) && is_array( $metrics['revenue'] ) ? $metrics['revenue'] : array();
		$current = (float) ( $revenue['external_confirmed_amount'] ?? 0 ) + (float) ( $revenue['amount'] ?? 0 );
		$previous = (float) ( $revenue['external_previous_confirmed_amount'] ?? 0 );
		$history = ! empty( $revenue['external_history_observed'] );
		$competing_action = ! in_array( $action, array( 'hold', 'improve_internal_links' ), true );
		$block = $competing_action || 'review_high_value' === $action || $current > 0 || $previous > 0 || $history;
		$reason = $competing_action ? 'source_has_higher_priority_action' : ( $block ? 'revenue_or_high_value_signal' : 'no_material_revenue_signal' );
		return array( 'block' => $block, 'reason' => $reason, 'action' => $action, 'current_amount' => $current, 'previous_external_amount' => $previous, 'external_history_observed' => $history );
	}




	public static function quote_table( $table ) {
		return '`' . str_replace( '`', '``', (string) $table ) . '`';
	}

	private static function normalize_url( $url ) {
		$url = trim( html_entity_decode( (string) $url, ENT_QUOTES, 'UTF-8' ) );
		if ( '' === $url ) { return ''; }
		if ( 0 === strpos( $url, '/' ) && 0 !== strpos( $url, '//' ) ) { $url = home_url( $url ); }
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) { return ''; }
		$scheme = strtolower( (string) ( $parts['scheme'] ?? 'https' ) );
		$host = strtolower( preg_replace( '/^www\./', '', (string) $parts['host'] ) );
		$path = isset( $parts['path'] ) ? '/' . ltrim( (string) $parts['path'], '/' ) : '/';
		$path = '/' === $path ? '/' : rtrim( $path, '/' ) . '/';
		return $scheme . '://' . $host . $path;
	}

	private static function normalize_anchor( $anchor ) {
		$anchor = html_entity_decode( wp_strip_all_tags( (string) $anchor ), ENT_QUOTES, 'UTF-8' );
		$anchor = preg_replace( '/[\p{Z}\s]+/u', ' ', $anchor );
		return trim( (string) $anchor );
	}

	private static function substr_count_utf8( $haystack, $needle ) {
		$haystack = (string) $haystack;
		$needle = (string) $needle;
		if ( '' === $needle ) { return 0; }
		return substr_count( $haystack, $needle );
	}

	private static function str_len( $value ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $value, 'UTF-8' ) : strlen( (string) $value );
	}

}
