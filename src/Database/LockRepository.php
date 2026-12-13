<?php

namespace MARR\Rebuild\Database;

/**
 * Fenced option leases for the existing marr_* workers.
 *
 * The lease format and compare-and-swap rules are adapted from the v13
 * includes/class-db.php implementation. Reads deliberately bypass WordPress's
 * option cache: a cached owner is never evidence of current lock ownership.
 */
final class LockRepository {
	private $db;

	private const NAMES = array(
		'marr_usage_feedback_lock_v1',
		'marr_market_data_refresh_lock',
		'marr_run_lock',
		'marr_decision_lock',
		'marr_gsc_detail_lock',
		'marr_corpus_lock',
		'marr_revenue_import_lock',
		'marr_internal_links_lock',
		'marr_db_migration_lock',
		'marr_scheduler_lock',
		'marr_social_preparation_lock',
	);

	public function __construct( Connection $db ) {
		$this->db = $db;
	}

	public function token( $name, $owner ) {
		$name = $this->name( $name );
		if ( null === $name || '' === (string) $owner ) {
			return null;
		}
		$current = $this->decode( $this->raw( $name ) );
		if ( ! $this->ownedBy( $current, $owner ) || empty( $current['fence'] ) ) {
			return null;
		}
		return array(
			'owner' => (string) $current['owner'],
			'fence' => (int) $current['fence'],
			'expires_at' => (int) ( $current['expires_at'] ?? 0 ),
		);
	}

	public function acquire( $name, $owner, $ttl ) {
		$name = $this->name( $name );
		if ( null === $name || '' === (string) $owner ) {
			return false;
		}
		$fence = $this->nextFence( $name );
		if ( $fence < 1 ) {
			return false;
		}
		$payload = array(
			'owner' => (string) $owner,
			'fence' => $fence,
			'expires_at' => time() + max( 1, (int) $ttl ),
		);
		$newRaw = maybe_serialize( $payload );
		$inserted = $this->insertAbsent( $name, $newRaw );
		if ( null === $inserted ) {
			return false;
		}
		if ( true === $inserted ) {
			return true;
		}

		$raw = $this->raw( $name );
		if ( null === $raw ) {
			// A competing releaser may have removed the row after INSERT IGNORE.
			return true === $this->insertAbsent( $name, $newRaw );
		}
		$current = $this->decode( $raw );
		$stale = ! is_array( $current ) || empty( $current['owner'] )
			|| empty( $current['expires_at'] ) || (int) $current['expires_at'] < time();
		if ( ! $stale ) {
			return false;
		}
		return $this->compareAndSwap( $name, (string) $raw, $newRaw );
	}

	public function refresh( $name, $owner, $fence, $ttl ) {
		$name = $this->name( $name );
		if ( null === $name || '' === (string) $owner || (int) $fence < 1 ) {
			return false;
		}
		$raw = $this->raw( $name );
		$current = $this->decode( $raw );
		if ( ! $this->ownedBy( $current, $owner, $fence ) ) {
			return false;
		}

		$target = time() + max( 1, (int) $ttl );
		if ( (int) ( $current['expires_at'] ?? 0 ) >= $target ) {
			// MySQL reports zero changed rows for a same-value UPDATE. A fresh
			// matching owner/fence is already a successful lease refresh.
			return true;
		}
		$current['expires_at'] = $target;
		if ( $this->compareAndSwap( $name, (string) $raw, maybe_serialize( $current ) ) ) {
			return true;
		}

		// A zero-row CAS may be a no-op or a competing owner. Verify the current
		// lease directly rather than guessing from the affected-row count.
		$confirmed = $this->decode( $this->raw( $name ) );
		if ( $this->ownedBy( $confirmed, $owner, $fence )
			&& (int) ( $confirmed['expires_at'] ?? 0 ) >= $target ) {
			$this->invalidate( $name );
			return true;
		}
		return false;
	}

	public function release( $name, $owner ) {
		$name = $this->name( $name );
		if ( null === $name || '' === (string) $owner ) {
			return false;
		}
		$raw = $this->raw( $name );
		if ( ! $this->ownedBy( $this->decode( $raw ), $owner ) ) {
			return false;
		}
		$changed = $this->db->query( $this->db->prepare(
			'DELETE FROM %i WHERE option_name = %s AND BINARY option_value = BINARY %s',
			$this->db->options, $name, (string) $raw
		) );
		if ( 1 !== (int) $changed ) {
			return false;
		}
		$this->invalidate( $name );
		return true;
	}

	private function name( $name ) {
		$name = sanitize_key( (string) $name );
		return in_array( $name, self::NAMES, true ) ? $name : null;
	}

	private function raw( $name ) {
		return $this->db->get_var( $this->db->prepare(
			'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1',
			$this->db->options, $name
		) );
	}

	private function decode( $raw ) {
		return null === $raw ? null : maybe_unserialize( $raw );
	}

	private function ownedBy( $current, $owner, $fence = null ) {
		return is_array( $current ) && ! empty( $current['owner'] )
			&& hash_equals( (string) $current['owner'], (string) $owner )
			&& ( null === $fence || ( isset( $current['fence'] ) && (int) $current['fence'] === (int) $fence ) );
	}

	/** true: inserted; false: already present; null: SQL failure. */
	private function insertAbsent( $name, $raw ) {
		$inserted = $this->db->query( $this->db->prepare(
			'INSERT IGNORE INTO %i (option_name,option_value,autoload) VALUES (%s,%s,%s)',
			$this->db->options, $name, $raw, 'off'
		) );
		if ( false === $inserted ) {
			return null;
		}
		if ( 1 !== (int) $inserted ) {
			return false;
		}
		$this->invalidate( $name );
		return true;
	}

	private function compareAndSwap( $name, $before, $after ) {
		$changed = $this->db->query( $this->db->prepare(
			'UPDATE %i SET option_value = %s WHERE option_name = %s AND BINARY option_value = BINARY %s',
			$this->db->options, $after, $name, $before
		) );
		if ( 1 !== (int) $changed ) {
			return false;
		}
		$this->invalidate( $name );
		return true;
	}

	private function nextFence( $name ) {
		$sequence = $name . '_fence_seq';
		if ( null === $this->insertAbsent( $sequence, '0' ) ) {
			return 0;
		}
		if ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE && get_class( $GLOBALS['wpdb'] ) === 'WP_SQLite_DB' ) {
			// Preserve the same monotonic fence allocation under contention.
			for ( $attempt = 0; $attempt < 3; $attempt++ ) {
				$raw = $this->raw( $sequence );
				if ( ! is_string( $raw ) || ! preg_match( '/^(?:0|[1-9][0-9]*)$/D', $raw )
					|| filter_var( $raw, FILTER_VALIDATE_INT ) === false || (int) $raw >= PHP_INT_MAX ) {
					return 0;
				}
				$next = (int) $raw + 1;
				if ( $this->compareAndSwap( $sequence, $raw, (string) $next ) ) { return $next; }
			}
			return 0;
		}
		$changed = $this->db->query( $this->db->prepare(
			'UPDATE %i SET option_value = LAST_INSERT_ID(CAST(option_value AS UNSIGNED) + 1) WHERE option_name = %s',
			$this->db->options, $sequence
		) );
		if ( 1 !== (int) $changed ) {
			return 0;
		}
		// LAST_INSERT_ID(expr) captures this increment on this connection. Reading
		// option_value instead could observe a competing allocator's later value
		// and issue the same fence to two consecutive successful leases.
		$value = $this->db->get_var( 'SELECT LAST_INSERT_ID()' );
		$this->invalidate( $sequence );
		if ( ! ( is_int( $value ) || is_string( $value ) ) ) {
			return 0;
		}
		$decimal = (string) $value;
		$maximum = (string) PHP_INT_MAX;
		if ( ! preg_match( '/\A[1-9][0-9]*\z/D', $decimal )
			|| strlen( $decimal ) > strlen( $maximum )
			|| ( strlen( $decimal ) === strlen( $maximum ) && strcmp( $decimal, $maximum ) > 0 ) ) {
			return 0;
		}
		return (int) $decimal;
	}

	private function invalidate( $name ) {
		wp_cache_delete( $name, 'options' );
		// Raw INSERT can race a cached absent option. Keep WordPress callers of
		// the existing option names consistent after a successful mutation.
		wp_cache_delete( 'notoptions', 'options' );
	}
}
