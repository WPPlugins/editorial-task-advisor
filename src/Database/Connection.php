<?php
namespace MARR\Rebuild\Database;

/**
 * A request-local wpdb boundary. Reads are checked immediately, never cached,
 * and preserve null for a successful read with no row. Writes retain wpdb's
 * false/affected-row contract so COMMIT ambiguity can be reconciled explicitly.
 * There are deliberately no retries, implicit commits or automatic transactions.
 */
final class Connection {
	private $driver;

	public function __construct( $driver ) {
		if ( ! is_object( $driver ) ) {
			throw new \InvalidArgumentException( 'A WordPress database connection is required.' );
		}
		$this->driver = $driver;
	}

	public function __get( $name ) {
		if ( ! in_array( $name, array( 'prefix', 'options', 'last_error', 'insert_id' ), true ) ) {
			throw new \InvalidArgumentException( 'Unsupported database property.' );
		}
		return $this->driver->$name;
	}

	public function prepare( $query, ...$arguments ) {
		$value = $this->driver->prepare( $query, ...$arguments );
		if ( ! is_string( $value ) || '' === $value ) {
			throw new DatabaseException( 'prepare' );
		}
		return $value;
	}

	public function esc_like( $value ) {
		return $this->driver->esc_like( $value );
	}

	public function get_charset_collate() {
		return $this->driver->get_charset_collate();
	}

	public function get_var( $query ) {
		$value = $this->driver->get_var( $query );
		$this->assertRead();
		return $value;
	}

	/** COUNT must not turn malformed or unavailable data into an apparently safe 0. */
	public function get_count( $query ): int {
		$value = $this->get_var( $query );
		if ( ! ( is_int( $value ) || is_string( $value ) ) || ! preg_match( '/\A[0-9]+\z/D', (string) $value ) ) {
			throw new DatabaseException( 'count-result' );
		}
		$digits = ltrim( (string) $value, '0' );
		$maximum = (string) PHP_INT_MAX;
		if ( strlen( $digits ) > strlen( $maximum ) || ( strlen( $digits ) === strlen( $maximum ) && strcmp( $digits, $maximum ) > 0 ) ) {
			throw new DatabaseException( 'count-overflow' );
		}
		return (int) $value;
	}

	public function get_row( $query, $output = 'OBJECT' ) {
		$value = $this->driver->get_row( $query, $output );
		$this->assertRead();
		$array_output = in_array( $output, array( 'ARRAY_A', 'ARRAY_N' ), true );
		if ( null !== $value && ( $array_output ? ! is_array( $value ) : ! is_object( $value ) ) ) {
			throw new DatabaseException( 'row-result' );
		}
		return $value;
	}

	public function get_results( $query, $output = 'OBJECT' ) {
		$value = $this->driver->get_results( $query, $output );
		$this->assertRead();
		if ( ! is_array( $value ) ) {
			throw new DatabaseException( 'rows-result' );
		}
		return $value;
	}

	public function get_col( $query ) {
		$value = $this->driver->get_col( $query );
		$this->assertRead();
		if ( ! is_array( $value ) ) {
			throw new DatabaseException( 'column-result' );
		}
		return $value;
	}

	public function query( $query ) {
		return $this->writeResult( $this->driver->query( $query ) );
	}

	public function insert( $table, array $data, $format = null ) {
		return $this->writeResult( $this->driver->insert( $table, $data, $format ) );
	}

	public function update( $table, array $data, array $where, $format = null, $where_format = null ) {
		return $this->writeResult( $this->driver->update( $table, $data, $where, $format, $where_format ) );
	}

	private function assertRead() {
		if ( '' !== (string) $this->driver->last_error ) {
			throw new DatabaseException( 'read' );
		}
	}

	private function writeResult( $result ) {
		return false === $result || '' !== (string) $this->driver->last_error ? false : $result;
	}
}
