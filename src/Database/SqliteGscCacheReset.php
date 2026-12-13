<?php
namespace MARR\Rebuild\Database;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** SQLite-only GSC cache invalidation. Never supplies a paid or general run session. */
final class SqliteGscCacheReset {
	private static function refusal() {
		return new \WP_Error( 'marr_gsc_sqlite_reset_unavailable', 'SQLiteの専用接続を確認できないため、Search Console設定を変更しません。' );
	}
	private static function uncertain() {
		return new \WP_Error( 'marr_gsc_detail_save_uncertain', 'Search Consoleキャッシュの初期化結果を確認できません。設定を再読み込みし、同じ操作を繰り返さないでください。', array( 'state_uncertain' => true, 'do_not_retry' => true ) );
	}
	private static function main_file( $connection ) {
		$rows = $connection->query( 'PRAGMA database_list' );
		while ( $db = $rows->fetchObject() ) {
			if ( 'main' === $db->name && '' !== $db->file ) { return realpath( $db->file ); }
		}
		return false;
	}
	private static function committed_reset( $connection, $options, array $tables, $ready ) {
		if ( false !== $connection->query( 'SELECT 1 FROM ' . $options . ' WHERE option_name = ? LIMIT 1', array( $ready ) )->fetchColumn() ) { return false; }
		foreach ( $tables as $table ) {
			if ( false !== $connection->query( 'SELECT 1 FROM ' . $table . ' LIMIT 1' )->fetchColumn() ) { return false; }
		}
		return true;
	}
	public static function run() {
		global $wpdb;
		if ( ! defined( 'DB_ENGINE' ) || 'sqlite' !== DB_ENGINE || ! defined( 'DB_PATH' )
			|| ! class_exists( '\\WP_SQLite_Connection', false ) || ! is_object( $wpdb )
			|| 'WP_SQLite_DB' !== get_class( $wpdb ) || ! \MARR\DB::version_ready() ) { return self::refusal(); }
		$names = array( $wpdb->options, \MARR\DB::table( 'gsc_query_daily' ), \MARR\DB::table( 'gsc_query_days' ) );
		if ( count( array_unique( $names ) ) !== 3 ) { return self::refusal(); }
		foreach ( $names as $name ) {
			if ( ! is_string( $name ) || ! preg_match( '/\\A[A-Za-z0-9_]+\\z/D', $name ) || 0 !== strpos( $name, $wpdb->prefix ) ) { return self::refusal(); }
		}
		$phase = 'prepare';
		$owned = null;
		try {
			$driver = $wpdb->get_driver();
			$primary = $driver->get_connection();
			$main = $primary->get_pdo();
			$path = realpath( DB_PATH );
			if ( ! $path || ! is_file( $path ) || $driver->inTransaction() || $main->inTransaction() || $path !== self::main_file( $primary ) ) { return self::refusal(); }
			$s = stat( $path );
			$journal = strtoupper( (string) $primary->query( 'PRAGMA journal_mode' )->fetchColumn() );
			if ( ! $s || ! in_array( $journal, array( 'WAL', 'DELETE', 'TRUNCATE', 'PERSIST' ), true ) ) { return self::refusal(); }
			$synchronous = $primary->query( 'PRAGMA synchronous' )->fetchColumn();
			if ( ! in_array( (string) $synchronous, array( '0', '1', '2', '3' ), true ) ) { return self::refusal(); }
			$owned = new \WP_SQLite_Connection( array( 'path' => $path, 'journal_mode' => $journal, 'synchronous' => (int) $synchronous, 'busy_timeout' => 1000 ) );
			if ( $journal !== strtoupper( (string) $owned->query( 'PRAGMA journal_mode' )->fetchColumn() )
				|| (string) $synchronous !== (string) $owned->query( 'PRAGMA synchronous' )->fetchColumn() ) { return self::refusal(); }
			clearstatcache( true, $path );
			$after = stat( $path );
			if ( ! $after || $s['dev'] !== $after['dev'] || $s['ino'] !== $after['ino']
				|| $main === $owned->get_pdo() || $path !== self::main_file( $owned ) ) { return self::refusal(); }
			$quoted = array_map( array( $owned, 'quote_identifier' ), $names );
			$options = array_shift( $quoted );
			$ready = \MARR\GSC_Detail::READY_FINGERPRINT_OPTION;
			$owned->query( 'BEGIN IMMEDIATE' );
			$phase = 'write';
			$format = $owned->query( 'SELECT option_value FROM ' . $options . ' WHERE option_name = ? LIMIT 1', array( \MARR\GSC_Detail::CACHE_FORMAT_OPTION ) )->fetchColumn();
			if ( false !== $format && \MARR\GSC_Detail::CACHE_FORMAT_VERSION !== (string) $format ) {
				$owned->query( 'ROLLBACK' );
				return self::uncertain();
			}
			foreach ( $quoted as $table ) { $owned->query( 'DELETE FROM ' . $table ); }
			$owned->query( 'DELETE FROM ' . $options . ' WHERE option_name = ?', array( $ready ) );
			if ( ! self::committed_reset( $owned, $options, $quoted, $ready ) ) { throw new \RuntimeException( 'GSC cache reset precommit readback failed.' ); }
			$phase = 'commit';
			$owned->query( 'COMMIT' );
			if ( ! self::committed_reset( $primary, $options, $quoted, $ready ) ) { return self::uncertain(); }
		} catch ( \Throwable $failure ) {
			if ( 'prepare' === $phase ) { return self::refusal(); }
			if ( 'write' === $phase ) {
				try { $owned->query( 'ROLLBACK' ); } catch ( \Throwable $ignored ) { return self::uncertain(); }
				return new \WP_Error( 'marr_gsc_detail_reset_failed', 'SQLiteのSearch Consoleキャッシュ更新を中止しました。設定は変更されていません。' );
			}
			return self::uncertain();
		}
		wp_cache_delete( $ready, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		delete_transient( \MARR\GSC_Detail::SCHEDULER_COMPLETE_TRANSIENT );
		return true;
	}
}
