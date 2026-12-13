<?php
namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Human recovery actions that must remain available even when premium code or
 * entitlement is unavailable. This class never starts paid AI work.
 */
final class Run_Recovery {
	public static function discard_stopped( $run_id, $expected_state_version = null ) {
		$native = class_exists( '\\MARR\\Rebuild\\Admin\\ArticleControl', false ) && \MARR\Rebuild\Admin\ArticleControl::domainAuthority( 'discard_stopped', (int) $run_id );
		if ( ! $native && ( ! is_admin() || ! current_user_can( 'manage_options' ) || get_current_user_id() < 1 ) ) {
			return new \WP_Error( 'marr_discard_stopped_authorization', __( '権限を持つ人間が明示操作した場合だけ停止中の処理を破棄できます。', 'editorial-task-advisor' ) );
		}
		if ( null !== $expected_state_version && ( ! is_int( $expected_state_version ) || $expected_state_version < 0 ) ) {
			return new \WP_Error( 'marr_discard_stopped_state_version', __( '確認した停止処理の状態世代を確認できません。', 'editorial-task-advisor' ) );
		}
		return \MARR\Rebuild\Database\RunSession::execute( static function () use ( $run_id, $expected_state_version ) { return self::discard_stopped_on_owned_session( $run_id, $expected_state_version ); } );
	}

	private static function discard_stopped_on_owned_session( $run_id, $expected_state_version ) {
		$services = \MARR\Rebuild\Database\Services::wordpress();
		$guard = DB::operational_guard();
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$owner = wp_generate_uuid4();
		if ( ! DB::acquire_lock( $owner, 900 ) ) {
			return new \WP_Error( 'marr_locked', __( '別のAI処理または状態変更が進行中です。', 'editorial-task-advisor' ) );
		}
		if ( ! DB::bind_run_lock_context( $owner ) ) {
			DB::release_lock( $owner );
			return new \WP_Error( 'marr_lock_fence_missing', __( '状態変更ロックの世代番号を固定できません。', 'editorial-task-advisor' ) );
		}
		$result = null;
		try {
			$result = self::discard_stopped_locked( $run_id, $expected_state_version );
			return $result;
		} finally {
			$services->unbind_run_lock_context();
			$data = is_wp_error( $result ) ? $result->get_error_data() : null;
			if ( \MARR\Rebuild\Database\RunSession::isCurrent() && ( ! is_array( $data ) || empty( $data['state_uncertain'] ) ) ) { $services->release_lock( $owner ); }
		}
	}

	private static function discard_stopped_locked( $run_id, $expected_state_version ) {
		global $wpdb;
		$services = \MARR\Rebuild\Database\Services::wordpress();
		$run_id = max( 0, (int) $run_id );
		$run = DB::get_run( $run_id );
		if ( ! is_array( $run )
			|| ! in_array( (string) ( $run['status'] ?? '' ), array( 'paused', 'failed' ), true )
			|| ! empty( $run['completed_at'] ) ) {
			return new \WP_Error( 'marr_discard_stopped_invalid', __( '破棄できる未解決の停止処理ではありません。', 'editorial-task-advisor' ) );
		}
		// The confirmed version is checked after acquiring the existing run lock.
		// Legacy internal callers may omit it; server confirmation always supplies it.
		if ( null !== $expected_state_version
			&& ( ! isset( $run['state_version'] ) || (string) $run['state_version'] !== (string) $expected_state_version ) ) {
			return new \WP_Error( 'marr_discard_stopped_state_changed', __( '確認後に停止処理の状態が変わりました。履歴で現在の状態を確認してください。', 'editorial-task-advisor' ) );
		}
		if ( 'new_article' === (string) ( $run['execution_type'] ?? '' ) && 'AWAITING_NEW_ARTICLE_DECISION' === (string) ( $run['stage'] ?? '' ) ) {
			return new \WP_Error( 'marr_discard_stopped_new_article_decision', __( 'この新規記事は編集評価画面の「今回は作らない」から閉じてください。', 'editorial-task-advisor' ) );
		}
		$active = DB::active_run_checked();
		if ( is_wp_error( $active ) ) {
			return $active;
		}
		if ( is_array( $active ) && (int) ( $active['id'] ?? 0 ) !== $run_id ) {
			return new \WP_Error( 'marr_discard_stopped_busy', __( '別のAI処理が進行中です。状態変更の競合を避けるため、完了後に停止処理を破棄してください。', 'editorial-task-advisor' ) );
		}
		if ( ! $services->bind_run_state( $run ) ) {
			return new \WP_Error( 'marr_run_state_version_missing', __( '停止処理の状態世代を固定できないため破棄しません。', 'editorial-task-advisor' ) );
		}

		$engines = DB::transaction_engine_status( array( 'runs', 'new_articles' ) );
		if ( empty( $engines['ok'] ) ) {
			$services->unbind_run_state( $run_id );
			return new \WP_Error( 'marr_discard_stopped_transaction_engine', __( '停止処理を安全に閉じるためのDBトランザクションを確認できないため破棄しません。', 'editorial-task-advisor' ) );
		}

		if ( class_exists( '\\MARR\\Rebuild\\Admin\\ArticleControl', false ) ) {
			$control = \MARR\Rebuild\Admin\ArticleControl::beforeMutation( 'discard_stopped', $run );
			if ( is_wp_error( $control ) ) { $services->unbind_run_state( $run_id ); return $control; }
		}

		$transaction_owned = false;
		$commit_uncertain = false;
		try {
			$result = json_decode( (string) ( $run['result_json'] ?? '' ), true );
			if ( ! is_array( $result ) ) { $result = array(); }
			$result['human_recovery_decision'] = array(
				'decision' => 'discard_stopped',
				'decided_at' => DB::now_mysql(),
				'decided_by_user_id' => get_current_user_id(),
				'paid_generation_started_by_this_action' => false,
				'previous_status' => sanitize_key( (string) ( $run['status'] ?? '' ) ),
				'previous_stage' => sanitize_key( (string) ( $run['stage'] ?? '' ) ),
				'previous_error_code' => sanitize_key( (string) ( $run['last_error_code'] ?? '' ) ),
			);
			$encoded = wp_json_encode( $result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			if ( ! is_string( $encoded ) ) {
				return new \WP_Error( 'marr_discard_stopped_result_encode', __( '停止処理を閉じる監査記録を安全に作れないため破棄しません。', 'editorial-task-advisor' ) );
			}
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				return new \WP_Error( 'marr_discard_stopped_transaction_start', __( '停止処理を安全に閉じるDBトランザクションを開始できません。', 'editorial-task-advisor' ) );
			}
			$transaction_owned = true;

			$now = DB::now_mysql();
			$updated = self::update_run_confirmed(
				$run_id,
				array(
					'status' => 'discarded',
					'stage' => 'discarded_after_rejection',
					'result_json' => $encoded,
					'next_attempt_at' => null,
					'completed_at' => $now,
				),
				array(
					'status' => 'discarded',
					'stage' => 'discarded_after_rejection',
					'result_json' => $encoded,
					'next_attempt_at' => null,
					'completed_at' => $now,
				)
			);
			if ( is_wp_error( $updated ) ) {
				$rolled_back = $wpdb->query( 'ROLLBACK' );
				$transaction_owned = false;
				if ( false === $rolled_back ) { return self::uncertain_transaction(); }
				return $updated;
			}

			$is_new_article = 'new_article' === (string) ( $run['execution_type'] ?? '' );
			$ledger_expected = null;
			if ( $is_new_article ) {
				$publication_db = new \MARR\Rebuild\Database\Connection( $wpdb );
				$publication = $publication_db->get_row( $publication_db->prepare( 'SELECT * FROM %i WHERE run_id = %d FOR UPDATE', DB::table( 'new_articles' ), $run_id ), ARRAY_A );
				// Closing an unfinished revision must not discard the human's
				// already-published article or erase its historical publication.
				// Keep a retained READY tuple in building state too: a concurrent
				// publication callback may already hold that exact CAS snapshot.
				if ( is_array( $publication ) && (int) ( $publication['run_id'] ?? 0 ) === $run_id
					&& ( ( 'human_published' === (string) ( $publication['state'] ?? '' ) && ! empty( $publication['human_published_at'] ) )
						|| ( 'building' === (string) ( $publication['state'] ?? '' ) && empty( $publication['human_published_at'] ) ) ) && ! empty( $publication['ready_at'] )
					&& preg_match( '/^[a-f0-9]{64}$/', (string) ( $publication['final_contract_hash'] ?? '' ) ) && preg_match( '/^[a-f0-9]{64}$/', (string) ( $publication['ready_fingerprint'] ?? '' ) )
					&& (int) ( $publication['draft_post_id'] ?? 0 ) > 0 && (int) $publication['draft_post_id'] === (int) ( $run['draft_post_id'] ?? 0 ) ) {
					$ledger = $publication;
				} else {
					$ledger = DB::upsert_new_article( $run_id, array(
						'state' => 'discarded',
						'draft_post_id' => max( 0, (int) ( $run['draft_post_id'] ?? 0 ) ),
						'requested_title' => (string) ( $run['input_title'] ?? '' ),
					) );
				}
				if ( is_wp_error( $ledger ) ) {
					$rolled_back = $wpdb->query( 'ROLLBACK' );
					$transaction_owned = false;
					if ( false === $rolled_back ) { return self::uncertain_transaction(); }
					return $ledger;
				}
				$ledger_expected = $ledger;
			}

			if ( false === $wpdb->query( 'COMMIT' ) ) {
				$commit_uncertain = true;
				$rolled_back = $wpdb->query( 'ROLLBACK' );
				$transaction_owned = false;
				if ( false === $rolled_back ) { return self::uncertain_transaction(); }
				$stored = DB::get_run( $run_id );
				$run_ok = is_array( $stored ) && $stored === $updated;
				$ledger_ok = true;
				if ( $is_new_article ) {
					$ledger = DB::new_article_for_run( $run_id );
					$ledger_ok = is_array( $ledger ) && $ledger === $ledger_expected;
				}
				if ( ! $run_ok || ! $ledger_ok ) {
					return new \WP_Error( 'marr_discard_stopped_commit_uncertain', __( '停止処理の破棄結果を確定確認できません。同じ操作を繰り返さず、履歴・保守で現在状態を確認してください。', 'editorial-task-advisor' ), array( 'state_uncertain' => true ) );
				}
				$commit_uncertain = false;
			}
			$transaction_owned = false;

			DB::event( $run_id, 'info', 'stopped_run_human_discarded', __( '人間が未解決の停止処理を追加のAI生成なしで破棄して終了しました。公開中の記事と既存の確認用原稿は変更していません。', 'editorial-task-advisor' ), array(
				'decided_by_user_id' => get_current_user_id(),
				'paid_generation_started_by_this_action' => false,
				'draft_post_id_preserved' => max( 0, (int) ( $run['draft_post_id'] ?? 0 ) ),
			) );
			$confirmed = DB::get_run( $run_id );
			return class_exists( '\\MARR\\Rebuild\\Admin\\ArticleControl', false ) ? \MARR\Rebuild\Admin\ArticleControl::afterMutation( 'discard_stopped', $confirmed ) : $confirmed;
		} catch ( \Throwable $failure ) {
			if ( $transaction_owned ) {
				$rolled_back = $wpdb->query( 'ROLLBACK' );
				$transaction_owned = false;
				if ( false === $rolled_back ) { return self::uncertain_transaction(); }
			}
			if ( $commit_uncertain ) { return self::uncertain_transaction(); }
			throw $failure;
		} finally {
			$services->unbind_run_state( $run_id );
		}
	}

	private static function uncertain_transaction() {
		return new \WP_Error( 'marr_discard_stopped_transaction_uncertain', __( '停止処理のDB確定・取消を確認できません。同じ操作を繰り返さず、履歴・保守で状態を確認してください。', 'editorial-task-advisor' ), array( 'state_uncertain' => true, 'do_not_retry' => true ) );
	}

	private static function update_run_confirmed( $run_id, array $data, array $expected ) {
		$written = DB::update_run( (int) $run_id, $data );
		if ( false === $written ) {
			return new \WP_Error( 'marr_discard_stopped_state_write', __( '停止処理を破棄済みとして保存・読み戻し確認できません。', 'editorial-task-advisor' ), array( 'state_uncertain' => true, 'write_rejected' => true ) );
		}
		$stored = DB::get_run( (int) $run_id );
		if ( ! is_array( $stored ) ) {
			return new \WP_Error( 'marr_discard_stopped_state_write', __( '停止処理を破棄済みとして保存・読み戻し確認できません。', 'editorial-task-advisor' ), array( 'state_uncertain' => true ) );
		}
		foreach ( $expected as $field => $value ) {
			if ( ! array_key_exists( $field, $stored ) ) {
				return new \WP_Error( 'marr_discard_stopped_state_write', __( '停止処理を破棄済みとして保存・読み戻し確認できません。', 'editorial-task-advisor' ), array( 'state_uncertain' => true, 'field' => $field ) );
			}
			$actual = $stored[ $field ];
			if ( null === $value ? null !== $actual : (string) $actual !== (string) $value ) {
				return new \WP_Error( 'marr_discard_stopped_state_write', __( '停止処理を破棄済みとして保存・読み戻し確認できません。', 'editorial-task-advisor' ), array( 'state_uncertain' => true, 'field' => $field ) );
			}
		}
		return $stored;
	}
}
