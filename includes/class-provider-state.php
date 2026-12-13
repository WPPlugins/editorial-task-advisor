<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Canonical external-provider state vocabulary. No credentials are stored here. */
final class Provider_State {
	const VERSION = 'provider-state-v1';
	const AVAILABLE = 'available';
	const UNVERIFIED = 'unverified';
	const AUTH_REQUIRED = 'auth_required';
	const REAUTH_REQUIRED = 'reauth_required';
	const PERMISSION_PENDING = 'permission_pending';
	const REVIEW_PENDING = 'review_pending';
	const RATE_LIMITED = 'rate_limited';
	const UNSUPPORTED_ACCOUNT = 'unsupported_account';
	const UNSUPPORTED_MARKET = 'unsupported_market';
	const UNAVAILABLE = 'unavailable';

	public static function all() {
		return array(
			self::AVAILABLE, self::UNVERIFIED, self::AUTH_REQUIRED, self::REAUTH_REQUIRED,
			self::PERMISSION_PENDING, self::REVIEW_PENDING, self::RATE_LIMITED,
			self::UNSUPPORTED_ACCOUNT, self::UNSUPPORTED_MARKET, self::UNAVAILABLE,
		);
	}

	public static function normalize( $state, $fallback = self::UNAVAILABLE ) {
		$state = sanitize_key( str_replace( '-', '_', (string) $state ) );
		return in_array( $state, self::all(), true ) ? $state : $fallback;
	}

	public static function label( $state ) {
		$labels = array(
			self::AVAILABLE => '利用可能',
			self::UNVERIFIED => '実地未確認',
			self::AUTH_REQUIRED => '認証が必要',
			self::REAUTH_REQUIRED => '再認証が必要',
			self::PERMISSION_PENDING => '権限確認待ち',
			self::REVIEW_PENDING => '審査待ち',
			self::RATE_LIMITED => '利用制限中',
			self::UNSUPPORTED_ACCOUNT => '現在のアカウントでは未対応',
			self::UNSUPPORTED_MARKET => '現在の市場では未対応',
			self::UNAVAILABLE => '利用不可',
		);
		$state = self::normalize( $state );
		return isset( $labels[ $state ] ) ? $labels[ $state ] : '要確認';
	}

	public static function from_error( $error ) {
		if ( ! is_wp_error( $error ) ) { return self::UNVERIFIED; }
		$code = strtolower( (string) $error->get_error_code() );
		$data = $error->get_error_data();
		$status = is_array( $data ) ? (int) ( $data['http_status'] ?? 0 ) : 0;
		if ( 429 === $status || false !== strpos( $code, '429' ) || false !== strpos( $code, 'rate' ) || false !== strpos( $code, 'quota' ) ) { return self::RATE_LIMITED; }
		if ( 401 === $status || false !== strpos( $code, 'reauth' ) || false !== strpos( $code, 'expired' ) ) { return self::REAUTH_REQUIRED; }
		if ( 403 === $status || false !== strpos( $code, 'permission' ) || false !== strpos( $code, 'forbidden' ) ) { return self::PERMISSION_PENDING; }
		if ( false !== strpos( $code, 'review' ) ) { return self::REVIEW_PENDING; }
		if ( false !== strpos( $code, 'market' ) || false !== strpos( $code, 'region' ) ) { return self::UNSUPPORTED_MARKET; }
		if ( false !== strpos( $code, 'account' ) ) { return self::UNSUPPORTED_ACCOUNT; }
		if ( false !== strpos( $code, 'oauth' ) || false !== strpos( $code, 'credential' ) || false !== strpos( $code, 'auth' ) || false !== strpos( $code, 'token' ) ) { return self::AUTH_REQUIRED; }
		return self::UNAVAILABLE;
	}
}
