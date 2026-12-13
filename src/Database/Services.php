<?php
namespace MARR\Rebuild\Database;

/**
 * Site-scoped request dependencies. Only repository objects and concurrency
 * bindings are retained; query results, options, locks and totals are never
 * memoized. Switching a multisite blog selects an independent service graph.
 */
final class Services {
	private static $wordpress = array();
	private $connection;
	private $tables;
	private $repositories;

	private const ROUTES = array(
		'acquire_lock' => array( 'LockRepository', 'acquire' ),
		'acquire_named_lock' => array( 'LockRepository', 'acquire' ),
		'activate' => array( 'MigrationRunner', 'activate' ),
		'active_run' => array( 'RunRepository', 'active_run' ),
		'active_run_checked' => array( 'RunRepository', 'active_run_checked' ),
		'backfill_artifact_metadata_v13' => array( 'ArtifactRepository', 'backfill_artifact_metadata_v13' ),
		'backfill_budget_entries' => array( 'BudgetRepository', 'backfill_budget_entries' ),
		'bind_run_lock_context' => array( 'RunRepository', 'bind_run_lock_context' ),
		'bind_run_state' => array( 'RunRepository', 'bind_run_state' ),
		'blocking_run' => array( 'RunRepository', 'blocking_run' ),
		'budget_ledger_integrity' => array( 'IntegrityRepository', 'budget_ledger_integrity' ),
		'completed_remake_integrity' => array( 'IntegrityRepository', 'completed_remake_integrity' ),
		'create_new_article_run' => array( 'RunRepository', 'create_new_article_run' ),
		'create_draft_cover_run' => array( 'RunRepository', 'create_draft_cover_run' ),
		'create_small_writer_trial_run' => array( 'RunRepository', 'create_small_writer_trial_run' ),
		'create_run' => array( 'RunRepository', 'create_run' ),
		'delete_state_option_verified' => array( 'OptionStore', 'delete_state_option_verified' ),
		'draft_cover_for_operation' => array( 'RunRepository', 'draft_cover_for_operation' ),
		'estimated_cost_total' => array( 'BudgetRepository', 'estimated_cost_total' ),
		'estimated_cost_total_excluding_run' => array( 'BudgetRepository', 'estimated_cost_total_excluding_run' ),
		'event' => array( 'EventRepository', 'event' ),
		'get_run' => array( 'RunRepository', 'get_run' ),
		'install' => array( 'MigrationRunner', 'install' ),
		'jst_date_key' => array( 'RuntimeRepository', 'jst_date_key' ),
		'maybe_upgrade' => array( 'MigrationRunner', 'maybe_upgrade' ),
		'month_key_from_utc_mysql' => array( 'RuntimeRepository', 'month_key_from_utc_mysql' ),
		'named_lock_token' => array( 'LockRepository', 'token' ),
		'new_article_for_run' => array( 'ArtifactRepository', 'new_article_for_run' ),
		'now_mysql' => array( 'RuntimeRepository', 'now_mysql' ),
		'operational_guard' => array( 'IntegrityRepository', 'operational_guard' ),
		'projected_month_cost_for_run_increase' => array( 'BudgetRepository', 'projected_month_cost_for_run_increase' ),
		'read_option_fresh' => array( 'OptionStore', 'read_option_fresh' ),
		'redact_log_text' => array( 'EventRepository', 'redact_log_text' ),
		'redact_log_value' => array( 'EventRepository', 'redact_log_value' ),
		'refresh_named_lock' => array( 'LockRepository', 'refresh' ),
		'relational_integrity' => array( 'IntegrityRepository', 'relational_integrity' ),
		'release_lock' => array( 'LockRepository', 'release' ),
		'release_named_lock' => array( 'LockRepository', 'release' ),
		'run_artifact' => array( 'ArtifactRepository', 'run_artifact' ),
		'run_artifact_hashes' => array( 'ArtifactRepository', 'run_artifact_hashes' ),
		'run_artifact_payload' => array( 'ArtifactRepository', 'run_artifact_payload' ),
		'run_attention_state' => array( 'IntegrityRepository', 'run_attention_state' ),
		'run_event_exists' => array( 'EventRepository', 'run_event_exists' ),
		'run_state_integrity' => array( 'IntegrityRepository', 'run_state_integrity' ),
		'scheduler_health' => array( 'RuntimeRepository', 'scheduler_health' ),
		'schema_structure_status' => array( 'SchemaInspector', 'schema_structure_status' ),
		'site_date_key' => array( 'RuntimeRepository', 'site_date_key' ),
		'source_has_open_rewrite_run' => array( 'RunRepository', 'source_has_open_rewrite_run' ),
		'storage_status' => array( 'SchemaInspector', 'storage_status' ),
		'store_article_artifact_metadata' => array( 'ArtifactRepository', 'store_article_artifact_metadata' ),
		'store_run_artifact' => array( 'ArtifactRepository', 'store_run_artifact' ),
		'transaction_engine_status' => array( 'SchemaInspector', 'transaction_engine_status' ),
		'unbind_run_lock_context' => array( 'RunRepository', 'unbind_run_lock_context' ),
		'unbind_run_state' => array( 'RunRepository', 'unbind_run_state' ),
		'update_run' => array( 'RunRepository', 'update_run' ),
		'upsert_new_article' => array( 'ArtifactRepository', 'upsert_new_article' ),
		'version_ready' => array( 'MigrationRunner', 'version_ready' ),
		'write_migration_version' => array( 'OptionStore', 'write_migration_version' ),
		'write_state_option_verified' => array( 'OptionStore', 'write_state_option_verified' ),
	);

	public function __construct( Connection $connection ) {
		$this->connection = $connection;
		$this->tables = new TableMap( $connection->prefix );
		$this->repositories = array(
			'OptionStore' => new OptionStore( $connection ),
			'LockRepository' => new LockRepository( $connection ),
			'SchemaInspector' => new SchemaInspector( $connection, $this->tables ),
			'RuntimeRepository' => new RuntimeRepository( $this ),
			'BudgetRepository' => new BudgetRepository( $this ),
			'RunRepository' => new RunRepository( $this ),
			'ArtifactRepository' => new ArtifactRepository( $this ),
			'EventRepository' => new EventRepository( $this ),
			'IntegrityRepository' => new IntegrityRepository( $this ),
			'MigrationRunner' => new MigrationRunner( $this ),
		);
	}

	public static function wordpress(): self {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			throw new DatabaseException( 'connection-unavailable' );
		}
		$key = spl_object_hash( $wpdb ) . '|' . $wpdb->prefix . '|' . $wpdb->options;
		if ( ! isset( self::$wordpress[ $key ] ) ) {
			self::$wordpress[ $key ] = new self( new Connection( $wpdb ) );
		}
		return self::$wordpress[ $key ];
	}

	public function connection(): Connection {
		return $this->connection;
	}

	/** Internal repository collaboration; not a new legacy/public DB operation. */
	public function artifact_write_context( array $run ) {
		return $this->repositories['RunRepository']->artifact_write_context( $run );
	}

	public function tables(): TableMap {
		return $this->tables;
	}

	public function table( $name ) {
		return $this->tables->name( $name );
	}

	public function call( $method, array $arguments ) {
		if ( 'table_names' === $method ) {
			return SchemaDefinition::tableNames();
		}
		if ( 'table' === $method ) {
			return $this->table( ...$arguments );
		}
		if ( ! isset( self::ROUTES[ $method ] ) ) {
			throw new \BadMethodCallException( 'Unknown database operation.' );
		}
		list( $repository, $operation ) = self::ROUTES[ $method ];
		if ( 'acquire_lock' === $method || 'release_lock' === $method ) {
			array_unshift( $arguments, 'marr_run_lock' );
		}
		return $this->repositories[ $repository ]->$operation( ...$arguments );
	}

	public function __call( $method, array $arguments ) {
		return $this->call( $method, $arguments );
	}
}
