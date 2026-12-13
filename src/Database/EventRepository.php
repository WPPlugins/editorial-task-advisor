<?php
namespace MARR\Rebuild\Database;


/**
 * Domain repository over the checked, uncached Connection boundary.
 * Proven state/SQL invariants adapted from the immutable v13 reference
 * includes/class-db.php; orchestration, transport and ownership are separated.
 * See resources/provenance.json and the database rebuild report for scope.
 */
final class EventRepository extends Repository {
	public function event( $run_id, $level, $code, $message, array $context = array() ) {
		$wpdb = $this->db;
		$run_id = (int) $run_id;
		$level = sanitize_key( $level );
		$code = sanitize_key( $code );
		$message = wp_strip_all_tags( $this->redact_log_text( (string) $message ) );
		if ( function_exists( 'mb_substr' ) ) {
			$message = mb_substr( $message, 0, 2000, 'UTF-8' );
		} else {
			$message = substr( $message, 0, 2000 );
		}
		$safe_context = $this->redact_log_value( $context );
		$context_json = empty( $safe_context ) ? null : wp_json_encode( $safe_context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! empty( $safe_context ) && ! is_string( $context_json ) ) {
			// Logging must never fail open or silently drop all diagnostic identity just
			// because one context string contains invalid UTF-8. Persist only a bounded
			// diagnostic fingerprint; never serialize secrets back into the log.
			$serialized = maybe_serialize( $safe_context );
			$context_json = wp_json_encode(
				array(
					'encoding_failed' => true,
					'serialized_bytes' => strlen( (string) $serialized ),
					'sha256' => hash( 'sha256', (string) $serialized ),
				),
				JSON_UNESCAPED_SLASHES
			);
		}
		if ( is_string( $context_json ) && strlen( $context_json ) > 16384 ) {
			$context_json = wp_json_encode( array( 'truncated' => true, 'original_bytes' => strlen( $context_json ), 'sha256' => hash( 'sha256', $context_json ) ), JSON_UNESCAPED_SLASHES );
		}
		$context_identity = is_string( $context_json ) ? $context_json : '';
		$event_key = hash( 'sha256', implode( '|', array( 'event-v2', $run_id, $level, $code, $message, hash( 'sha256', $context_identity ) ) ) );

		// Prevent a failing scheduler/network dependency from flooding the DB with
		// byte-identical events every few minutes. Context participates in the key, so
		// two failures with different source/run evidence are never collapsed together.
		// The indexed event_key avoids repeated scans of the TEXT message column.
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - 10 * MINUTE_IN_SECONDS );
		$duplicate_raw = $wpdb->get_count( $wpdb->prepare(
			'SELECT COUNT(*) FROM %i WHERE event_key = %s AND created_at >= %s',
			$this->services->table( 'events' ), $event_key, $cutoff
		) );
		if ( null === $duplicate_raw ) {
			// Event persistence is diagnostic-only. A DB read failure must not cause the
			// primary workflow to assume the event was saved or attempt an unbounded scan.
			return false;
		}
		if ( (int) $duplicate_raw > 0 ) {
			return true;
		}

		$inserted = $wpdb->insert(
			$this->services->table( 'events' ),
			array(
				'run_id'       => $run_id,
				'level'        => $level,
				'code'         => $code,
				'event_key'    => $event_key,
				'message'      => $message,
				'context_json' => $context_json,
				'created_at'   => $this->services->now_mysql(),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		if ( false !== $inserted ) { try { do_action( 'marr_usage_feedback_observed_event', $level, $code ); } catch ( \Throwable $feedback_failure ) { /* Feedback must not fail event persistence. */ } }
		return false !== $inserted;
	}

	public function run_event_exists( $run_id, $code ) {
		$wpdb = $this->db;
		$run_id = max( 0, (int) $run_id );
		$code   = sanitize_key( (string) $code );
		if ( $run_id < 1 || '' === $code ) {
			return false;
		}
		$value = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE run_id = %d AND code = %s ORDER BY id DESC LIMIT 1',
				$this->services->table( 'events' ),
				$run_id,
				$code
			)
		);
		if ( ! empty( $wpdb->last_error ) ) {
			return null;
		}
		return null !== $value && (int) $value > 0;
	}

	public function redact_log_text( $text ) {
		return Redactor::text( $text );
	}

	public function redact_log_value( $value, $key = '' ) {
		return Redactor::value( $value, $key );
	}
}
