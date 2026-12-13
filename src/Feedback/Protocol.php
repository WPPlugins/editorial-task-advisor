<?php
namespace COMDECIS\Feedback\V1;

if ( ! defined( 'ABSPATH' ) ) {
    if ( 'cli' !== PHP_SAPI ) { exit; }
}

if ( ! class_exists( __NAMESPACE__ . '\\Protocol', false ) ) {

/** Portable, content-free wire contract. Policies are trusted adapter code. */
final class Protocol {
	const IMPLEMENTATION_VERSION = '1';
	const SCHEMA = 'COMDECIS_USAGE_FEEDBACK_V1';
	const RECEIPT = 'COMDECIS_USAGE_FEEDBACK_RECEIPT_V1';
	const MAX_BYTES = 1024;
	const MAX_COUNT = 99999;
	const MAX_COUNTERS = 8;
	const FIELDS = array( 'schema','product_id','product_version','metric_set_version','recipient_id','consent_revision','batch_id','purpose_id','edition','runtime','period_start','period_end','counters' );

	public static function uuid( $id ) {
		return is_string( $id ) && 1 === preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $id );
	}
	public static function date( $day ) {
		if ( ! is_string( $day ) || ! preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $day ) ) { return false; }
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $day, new \DateTimeZone( 'UTC' ) );
		return $date && $date->format( 'Y-m-d' ) === $day;
	}
	public static function binding( array $policy ) {
		return array( 'schema'=>self::SCHEMA, 'product_id'=>$policy['product_id'], 'metric_set_version'=>$policy['metric_set_version'], 'recipient_id'=>$policy['recipient_id'], 'consent_revision'=>$policy['consent_revision'] );
	}
	public static function counts( $counts, array $allowed ) {
		if ( ! is_array( $counts ) || count( $counts ) > self::MAX_COUNTERS || count( $counts ) > count( $allowed ) ) { return false; }
		foreach ( $counts as $key=>$value ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) || ! is_int( $value ) || $value < 1 || $value > self::MAX_COUNT ) { return false; }
		}
		return true;
	}
	public static function valid_report( $report, array $policy, $today = null, $check_age = true ) {
		if ( ! is_array( $report ) || count( $report ) !== count( self::FIELDS ) || array_diff( array_keys( $report ), self::FIELDS ) ) { return false; }
		foreach ( self::binding( $policy ) as $key=>$value ) { if ( ( $report[ $key ] ?? null ) !== $value ) { return false; } }
		if ( ! self::uuid( $report['batch_id'] ?? null ) || ! self::uuid( $report['purpose_id'] ?? null )
			|| ! is_string( $report['product_version'] ?? null ) || ! preg_match( '/^(?:0|[1-9][0-9]{0,3})(?:\.(?:0|[1-9][0-9]{0,3})){1,3}$/D', $report['product_version'] )
			|| ! in_array( $report['edition'] ?? null, $policy['editions'], true )
			|| ! self::counts( $report['counters'] ?? null, $policy['counters'] ) || ! $report['counters']
			|| ! is_array( $report['runtime'] ?? null ) || count( $report['runtime'] ) !== count( $policy['runtime_fields'] )
			|| array_diff( array_keys( $report['runtime'] ), $policy['runtime_fields'] ) ) { return false; }
		$parts = count( explode( '.', $report['product_version'] ) );
		if ( $parts < $policy['version_parts'][0] || $parts > $policy['version_parts'][1] ) { return false; }
		foreach ( $report['runtime'] as $value ) { if ( ! is_string( $value ) || ! preg_match( '/^(?:0|[1-9][0-9]{0,2})\.(?:0|[1-9][0-9]{0,2})$/D', $value ) ) { return false; } }
		if ( ! self::date( $report['period_start'] ?? null ) || ! self::date( $report['period_end'] ?? null ) || $report['period_end'] < $report['period_start'] ) { return false; }
		$today = null === $today ? gmdate( 'Y-m-d' ) : $today;
		if ( ! self::date( $today ) ) { return false; }
		$start = strtotime( $report['period_start'] . ' 00:00:00 UTC' ); $end = strtotime( $report['period_end'] . ' 00:00:00 UTC' );
		$cutoff = gmdate( 'Y-m-d', strtotime( $today . ' 00:00:00 UTC' ) - 29 * 86400 );
		if ( $end - $start > 29 * 86400 || ( $check_age && ( $report['period_start'] < $cutoff || $report['period_end'] > $today ) ) ) { return false; }
		$body = self::canonical( $report ); return is_string( $body ) && strlen( $body ) <= self::MAX_BYTES;
	}
	public static function canonical( array $report ) {
		foreach ( $report as $key=>$value ) { if ( is_array( $value ) ) { ksort( $value, SORT_STRING ); $report[ $key ] = $value; } }
		ksort( $report, SORT_STRING ); return json_encode( $report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
	/** Receipt validation binds bytes; authenticated origin is a separate requirement. */
	public static function valid_receipt( $receipt, array $report, array $policy ) {
		$keys = array( 'schema','status','product_id','recipient_id','consent_revision','batch_id','purpose_id','body_sha256' );
		if ( ! self::valid_report( $report, $policy ) || ! is_array( $receipt ) || count( $receipt ) !== count( $keys ) || array_diff( array_keys( $receipt ), $keys )
			|| self::RECEIPT !== ( $receipt['schema'] ?? null ) || ! in_array( $receipt['status'] ?? null, array( 'stored','duplicate' ), true ) ) { return false; }
		foreach ( array( 'product_id','recipient_id','consent_revision','batch_id','purpose_id' ) as $key ) { if ( ( $receipt[ $key ] ?? null ) !== $report[ $key ] ) { return false; } }
		return is_string( $receipt['body_sha256'] ?? null ) && hash_equals( hash( 'sha256', self::canonical( $report ) ), $receipt['body_sha256'] );
	}
}
}
