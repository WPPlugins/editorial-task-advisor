<?php
namespace MARR\Rebuild\Database;

use MARR\Settings;

/**
 * Domain repository over the checked, uncached Connection boundary.
 * Proven state/SQL invariants adapted from the immutable v13 reference
 * includes/class-db.php; orchestration, transport and ownership are separated.
 * See resources/provenance.json and the database rebuild report for scope.
 */
final class RuntimeRepository extends Repository {
	public function now_mysql() {
		return current_time( 'mysql', true );
	}

	public function site_date_key() {
		return Settings::site_date_key();
	}

	public function jst_date_key() {
		return $this->site_date_key();
	}

	public function scheduler_health( $stale_after = 1800 ) {
		$last = $this->services->read_option_fresh( 'marr_last_tick', array() );
		if ( ! is_array( $last ) || empty( $last['created_at'] ) ) {
			return array( 'state' => 'unknown', 'age_seconds' => null, 'last_tick' => array(), 'detail' => '最終起動記録がまだありません。' );
		}
		$ts = strtotime( (string) $last['created_at'] . ' UTC' );
		if ( false === $ts ) {
			return array( 'state' => 'invalid', 'age_seconds' => null, 'last_tick' => $last, 'detail' => '最終起動時刻を解釈できません。' );
		}
		$age = max( 0, time() - $ts );
		$consecutive_errors = max( 0, (int) ( $last['consecutive_errors'] ?? 0 ) );
		$state = 'healthy';
		if ( $age > max( 300, (int) $stale_after ) ) {
			$state = 'stale';
		} elseif ( 'error' === (string) ( $last['status'] ?? '' ) && $consecutive_errors >= 3 ) {
			$state = 'degraded';
		}
		$detail = 'degraded' === $state
			? sprintf( 'スケジューラーは起動していますがエラーが%d回連続しています。', $consecutive_errors )
			: sprintf( '最終起動から約%d分', (int) floor( $age / 60 ) );
		$supervisor = $this->services->read_option_fresh( 'marr_job_supervisor', array() );
		$supervisor = is_array( $supervisor ) ? $supervisor : array();
		return array(
			'state' => $state,
			'age_seconds' => $age,
			'consecutive_errors' => $consecutive_errors,
			'last_tick' => $last,
			'last_started_at' => (string) ( $supervisor['last_started_at'] ?? '' ),
			'last_completed_at' => (string) ( $supervisor['last_completed_at'] ?? '' ),
			'last_success_at' => (string) ( $supervisor['last_success_at'] ?? ( $last['last_success_at'] ?? '' ) ),
			'last_failure_at' => (string) ( $supervisor['last_failure_at'] ?? '' ),
			'last_failure_code' => (string) ( $supervisor['last_failure_code'] ?? '' ),
			'last_failure_reason' => (string) ( $supervisor['last_failure_reason'] ?? '' ),
			'next_scheduled_at' => (string) ( $supervisor['next_scheduled_at'] ?? '' ),
			'job_running' => ! empty( $supervisor['running'] ),
			'stale_recovery_count' => max( 0, (int) ( $supervisor['stale_recovery_count'] ?? 0 ) ),
			'last_job' => is_array( $supervisor['last_job'] ?? null ) ? $supervisor['last_job'] : array(),
			'detail' => $detail,
		);
	}

	public function month_key_from_utc_mysql( $utc_mysql ) {
		$value = trim( (string) $utc_mysql );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) ) {
			return '';
		}
		try {
			$dt = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );
			$errors = \DateTimeImmutable::getLastErrors();
			if ( false === $dt || ( is_array( $errors ) && ( (int) $errors['warning_count'] > 0 || (int) $errors['error_count'] > 0 ) ) || $dt->format( 'Y-m-d H:i:s' ) !== $value ) {
				return '';
			}
			return $dt->setTimezone( Settings::site_timezone() )->format( 'Y-m' );
		} catch ( \Throwable $e ) {
			return '';
		}
	}
}
