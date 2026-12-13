<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Supervises the outer scheduler invocation without replacing Run state.
 *
 * The existing Runner/DB contracts remain authoritative for paid-generation
 * idempotency, checkpoints and retries. This class only serializes marr_tick
 * itself and preserves small, readback-verified lifecycle evidence so a crash,
 * duplicate cron fire or stale invocation is visible on the next request.
 */
final class Job_Supervisor {
	const OPTION = 'marr_job_supervisor';
	const LOCK = 'marr_scheduler_lock';
	const LOCK_TTL = 1800;
	const SCHEMA = 1;

	public static function begin( $source ) {
		$source = sanitize_key( (string) $source );
		$owner = wp_generate_uuid4();
		if ( ! DB::acquire_named_lock( self::LOCK, $owner, self::LOCK_TTL ) ) {
			DB::event( 0, 'info', 'scheduler_overlap_blocked', '重複した定期実行を検出したため、先に開始した処理を優先して二重実行を止めました。', array( 'source' => $source ) );
			return new \WP_Error( 'marr_scheduler_overlap', '別の定期実行が進行中のため、この起動は二重処理せず終了します。' );
		}
		$token = DB::named_lock_token( self::LOCK, $owner );
		if ( ! is_array( $token ) || empty( $token['fence'] ) ) {
			DB::release_named_lock( self::LOCK, $owner );
			return new \WP_Error( 'marr_scheduler_lock_fence_missing', '定期実行ロックの世代番号を確認できないため処理を開始しません。' );
		}

		$previous = get_option( self::OPTION, array() );
		$previous = is_array( $previous ) ? $previous : array();
		$stale_job = ! empty( $previous['running'] ) && is_array( $previous['current_job'] ?? null )
			? $previous['current_job']
			: array();
		$now = DB::now_mysql();
		$job = array(
			'job_id' => wp_generate_uuid4(),
			'owner' => $owner,
			'fence' => (int) $token['fence'],
			'source' => $source,
			'started_at' => $now,
		);
		$state = array(
			'schema' => self::SCHEMA,
			'running' => true,
			'current_job' => array(
				'job_id' => (string) $job['job_id'],
				'source' => $source,
				'started_at' => $now,
				'lock_fence' => (int) $token['fence'],
			),
			'last_started_at' => $now,
			'last_completed_at' => (string) ( $previous['last_completed_at'] ?? '' ),
			'last_success_at' => (string) ( $previous['last_success_at'] ?? '' ),
			'last_failure_at' => (string) ( $previous['last_failure_at'] ?? '' ),
			'last_failure_code' => sanitize_key( (string) ( $previous['last_failure_code'] ?? '' ) ),
			'last_failure_reason' => self::clean_message( (string) ( $previous['last_failure_reason'] ?? '' ) ),
			'last_status' => sanitize_key( (string) ( $previous['last_status'] ?? '' ) ),
			'last_job' => is_array( $previous['last_job'] ?? null ) ? $previous['last_job'] : array(),
			'stale_recovery_count' => max( 0, (int) ( $previous['stale_recovery_count'] ?? 0 ) ) + ( empty( $stale_job ) ? 0 : 1 ),
			'last_stale_job' => empty( $stale_job ) ? ( is_array( $previous['last_stale_job'] ?? null ) ? $previous['last_stale_job'] : array() ) : self::bounded_job( $stale_job ),
			'last_stale_recovered_at' => empty( $stale_job ) ? (string) ( $previous['last_stale_recovered_at'] ?? '' ) : $now,
			'next_scheduled_at' => self::next_scheduled_at(),
			'updated_at' => $now,
		);
		if ( ! DB::write_state_option_verified( self::OPTION, $state ) ) {
			DB::release_named_lock( self::LOCK, $owner );
			return new \WP_Error( 'marr_job_supervisor_start_write_failed', '定期実行の開始記録を保存して確認できないため、外部処理を開始しません。' );
		}
		if ( ! empty( $stale_job ) ) {
			DB::event( 0, 'warning', 'scheduler_stale_job_recovered', '前回の定期実行が完了記録なしで残っていたため、期限切れロックを引き継いで安全に再開しました。', array( 'previous_job_id' => (string) ( $stale_job['job_id'] ?? '' ), 'previous_started_at' => (string) ( $stale_job['started_at'] ?? '' ), 'new_job_id' => (string) $job['job_id'] ) );
		}
		return $job;
	}

	public static function heartbeat( array $job ) {
		if ( empty( $job['owner'] ) || empty( $job['fence'] ) ) {
			return false;
		}
		return DB::refresh_named_lock( self::LOCK, (string) $job['owner'], (int) $job['fence'], self::LOCK_TTL );
	}

	public static function finish( array $job, $status, $message = '', $error_code = '', $run_id = 0 ) {
		$owner = (string) ( $job['owner'] ?? '' );
		try {
			$state = get_option( self::OPTION, array() );
			if ( ! is_array( $state ) || empty( $state['running'] ) || ! is_array( $state['current_job'] ?? null ) ) {
				return false;
			}
			$current_job_id = (string) ( $state['current_job']['job_id'] ?? '' );
			if ( '' === $current_job_id || ! hash_equals( $current_job_id, (string) ( $job['job_id'] ?? '' ) ) ) {
				DB::event( 0, 'warning', 'scheduler_job_finish_identity_mismatch', '定期実行の終了時に開始記録との一致を確認できなかったため、別の実行状態を上書きしませんでした。', array() );
				return false;
			}
			$now = DB::now_mysql();
			$status = sanitize_key( (string) $status );
			if ( '' === $status ) {
				$status = 'error';
			}
			$message = self::clean_message( (string) $message );
			$error_code = sanitize_key( (string) $error_code );
			$last_job = array(
				'job_id' => $current_job_id,
				'source' => sanitize_key( (string) ( $state['current_job']['source'] ?? $job['source'] ?? '' ) ),
				'started_at' => (string) ( $state['current_job']['started_at'] ?? $job['started_at'] ?? '' ),
				'completed_at' => $now,
				'status' => $status,
				'run_id' => max( 0, (int) $run_id ),
			);
			$state['schema'] = self::SCHEMA;
			$state['running'] = false;
			$state['current_job'] = array();
			$state['last_completed_at'] = $now;
			$state['last_status'] = $status;
			$state['last_job'] = $last_job;
			$state['next_scheduled_at'] = self::next_scheduled_at();
			$state['updated_at'] = $now;
			if ( 'error' === $status ) {
				$state['last_failure_at'] = $now;
				$state['last_failure_code'] = $error_code;
				$state['last_failure_reason'] = $message;
			} else {
				$state['last_success_at'] = $now;
			}
			if ( ! DB::write_state_option_verified( self::OPTION, $state ) ) {
				DB::event( 0, 'warning', 'scheduler_job_finish_write_failed', '定期実行の終了記録を保存して読み戻し確認できませんでした。次回起動時に未完了記録として扱います。', array( 'job_id' => $current_job_id ) );
				return false;
			}
			return true;
		} finally {
			if ( '' !== $owner ) {
				DB::release_named_lock( self::LOCK, $owner );
			}
		}
	}

	public static function snapshot() {
		$state = get_option( self::OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	private static function next_scheduled_at() {
		$event = function_exists( 'wp_get_scheduled_event' ) ? wp_get_scheduled_event( 'marr_tick' ) : false;
		return is_object( $event ) && isset( $event->timestamp ) && (int) $event->timestamp > 0
			? gmdate( 'Y-m-d H:i:s', (int) $event->timestamp )
			: '';
	}

	private static function clean_message( $message ) {
		$message = wp_strip_all_tags( DB::redact_log_text( (string) $message ) );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $message, 0, 1000, 'UTF-8' );
		}
		return substr( $message, 0, 1000 );
	}

	private static function bounded_job( array $job ) {
		return array(
			'job_id' => substr( (string) ( $job['job_id'] ?? '' ), 0, 80 ),
			'source' => sanitize_key( (string) ( $job['source'] ?? '' ) ),
			'started_at' => substr( (string) ( $job['started_at'] ?? '' ), 0, 32 ),
			'lock_fence' => max( 0, (int) ( $job['lock_fence'] ?? 0 ) ),
		);
	}
}
