<?php
namespace MARR\Rebuild\Database;

/** Preserve each legacy caller's explicit stop signal without inventing data. */
final class FailurePolicy {
	public static function result( $method, array $arguments, DatabaseException $error ) {
		$detail = '保存データをSQLで読み取れないため、空または0件と推測せず処理を停止します。';
		if ( in_array( $method, array( 'get_run', 'active_run', 'run_artifact', 'new_article_for_run' ), true ) ) {
			// These APIs have no error value distinct from legitimate absence.
			// Propagate to the request boundary instead of returning a false absence.
			throw $error;
		}
		if ( 'update_run' === $method ) {
			// RunRepository rolls back its own cost transaction before propagation.
			return false;
		}
		if ( in_array( $method, array( 'activate', 'install', 'version_ready', 'maybe_upgrade', 'event', 'write_state_option_verified', 'delete_state_option_verified', 'bind_run_lock_context', 'refresh_named_lock', 'acquire_named_lock', 'release_named_lock', 'acquire_lock', 'release_lock' ), true ) ) {
			return false;
		}
		if ( in_array( $method, array( 'run_event_exists', 'named_lock_token' ), true ) ) {
			return null;
		}
		if ( in_array( $method, array( 'create_run', 'create_new_article_run' ), true ) ) {
			return 0;
		}
		if ( 'source_has_open_rewrite_run' === $method ) {
			return true;
		}
		if ( 'run_state_integrity' === $method ) {
			return array( 'ok' => false, 'active_count' => null, 'blocked_count' => null, 'unknown_status_count' => null, 'unknown_execution_count' => null, 'terminal_mismatch_count' => null, 'identity_mismatch_count' => null, 'stage_mismatch_count' => null, 'detail' => $detail );
		}
		if ( 'run_attention_state' === $method ) {
			return array( 'read_ok' => false, 'needs_attention' => true, 'blocked_count' => null, 'run_ids' => array(), 'detail' => $detail );
		}
		if ( 'budget_ledger_integrity' === $method ) {
			return array( 'ok' => false, 'invalid_amounts' => null, 'orphan_entries' => null, 'under_reserved_runs' => null, 'detail' => $detail );
		}
		if ( 'relational_integrity' === $method ) {
			return array( 'ok' => false, 'counts' => array(), 'detail' => $detail );
		}
		if ( 'schema_structure_status' === $method ) {
			return array( 'ok' => false, 'missing_tables' => array(), 'missing_columns' => array(), 'missing_indexes' => array(), 'transaction_engines' => array( 'ok' => false, 'engines' => array(), 'unsupported' => array( 'database' => 'unreadable' ) ), 'read_error' => true );
		}
		if ( 'transaction_engine_status' === $method ) {
			return array( 'ok' => false, 'engines' => array(), 'unsupported' => array( 'database' => 'unreadable' ) );
		}
		if ( 'storage_status' === $method ) {
			return array( 'available' => false, 'table_count' => 0, 'total_bytes' => 0, 'total_mb' => 0, 'estimated_rows' => 0, 'largest_table' => '', 'largest_bytes' => 0, 'tables' => array() );
		}
		if ( 'scheduler_health' === $method ) {
			return array( 'state' => 'unavailable', 'age_seconds' => null, 'last_tick' => array(), 'detail' => $detail );
		}
		$codes = array(
			'create_small_writer_trial_run' => 'marr_small_writer_factory_unreadable',
			'operational_guard' => 'marr_database_unreadable',
			'completed_remake_integrity' => 'marr_completed_run_integrity_unreadable',
			'active_run_checked' => 'marr_active_run_unreadable',
			'blocking_run' => 'marr_blocked_run_unreadable',
			'store_article_artifact_metadata' => 'marr_artifact_metadata_run_unreadable',
			'store_run_artifact' => 'marr_artifact_write_readback',
			'run_artifact_payload' => 'marr_artifact_unreadable',
			'run_artifact_hashes' => 'marr_artifact_hashes_unreadable',
			'upsert_new_article' => 'marr_new_article_ledger_read',
		);
		if ( 'estimated_cost_total' === $method ) {
			$codes[ $method ] = ! empty( $arguments[0] ) ? 'marr_budget_month_read_failed' : 'marr_budget_total_read_failed';
		}
		if ( 'estimated_cost_total_excluding_run' === $method ) {
			$codes[ $method ] = ! empty( $arguments[1] ) ? 'marr_budget_month_excluding_read_failed' : 'marr_budget_total_excluding_read_failed';
		}
		if ( 'projected_month_cost_for_run_increase' === $method ) {
			$codes[ $method ] = 'marr_budget_month_read_failed';
		}
		if ( isset( $codes[ $method ] ) ) {
			return new \WP_Error( $codes[ $method ], $detail );
		}
		throw $error;
	}
}
