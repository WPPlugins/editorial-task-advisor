<?php
namespace MARR\Rebuild\Database;

/** Identifiers stay on the existing site-specific marr_* storage namespace. */
final class TableMap {
	private $prefix;

	public function __construct( $wordpress_prefix ) {
		$wordpress_prefix = (string) $wordpress_prefix;
		if ( ! preg_match( '/\A[A-Za-z0-9_]+\z/D', $wordpress_prefix ) ) {
			throw new \InvalidArgumentException( 'Invalid WordPress table prefix.' );
		}
		$this->prefix = $wordpress_prefix . 'marr_';
	}

	public function prefix(): string {
		return $this->prefix;
	}

	public function name( $name ): string {
		$name = (string) $name;
		if ( '' === $name ) {
			return $this->prefix;
		}
		if ( ! in_array( $name, SchemaDefinition::tableNames(), true ) ) {
			throw new \InvalidArgumentException( 'Unknown MARR database table identifier.' );
		}
		return $this->prefix . $name;
	}
}
