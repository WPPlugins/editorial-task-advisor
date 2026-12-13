<?php
namespace MARR;
defined( 'ABSPATH' ) || exit;
/** Source inventory only: fixed current-site schema and COUNT statements, no import planning or writes. */
final class Importer_Counts {
    public static function overview() { return array( self::pretty(), self::thirsty() ); }
    const ID = 'pretty-links';
    const SOURCE_PLUGIN = 'PrettyLinks';
    const ADAPTER_VERSION = 'pretty-links-importer-v1';
	private static function pretty() {
		global $wpdb;
		$schema = self::schema();
		$error_code = is_wp_error( $schema ) ? $schema->get_error_code() : '';
		$schema = is_array( $schema ) ? $schema : array();
		$detected = ! empty( $schema['detected'] );
		$supported = ! empty( $schema['supported'] );
		$count = '' === $error_code ? 0 : null;
		if ( $detected && $supported ) {
			$table = (string) $schema['table'];
			if ( in_array( 'link_status', (array) $schema['columns'], true ) ) {
				$count_raw = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE link_status = 'enabled'", $table ) );
			} else {
				$count_raw = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
			}
			if ( '' !== $wpdb->last_error || ! ( is_string( $count_raw ) || is_int( $count_raw ) ) || ! preg_match( '/^\d+$/D', (string) $count_raw ) ) {
				$error_code = 'marr_pretty_links_count_unreadable';
				$count = null;
			} else { $count = (int) $count_raw; }
		}
		return array(
			'adapter_id'=>self::ID,
			'source_plugin'=>self::SOURCE_PLUGIN,
			'detected'=>$detected,
			'schema_supported'=>$supported,
			'importable_count'=>$count,
			'read_ok'=>'' === $error_code,
			'error_code'=>$error_code,
			'source_write'=>false,
			'source_delete'=>false,
			'source_disable'=>false,
			'adapter_version'=>self::ADAPTER_VERSION,
		);
	}

	private static function schema() {
		global $wpdb;
		$table = $wpdb->prefix . 'prli_links';
		$like = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $table ) : addcslashes( $table, '_%\\' );
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
		if ( '' !== $wpdb->last_error || ( null !== $found && ! is_string( $found ) ) ) { return new \WP_Error( 'marr_pretty_links_schema_unreadable', 'PrettyLinksの保存状態を読み取れません。未検出とは判定していません。' ); }
		$exists = (string) $found === $table;
		if ( ! $exists ) { return array( 'detected'=>false, 'supported'=>false, 'table'=>$table, 'columns'=>array() ); }
		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), 0 );
		if ( '' !== $wpdb->last_error || ! is_array( $columns ) ) { return new \WP_Error( 'marr_pretty_links_schema_unreadable', 'PrettyLinksの保存状態を読み取れません。未検出とは判定していません。' ); }
		$columns = array_map( 'strval', $columns );
		$supported = empty( array_diff( array( 'id','url','slug' ), $columns ) );
		return array( 'detected'=>true, 'supported'=>$supported, 'table'=>$table, 'columns'=>$columns );
	}

	private static function thirsty() {
		global $wpdb;
		$count_raw = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE post_type = 'thirstylink' AND post_status NOT IN ('trash','auto-draft')", $wpdb->posts ) );
		$read_ok = '' === $wpdb->last_error && ( is_string( $count_raw ) || is_int( $count_raw ) ) && preg_match( '/^\d+$/D', (string) $count_raw );
		$count = $read_ok ? (int) $count_raw : null;
		return array(
			'adapter_id'=>'thirstyaffiliates',
			'source_plugin'=>'ThirstyAffiliates',
			'detected'=>$count>0 || post_type_exists('thirstylink'),
			'schema_supported'=>true,
			'importable_count'=>$count,
			'read_ok'=>(bool) $read_ok,
			'error_code'=>$read_ok ? '' : 'marr_thirsty_count_unreadable',
			'source_write'=>false,
			'source_delete'=>false,
			'source_disable'=>false,
			'adapter_version'=>'thirstyaffiliates-importer-v1',
		);
	}

}
