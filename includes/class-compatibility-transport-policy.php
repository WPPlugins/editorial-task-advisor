<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure retry/backoff and endpoint policy for a future Compatibility transport.
 *
 * This class performs no HTTP request. It only classifies bounded transport
 * outcomes so the eventual adapter can remain separate from signed-data use.
 */
final class Compatibility_Transport_Policy {
	const CONTRACT_VERSION = 'compatibility-transport-policy-v1';
	const MAX_ATTEMPTS = 3;
	const MAX_RETRY_AFTER = 60;

	private static $retryable = array( 'dns_failure', 'connect_timeout', 'read_timeout', 'http_429', 'http_500', 'http_502', 'http_503' );
	private static $terminal = array( 'tls_error', 'http_400', 'http_401', 'http_403', 'http_404', 'http_409', 'invalid_response', 'schema_mismatch', 'endpoint_rejected' );

	public static function retry_decision( $failure_class, $attempt, $retry_after_seconds = null ) {
		$failure_class = strtolower( trim( (string) $failure_class ) );
		$attempt = max( 1, (int) $attempt );
		if ( ! in_array( $failure_class, self::$retryable, true ) && ! in_array( $failure_class, self::$terminal, true ) ) {
			return self::result( false, 0, 'unknown_failure_class', $attempt, $failure_class );
		}
		if ( in_array( $failure_class, self::$terminal, true ) ) {
			return self::result( false, 0, 'terminal_failure', $attempt, $failure_class );
		}
		if ( $attempt >= self::MAX_ATTEMPTS ) {
			return self::result( false, 0, 'retry_limit_reached', $attempt, $failure_class );
		}
		$backoff = 1 === $attempt ? 2 : 8;
		if ( 'http_429' === $failure_class && null !== $retry_after_seconds ) {
			$retry_after = max( 0, min( self::MAX_RETRY_AFTER, (int) $retry_after_seconds ) );
			$backoff = max( $backoff, $retry_after );
		}
		return self::result( true, $backoff, 'retry_bounded', $attempt, $failure_class );
	}

	/** Allow only HTTPS requests that remain on the configured origin. */
	public static function endpoint_allowed( $request_url, $expected_origin ) {
		$request = wp_parse_url( trim( (string) $request_url ) );
		$origin = wp_parse_url( trim( (string) $expected_origin ) );
		if ( ! is_array( $request ) || ! is_array( $origin ) ) {
			return false;
		}
		if ( 'https' !== strtolower( (string) ( isset( $request['scheme'] ) ? $request['scheme'] : '' ) ) || 'https' !== strtolower( (string) ( isset( $origin['scheme'] ) ? $origin['scheme'] : '' ) ) ) {
			return false;
		}
		if ( empty( $request['host'] ) || empty( $origin['host'] ) || strtolower( (string) $request['host'] ) !== strtolower( (string) $origin['host'] ) ) {
			return false;
		}
		if ( isset( $request['user'] ) || isset( $request['pass'] ) || isset( $request['fragment'] ) || isset( $origin['user'] ) || isset( $origin['pass'] ) || isset( $origin['fragment'] ) ) {
			return false;
		}
		$request_port = isset( $request['port'] ) ? (int) $request['port'] : 443;
		$origin_port = isset( $origin['port'] ) ? (int) $origin['port'] : 443;
		return $request_port === $origin_port;
	}

	public static function request_contract( $request_url, $expected_origin ) {
		$allowed = self::endpoint_allowed( $request_url, $expected_origin );
		return array(
			'allowed' => $allowed,
			'reason' => $allowed ? 'origin_allowed' : 'endpoint_rejected',
			'method' => 'GET',
			'credentials_in_url' => false,
			'content_mutation' => false,
			'settings_mutation' => false,
			'network_implemented' => false,
			'contract_version' => self::CONTRACT_VERSION,
		);
	}

	private static function result( $retry, $delay, $reason, $attempt, $failure_class ) {
		return array(
			'retry' => (bool) $retry,
			'delay_seconds' => (int) $delay,
			'reason' => (string) $reason,
			'attempt' => (int) $attempt,
			'failure_class' => (string) $failure_class,
			'max_attempts' => self::MAX_ATTEMPTS,
			'content_mutation' => false,
			'credential_mutation' => false,
			'contract_version' => self::CONTRACT_VERSION,
		);
	}
}
