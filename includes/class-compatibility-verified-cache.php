<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Immutable verified-cache record contract for Compatibility Watch.
 *
 * Records contain only an already verified signed envelope plus provenance.
 * Corruption, stale data, key revocation and rollback/replay evidence fail
 * closed. No DB/file persistence implementation is provided here.
 */
final class Compatibility_Verified_Cache {
	const CONTRACT_VERSION = 'compatibility-verified-cache-v1';
	const CACHE_SCHEMA = 'aedfw-compatibility-cache-v1';
	const DEFAULT_TTL = 3600;
	const MAX_TTL = 21600;
	const MAX_RECORD_BYTES = 393216;
	const MAX_CLOCK_SKEW = 300;

	public static function prepare_record( array $verified_result, $envelope, $now = null, $ttl = self::DEFAULT_TTL ) {
		$now = null === $now ? time() : (int) $now;
		$ttl = (int) $ttl;
		if ( empty( $verified_result['accepted'] ) || 'fresh' !== (string) ( isset( $verified_result['state'] ) ? $verified_result['state'] : '' ) || empty( $verified_result['manifest'] ) ) {
			return self::result( false, 'cache_requires_fresh_verified_manifest' );
		}
		if ( $ttl <= 0 || $ttl > self::MAX_TTL ) {
			return self::result( false, 'invalid_cache_ttl' );
		}
		$decoded = self::decode_json_or_array( $envelope );
		if ( empty( $decoded ) ) {
			return self::result( false, 'invalid_cache_envelope' );
		}
		$manifest = $verified_result['manifest'];
		$manifest_expires = self::parse_utc_timestamp( (string) ( isset( $manifest['expires_at'] ) ? $manifest['expires_at'] : '' ) );
		$manifest_issued = self::parse_utc_timestamp( (string) ( isset( $manifest['issued_at'] ) ? $manifest['issued_at'] : '' ) );
		if ( false === $manifest_expires || false === $manifest_issued || $manifest_expires <= $now ) {
			return self::result( false, 'invalid_cache_manifest_time' );
		}
		$cache_expires = min( $manifest_expires, $now + $ttl );
		$envelope_json = Compatibility_Watch::canonical_json( $decoded );
		$base = array(
			'schema' => self::CACHE_SCHEMA,
			'saved_at' => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
			'cache_expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', $cache_expires ),
			'manifest_issued_at' => (string) $manifest['issued_at'],
			'manifest_expires_at' => (string) $manifest['expires_at'],
			'manifest_id' => (string) ( isset( $manifest['manifest_id'] ) ? $manifest['manifest_id'] : '' ),
			'trusted_key_id' => (string) ( isset( $verified_result['trusted_key_id'] ) ? $verified_result['trusted_key_id'] : '' ),
			'provenance' => 'verified_live',
			'envelope_sha256' => hash( 'sha256', $envelope_json ),
			'envelope' => $decoded,
		);
		$base['record_sha256'] = hash( 'sha256', Compatibility_Watch::canonical_json( $base ) );
		return self::result( true, 'cache_record_prepared', $base );
	}

	public static function validate_record( $record, array $trusted_key_descriptors, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		if ( is_string( $record ) && strlen( $record ) > self::MAX_RECORD_BYTES ) {
			return self::result( false, 'cache_record_too_large' );
		}
		$decoded = self::decode_json_or_array( $record );
		if ( empty( $decoded ) ) {
			return self::result( false, 'invalid_cache_record' );
		}
		$required = array( 'schema', 'saved_at', 'cache_expires_at', 'manifest_issued_at', 'manifest_expires_at', 'manifest_id', 'trusted_key_id', 'provenance', 'envelope_sha256', 'envelope', 'record_sha256' );
		if ( array_diff( $required, array_keys( $decoded ) ) || array_diff( array_keys( $decoded ), $required ) ) {
			return self::result( false, 'invalid_cache_record_shape' );
		}
		if ( self::CACHE_SCHEMA !== (string) $decoded['schema'] || 'verified_live' !== (string) $decoded['provenance'] ) {
			return self::result( false, 'invalid_cache_provenance' );
		}

		$claimed_record_hash = strtolower( trim( (string) $decoded['record_sha256'] ) );
		$hashable = $decoded;
		unset( $hashable['record_sha256'] );
		$actual_record_hash = hash( 'sha256', Compatibility_Watch::canonical_json( $hashable ) );
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $claimed_record_hash ) || ! hash_equals( $claimed_record_hash, $actual_record_hash ) ) {
			return self::result( false, 'cache_record_corrupt' );
		}

		$saved_at = self::parse_utc_timestamp( (string) $decoded['saved_at'] );
		$cache_expires = self::parse_utc_timestamp( (string) $decoded['cache_expires_at'] );
		$manifest_issued = self::parse_utc_timestamp( (string) $decoded['manifest_issued_at'] );
		$manifest_expires = self::parse_utc_timestamp( (string) $decoded['manifest_expires_at'] );
		if ( false === $saved_at || false === $cache_expires || false === $manifest_issued || false === $manifest_expires || $saved_at > $now + self::MAX_CLOCK_SKEW || $cache_expires <= $saved_at || $cache_expires > $saved_at + self::MAX_TTL || $cache_expires > $manifest_expires ) {
			return self::result( false, 'invalid_cache_time_contract' );
		}
		if ( $now > $cache_expires ) {
			return self::result( false, 'cache_stale' );
		}

		$envelope = is_array( $decoded['envelope'] ) ? $decoded['envelope'] : array();
		if ( empty( $envelope ) ) {
			return self::result( false, 'invalid_cache_envelope' );
		}
		$actual_envelope_hash = hash( 'sha256', Compatibility_Watch::canonical_json( $envelope ) );
		if ( ! hash_equals( strtolower( (string) $decoded['envelope_sha256'] ), $actual_envelope_hash ) ) {
			return self::result( false, 'cache_envelope_corrupt' );
		}

		$verified = Compatibility_Watch::verify_with_key_contract( $envelope, $trusted_key_descriptors, $now );
		if ( empty( $verified['accepted'] ) ) {
			return self::result( false, 'cache_envelope_not_currently_trusted', array(), $verified );
		}
		$manifest = $verified['manifest'];
		if ( (string) $manifest['issued_at'] !== (string) $decoded['manifest_issued_at'] || (string) $manifest['expires_at'] !== (string) $decoded['manifest_expires_at'] || (string) $manifest['manifest_id'] !== (string) $decoded['manifest_id'] || (string) $verified['trusted_key_id'] !== (string) $decoded['trusted_key_id'] ) {
			return self::result( false, 'cache_provenance_mismatch' );
		}
		$verified['state'] = 'cached';
		$verified['cache_provenance'] = array(
			'saved_at' => (string) $decoded['saved_at'],
			'cache_expires_at' => (string) $decoded['cache_expires_at'],
			'manifest_id' => (string) $decoded['manifest_id'],
			'manifest_issued_at' => (string) $decoded['manifest_issued_at'],
			'trusted_key_id' => (string) $decoded['trusted_key_id'],
			'record_sha256' => $claimed_record_hash,
		);
		$verified['freshness_floor'] = array(
			'issued_at' => (string) $decoded['manifest_issued_at'],
			'manifest_id' => (string) $decoded['manifest_id'],
		);
		return self::result( true, 'cache_record_verified', $decoded, $verified );
	}

	public static function evaluate_communication_failure( $record, array $trusted_key_descriptors, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		if ( null === $record ) {
			$hold = Compatibility_Watch::evaluate_transport( null, array(), $now, false, null );
			return self::result( false, 'communication_failure_no_verified_cache', array(), $hold );
		}
		$cached = self::validate_record( $record, $trusted_key_descriptors, $now );
		if ( empty( $cached['ok'] ) || empty( $cached['verified_result']['accepted'] ) ) {
			$hold = Compatibility_Watch::evaluate_transport( null, array(), $now, false, null );
			$hold['cache_rejection_reason'] = (string) $cached['reason'];
			return self::result( false, 'communication_failure_cache_rejected', array(), $hold );
		}
		$verified = $cached['verified_result'];
		$verified['state'] = 'cached';
		$verified['transport'] = 'communication_failure_using_verified_cache_record';
		$verified['transport_severity'] = 'NOTICE';
		return self::result( true, 'communication_failure_using_verified_cache_record', $cached['record'], $verified );
	}

	public static function verify_live_against_record( $live_envelope, array $trusted_key_descriptors, $record, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		if ( null === $record ) {
			$verified = Compatibility_Watch::verify_with_key_contract( $live_envelope, $trusted_key_descriptors, $now );
			return self::result( ! empty( $verified['accepted'] ), (string) $verified['reason'], array(), $verified );
		}
		$cached = self::validate_record( $record, $trusted_key_descriptors, $now );
		if ( empty( $cached['ok'] ) || empty( $cached['verified_result']['accepted'] ) ) {
			return self::result( false, 'cache_invalid_safe_hold', array(), isset( $cached['verified_result'] ) ? $cached['verified_result'] : array() );
		}
		$verified = Compatibility_Watch::verify_with_key_contract( $live_envelope, $trusted_key_descriptors, $now, $cached['verified_result']['freshness_floor'] );
		return self::result( ! empty( $verified['accepted'] ), (string) $verified['reason'], array(), $verified );
	}

	public static function read_from_adapter( Compatibility_Cache_Adapter $adapter, array $trusted_key_descriptors, $now = null ) {
		$snapshot = $adapter->read_snapshot();
		if ( ! is_array( $snapshot ) || ! array_key_exists( 'revision', $snapshot ) || ! array_key_exists( 'record', $snapshot ) ) {
			return self::result( false, 'invalid_cache_adapter_snapshot' );
		}
		if ( null === $snapshot['record'] ) {
			$out = self::result( false, 'cache_empty' );
			$out['revision'] = (string) $snapshot['revision'];
			return $out;
		}
		$out = self::validate_record( $snapshot['record'], $trusted_key_descriptors, $now );
		$out['revision'] = (string) $snapshot['revision'];
		return $out;
	}

	public static function compare_and_swap_record( Compatibility_Cache_Adapter $adapter, $expected_revision, array $prepared_record ) {
		$validated_shape = self::decode_json_or_array( $prepared_record );
		if ( empty( $validated_shape['record_sha256'] ) || self::CACHE_SCHEMA !== (string) ( isset( $validated_shape['schema'] ) ? $validated_shape['schema'] : '' ) ) {
			return self::result( false, 'cache_write_requires_prepared_record' );
		}
		$write = $adapter->compare_and_swap( (string) $expected_revision, $prepared_record );
		if ( ! is_array( $write ) || empty( $write['ok'] ) || ! isset( $write['revision'] ) ) {
			return self::result( false, 'cache_atomic_write_conflict' );
		}
		$out = self::result( true, 'cache_atomic_write_committed', $prepared_record );
		$out['revision'] = (string) $write['revision'];
		return $out;
	}

	private static function result( $ok, $reason, array $record = array(), array $verified = array() ) {
		return array(
			'ok' => (bool) $ok,
			'reason' => (string) $reason,
			'record' => $record,
			'verified_result' => $verified,
			'content_mutation' => false,
			'credential_mutation' => false,
			'db_backend_implemented' => false,
			'contract_version' => self::CONTRACT_VERSION,
		);
	}

	private static function decode_json_or_array( $value ) {
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return array();
		}
		$decoded = json_decode( $value, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	private static function parse_utc_timestamp( $value ) {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $value ) ) {
			return false;
		}
		$time = strtotime( (string) $value );
		return false === $time ? false : (int) $time;
	}
}
