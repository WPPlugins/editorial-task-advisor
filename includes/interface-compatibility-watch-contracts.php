<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Atomic persistence boundary for Compatibility Watch verified-cache records.
 *
 * Implementations must treat the complete record as one immutable value. A
 * writer may replace that value only when the caller's expected revision still
 * matches. This contract deliberately does not prescribe WordPress options,
 * custom tables, files, or any other storage backend.
 */
interface Compatibility_Cache_Adapter {
	/** Return array( 'revision' => string, 'record' => array|string|null ). */
	public function read_snapshot();

	/** Atomically replace the complete record when the revision still matches. */
	public function compare_and_swap( $expected_revision, array $record );
}

/**
 * Future network transport boundary.
 *
 * No implementation ships in this source line. The verifier, key contract and
 * cache validator remain independent from whichever HTTP client is used later.
 */
interface Compatibility_Transport_Adapter {
	/** Return a bounded transport result; never mutate articles/settings here. */
	public function fetch( array $request );
}
