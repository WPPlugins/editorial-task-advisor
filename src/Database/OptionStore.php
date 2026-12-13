<?php
namespace MARR\Rebuild\Database;

/** Verified operational options; durable reads always bypass the option cache. */
final class OptionStore {
	private $db;

	public function __construct( Connection $db ) {
		$this->db = $db;
	}

	public function read_option_fresh( $name, $default = false ) {
		$name = sanitize_key( (string) $name );
		if ( 0 !== strpos( $name, 'marr_' ) ) {
			throw new \InvalidArgumentException( 'Unknown editorial state option.' );
		}
		$row = $this->db->get_row( $this->db->prepare(
			'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $this->db->options, $name
		), ARRAY_A );
		if ( null === $row ) {
			return $default;
		}
		if ( ! is_array( $row ) || ! array_key_exists( 'option_value', $row ) ) {
			throw new DatabaseException( 'option-result' );
		}
		return maybe_unserialize( $row['option_value'] );
	}

	public function write_state_option_verified( $name, array $value ) {
		$name = sanitize_key( (string) $name );
		$allowed = array( 'marr_corpus_status', 'marr_decision_status', 'marr_daily_brief', 'marr_auto_defer', 'marr_last_tick', 'marr_last_notice', 'marr_internal_links_compat', 'marr_scheduler_alert', 'marr_job_supervisor' );
		if ( ! in_array( $name, $allowed, true ) ) {
			return false;
		}
		update_option( $name, $value, false );
		$stored = $this->read_option_fresh( $name, null );
		$verified = is_array( $stored ) && hash_equals( hash( 'sha256', maybe_serialize( $value ) ), hash( 'sha256', maybe_serialize( $stored ) ) );
		if ( $verified ) {
			$this->invalidate( $name );
		}
		return $verified;
	}

	public function delete_state_option_verified( $name ) {
		$name = sanitize_key( (string) $name );
		if ( ! in_array( $name, array( 'marr_auto_defer', 'marr_gsc_detail_ready_fingerprint', 'marr_internal_links_compat', 'marr_scheduler_alert' ), true ) ) {
			return false;
		}
		$sentinel = new \stdClass();
		$stored = $this->read_option_fresh( $name, $sentinel );
		// Preserve WordPress option-deletion hooks while checking durable absence.
		if ( $sentinel !== $stored && true !== delete_option( $name ) ) {
			return false;
		}
		$this->invalidate( $name );
		return $sentinel === $this->read_option_fresh( $name, $sentinel );
	}

	/** Exact feedback snapshot; only the fresh action-owned connection may write it. */
	public function feedback_snapshot() { return $this->feedback_snapshot_for( 'marr_usage_feedback_v1' ); }
	public function feedback_sharing_snapshot() { return $this->feedback_snapshot_for( 'marr_usage_feedback_sharing_v1' ); }
	private function feedback_snapshot_for( $name ) {
		if ( ! RunSession::isCurrent() || $this->db !== Services::wordpress()->connection() ) { throw new DatabaseException( 'feedback-session' ); }
		$row = $this->db->get_row( $this->db->prepare( 'SELECT option_value FROM %i WHERE option_name=%s LIMIT 1', $this->db->options, $name ), ARRAY_A );
		if ( null === $row ) { return array( 'raw'=>null, 'value'=>false ); }
		if ( ! is_array( $row ) || ! is_string( $row['option_value'] ?? null ) ) { throw new DatabaseException( 'feedback-result' ); }
		return array( 'raw'=>$row['option_value'], 'value'=>maybe_unserialize( $row['option_value'] ) );
	}

	/** Atomic prior-state CAS plus exact live owner/fence lease; never a generic option write. */
	public function write_feedback_state_verified( array $value, $expected_raw, array $lease ) { return $this->write_feedback_for( 'marr_usage_feedback_v1', 'aed-local-feedback-v1', $value, $expected_raw, $lease ); }
	public function write_feedback_sharing_verified( array $value, $expected_raw, array $lease ) { return $this->write_feedback_for( 'marr_usage_feedback_sharing_v1', 'aed-feedback-sharing-v1', $value, $expected_raw, $lease ); }
	private function write_feedback_for( $name, $schema, array $value, $expected_raw, array $lease ) {
		if ( ! RunSession::isCurrent() || $this->db !== Services::wordpress()->connection() || ( null !== $expected_raw && ! is_string( $expected_raw ) )
			|| $schema !== ( $value['schema'] ?? null ) || ! is_string( $lease['owner'] ?? null ) || '' === $lease['owner']
			|| ! is_int( $lease['fence'] ?? null ) || $lease['fence'] < 1 || ! is_int( $lease['expires_at'] ?? null ) || $lease['expires_at'] < time() ) { return false; }
		$lease_raw = maybe_serialize( array( 'owner'=>$lease['owner'], 'fence'=>$lease['fence'], 'expires_at'=>$lease['expires_at'] ) );
		$next_raw = maybe_serialize( $value );
		if ( null === $expected_raw ) {
			$sql = $this->db->prepare(
				'INSERT INTO %i (option_name,option_value,autoload) SELECT %s,%s,%s FROM %i AS feedback_lease WHERE feedback_lease.option_name=%s AND BINARY feedback_lease.option_value=BINARY %s AND %d>=UNIX_TIMESTAMP() AND NOT EXISTS (SELECT 1 FROM %i AS feedback_state WHERE feedback_state.option_name=%s)',
				$this->db->options, $name, $next_raw, 'off', $this->db->options, 'marr_usage_feedback_lock_v1', $lease_raw, $lease['expires_at'], $this->db->options, $name
			);
		} else {
			$sql = $this->db->prepare(
				'UPDATE %i AS feedback_state INNER JOIN %i AS feedback_lease ON feedback_lease.option_name=%s SET feedback_state.option_value=%s,feedback_state.autoload=%s WHERE feedback_state.option_name=%s AND BINARY feedback_state.option_value=BINARY %s AND BINARY feedback_lease.option_value=BINARY %s AND %d>=UNIX_TIMESTAMP()',
				$this->db->options, $this->db->options, 'marr_usage_feedback_lock_v1', $next_raw, 'off', $name, $expected_raw, $lease_raw, $lease['expires_at']
			);
		}
		$changed = $this->db->query( $sql );
		$this->invalidate( $name );
		if ( 1 !== (int) $changed && ! ( 0 === $changed && is_string( $expected_raw ) && hash_equals( $expected_raw, $next_raw ) ) ) { return false; }
		$after = $this->feedback_snapshot_for( $name );
		$current_lease = $this->read_option_fresh( 'marr_usage_feedback_lock_v1', null );
		return is_string( $after['raw'] ) && hash_equals( $next_raw, $after['raw'] )
			&& is_array( $current_lease ) && hash_equals( $lease_raw, maybe_serialize( $current_lease ) ) && $lease['expires_at'] >= time();
	}

	/** Priority privacy stop: exact prior raw CAS; cannot change the old capability binding. */
	public function revoke_feedback_sharing_verified( array $value, $expected_raw ) {
		if ( ! RunSession::isCurrent() || $this->db !== Services::wordpress()->connection() || ! is_string( $expected_raw ) || ! is_array( $old = maybe_unserialize( $expected_raw ) )
			|| 'aed-feedback-sharing-v1' !== ( $old['schema'] ?? null ) || false !== ( $value['enabled'] ?? null ) || ! in_array( $value['phase'] ?? null, array( 'off','erase' ), true )
			|| ! is_string( $value['revision'] ?? null ) || ! preg_match( '/^[a-f0-9-]{36}$/D', $value['revision'] ) || $value['revision'] === ( $old['revision'] ?? '' ) ) { return false; }
		$changeable = array( 'enabled','revision','phase','status','pending','local_hash','attempts','retry_at' );
		foreach ( $old as $key=>$before ) { if ( ! in_array( $key, $changeable, true ) && ( ! array_key_exists( $key, $value ) || $value[$key] !== $before ) ) { return false; } }
		if ( array_diff( array_keys( $value ), array_keys( $old ) ) || array() !== $value['pending'] || '' !== $value['local_hash'] || 0 !== $value['attempts'] || 0 !== $value['retry_at'] ) { return false; }
		$raw = maybe_serialize( $value );
		$changed = $this->db->query( $this->db->prepare( 'UPDATE %i SET option_value=%s,autoload=%s WHERE option_name=%s AND BINARY option_value=BINARY %s', $this->db->options, $raw, 'off', 'marr_usage_feedback_sharing_v1', $expected_raw ) );
		$this->invalidate( 'marr_usage_feedback_sharing_v1' ); $after = $this->feedback_sharing_snapshot();
		return 1 === (int) $changed && is_string( $after['raw'] ) && hash_equals( $raw, $after['raw'] );
	}

	/** The only generic generation write is the migration's durable marker. */
	public function write_migration_version( $version, array $lease ) {
		if ( empty( $lease['owner'] ) || empty( $lease['fence'] ) || (int) ( $lease['expires_at'] ?? 0 ) < time() ) {
			return false;
		}
		$raw_lease = maybe_serialize( $lease );
		$changed = $this->db->query( $this->db->prepare(
			'INSERT INTO %i (option_name,option_value,autoload) SELECT %s,%s,%s FROM %i WHERE option_name=%s AND BINARY option_value = BINARY %s ON DUPLICATE KEY UPDATE option_value=VALUES(option_value),autoload=VALUES(autoload)',
			$this->db->options, 'marr_db_version', (string) $version, 'off', $this->db->options, 'marr_db_migration_lock', $raw_lease
		) );
		if ( false === $changed ) {
			return false;
		}
		$this->invalidate( 'marr_db_version' );
		$current_lease = $this->read_option_fresh( 'marr_db_migration_lock', null );
		return is_array( $current_lease )
			&& hash_equals( hash( 'sha256', $raw_lease ), hash( 'sha256', maybe_serialize( $current_lease ) ) )
			&& (int) $current_lease['expires_at'] >= time()
			&& hash_equals( (string) $version, (string) $this->read_option_fresh( 'marr_db_version', '' ) );
	}

	private function invalidate( $name ) {
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}
