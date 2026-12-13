<?php
namespace MARR\Rebuild\Database;

/**
 * Versioned, data-only schema contract for the existing marr_* storage format.
 *
 * The SQL resource is retained for compatibility; schema inspection and migration
 * orchestration live in separate classes and never mark readiness from dbDelta.
 */
final class SchemaDefinition {
	const VERSION = '13';

	public static function tableNames(): array {
		return array( 'runs', 'ledger', 'run_artifacts', 'budget_entries', 'new_articles', 'corpus', 'decisions', 'opportunities', 'gsc_query_daily', 'gsc_query_days', 'revenue_external', 'revenue_imports', 'internal_links', 'events', 'import_batches', 'import_items', 'article_health' );
	}

	public static function requirements(): array {
		return require __DIR__ . '/resources/requirements-v13.php';
	}

	/**
	 * Build dbDelta-compatible statements with names validated by TableMap.
	 * Charset/collation must come from wpdb::get_charset_collate().
	 *
	 * @return array<string,string>
	 */
	public static function statements( TableMap $tables, $charset ): array {
		$charset = trim( (string) $charset );
		// wpdb emits SQL identifiers, spaces and optional '=' only. Reject a second
		// statement or a comment even if a caller supplies its own charset string.
		if ( '' !== $charset && ! preg_match( '/\A[A-Za-z0-9_ =]+\z/D', $charset ) ) {
			throw new \InvalidArgumentException( 'Invalid database charset or collation.' );
		}
		$definitions = require __DIR__ . '/resources/schema-v13.php';
		$statements = array();
		foreach ( self::tableNames() as $name ) {
			$statements[ $name ] = 'CREATE TABLE ' . $tables->name( $name ) . " (\n"
				. $definitions[ $name ] . "\n) " . $charset . ';';
		}
		return $statements;
	}
}
