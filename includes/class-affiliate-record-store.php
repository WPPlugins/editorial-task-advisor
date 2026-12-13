<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Read/recovery side of Editorial Task Advisor-owned affiliate records. */
final class Affiliate_Record_Store {
	const VERSION = 'affiliate-record-store-v1';
	const META_KEY = '_marr_affiliate_offers_v1';
	const MAX_RECORDS = 40;

	public static function records( $post_id ) {
		$post_id = absint( $post_id );
		if ( $post_id < 1 ) { return array(); }
		$rows = get_post_meta( $post_id, self::META_KEY, true );
		return is_array( $rows ) ? array_values( array_filter( $rows, 'is_array' ) ) : array();
	}

	public static function active( $post_id ) {
		return array_values( array_filter( self::records( $post_id ), static function ( $row ) { return 'active' === (string) ( $row['state'] ?? '' ); } ) );
	}

	public static function summary( $post_id ) {
		$rows = self::records( $post_id );
		$active = array();
		foreach ( $rows as $row ) {
			if ( 'active' !== (string) ( $row['state'] ?? '' ) ) { continue; }
			$active[] = array(
				'record_id' => sanitize_key( (string) ( $row['record_id'] ?? '' ) ),
				'provider_id' => sanitize_key( (string) ( $row['provider_id'] ?? '' ) ),
				'advertiser' => wp_strip_all_tags( (string) ( $row['offer']['advertiser'] ?? '' ) ),
				'expiry' => wp_strip_all_tags( (string) ( $row['offer']['expiry'] ?? '' ) ),
				'provenance' => wp_strip_all_tags( (string) ( $row['provenance']['source'] ?? '' ) ),
			);
		}
		return array( 'store_version'=>self::VERSION, 'post_id'=>absint( $post_id ), 'record_count'=>count( $rows ), 'active_count'=>count( $active ), 'active'=>$active );
	}

	public static function rollback( $post_id, $record_id, array $approval ) {
		$post_id = absint( $post_id );
		$record_id = sanitize_key( (string) $record_id );
		if ( $post_id < 1 || '' === $record_id ) { return new \WP_Error( 'marr_affiliate_rollback_identity', '戻す対象の収益化記録を特定できません。' ); }
		$gate = Entitlement_Resolver::gate( 'affiliate.rollback', 'admin_post', array( 'existing_resource'=>true ) );
		if ( is_wp_error( $gate ) ) { return $gate; }
		$user_id = max( 0, (int) ( $approval['approved_by_user_id'] ?? 0 ) );
		if ( empty( $approval['human_approved'] ) || $user_id < 1 ) { return new \WP_Error( 'marr_affiliate_rollback_human_approval', '人間による明示的な確認なしでは収益化記録を戻しません。' ); }
		$rows = self::records( $post_id );
		$found = false;
		foreach ( $rows as &$row ) {
			if ( ! hash_equals( (string) ( $row['record_id'] ?? '' ), $record_id ) ) { continue; }
			$found = true;
			if ( 'active' !== (string) ( $row['state'] ?? '' ) ) { return array( 'ok'=>true, 'idempotent'=>true, 'record'=>$row ); }
			$row['state'] = 'rolled_back';
			$row['rolled_back_at'] = DB::now_mysql();
			$row['rolled_back_by_user_id'] = $user_id;
			break;
		}
		unset( $row );
		if ( ! $found ) { return new \WP_Error( 'marr_affiliate_rollback_not_owned', 'AI編集部が所有する記録として確認できないため、変更しません。' ); }
		if ( false === update_post_meta( $post_id, self::META_KEY, wp_slash( array_slice( $rows, -self::MAX_RECORDS ) ) ) ) { return new \WP_Error( 'marr_affiliate_rollback_save', '収益化記録のロールバック保存に失敗しました。' ); }
		$readback = self::records( $post_id );
		foreach ( $readback as $row ) {
			if ( hash_equals( (string) ( $row['record_id'] ?? '' ), $record_id ) && 'rolled_back' === (string) ( $row['state'] ?? '' ) ) {
				DB::event( 0, 'info', 'affiliate_owned_record_rolled_back', 'AI編集部が作成した収益化記録を人間確認の上でロールバックしました。', array( 'post_id'=>$post_id, 'record_id'=>$record_id, 'provider_id'=>(string)($row['provider_id']??'') ) );
				return array( 'ok'=>true, 'idempotent'=>false, 'record'=>$row );
			}
		}
		return new \WP_Error( 'marr_affiliate_rollback_readback', 'ロールバック後の保存内容を読み戻して確認できません。' );
	}
}
