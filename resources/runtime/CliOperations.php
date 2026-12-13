<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Explicitly reused CLI command algorithms, capability gates and output redaction.
 * Entry-point registration and typed database-failure handling live in MARR\Rebuild\Runtime.
 * Reference includes/class-cli.php SHA-256: a9dda287c7ff97c79e50fab372f58913b9094ccb4b62aeaa3532cfa5860e5f09.
 */
trait Cli_Operations {

	private function operation_tick() {
		if ( ! $this->require_capability( 'site_audit.discover' ) ) { return; }
		$result = Plugin::instance()->run_tick( 'wp-cli' );
		$this->output( $result );
	}

	private function operation_sync() {
		if ( ! $this->require_capability( 'site_audit.discover' ) ) { return; }
		$result = Corpus::sync();
		if ( empty( $result['complete'] ) ) {
			$code = ! empty( $result['error_code'] ) ? (string) $result['error_code'] : 'marr_corpus_sync_failed';
			$message = ! empty( $result['error_message'] ) ? (string) $result['error_message'] : 'サイト全体の記事情報を最後まで更新できませんでした。';
			$this->output( new \WP_Error( $code, $message ) );
			return;
		}
		$this->output( $result );
	}

	private function operation_templates( $args, $assoc_args ) {
		if ( ! $this->require_capability( 'site_profile.refresh' ) ) { return; }
		$post_id = isset( $assoc_args['post_id'] ) ? (int) $assoc_args['post_id'] : 0;
		$this->output( Templates::capture( $post_id ) );
	}

	private function operation_decisions_refresh() {
		if ( ! $this->require_capability( 'site_audit.discover' ) ) { return; }
		$site_url = trim( (string) Settings::get( 'gsc_site_url', '' ) );
		if ( $site_url !== '' ) {
			$detail = GSC_Detail::sync_missing( $site_url );
			if ( is_wp_error( $detail ) ) {
				$this->output( $detail );
				return;
			}
		}
		$this->output( Decision::refresh() );
	}

	private function operation_gsc_detail_sync( $args, $assoc_args ) {
		if ( ! $this->require_capability( 'external_connection.discover' ) ) { return; }
		$days = isset( $assoc_args['days'] ) ? (int) $assoc_args['days'] : null;
		$this->output( GSC_Detail::sync_missing( (string) Settings::get( 'gsc_site_url', '' ), $days ) );
	}

	private function operation_gsc_detail_status() {
		if ( ! $this->require_capability( 'external_connection.discover' ) ) { return; }
		$this->output( GSC_Detail::coverage() );
	}

	private function operation_internal_links_status() {
		if ( ! $this->require_capability( 'internal_link.discover' ) ) { return; }
		global $wpdb;
		$preflight = Internal_Links::preflight_status();
		$compatibility = Internal_Links::compatibility();
		$recent = Internal_Links::recent( 10 );
		$recent_read_ok = is_array( $recent ) && '' === $wpdb->last_error;
		$result = array( 'preflight' => $preflight, 'compatibility' => $compatibility, 'recent' => $recent );
		if ( ! $recent_read_ok ) {
			$result['recent_read_error'] = array(
				'code' => 'marr_internal_links_recent_unreadable',
				'message' => __( 'Internal-link history could not be read from the database. Run this command again. If the problem persists, review Diagnostics under Technical information in the plugin admin.', 'editorial-task-advisor' ),
			);
		}
		$this->output( $result );
	}

	private function operation_internal_links_observe() {
		if ( ! $this->require_capability( 'internal_link.preview' ) ) { return; }
		$this->output( Internal_Links::observe() );
	}

	private function operation_decisions( $args, $assoc_args ) {
		if ( ! $this->require_capability( 'site_audit.discover' ) ) { return; }
		$limit = isset( $assoc_args['limit'] ) ? (int) $assoc_args['limit'] : 30;
		$this->output( Decision::recent( $limit ) );
	}

	private function operation_opportunities( $args, $assoc_args ) {
		if ( ! $this->require_capability( 'site_audit.discover' ) ) { return; }
		$limit = isset( $assoc_args['limit'] ) ? (int) $assoc_args['limit'] : 30;
		$this->output( Opportunity::recent( $limit ) );
	}

	private function operation_google_test() {
		if ( ! $this->require_capability( 'external_connection.verify' ) ) { return; }
		$credential = Google::credential_status();
		if ( is_wp_error( $credential ) ) {
			$this->output( $credential );
			return;
		}
		$gsc = Google::gsc_query( (string) Settings::get( 'gsc_site_url', '' ), array( 'startDate' => gmdate( 'Y-m-d', time() - 10 * DAY_IN_SECONDS ), 'endDate' => gmdate( 'Y-m-d', time() - 3 * DAY_IN_SECONDS ), 'dimensions' => array( 'page' ), 'dimensionFilterGroups' => Settings::gsc_page_filter_groups(), 'type' => 'web', 'rowLimit' => 1, 'dataState' => 'final' ) );
		if ( is_wp_error( $gsc ) ) {
			$this->output( $gsc );
			return;
		}
		$ga4 = Google::ga4_run_report( (string) Settings::get( 'ga4_property_id', '' ), array( 'dateRanges' => array( array( 'startDate' => '7daysAgo', 'endDate' => '3daysAgo' ) ), 'dimensions' => array( array( 'name' => 'landingPage' ) ), 'metrics' => array( array( 'name' => 'sessions' ) ), 'limit' => '1' ) );
		$this->output( is_wp_error( $ga4 ) ? $ga4 : array( 'credential' => $credential, 'gsc' => 'ok', 'ga4' => 'ok' ) );
	}

	private function operation_status() {
		if ( ! $this->require_capability( 'health.discover' ) ) { return; }
		$this->output( array(
			'paid_api_emergency_stop' => (bool) Settings::get( 'emergency_paid_api_stop', 0 ),
			'preflight'               => Preflight::run( true ),
			'active_run'              => DB::active_run(),
			'corpus'                  => Corpus::status(),
			'db_storage'              => DB::storage_status(),
		) );
	}

	private function output( $result ) {
		if ( is_wp_error( $result ) ) {
			$message = DB::redact_log_text( $result->get_error_code() . ': ' . $result->get_error_message() );
			\WP_CLI::error( $message );
		}
		$safe = self::safe_cli_value( $result );
		\WP_CLI::log( wp_json_encode( $safe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
	}

	private function require_capability( $capability, array $context = array() ) {
		$gate = Entitlement_Resolver::gate( $capability, 'cli', $context );
		if ( is_wp_error( $gate ) ) {
			$this->output( $gate );
			return false;
		}
		return true;
	}

	private static function safe_cli_value( $value, $key = '' ) {
		$key = strtolower( (string) $key );
		if ( 'result_json' === $key ) {
			return '[OMITTED_GENERATED_PAYLOAD]';
		}
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $child_key => $child_value ) {
				$out[ $child_key ] = self::safe_cli_value( $child_value, (string) $child_key );
			}
			return $out;
		}
		return DB::redact_log_value( $value, $key );
	}
}
