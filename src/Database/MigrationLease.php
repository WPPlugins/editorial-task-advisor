<?php
namespace MARR\Rebuild\Database;

/** A migration data writer must renew the same owner/fence before each row. */
final class MigrationLease {
	private $services;
	private $owner;
	private $fence;

	public function __construct( Services $services, array $lease ) {
		$this->services = $services;
		$this->owner = (string) ( $lease['owner'] ?? '' );
		$this->fence = (int) ( $lease['fence'] ?? 0 );
	}

	public function refresh() {
		if ( '' === $this->owner || $this->fence < 1 || ! $this->services->refresh_named_lock( 'marr_db_migration_lock', $this->owner, $this->fence, 300 ) ) {
			return null;
		}
		$current = $this->services->named_lock_token( 'marr_db_migration_lock', $this->owner );
		return is_array( $current ) && (int) $current['fence'] === $this->fence && (int) $current['expires_at'] >= time() ? $current : null;
	}
}
