<?php
namespace MARR\Rebuild\Database;

/** Shared dependencies only; no query results or operational-state caches. */
abstract class Repository {
	protected $services;
	protected $db;

	public function __construct( Services $services ) {
		$this->services = $services;
		$this->db = $services->connection();
	}
}
