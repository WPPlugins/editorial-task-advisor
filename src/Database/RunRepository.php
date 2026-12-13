<?php
namespace MARR\Rebuild\Database;

use MARR\Settings;

/**
 * Domain repository over the checked, uncached Connection boundary.
 * Proven state/SQL invariants adapted from the immutable v13 reference
 * includes/class-db.php; orchestration, transport and ownership are separated.
 * See resources/provenance.json and the database rebuild report for scope.
 */
final class RunRepository extends Repository {
	private $bound_run_versions = array();
	private $run_lock_context = null;
	private $cost_transaction_open = false;

	public function bind_run_state( array $run ) {
		$run_id = isset( $run['id'] ) ? (int) $run['id'] : 0;
		if ( $run_id < 1 || ! isset( $run['state_version'] ) ) {
			return false;
		}
		$this->bound_run_versions[ $run_id ] = max( 0, (int) $run['state_version'] );
		return true;
	}

	public function unbind_run_state( $run_id ) {
		unset( $this->bound_run_versions[ (int) $run_id ] );
	}

	private function bound_run_version( $run_id ) {
		$run_id = (int) $run_id;
		return array_key_exists( $run_id, $this->bound_run_versions ) ? (int) $this->bound_run_versions[ $run_id ] : null;
	}

	/** Snapshot of authority for the artifact write's own atomic SQL predicate. */
	public function artifact_write_context( array $run ) {
		$run_id = (int) ( $run['id'] ?? 0 );
		if ( $run_id < 1 || ! isset( $run['state_version'] ) ) { return false; }
		$version = $this->bound_run_version( $run_id );
		$lease = null;
		if ( is_array( $this->run_lock_context ) ) {
			$current = $this->services->named_lock_token( 'marr_run_lock', (string) $this->run_lock_context['owner'] );
			if ( ! is_array( $current ) || (int) $current['fence'] !== (int) $this->run_lock_context['fence'] || (int) $current['expires_at'] < time() ) {
				return false;
			}
			$lease = $current;
		}
		return array( 'state_version' => null === $version ? (int) $run['state_version'] : $version, 'lease' => $lease );
	}

	public function get_run( $run_id ) {
		$wpdb = $this->db;
		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				$this->services->table( 'runs' ),
				(int) $run_id
			),
			ARRAY_A
		);
	}

	private function run_row_matches_write( array $row, array $data ) {
		$numeric = array( 'state_version','draft_post_id','cover_media_id','attempts','requested_by_user_id','source_post_id','cycle' );
		$floats = array( 'estimated_cost_usd' );
		foreach ( $data as $field => $expected ) {
			if ( ! array_key_exists( $field, $row ) ) {
				return false;
			}
			$actual = $row[ $field ];
			if ( null === $expected ) {
				if ( null !== $actual ) {
					return false;
				}
				continue;
			}
			if ( in_array( $field, $numeric, true ) ) {
				if ( (int) $actual !== (int) $expected ) {
					return false;
				}
				continue;
			}
			if ( in_array( $field, $floats, true ) ) {
				if ( abs( (float) $actual - (float) $expected ) > 0.000001 ) {
					return false;
				}
				continue;
			}
			if ( (string) $actual !== (string) $expected ) {
				return false;
			}
		}
		return true;
	}

	public function update_run( $run_id, array $data ) {
		try {
			return $this->persist_run( $run_id, $data );
		} catch ( DatabaseException $error ) {
			if ( $this->cost_transaction_open ) {
				$this->rollback_cost_transaction();
			}
			throw $error;
		}
	}

	private function rollback_cost_transaction() {
		$this->cost_transaction_open = false;
		return $this->db->query( 'ROLLBACK' );
	}

	private function persist_run( $run_id, array $data ) {
		$wpdb = $this->db;
		$run_id = (int) $run_id;
		if ( $run_id < 1 ) {
			return false;
		}
		if ( array_key_exists( 'estimated_cost_usd', $data ) && ( ! is_numeric( $data['estimated_cost_usd'] ) || ! is_finite( (float) $data['estimated_cost_usd'] ) || (float) $data['estimated_cost_usd'] < 0 ) ) {
			return false;
		}
		if ( ! $this->refresh_bound_run_lock( 900 ) ) {
			return false;
		}
		if ( array_key_exists( 'last_error_message', $data ) && null !== $data['last_error_message'] ) {
			$data['last_error_message'] = wp_strip_all_tags( $this->services->redact_log_text( (string) $data['last_error_message'] ) );
		}
		$budget_reason = isset( $data['_budget_reason'] ) ? sanitize_key( (string) $data['_budget_reason'] ) : 'run_cost_increase';
		unset( $data['_budget_reason'] );
		$data['updated_at'] = $this->services->now_mysql();
		$bound_version = $this->bound_run_version( $run_id );

		if ( ! array_key_exists( 'estimated_cost_usd', $data ) ) {
			$where = array( 'id' => $run_id );
			if ( null !== $bound_version ) {
				$where['state_version'] = $bound_version;
				$data['state_version'] = $bound_version + 1;
			}
			$ok = $wpdb->update( $this->services->table( 'runs' ), $data, $where );
			if ( false !== $ok && null !== $bound_version && 1 === (int) $ok ) {
				$this->bound_run_versions[ $run_id ] = $bound_version + 1;
			}
			return null !== $bound_version && 1 !== (int) $ok ? false : $ok;
		}

		$cost_engines = $this->services->transaction_engine_status( array( 'runs','budget_entries' ) );
		if ( empty( $cost_engines['ok'] ) ) {
			return false;
		}
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return false;
		}
		$this->cost_transaction_open = true;
		$current = $wpdb->get_row( $wpdb->prepare( 'SELECT estimated_cost_usd,state_version FROM %i WHERE id = %d FOR UPDATE', $this->services->table( 'runs' ), $run_id ), ARRAY_A );
		if ( ! is_array( $current ) || ( null !== $bound_version && (int) $current['state_version'] !== $bound_version ) ) {
			$this->rollback_cost_transaction();
			return false;
		}
		if ( ! isset( $current['estimated_cost_usd'] ) || ! is_numeric( $current['estimated_cost_usd'] ) || ! is_finite( (float) $current['estimated_cost_usd'] ) || (float) $current['estimated_cost_usd'] < 0 ) {
			$this->rollback_cost_transaction();
			return false;
		}
		$before = max( 0, (float) $current['estimated_cost_usd'] );
		$after  = max( 0, (float) $data['estimated_cost_usd'] );
		$where = array( 'id' => $run_id );
		if ( null !== $bound_version ) {
			$where['state_version'] = $bound_version;
			$data['state_version'] = $bound_version + 1;
		}
		$ok = $wpdb->update( $this->services->table( 'runs' ), $data, $where );
		if ( false === $ok || ( null !== $bound_version && 1 !== (int) $ok ) ) {
			$this->rollback_cost_transaction();
			return false;
		}
		$entry_key = '';
		$delta = 0.0;
		if ( $after > $before + 0.0000005 ) {
			$delta = round( $after - $before, 6 );
			$created_at = $this->services->now_mysql();
			$month_key = $this->services->month_key_from_utc_mysql( $created_at );
			if ( '' === $month_key ) {
				$this->rollback_cost_transaction();
				return false;
			}
			$entry_key = hash( 'sha256', implode( '|', array( 'budget-v1', $run_id, number_format( $before, 6, '.', '' ), number_format( $after, 6, '.', '' ), $created_at, $budget_reason ) ) );
			$inserted = $wpdb->insert(
				$this->services->table( 'budget_entries' ),
				array( 'run_id' => $run_id, 'entry_key' => $entry_key, 'amount_usd' => $delta, 'reason' => $budget_reason !== '' ? $budget_reason : 'run_cost_increase', 'month_key' => $month_key, 'created_at' => $created_at ),
				array( '%d','%s','%f','%s','%s','%s' )
			);
			if ( false === $inserted ) {
				$this->rollback_cost_transaction();
				return false;
			}
		}
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			// COMMIT can be ambiguous when the connection drops after the server
			// accepted it. Never retry the mutation blindly. Re-read both sides of the
			// atomic write; accept only a complete run-row + budget-entry match.
			$this->rollback_cost_transaction();
			$stored = $this->get_run( $run_id );
			$budget_match = true;
			if ( $entry_key !== '' ) {
				$entry = $wpdb->get_row( $wpdb->prepare( 'SELECT amount_usd FROM %i WHERE entry_key = %s AND run_id = %d LIMIT 1', $this->services->table( 'budget_entries' ), $entry_key, $run_id ), ARRAY_A );
				$budget_match = is_array( $entry ) && abs( (float) $entry['amount_usd'] - (float) $delta ) <= 0.000001;
			}
			if ( ! is_array( $stored ) || ! $this->run_row_matches_write( $stored, $data ) || ! $budget_match ) {
				return false;
			}
			if ( null !== $bound_version ) {
				$this->bound_run_versions[ $run_id ] = $bound_version + 1;
			}
			return $ok;
		}
		$this->cost_transaction_open = false;
		if ( null !== $bound_version ) {
			$this->bound_run_versions[ $run_id ] = $bound_version + 1;
		}
		return $ok;
	}

	public function active_run() {
		$wpdb = $this->db;
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE status IN ('queued','running','waiting','retry') ORDER BY id ASC LIMIT 1",
				$this->services->table( 'runs' )
			),
			ARRAY_A
		);
	}

	public function active_run_checked() {
		$wpdb = $this->db;
		$row = $this->active_run();
		if ( ! empty( $wpdb->last_error ) ) {
			return new \WP_Error( 'marr_active_run_unreadable', '進行中Runの有無を読み取れないため、新しい実行や状態変更を開始しません。' );
		}
		return $row;
	}

	public function source_has_open_rewrite_run( $source_post_id ) {
		$wpdb = $this->db;
		$source_post_id = max( 0, (int) $source_post_id );
		if ( $source_post_id < 1 ) {
			return false;
		}
		$count = $wpdb->get_count(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE execution_type = 'remake' AND source_post_id = %d AND status IN ('queued','running','waiting','retry','paused','failed') AND completed_at IS NULL",
				$this->services->table( 'runs' ),
				$source_post_id
			)
		);
		if ( null === $count || ! empty( $wpdb->last_error ) ) {
			return true;
		}
		return (int) $count > 0;
	}

	public function blocking_run( $exclude_run_id = 0 ) {
		$wpdb = $this->db;
		$exclude_run_id = max( 0, (int) $exclude_run_id );
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE status IN ('paused','failed') AND completed_at IS NULL AND NOT (execution_type = 'new_article' AND status = 'paused' AND stage = 'AWAITING_NEW_ARTICLE_DECISION') AND (%d = 0 OR id <> %d) ORDER BY id ASC LIMIT 1",
				$this->services->table( 'runs' ),
				$exclude_run_id,
				$exclude_run_id
			),
			ARRAY_A
		);
		if ( ! empty( $wpdb->last_error ) ) {
			return new \WP_Error( 'marr_blocked_run_unreadable', '停止中Runの有無を読み取れないため、新しい実行を開始しません。' );
		}
		return $row;
	}

	public function create_run( $source_post_id, $cycle, $date_key, $source_hash, $requested_by_user_id = 0 ) {
		$wpdb = $this->db;
		$key = hash( 'sha256', $date_key . '|' . (int) $source_post_id . '|' . (int) $cycle );
		$now = $this->services->now_mysql();
		$ok  = $wpdb->insert(
			$this->services->table( 'runs' ),
			array(
				'idempotency_key'      => $key,
				'execution_type'       => 'remake',
				'requested_by_user_id' => max( 0, (int) $requested_by_user_id ),
				'date_key'             => $date_key,
				'source_post_id' => (int) $source_post_id,
				'cycle'          => (int) $cycle,
				'status'         => 'queued',
				'stage'          => 'preflight',
				'source_hash'    => $source_hash,
				'created_at'     => $now,
				'updated_at'     => $now,
			),
			array( '%s', '%s', '%d', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( false === $ok ) {
			$existing = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE idempotency_key = %s', $this->services->table( 'runs' ), $key ) );
			return $existing ? (int) $existing : 0;
		}

		return (int) $wpdb->insert_id;
	}

	public function create_new_article_run( $title, $requested_by_user_id ) {
		$wpdb = $this->db;
		$title = trim( wp_strip_all_tags( (string) $title ) );
		if ( '' === $title ) {
			return 0;
		}
		$date_key  = $this->services->site_date_key();
		$normalized = function_exists( 'mb_strtolower' ) ? mb_strtolower( preg_replace( '/[\p{Z}\s]+/u', '', $title ), 'UTF-8' ) : strtolower( preg_replace( '/\s+/', '', $title ) );
		$key       = hash( 'sha256', 'new_article|' . $date_key . '|' . $normalized );
		$now       = $this->services->now_mysql();
		$ok        = $wpdb->insert(
			$this->services->table( 'runs' ),
			array(
				'idempotency_key'     => $key,
				'execution_type'      => 'new_article',
				'input_title'         => $title,
				'requested_by_user_id'=> max( 0, (int) $requested_by_user_id ),
				'date_key'            => $date_key,
				'source_post_id'      => 0,
				'cycle'               => 0,
				'status'              => 'queued',
				'stage'               => 'new_article_preflight',
				'source_hash'         => hash( 'sha256', $title ),
				'created_at'          => $now,
				'updated_at'          => $now,
			),
			array( '%s','%s','%s','%d','%s','%d','%d','%s','%s','%s','%s','%s' )
		);
		if ( false === $ok ) {
			$existing = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE idempotency_key = %s', $this->services->table( 'runs' ), $key ) );
			return $existing ? (int) $existing : 0;
		}
		return (int) $wpdb->insert_id;
	}

	/** Dedicated factory: native tables/lease, atomic typed identity, no historical ID reuse. */
	public function create_small_writer_trial_run( $title, $requested_by_user_id, $attempt_id, $plan_id ) {
		$wpdb = $this->db;
		$title = trim( wp_strip_all_tags( (string) $title ) );
		if ( '' === $title || (int) $requested_by_user_id < 1
			|| ! preg_match( '/^[a-f0-9]{32}$/D', (string) $attempt_id )
			|| ! preg_match( '/^[a-f0-9]{64}$/D', (string) $plan_id )
			|| ! RunSession::isCurrent() || ! is_array( $this->run_lock_context )
			|| ! $this->refresh_bound_run_lock( 900 ) ) {
			return new \WP_Error( 'marr_small_writer_factory_authority', '新しい試験実行の識別・専用接続・ロックを確認できません。' );
		}
		$token = $this->services->named_lock_token( 'marr_run_lock', (string) $this->run_lock_context['owner'] );
		if ( ! is_array( $token ) || (int) $token['fence'] !== (int) $this->run_lock_context['fence'] ) {
			return new \WP_Error( 'marr_small_writer_factory_fence', '試験実行のロック世代が失効しています。' );
		}
		$key = hash( 'sha256', 'small_writer_trial|' . (int) get_current_blog_id() . '|' . $attempt_id . '|' . $plan_id );
		$now = $this->services->now_mysql();
		$ok = $wpdb->query( $wpdb->prepare(
			"INSERT INTO %i (idempotency_key,execution_type,input_title,requested_by_user_id,date_key,source_post_id,cycle,status,stage,source_hash,created_at,updated_at) SELECT %s,'small_writer_trial',%s,%d,%s,0,0,'queued','small_writer_prepare',%s,%s,%s FROM %i trial_lock WHERE trial_lock.option_name=%s AND BINARY trial_lock.option_value=BINARY %s AND %d >= UNIX_TIMESTAMP()",
			$this->services->table( 'runs' ), $key, $title, (int) $requested_by_user_id,
			$this->services->site_date_key(), $plan_id, $now, $now, $wpdb->options,
			'marr_run_lock', maybe_serialize( $token ), (int) $token['expires_at']
		) );
		// Duplicate/unknown INSERT must never be promoted into a new run or auto-retried.
		if ( false === $ok || 1 !== (int) $ok || (int) $wpdb->insert_id < 1 ) {
			return new \WP_Error( 'marr_small_writer_factory_not_new', '試験実行を新規登録したと確認できません。既存IDを再利用せず停止します。', array( 'state_uncertain' => true, 'do_not_retry' => true ) );
		}
		$id = (int) $wpdb->insert_id;
		$row = $this->get_run( $id );
		if ( ! is_array( $row ) || $row['execution_type'] !== 'small_writer_trial'
			|| $row['stage'] !== 'small_writer_prepare' || $row['status'] !== 'queued'
			|| ! hash_equals( $key, (string) $row['idempotency_key'] )
			|| ! hash_equals( $plan_id, (string) $row['source_hash'] )
			|| (int) $row['requested_by_user_id'] !== (int) $requested_by_user_id ) {
			return new \WP_Error( 'marr_small_writer_factory_readback', '新しい試験実行の読戻しが一致しません。', array( 'state_uncertain' => true, 'do_not_retry' => true ) );
		}
		return $id;
	}

	/** Read-only exact operation lookup. It never creates, requeues or grants authority. */
	public function draft_cover_for_operation( $requested_by_user_id, $operation_hex ) {
		if ( (int) $requested_by_user_id < 1 || ! preg_match( '/^[a-f0-9]{32}$/D', (string) $operation_hex ) ) {
			return new \WP_Error( 'marr_draft_cover_operation_identity', '画像作成の利用者または操作IDを確認できません。' );
		}
		$key = hash( 'sha256', 'draft_cover|' . (int) get_current_blog_id() . '|' . $operation_hex );
		try {
			$row = $this->db->get_row( $this->db->prepare(
				"SELECT * FROM %i WHERE BINARY idempotency_key=BINARY %s AND execution_type='draft_cover' AND requested_by_user_id=%d LIMIT 1",
				$this->services->table( 'runs' ), $key, (int) $requested_by_user_id
			), ARRAY_A );
		} catch ( DatabaseException $error ) {
			return new \WP_Error( 'marr_draft_cover_operation_unavailable', '画像作成の保存結果を取得できません。未登録とは判断せず停止します。', array( 'acquisition_failed' => true, 'do_not_retry' => true ) );
		}
		if ( null === $row ) { return null; }
		if ( ! is_array( $row ) || (int) ( $row['id'] ?? 0 ) < 1
			|| 'draft_cover' !== ( $row['execution_type'] ?? null )
			|| ! hash_equals( $key, (string) ( $row['idempotency_key'] ?? '' ) )
			|| (int) ( $row['requested_by_user_id'] ?? 0 ) !== (int) $requested_by_user_id
			|| 0 !== (int) ( $row['source_post_id'] ?? -1 ) || 0 !== (int) ( $row['cycle'] ?? -1 )
			|| (int) ( $row['draft_post_id'] ?? 0 ) < 1 || '' === trim( (string) ( $row['input_title'] ?? '' ) )
			|| ! preg_match( '/^[a-f0-9]{64}$/D', (string) ( $row['source_hash'] ?? '' ) ) ) {
			return new \WP_Error( 'marr_draft_cover_operation_readback', '保存済みの画像作成操作の識別が一致しません。', array( 'state_uncertain' => true, 'do_not_retry' => true ) );
		}
		return $row;
	}

	/** A new cover job uses the existing native session, global lease and unique key. */
	public function create_draft_cover_run( $title, $requested_by_user_id, $operation_hex, $plan_id, $draft_id ) {
		$wpdb = $this->db;
		$title = trim( wp_strip_all_tags( (string) $title ) );
		if ( '' === $title || (int) $requested_by_user_id < 1 || (int) $draft_id < 1
			|| ! preg_match( '/^[a-f0-9]{32}$/D', (string) $operation_hex )
			|| ! preg_match( '/^[a-f0-9]{64}$/D', (string) $plan_id )
			|| ! RunSession::isCurrent() || ! is_array( $this->run_lock_context )
			|| ! $this->refresh_bound_run_lock( 900 ) ) {
			return new \WP_Error( 'marr_draft_cover_factory_authority', '画像作成の識別・専用接続・処理ロックを確認できません。' );
		}
		$token = $this->services->named_lock_token( 'marr_run_lock', (string) $this->run_lock_context['owner'] );
		if ( ! is_array( $token ) || (int) $token['fence'] !== (int) $this->run_lock_context['fence'] ) {
			return new \WP_Error( 'marr_draft_cover_factory_fence', '画像作成のロック世代が失効しています。' );
		}
		$existing = $this->draft_cover_for_operation( $requested_by_user_id, $operation_hex );
		if ( is_wp_error( $existing ) ) { return $existing; }
		if ( is_array( $existing ) ) {
			return new \WP_Error( 'marr_draft_cover_factory_not_new', 'この画像作成操作は登録済みです。保存済みの結果を確認してください。', array( 'existing_run_id' => (int) $existing['id'], 'do_not_retry' => true ) );
		}
		$key = hash( 'sha256', 'draft_cover|' . (int) get_current_blog_id() . '|' . $operation_hex );
		$date_key = $this->services->site_date_key();
		$now = $this->services->now_mysql();
		try {
			$ok = $wpdb->query( $wpdb->prepare(
				"INSERT INTO %i (idempotency_key,execution_type,input_title,requested_by_user_id,date_key,source_post_id,cycle,draft_post_id,status,stage,source_hash,created_at,updated_at) SELECT %s,'draft_cover',%s,%d,%s,0,0,%d,'queued','draft_cover_generate',%s,%s,%s FROM %i cover_lock WHERE cover_lock.option_name=%s AND BINARY cover_lock.option_value=BINARY %s AND %d >= UNIX_TIMESTAMP()",
				$this->services->table( 'runs' ), $key, $title, (int) $requested_by_user_id,
				$date_key, (int) $draft_id, $plan_id, $now, $now, $wpdb->options,
				'marr_run_lock', maybe_serialize( $token ), (int) $token['expires_at']
			) );
			if ( false === $ok || 1 !== (int) $ok || (int) $wpdb->insert_id < 1 ) {
				return new \WP_Error( 'marr_draft_cover_factory_not_new', '画像作成を新規登録したと確認できません。再送せず保存結果を確認してください。', array( 'state_uncertain' => true, 'do_not_retry' => true ) );
			}
			$id = (int) $wpdb->insert_id;
			$row = $this->get_run( $id );
		} catch ( DatabaseException $error ) {
			return new \WP_Error( 'marr_draft_cover_factory_unknown', '画像作成の登録結果を確認できません。再送せず操作IDで保存結果を確認してください。', array( 'state_uncertain' => true, 'do_not_retry' => true ) );
		}
		$expected = array( 'idempotency_key' => $key, 'execution_type' => 'draft_cover', 'input_title' => $title,
			'requested_by_user_id' => (int) $requested_by_user_id, 'date_key' => $date_key, 'source_post_id' => 0,
			'cycle' => 0, 'draft_post_id' => (int) $draft_id, 'status' => 'queued', 'stage' => 'draft_cover_generate',
			'source_hash' => (string) $plan_id, 'state_version' => 0 );
		if ( ! is_array( $row ) || ! $this->run_row_matches_write( $row, $expected ) ) {
			return new \WP_Error( 'marr_draft_cover_factory_readback', '新しい画像作成の読戻しが一致しません。', array( 'state_uncertain' => true, 'do_not_retry' => true ) );
		}
		return $id;
	}

	public function bind_run_lock_context( $owner ) {
		$token = $this->services->named_lock_token( 'marr_run_lock', $owner );
		if ( ! is_array( $token ) ) {
			return false;
		}
		$this->run_lock_context = $token;
		return true;
	}

	public function unbind_run_lock_context() {
		$this->run_lock_context = null;
	}

	private function refresh_bound_run_lock( $ttl = 600 ) {
		if ( ! is_array( $this->run_lock_context ) ) {
			return true;
		}
		$owner = (string) $this->run_lock_context['owner'];
		$fence = (int) $this->run_lock_context['fence'];
		if ( ! $this->services->refresh_named_lock( 'marr_run_lock', $owner, $fence, $ttl ) ) {
			return false;
		}
		$this->run_lock_context['expires_at'] = time() + max( 1, (int) $ttl );
		return true;
	}
}
