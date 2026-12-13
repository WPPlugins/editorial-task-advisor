<?php
namespace MARR\Rebuild\Database;

use MARR\Settings;

/**
 * Retryable v13 installation, separated from schema definitions and data access.
 * dbDelta output is never completion evidence: bounded backfills, exact schema
 * inspection, engine checks and a durable uncached marker read must all pass.
 */
final class MigrationRunner extends Repository {
	public function activate() {
		$this->install();
		if ( false === get_option( Settings::OPTION, false ) ) {
			add_option( Settings::OPTION, Settings::defaults(), '', false );
		}
	}

	public function version_ready() {
		return hash_equals( SchemaDefinition::VERSION, (string) $this->services->read_option_fresh( 'marr_db_version', '' ) );
	}

	public function maybe_upgrade() {
		return $this->version_ready() ? true : $this->install();
	}

	public function install() {
		$owner = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : hash( 'sha256', uniqid( 'marr-db-', true ) );
		if ( ! $this->services->acquire_named_lock( 'marr_db_migration_lock', $owner, 300 ) ) {
			return false;
		}
		try {
			$lease = $this->services->named_lock_token( 'marr_db_migration_lock', $owner );
			return is_array( $lease ) ? $this->apply( $owner, $lease['fence'] ) : false;
		} finally {
			$this->services->release_named_lock( 'marr_db_migration_lock', $owner );
		}
	}

	private function apply( $owner, $fence ) {
		$lease = $this->renew( $owner, $fence );
		// Reinstallation must close operational hooks too. A crash after this
		// durable invalidation leaves the migration retryable on the next request.
		if ( ! is_array( $lease ) || ! $this->services->write_migration_version( '12', $lease ) ) {
			return false;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		foreach ( SchemaDefinition::statements( $this->services->tables(), $this->db->get_charset_collate() ) as $statement ) {
			if ( ! is_array( $this->renew( $owner, $fence ) ) ) {
				return false;
			}
			dbDelta( $statement );
		}
		$lease = $this->renew( $owner, $fence );
		if ( ! is_array( $lease ) || ! $this->services->backfill_budget_entries( $lease ) ) {
			return false;
		}
		$lease = $this->renew( $owner, $fence );
		if ( ! is_array( $lease ) || ! $this->services->backfill_artifact_metadata_v13( $lease ) ) {
			return false;
		}
		if ( ! is_array( $this->renew( $owner, $fence ) ) ) {
			return false;
		}
		$structure = $this->services->schema_structure_status();
		if ( empty( $structure['ok'] ) ) {
			return false;
		}
		$lease = $this->renew( $owner, $fence );
		return is_array( $lease ) && $this->services->write_migration_version( SchemaDefinition::VERSION, $lease );
	}

	private function renew( $owner, $fence ) {
		if ( ! $this->services->refresh_named_lock( 'marr_db_migration_lock', $owner, $fence, 300 ) ) {
			return null;
		}
		$lease = $this->services->named_lock_token( 'marr_db_migration_lock', $owner );
		return is_array( $lease ) && (int) $lease['fence'] === (int) $fence ? $lease : null;
	}
}
