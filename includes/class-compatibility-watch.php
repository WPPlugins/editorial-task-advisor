<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Local fail-closed boundary for signed Compatibility Watch data.
 *
 * This class deliberately contains no HTTP client, scheduler, DB writer, code
 * loader, or settings mutator. The first foundation only verifies signed,
 * non-executable data and returns bounded decisions for later human-reviewed
 * integration work.
 */
final class Compatibility_Watch {
	const CONTRACT_VERSION = 'compatibility-watch-v1';
	const MANIFEST_SCHEMA = 'aedfw-compatibility-manifest-v1';
	const MAX_CLOCK_SKEW = 300;
	const MAX_ENVELOPE_BYTES = 262144;
	const MAX_ENTRIES = 200;

	private static $severity_rank = array( 'INFO' => 0, 'NOTICE' => 1, 'HIGH' => 2, 'CRITICAL' => 3 );
	private static $status_values = array( 'supported', 'planned_change', 'deprecated', 'degraded', 'unavailable', 'unknown' );
	private static $action_values = array( 'none', 'warn_only', 'disable_new_requests', 'offer_fallback' );
	private static $credential_migration_values = array( 'not_required', 'required', 'unknown' );

	public static function runtime_support() {
		return array(
			'ed25519_available' => function_exists( 'sodium_crypto_sign_verify_detached' ) && defined( 'SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES' ) && defined( 'SODIUM_CRYPTO_SIGN_BYTES' ),
			'contract_version' => self::CONTRACT_VERSION,
		);
	}

	/**
	 * Verify a signed envelope and return non-executable compatibility state.
	 * Trusted public keys are injected by the caller; this foundation ships no
	 * developer private key and does not fetch keys from a remote service.
	 */
	public static function verify_signed_envelope( $envelope, array $trusted_public_keys, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		if ( is_string( $envelope ) && strlen( $envelope ) > self::MAX_ENVELOPE_BYTES ) {
			return self::result( false, 'envelope_too_large', 'HIGH', 'rejected' );
		}
		$decoded = self::decode_envelope( $envelope );
		if ( empty( $decoded ) ) {
			return self::result( false, 'invalid_envelope', 'HIGH', 'rejected' );
		}
		if ( ! isset( $decoded['manifest'], $decoded['signature'] ) || ! is_array( $decoded['manifest'] ) || ! is_array( $decoded['signature'] ) ) {
			return self::result( false, 'invalid_envelope_shape', 'HIGH', 'rejected' );
		}
		if ( count( array_diff( array_keys( $decoded ), array( 'manifest', 'signature' ) ) ) > 0 ) {
			return self::result( false, 'unexpected_envelope_field', 'HIGH', 'rejected' );
		}
		$sig = $decoded['signature'];
		if ( 'ed25519' !== strtolower( trim( (string) ( isset( $sig['algorithm'] ) ? $sig['algorithm'] : '' ) ) ) ) {
			return self::result( false, 'unsupported_signature_algorithm', 'HIGH', 'rejected' );
		}
		$key_id = trim( (string) ( isset( $sig['key_id'] ) ? $sig['key_id'] : '' ) );
		if ( ! preg_match( '/^[A-Za-z0-9._-]{1,80}$/', $key_id ) || ! isset( $trusted_public_keys[ $key_id ] ) ) {
			return self::result( false, 'untrusted_key', 'HIGH', 'rejected' );
		}
		$support = self::runtime_support();
		if ( empty( $support['ed25519_available'] ) ) {
			return self::result( false, 'signature_runtime_unavailable', 'HIGH', 'safe_hold' );
		}
		$public_key = base64_decode( (string) $trusted_public_keys[ $key_id ], true );
		$signature = base64_decode( (string) ( isset( $sig['value'] ) ? $sig['value'] : '' ), true );
		if ( false === $public_key || false === $signature || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $public_key ) || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $signature ) ) {
			return self::result( false, 'invalid_signature_encoding', 'HIGH', 'rejected' );
		}
		try {
			$canonical = self::canonical_json( $decoded['manifest'] );
		} catch ( \Exception $e ) {
			return self::result( false, 'noncanonical_manifest_value', 'HIGH', 'rejected' );
		}
		if ( ! sodium_crypto_sign_verify_detached( $signature, $canonical, $public_key ) ) {
			return self::result( false, 'signature_invalid', 'HIGH', 'rejected' );
		}
		$validated = self::validate_manifest( $decoded['manifest'], $now );
		if ( empty( $validated['ok'] ) ) {
			$severity = isset( $validated['severity'] ) ? (string) $validated['severity'] : 'HIGH';
			$state = 'stale_manifest' === (string) ( isset( $validated['reason'] ) ? $validated['reason'] : '' ) ? 'stale' : 'rejected';
			return self::result( false, (string) $validated['reason'], $severity, $state, array(), array(), $key_id );
		}
		$manifest = $validated['manifest'];
		$actions = self::feature_actions( $manifest );
		return self::result( true, 'verified', (string) $validated['severity'], 'fresh', $manifest, $actions, $key_id );
	}

	/**
	 * Resolve a live/cached transport outcome without performing communication.
	 * A fresh signed cache can be reused. Otherwise communication loss becomes a
	 * bounded safe hold; it never produces a plugin-wide stop by itself.
	 */
	/**
	 * Resolve the bounded public-key lifecycle contract before signature use.
	 * An optional freshness floor prevents rollback to an older still-valid
	 * signed manifest after a newer verified cache record has been observed.
	 */
	public static function verify_with_key_contract( $envelope, array $trusted_key_descriptors, $now = null, array $freshness_floor = array() ) {
		$now = null === $now ? time() : (int) $now;
		if ( ! class_exists( __NAMESPACE__ . '\\Compatibility_Trusted_Keys' ) ) {
			return self::result( false, 'trusted_key_contract_unavailable', 'HIGH', 'safe_hold' );
		}
		$resolved = Compatibility_Trusted_Keys::resolve( $trusted_key_descriptors, $now );
		if ( empty( $resolved['ok'] ) ) {
			$out = self::result( false, (string) $resolved['reason'], 'HIGH', 'safe_hold' );
			$out['key_contract'] = $resolved;
			return $out;
		}
		$verified = self::verify_signed_envelope( $envelope, $resolved['trusted_public_keys'], $now );
		$verified['key_contract'] = $resolved;
		if ( empty( $verified['accepted'] ) || empty( $freshness_floor ) ) {
			return $verified;
		}
		$freshness = self::enforce_freshness_floor( $verified['manifest'], $freshness_floor );
		if ( empty( $freshness['ok'] ) ) {
			$out = self::result( false, (string) $freshness['reason'], 'HIGH', 'rejected', array(), array(), (string) $verified['trusted_key_id'] );
			$out['key_contract'] = $resolved;
			$out['freshness_floor'] = $freshness_floor;
			return $out;
		}
		$verified['freshness_floor'] = $freshness_floor;
		return $verified;
	}

	public static function evaluate_transport( $live_envelope, array $trusted_public_keys, $now = null, $communication_ok = true, $cached_envelope = null ) {
		$now = null === $now ? time() : (int) $now;
		if ( $communication_ok ) {
			$result = self::verify_signed_envelope( $live_envelope, $trusted_public_keys, $now );
			$result['transport'] = 'live';
			return $result;
		}
		if ( null !== $cached_envelope ) {
			$cached = self::verify_signed_envelope( $cached_envelope, $trusted_public_keys, $now );
			if ( ! empty( $cached['accepted'] ) ) {
				$cached['state'] = 'cached';
				$cached['transport'] = 'communication_failure_using_fresh_cache';
				$cached['transport_severity'] = 'NOTICE';
				return $cached;
			}
		}
		$out = self::result( false, 'communication_failure_no_fresh_verified_cache', 'HIGH', 'safe_hold' );
		$out['transport'] = 'communication_failure';
		return $out;
	}

	/** Deterministic JSON used by both signer tooling and local verification. */
	public static function canonical_json( $value ) {
		$normalized = self::canonical_value( $value );
		$json = json_encode( $normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $json ) {
			throw new \InvalidArgumentException( 'Manifest JSON could not be encoded.' );
		}
		return $json;
	}

	private static function decode_envelope( $envelope ) {
		if ( is_array( $envelope ) ) {
			return $envelope;
		}
		if ( ! is_string( $envelope ) || '' === trim( $envelope ) ) {
			return array();
		}
		$decoded = json_decode( $envelope, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	private static function validate_manifest( array $manifest, $now ) {
		$required = array( 'schema', 'manifest_id', 'issued_at', 'expires_at', 'entries' );
		foreach ( $required as $field ) {
			if ( ! array_key_exists( $field, $manifest ) ) {
				return array( 'ok' => false, 'reason' => 'missing_manifest_field', 'severity' => 'HIGH' );
			}
		}
		if ( self::MANIFEST_SCHEMA !== (string) $manifest['schema'] ) {
			return array( 'ok' => false, 'reason' => 'unsupported_manifest_schema', 'severity' => 'HIGH' );
		}
		if ( ! preg_match( '/^[A-Za-z0-9._:-]{1,120}$/', (string) $manifest['manifest_id'] ) ) {
			return array( 'ok' => false, 'reason' => 'invalid_manifest_id', 'severity' => 'HIGH' );
		}
		$issued = self::parse_utc_timestamp( (string) $manifest['issued_at'] );
		$expires = self::parse_utc_timestamp( (string) $manifest['expires_at'] );
		if ( false === $issued || false === $expires || $expires <= $issued ) {
			return array( 'ok' => false, 'reason' => 'invalid_manifest_time', 'severity' => 'HIGH' );
		}
		if ( $issued > $now + self::MAX_CLOCK_SKEW ) {
			return array( 'ok' => false, 'reason' => 'manifest_from_future', 'severity' => 'HIGH' );
		}
		if ( $now > $expires ) {
			return array( 'ok' => false, 'reason' => 'stale_manifest', 'severity' => 'HIGH' );
		}
		if ( ! is_array( $manifest['entries'] ) || empty( $manifest['entries'] ) || ! self::is_list( $manifest['entries'] ) || count( $manifest['entries'] ) > self::MAX_ENTRIES ) {
			return array( 'ok' => false, 'reason' => 'invalid_manifest_entries', 'severity' => 'HIGH' );
		}
		$normalized_entries = array();
		$seen_dependencies = array();
		$aggregate = 'INFO';
		foreach ( $manifest['entries'] as $entry ) {
			$normalized = self::normalize_entry( $entry );
			if ( empty( $normalized ) ) {
				return array( 'ok' => false, 'reason' => 'invalid_manifest_entry', 'severity' => 'HIGH' );
			}
			$dependency_id = (string) $normalized['dependency_id'];
			if ( isset( $seen_dependencies[ $dependency_id ] ) ) {
				return array( 'ok' => false, 'reason' => 'duplicate_dependency_entry', 'severity' => 'HIGH' );
			}
			$seen_dependencies[ $dependency_id ] = true;
			$normalized_entries[] = $normalized;
			if ( self::$severity_rank[ $normalized['severity'] ] > self::$severity_rank[ $aggregate ] ) {
				$aggregate = $normalized['severity'];
			}
		}
		$out = $manifest;
		$out['entries'] = $normalized_entries;
		return array( 'ok' => true, 'reason' => 'verified', 'severity' => $aggregate, 'manifest' => $out );
	}

	private static function normalize_entry( $entry ) {
		if ( ! is_array( $entry ) ) {
			return array();
		}
		$dependency_id = strtolower( trim( (string) ( isset( $entry['dependency_id'] ) ? $entry['dependency_id'] : '' ) ) );
		$dependency = Dependency_Registry::get( $dependency_id );
		if ( empty( $dependency ) ) {
			return array();
		}
		$status = strtolower( trim( (string) ( isset( $entry['status'] ) ? $entry['status'] : '' ) ) );
		$severity = strtoupper( trim( (string) ( isset( $entry['severity'] ) ? $entry['severity'] : '' ) ) );
		$action = strtolower( trim( (string) ( isset( $entry['recommended_action'] ) ? $entry['recommended_action'] : '' ) ) );
		$credential_migration = strtolower( trim( (string) ( isset( $entry['credential_migration'] ) ? $entry['credential_migration'] : 'unknown' ) ) );
		if ( ! in_array( $status, self::$status_values, true ) || ! isset( self::$severity_rank[ $severity ] ) || ! in_array( $action, self::$action_values, true ) || ! in_array( $credential_migration, self::$credential_migration_values, true ) ) {
			return array();
		}
		$modules = isset( $entry['affected_modules'] ) ? $entry['affected_modules'] : array();
		if ( ! is_array( $modules ) || ! self::is_list( $modules ) ) {
			return array();
		}
		$normalized_modules = array();
		foreach ( $modules as $module ) {
			$module = strtolower( trim( (string) $module ) );
			if ( ! Dependency_Registry::module_allowed( $dependency_id, $module ) ) {
				return array();
			}
			$normalized_modules[] = $module;
		}
		$normalized_modules = array_values( array_unique( $normalized_modules ) );
		if ( 'disable_new_requests' === $action && empty( $normalized_modules ) ) {
			return array();
		}
		return array(
			'dependency_id' => $dependency_id,
			'status' => $status,
			'severity' => $severity,
			'recommended_action' => $action,
			'affected_modules' => $normalized_modules,
			'replacement' => trim( (string) ( isset( $entry['replacement'] ) ? $entry['replacement'] : '' ) ),
			'credential_migration' => $credential_migration,
			'evidence_url' => trim( (string) ( isset( $entry['evidence_url'] ) ? $entry['evidence_url'] : '' ) ),
		);
	}

	private static function feature_actions( array $manifest ) {
		$actions = array();
		foreach ( (array) $manifest['entries'] as $entry ) {
			if ( 'CRITICAL' !== (string) $entry['severity'] || 'disable_new_requests' !== (string) $entry['recommended_action'] ) {
				continue;
			}
			foreach ( (array) $entry['affected_modules'] as $module ) {
				$actions[] = array(
					'dependency_id' => (string) $entry['dependency_id'],
					'module' => (string) $module,
					'action' => 'disable_new_requests',
					'authority' => 'fresh_verified_signed_manifest',
					'content_mutation' => false,
					'credential_mutation' => false,
					'plugin_wide_disable' => false,
				);
			}
		}
		return $actions;
	}

	private static function result( $accepted, $reason, $severity, $state, array $manifest = array(), array $actions = array(), $key_id = '' ) {
		return array(
			'accepted' => (bool) $accepted,
			'reason' => (string) $reason,
			'severity' => isset( self::$severity_rank[ (string) $severity ] ) ? (string) $severity : 'HIGH',
			'state' => (string) $state,
			'manifest' => $manifest,
			'feature_actions' => $actions,
			'trusted_key_id' => (string) $key_id,
			'plugin_wide_disable' => false,
			'content_mutation' => false,
			'affiliate_destination_mutation' => false,
			'credential_mutation' => false,
			'db_mutation' => false,
			'executable_payload' => false,
			'contract_version' => self::CONTRACT_VERSION,
		);
	}

	private static function enforce_freshness_floor( array $manifest, array $floor ) {
		if ( ! isset( $floor['issued_at'], $floor['manifest_id'] ) ) {
			return array( 'ok' => false, 'reason' => 'invalid_freshness_floor' );
		}
		$floor_time = self::parse_utc_timestamp( (string) $floor['issued_at'] );
		$current_time = self::parse_utc_timestamp( (string) ( isset( $manifest['issued_at'] ) ? $manifest['issued_at'] : '' ) );
		$floor_id = (string) $floor['manifest_id'];
		$current_id = (string) ( isset( $manifest['manifest_id'] ) ? $manifest['manifest_id'] : '' );
		if ( false === $floor_time || false === $current_time || ! preg_match( '/^[A-Za-z0-9._:-]{1,120}$/', $floor_id ) ) {
			return array( 'ok' => false, 'reason' => 'invalid_freshness_floor' );
		}
		if ( $current_time < $floor_time ) {
			return array( 'ok' => false, 'reason' => 'replay_older_manifest' );
		}
		if ( $current_time === $floor_time && $current_id !== $floor_id ) {
			return array( 'ok' => false, 'reason' => 'conflicting_manifest_at_same_time' );
		}
		return array( 'ok' => true, 'reason' => 'freshness_floor_satisfied' );
	}

	private static function parse_utc_timestamp( $value ) {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $value ) ) {
			return false;
		}
		$time = strtotime( $value );
		return false === $time ? false : (int) $time;
	}

	private static function canonical_value( $value ) {
		if ( is_array( $value ) ) {
			if ( self::is_list( $value ) ) {
				$out = array();
				foreach ( $value as $item ) {
					$out[] = self::canonical_value( $item );
				}
				return $out;
			}
			$out = array();
			$keys = array_keys( $value );
			foreach ( $keys as $key ) {
				if ( ! is_string( $key ) ) {
					throw new \InvalidArgumentException( 'Canonical objects require string keys.' );
				}
			}
			sort( $keys, SORT_STRING );
			foreach ( $keys as $key ) {
				$out[ $key ] = self::canonical_value( $value[ $key ] );
			}
			return $out;
		}
		if ( is_string( $value ) || is_int( $value ) || is_bool( $value ) || null === $value ) {
			return $value;
		}
		throw new \InvalidArgumentException( 'Unsupported canonical manifest value.' );
	}

	private static function is_list( array $value ) {
		$index = 0;
		foreach ( $value as $key => $unused ) {
			unset( $unused );
			if ( $key !== $index ) {
				return false;
			}
			$index++;
		}
		return true;
	}
}
