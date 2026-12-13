<?php
namespace MARR\Rebuild\Database;

/** Read-only schema and storage checks. Every call observes current database state. */
final class SchemaInspector {

	private $db;
	private $tables;

	public function __construct( Connection $db, TableMap $tables ) {
		$this->db = $db;
		$this->tables = $tables;
	}

	/**
	 * Verify the entire compatibility schema, including ordered index signatures.
	 * SQL failures propagate to the facade; absence remains a reported mismatch.
	 */
	public function schema_structure_status(): array {
		$missing_tables = array();
		$missing_columns = array();
		$missing_indexes = array();
		foreach ( SchemaDefinition::requirements() as $name => $required ) {
			$table = $this->tables->name( $name );
			$found = $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->likeLiteral( $table ) ) );
			if ( ! is_string( $found ) || ! hash_equals( $table, $found ) ) {
				$missing_tables[] = $name;
				continue;
			}

			$columns = array();
			foreach ( $this->db->get_results( $this->db->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A ) as $row ) {
				if ( isset( $row['Field'] ) && is_string( $row['Field'] ) ) {
					$columns[ $row['Field'] ] = true;
				}
			}
			foreach ( $required['columns'] as $column ) {
				if ( ! isset( $columns[ $column ] ) ) {
					$missing_columns[ $name ][] = $column;
				}
			}

			$indexes = array();
			foreach ( $this->db->get_results( $this->db->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A ) as $row ) {
				if ( isset( $row['Key_name'] ) && is_string( $row['Key_name'] ) && '' !== $row['Key_name'] ) {
					$indexes[ $row['Key_name'] ][] = $row;
				}
			}
			foreach ( $required['unique_indexes'] as $index ) {
				$expected = $required['unique_index_columns'][ $index ] ?? array();
				if ( ! $this->indexMatches( $indexes[ $index ] ?? array(), $expected, true ) ) {
					$missing_indexes[ $name ][] = $index . ':unique';
				}
			}
			foreach ( $required['indexes'] ?? array() as $index ) {
				$expected = $required['ordinary_index_columns'][ $index ] ?? array();
				if ( ! $this->indexMatches( $indexes[ $index ] ?? array(), $expected, false ) ) {
					$missing_indexes[ $name ][] = $index;
				}
			}
		}

		$engines = $this->transaction_engine_status( $this->transactionalTables() );
		return array(
			'ok' => empty( $missing_tables ) && empty( $missing_columns ) && empty( $missing_indexes ) && $engines['ok'],
			'missing_tables' => $missing_tables,
			'missing_columns' => $missing_columns,
			'missing_indexes' => $missing_indexes,
			'transaction_engines' => $engines,
		);
	}

	/** Check rollback-capable engines without attempting a conversion. */
	public function transaction_engine_status( array $names ): array {
		$allowed = $this->transactionalTables();
		$engines = array();
		$unsupported = array();
		foreach ( array_values( array_unique( $names ) ) as $name ) {
			$name = sanitize_key( (string) $name );
			if ( ! in_array( $name, $allowed, true ) ) {
				$unsupported[ '' === $name ? '(empty)' : $name ] = 'not-allowed';
				continue;
			}
			$table = $this->tables->name( $name );
			$row = $this->db->get_row( $this->db->prepare( 'SHOW TABLE STATUS LIKE %s', $this->likeLiteral( $table ) ), ARRAY_A );
			$engine = is_array( $row ) && isset( $row['Engine'] ) ? strtolower( trim( (string) $row['Engine'] ) ) : '';
			if ( ! is_array( $row ) || ! isset( $row['Name'] ) || (string) $row['Name'] !== $table ) {
				$engine = 'missing';
			}
			$engines[ $name ] = $engine;
			if ( 'innodb' !== $engine ) {
				$unsupported[ $name ] = '' === $engine ? 'unknown' : $engine;
			}
		}
		return array( 'ok' => empty( $unsupported ), 'engines' => $engines, 'unsupported' => $unsupported );
	}

	/** Table rows from SHOW TABLE STATUS are estimates, not exact record counts. */
	public function storage_status(): array {
		$prefix = $this->tables->prefix();
		$rows = $this->db->get_results( $this->db->prepare( 'SHOW TABLE STATUS LIKE %s', $this->likeLiteral( $prefix ) . '%' ), ARRAY_A );
		$tables = array();
		$total_bytes = 0;
		$total_rows = 0;
		$largest_table = '';
		$largest_bytes = 0;
		foreach ( $rows as $row ) {
			$name = isset( $row['Name'] ) ? (string) $row['Name'] : '';
			if ( '' === $name || 0 !== strpos( $name, $prefix ) ) {
				continue;
			}
			$bytes = max( 0, (int) ( $row['Data_length'] ?? 0 ) ) + max( 0, (int) ( $row['Index_length'] ?? 0 ) );
			$count = max( 0, (int) ( $row['Rows'] ?? 0 ) );
			$short = substr( $name, strlen( $prefix ) );
			$tables[ $short ] = array( 'estimated_rows' => $count, 'bytes' => $bytes );
			$total_bytes += $bytes;
			$total_rows += $count;
			if ( $bytes > $largest_bytes ) {
				$largest_table = $short;
				$largest_bytes = $bytes;
			}
		}
		return array(
			'available' => true,
			'table_count' => count( $tables ),
			'total_bytes' => $total_bytes,
			'total_mb' => round( $total_bytes / 1048576, 2 ),
			'estimated_rows' => $total_rows,
			'largest_table' => $largest_table,
			'largest_bytes' => $largest_bytes,
			'tables' => $tables,
		);
	}

	private function likeLiteral( $value ): string {
		return addcslashes( (string) $value, '_%\\' );
	}

	private function transactionalTables(): array {
		return array( 'runs', 'ledger', 'run_artifacts', 'budget_entries', 'new_articles', 'decisions', 'opportunities', 'gsc_query_daily', 'gsc_query_days', 'revenue_external', 'revenue_imports', 'internal_links', 'events', 'import_batches', 'import_items', 'article_health' );
	}

	/** Reject reordered, duplicate, prefixed, partial or incorrectly unique keys. */
	private function indexMatches( array $rows, array $expected, $unique ): bool {
		if ( empty( $expected ) || count( $rows ) !== count( $expected ) ) {
			return false;
		}
		$columns = array();
		$non_unique = $unique ? array( 0, '0' ) : array( 1, '1' );
		foreach ( $rows as $row ) {
			$sequence = $row['Seq_in_index'] ?? null;
			if ( ! ( is_int( $sequence ) || is_string( $sequence ) ) || ! preg_match( '/\A[1-9][0-9]*\z/D', (string) $sequence ) ) {
				return false;
			}
			$position = (int) $sequence;
			if ( $position > count( $expected ) || isset( $columns[ $position ] )
				|| ! in_array( $row['Non_unique'] ?? null, $non_unique, true )
				|| ! isset( $row['Column_name'] ) || ! is_string( $row['Column_name'] ) || '' === $row['Column_name']
				|| ! array_key_exists( 'Sub_part', $row ) || null !== $row['Sub_part'] ) {
				return false;
			}
			$columns[ $position ] = $row['Column_name'];
		}
		ksort( $columns, SORT_NUMERIC );
		return array_keys( $columns ) === range( 1, count( $expected ) ) && array_values( $columns ) === $expected;
	}
}
