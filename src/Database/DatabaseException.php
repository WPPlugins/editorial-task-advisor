<?php
namespace MARR\Rebuild\Database;

/** An unavailable database result is never an empty result. */
final class DatabaseException extends \RuntimeException {
	private $operation;

	public function __construct( $operation ) {
		$this->operation = (string) $operation;
		// Do not place SQL, serialized options or database credentials in errors.
		parent::__construct( 'Editorial Task Advisor database operation failed: ' . $this->operation );
	}

	public function operation(): string {
		return $this->operation;
	}
}
