<?php

namespace MARR\Rebuild\Runtime;

if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once dirname( __DIR__, 2 ) . '/resources/runtime/CliOperations.php';

/** Compatible WordPress CLI adapter with explicit database-failure boundaries. */
final class CommandLine {
	use \MARR\Cli_Operations;

	public static function register() {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\\WP_CLI' ) ) {
			\WP_CLI::add_command( 'marr', __CLASS__ );
		}
	}

	/** Run one resumable state-machine step. */
	public function tick() {
		try {
			$this->operation_tick();
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) {
			\WP_CLI::error( \MARR\Rebuild\Support\DatabaseFailure::message() );
		}
	}

	/** Queue a specific eligible source post. ## OPTIONS --post_id=<id> */
	public function sync() {
		try {
			$this->operation_sync();
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) {
			\WP_CLI::error( \MARR\Rebuild\Support\DatabaseFailure::message() );
		}
	}

	/** Capture canonical SWELL templates. ## OPTIONS [--post_id=<id>] */
	public function templates( $args, $assoc_args ) {
		try {
			$this->operation_templates( $args, $assoc_args );
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) {
			\WP_CLI::error( \MARR\Rebuild\Support\DatabaseFailure::message() );
		}
	}

	/** Refresh GSC/GA4/UX/revenue/internal-audit decisions. */
	public function decisions_refresh() {
		try {
			$this->operation_decisions_refresh();
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) {
			\WP_CLI::error( \MARR\Rebuild\Support\DatabaseFailure::message() );
		}
	}

	/** Incrementally cache daily GSC query x page detail. ## OPTIONS [--days=<n>] */
	public function gsc_detail_sync( $args, $assoc_args ) {
		try {
			$this->operation_gsc_detail_sync( $args, $assoc_args );
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) {
			\WP_CLI::error( \MARR\Rebuild\Support\DatabaseFailure::message() );
		}
	}

	/** Show GSC daily-detail cache coverage. */
	public function gsc_detail_status() {
		try {
			$this->operation_gsc_detail_status();
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) {
			\WP_CLI::error( \MARR\Rebuild\Support\DatabaseFailure::message() );
		}
	}

	/** Show Internal Links Manager compatibility/dry-run status without writing ILM rules. */
	public function internal_links_status() {
		try {
			$this->operation_internal_links_status();
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) {
			\WP_CLI::error( \MARR\Rebuild\Support\DatabaseFailure::message() );
		}
	}

	/** Run one Internal Links Manager observation/dry-run. Never writes an ILM rule. */
	public function internal_links_observe() {
		try {
			$this->operation_internal_links_observe();
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) {
			\WP_CLI::error( \MARR\Rebuild\Support\DatabaseFailure::message() );
		}
	}

	/** Show the latest editorial decisions. ## OPTIONS [--limit=<n>] */
	public function decisions( $args, $assoc_args ) {
		try {
			$this->operation_decisions( $args, $assoc_args );
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) {
			\WP_CLI::error( \MARR\Rebuild\Support\DatabaseFailure::message() );
		}
	}

	/** Show the latest search-demand/new-article observations. ## OPTIONS [--limit=<n>] */
	public function opportunities( $args, $assoc_args ) {
		try {
			$this->operation_opportunities( $args, $assoc_args );
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) {
			\WP_CLI::error( \MARR\Rebuild\Support\DatabaseFailure::message() );
		}
	}

	/** Verify read-only Google credentials and API access. */
	public function google_test() {
		try {
			$this->operation_google_test();
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) {
			\WP_CLI::error( \MARR\Rebuild\Support\DatabaseFailure::message() );
		}
	}

	/** Show preflight and current run status. */
	public function status() {
		try {
			$this->operation_status();
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) {
			\WP_CLI::error( \MARR\Rebuild\Support\DatabaseFailure::message() );
		}
	}
}

if ( ! class_exists( '\\MARR\\CLI', false ) ) {
	class_alias( CommandLine::class, 'MARR\\CLI' );
}
