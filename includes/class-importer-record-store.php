<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Local, MARR-owned representation of imported link assets.
 *
 * Source-plugin rows/posts are never changed or deleted. An imported asset is
 * considered active only while both its batch and item are in completed state.
 */
final class Importer_Record_Store {
	const TARGET_PREFIX = 'marr-imported-link:';

	public static function active( $adapter_id = '' ) {
		$rows = self::active_checked( $adapter_id );
		return is_wp_error( $rows ) ? array() : $rows;
	}

	/** Preserve unavailable data for internal evidence consumers; legacy active() remains an array API. */
	public static function active_checked( $adapter_id = '' ) {
		global $wpdb;
		$adapter_id = sanitize_key( (string) $adapter_id );
		if ( '' !== $adapter_id ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT i.*, b.adapter_id, b.source_plugin, b.source_fingerprint, b.executed_at FROM %i i INNER JOIN %i b ON b.id = i.batch_id WHERE b.state = 'completed' AND i.state = 'completed' AND b.adapter_id = %s ORDER BY i.id ASC",
					DB::table( 'import_items' ),
					DB::table( 'import_batches' ),
					$adapter_id
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT i.*, b.adapter_id, b.source_plugin, b.source_fingerprint, b.executed_at FROM %i i INNER JOIN %i b ON b.id = i.batch_id WHERE b.state = 'completed' AND i.state = 'completed' ORDER BY i.id ASC",
					DB::table( 'import_items' ),
					DB::table( 'import_batches' )
				),
				ARRAY_A
			);
		}
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) { return new \WP_Error( 'marr_importer_active_unreadable', '取込済みの関連資産を読み取れないため、0件とは判定しません。' ); }
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! self::owned_target( (string) ( $row['target_identity'] ?? '' ) ) ) { continue; }
			$decoded = json_decode( (string) ( $row['after_json'] ?? '' ), true );
			if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) || ! isset( $decoded['related_post_ids'] ) || ! is_array( $decoded['related_post_ids'] ) ) {
				return new \WP_Error( 'marr_importer_active_unreadable', '取込済み資産の内容や関連記事を確認できないため、0件とは判定しません。' );
			}
			$related_ids = $decoded['related_post_ids'];
			if ( $related_ids && array_keys($related_ids)!==range(0,count($related_ids)-1) ) { return new \WP_Error('marr_importer_active_unreadable','取込済み資産の関連記事一覧を確認できません。'); }
			foreach ( $related_ids as $related_id ) { if ( !is_int($related_id) || $related_id<1 ) { return new \WP_Error('marr_importer_active_unreadable','取込済み資産の関連記事IDを確認できません。'); } }
			$decoded['batch_id'] = (int) $row['batch_id'];
			$decoded['adapter_id'] = sanitize_key( (string) $row['adapter_id'] );
			$decoded['source_plugin'] = (string) $row['source_plugin'];
			$decoded['source_identity'] = (string) $row['source_identity'];
			$decoded['target_identity'] = (string) $row['target_identity'];
			$decoded['executed_at'] = (string) $row['executed_at'];
			$out[] = $decoded;
		}
		return $out;
	}

	public static function summary_for_post( $post_id ) {
		$post_id = absint( $post_id );
		$out = array( 'read_ok'=>true, 'active_count'=>0, 'adapters'=>array(), 'source_plugins'=>array(), 'priority_engine'=>false, 'error_code'=>'' );
		if ( $post_id < 1 ) { return $out; }
		$records = self::active_checked();
		if ( is_wp_error( $records ) ) { $out['read_ok']=false; $out['active_count']=null; $out['error_code']=$records->get_error_code(); return $out; }
		foreach ( $records as $record ) {
			$related = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $record['related_post_ids'] ?? array() ) ) ) ) );
			if ( ! in_array( $post_id, $related, true ) ) { continue; }
			++$out['active_count'];
			$adapter = sanitize_key( (string) ( $record['adapter_id'] ?? '' ) );
			$plugin = wp_strip_all_tags( (string) ( $record['source_plugin'] ?? '' ) );
			if ( '' !== $adapter ) { $out['adapters'][] = $adapter; }
			if ( '' !== $plugin ) { $out['source_plugins'][] = $plugin; }
		}
		$out['adapters'] = array_values( array_unique( $out['adapters'] ) );
		$out['source_plugins'] = array_values( array_unique( $out['source_plugins'] ) );
		sort( $out['adapters'] ); sort( $out['source_plugins'] );
		return $out;
	}

	public static function batch( $batch_id ) {
		global $wpdb;
		$batch_id = absint( $batch_id );
		if ( $batch_id < 1 ) { return array(); }
		$batch = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 1', DB::table( 'import_batches' ), $batch_id ), ARRAY_A );
		if ( ! is_array( $batch ) ) { return array(); }
		$items = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE batch_id = %d ORDER BY id ASC', DB::table( 'import_items' ), $batch_id ), ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $items ) ) { return array(); }
		$batch['items'] = $items;
		$batch['plan'] = self::decode_json( (string) ( $batch['plan_json'] ?? '' ) );
		$batch['diff'] = self::decode_json( (string) ( $batch['diff_json'] ?? '' ) );
		return $batch;
	}

	public static function recent_batches( $limit = 10 ) {
		global $wpdb;
		$limit = max( 1, min( 50, absint( $limit ) ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', DB::table( 'import_batches' ), $limit ), ARRAY_A );
		if ( ! is_array( $rows ) ) { return array(); }
		foreach ( $rows as $key => $row ) {
			$rows[ $key ]['plan'] = self::decode_json( (string) ( $row['plan_json'] ?? '' ) );
			$rows[ $key ]['diff'] = self::decode_json( (string) ( $row['diff_json'] ?? '' ) );
		}
		return $rows;
	}

	public static function target_identity( $adapter_id, $source_identity ) {
		return self::TARGET_PREFIX . hash( 'sha256', sanitize_key( (string) $adapter_id ) . '|' . (string) $source_identity );
	}

	public static function owned_target( $target_identity ) {
		return 0 === strpos( (string) $target_identity, self::TARGET_PREFIX );
	}

	public static function canonical_json( array $value ) {
		$value = self::sort_recursive( $value );
		$json = wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return is_string( $json ) ? $json : '';
	}

	public static function hash_record( array $value ) {
		$json = self::canonical_json( $value );
		return '' !== $json ? hash( 'sha256', $json ) : '';
	}

	private static function sort_recursive( $value ) {
		if ( ! is_array( $value ) ) { return $value; }
		if ( self::is_assoc( $value ) ) {
			ksort( $value );
			foreach ( $value as $key => $child ) { $value[ $key ] = self::sort_recursive( $child ); }
			return $value;
		}
		foreach ( $value as $key => $child ) { $value[ $key ] = self::sort_recursive( $child ); }
		return array_values( $value );
	}

	private static function is_assoc( array $value ) {
		if ( array() === $value ) { return false; }
		return array_keys( $value ) !== range( 0, count( $value ) - 1 );
	}

	private static function decode_json( $json ) {
		$decoded = json_decode( (string) $json, true );
		return is_array( $decoded ) ? $decoded : array();
	}
}
