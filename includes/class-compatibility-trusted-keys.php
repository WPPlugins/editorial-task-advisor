<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Local public-key rotation and revocation contract for Compatibility Watch.
 *
 * The contract accepts public Ed25519 keys only. It deliberately contains no
 * production key material itself, no private-key field and no remote fetch.
 */
final class Compatibility_Trusted_Keys {
	const CONTRACT_VERSION = 'compatibility-trusted-keys-v1';
	const MAX_KEYS = 16;
	const PUBLIC_KEY_BYTES = 32;
	const PURPOSE = 'compatibility_manifest';

	public static function resolve( array $descriptors, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		if ( empty( $descriptors ) || count( $descriptors ) > self::MAX_KEYS || ! self::is_list( $descriptors ) ) {
			return self::result( false, 'invalid_key_set', array(), array(), array( 'key_set_shape' ) );
		}

		$trusted = array();
		$statuses = array();
		$errors = array();
		$seen = array();
		foreach ( $descriptors as $index => $descriptor ) {
			$normalized = self::normalize_descriptor( $descriptor );
			if ( empty( $normalized ) ) {
				$errors[] = 'invalid_descriptor:' . (string) $index;
				continue;
			}
			$key_id = $normalized['key_id'];
			if ( isset( $seen[ $key_id ] ) ) {
				$errors[] = 'duplicate_key_id:' . $key_id;
				continue;
			}
			$seen[ $key_id ] = true;

			$not_before = self::parse_utc_timestamp( $normalized['not_before'] );
			$not_after = self::parse_utc_timestamp( $normalized['not_after'] );
			$revoked_at = '' === $normalized['revoked_at'] ? false : self::parse_utc_timestamp( $normalized['revoked_at'] );
			if ( false === $not_before || false === $not_after || $not_after <= $not_before || ( '' !== $normalized['revoked_at'] && false === $revoked_at ) || ( false !== $revoked_at && $revoked_at > $not_after ) ) {
				$errors[] = 'invalid_key_window:' . $key_id;
				continue;
			}

			$status = 'active';
			if ( false !== $revoked_at && $now >= $revoked_at ) {
				$status = 'revoked';
			} elseif ( $now < $not_before ) {
				$status = 'pending';
			} elseif ( $now > $not_after ) {
				$status = 'expired';
			}
			$statuses[ $key_id ] = array(
				'status' => $status,
				'not_before' => $normalized['not_before'],
				'not_after' => $normalized['not_after'],
				'revoked_at' => $normalized['revoked_at'],
			);
			if ( 'active' === $status ) {
				$trusted[ $key_id ] = $normalized['public_key'];
			}
		}

		if ( ! empty( $errors ) ) {
			return self::result( false, 'invalid_key_contract', array(), $statuses, $errors );
		}
		if ( empty( $trusted ) ) {
			return self::result( false, 'no_active_trusted_key', array(), $statuses, array() );
		}
		return self::result( true, 'trusted_keys_resolved', $trusted, $statuses, array() );
	}

	private static function normalize_descriptor( $descriptor ) {
		if ( ! is_array( $descriptor ) ) {
			return array();
		}
		$allowed = array( 'key_id', 'algorithm', 'public_key', 'purpose', 'not_before', 'not_after', 'revoked_at' );
		if ( array_diff( array_keys( $descriptor ), $allowed ) || array_diff( $allowed, array_keys( $descriptor ) ) ) {
			return array();
		}
		$key_id = trim( (string) $descriptor['key_id'] );
		$algorithm = strtolower( trim( (string) $descriptor['algorithm'] ) );
		$purpose = strtolower( trim( (string) $descriptor['purpose'] ) );
		$public_key = trim( (string) $descriptor['public_key'] );
		if ( ! preg_match( '/^[A-Za-z0-9._-]{1,80}$/', $key_id ) || 'ed25519' !== $algorithm || self::PURPOSE !== $purpose ) {
			return array();
		}
		$decoded = base64_decode( $public_key, true );
		if ( false === $decoded || self::PUBLIC_KEY_BYTES !== strlen( $decoded ) ) {
			return array();
		}
		return array(
			'key_id' => $key_id,
			'algorithm' => 'ed25519',
			'public_key' => $public_key,
			'purpose' => self::PURPOSE,
			'not_before' => trim( (string) $descriptor['not_before'] ),
			'not_after' => trim( (string) $descriptor['not_after'] ),
			'revoked_at' => trim( (string) $descriptor['revoked_at'] ),
		);
	}

	private static function result( $ok, $reason, array $trusted, array $statuses, array $errors ) {
		return array(
			'ok' => (bool) $ok,
			'reason' => (string) $reason,
			'trusted_public_keys' => $trusted,
			'key_statuses' => $statuses,
			'errors' => array_values( $errors ),
			'private_key_present' => false,
			'contract_version' => self::CONTRACT_VERSION,
		);
	}

	private static function parse_utc_timestamp( $value ) {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $value ) ) {
			return false;
		}
		$time = strtotime( (string) $value );
		return false === $time ? false : (int) $time;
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
