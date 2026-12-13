<?php
namespace MARR;

use MARR\Rebuild\Database\DatabaseException;
use MARR\Rebuild\Database\FailurePolicy;
use MARR\Rebuild\Database\SchemaDefinition;
use MARR\Rebuild\Database\Redactor;
use MARR\Rebuild\Database\Services;

/**
 * Public compatibility boundary. All work belongs to the new database module;
 * the previous includes/class-db.php is never loaded or called.
 * Existing successful and legitimately empty result shapes remain unchanged.
 */
final class DB {
	const VERSION = SchemaDefinition::VERSION;
	const V13_BACKFILL_BATCH_SIZE = 100;

	private static function invoke( $method, array $arguments ) {
		// Pure compatibility helpers remain usable before wpdb is initialized.
		if ( 'table_names' === $method ) {
			return SchemaDefinition::tableNames();
		}
		if ( 'redact_log_text' === $method ) {
			return Redactor::text( ...$arguments );
		}
		if ( 'redact_log_value' === $method ) {
			return Redactor::value( ...$arguments );
		}
		if ( 'now_mysql' === $method ) {
			return current_time( 'mysql', true );
		}
		if ( 'site_date_key' === $method || 'jst_date_key' === $method ) {
			return Settings::site_date_key();
		}
		try {
			return Services::wordpress()->call( $method, $arguments );
		} catch ( DatabaseException $error ) {
			return FailurePolicy::result( $method, $arguments, $error );
		}
	}

	public static function table_names() {
		return self::invoke( 'table_names', array(  ) );
	}

	public static function table( $name ) {
		return self::invoke( 'table', array( $name ) );
	}

	public static function activate() {
		return self::invoke( 'activate', array(  ) );
	}

	public static function install() {
		return self::invoke( 'install', array(  ) );
	}

	public static function version_ready() {
		return self::invoke( 'version_ready', array(  ) );
	}

	public static function operational_guard() {
		return self::invoke( 'operational_guard', array(  ) );
	}

	public static function run_state_integrity() {
		return self::invoke( 'run_state_integrity', array(  ) );
	}

	public static function run_attention_state() {
		return self::invoke( 'run_attention_state', array(  ) );
	}

	public static function maybe_upgrade() {
		return self::invoke( 'maybe_upgrade', array(  ) );
	}

	public static function schema_structure_status() {
		return self::invoke( 'schema_structure_status', array(  ) );
	}

	public static function now_mysql() {
		return self::invoke( 'now_mysql', array(  ) );
	}

	public static function site_date_key() {
		return self::invoke( 'site_date_key', array(  ) );
	}

	public static function jst_date_key() {
		return self::invoke( 'jst_date_key', array(  ) );
	}

	public static function scheduler_health( $stale_after = 1800 ) {
		return self::invoke( 'scheduler_health', array( $stale_after ) );
	}

	public static function event( $run_id, $level, $code, $message, array $context = array() ) {
		return self::invoke( 'event', array( $run_id, $level, $code, $message, $context ) );
	}

	public static function run_event_exists( $run_id, $code ) {
		return self::invoke( 'run_event_exists', array( $run_id, $code ) );
	}

	public static function redact_log_text( $text ) {
		return self::invoke( 'redact_log_text', array( $text ) );
	}

	public static function redact_log_value( $value, $key = '' ) {
		return self::invoke( 'redact_log_value', array( $value, $key ) );
	}

	public static function read_option_fresh( $option_name, $default = false ) {
		return self::invoke( 'read_option_fresh', array( $option_name, $default ) );
	}

	public static function write_state_option_verified( $option_name, array $value ) {
		return self::invoke( 'write_state_option_verified', array( $option_name, $value ) );
	}

	public static function delete_state_option_verified( $option_name ) {
		return self::invoke( 'delete_state_option_verified', array( $option_name ) );
	}

	public static function transaction_engine_status( array $names ) {
		return self::invoke( 'transaction_engine_status', array( $names ) );
	}

	public static function storage_status() {
		return self::invoke( 'storage_status', array(  ) );
	}

	public static function bind_run_state( array $run ) {
		return self::invoke( 'bind_run_state', array( $run ) );
	}

	public static function unbind_run_state( $run_id ) {
		return self::invoke( 'unbind_run_state', array( $run_id ) );
	}

	public static function get_run( $run_id ) {
		return self::invoke( 'get_run', array( $run_id ) );
	}

	public static function update_run( $run_id, array $data ) {
		return self::invoke( 'update_run', array( $run_id, $data ) );
	}

	public static function budget_ledger_integrity() {
		return self::invoke( 'budget_ledger_integrity', array(  ) );
	}

	public static function relational_integrity() {
		return self::invoke( 'relational_integrity', array(  ) );
	}

	public static function completed_remake_integrity( $run_id ) {
		return self::invoke( 'completed_remake_integrity', array( $run_id ) );
	}

	public static function estimated_cost_total( $month_only = false ) {
		return self::invoke( 'estimated_cost_total', array( $month_only ) );
	}

	public static function estimated_cost_total_excluding_run( $run_id, $month_only = false ) {
		return self::invoke( 'estimated_cost_total_excluding_run', array( $run_id, $month_only ) );
	}

	public static function projected_month_cost_for_run_increase( $run_id, $current_total, $new_total ) {
		return self::invoke( 'projected_month_cost_for_run_increase', array( $run_id, $current_total, $new_total ) );
	}

	public static function active_run() {
		return self::invoke( 'active_run', array(  ) );
	}

	public static function active_run_checked() {
		return self::invoke( 'active_run_checked', array(  ) );
	}

	public static function source_has_open_rewrite_run( $source_post_id ) {
		return self::invoke( 'source_has_open_rewrite_run', array( $source_post_id ) );
	}

	public static function blocking_run( $exclude_run_id = 0 ) {
		return self::invoke( 'blocking_run', array( $exclude_run_id ) );
	}

	public static function create_run( $source_post_id, $cycle, $date_key, $source_hash, $requested_by_user_id = 0 ) {
		return self::invoke( 'create_run', array( $source_post_id, $cycle, $date_key, $source_hash, $requested_by_user_id ) );
	}

	public static function create_new_article_run( $title, $requested_by_user_id ) {
		return self::invoke( 'create_new_article_run', array( $title, $requested_by_user_id ) );
	}

	public static function create_small_writer_trial_run( $title, $requested_by_user_id, $attempt_id, $plan_id ) {
		return self::invoke( 'create_small_writer_trial_run', array( $title, $requested_by_user_id, $attempt_id, $plan_id ) );
	}

	public static function create_draft_cover_run( $title, $requested_by_user_id, $operation_hex, $plan_id, $draft_id ) {
		return self::invoke( 'create_draft_cover_run', array( $title, $requested_by_user_id, $operation_hex, $plan_id, $draft_id ) );
	}

	public static function draft_cover_for_operation( $requested_by_user_id, $operation_hex ) {
		return self::invoke( 'draft_cover_for_operation', array( $requested_by_user_id, $operation_hex ) );
	}

	public static function store_article_artifact_metadata( $run_id, $artifact_type, array $payload, $content_hash, $created_at ) {
		return self::invoke( 'store_article_artifact_metadata', array( $run_id, $artifact_type, $payload, $content_hash, $created_at ) );
	}

	public static function store_run_artifact( $run_id, $artifact_type, array $payload ) {
		return self::invoke( 'store_run_artifact', array( $run_id, $artifact_type, $payload ) );
	}

	public static function run_artifact( $run_id, $artifact_type ) {
		return self::invoke( 'run_artifact', array( $run_id, $artifact_type ) );
	}

	public static function run_artifact_payload( $run_id, $artifact_type ) {
		return self::invoke( 'run_artifact_payload', array( $run_id, $artifact_type ) );
	}

	public static function run_artifact_hashes( $run_id ) {
		return self::invoke( 'run_artifact_hashes', array( $run_id ) );
	}

	public static function upsert_new_article( $run_id, array $data, ?array $expected = null ) {
		return self::invoke( 'upsert_new_article', array( $run_id, $data, $expected ) );
	}

	public static function new_article_for_run( $run_id ) {
		return self::invoke( 'new_article_for_run', array( $run_id ) );
	}

	public static function bind_run_lock_context( $owner ) {
		return self::invoke( 'bind_run_lock_context', array( $owner ) );
	}

	public static function unbind_run_lock_context() {
		return self::invoke( 'unbind_run_lock_context', array(  ) );
	}

	public static function named_lock_token( $option_name, $owner ) {
		return self::invoke( 'named_lock_token', array( $option_name, $owner ) );
	}

	public static function refresh_named_lock( $option_name, $owner, $fence, $ttl ) {
		return self::invoke( 'refresh_named_lock', array( $option_name, $owner, $fence, $ttl ) );
	}

	public static function acquire_named_lock( $option_name, $owner, $ttl ) {
		return self::invoke( 'acquire_named_lock', array( $option_name, $owner, $ttl ) );
	}

	public static function release_named_lock( $option_name, $owner ) {
		return self::invoke( 'release_named_lock', array( $option_name, $owner ) );
	}

	public static function acquire_lock( $owner, $ttl = 600 ) {
		return self::invoke( 'acquire_lock', array( $owner, $ttl ) );
	}

	public static function release_lock( $owner ) {
		return self::invoke( 'release_lock', array( $owner ) );
	}
}
