<?php
namespace MARR\Rebuild\Integrations;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Secure the official API transport without changing the shared SDK constants. */
final class Freemius_Transport {
	private const AED_ACTIVATE = 'fs_activate_license_37250';
	private const AED_HOSTED_REGISTRATION = '/action/service/user/install/';
	private const AED_REGISTRATION_INTENT = 'aedfw_pro_hosted_registration_intent';
	private const AED_REGISTRATION_INTENT_VALUE = 'awaiting-authoritative-reconciliation-v1';
	private const HOSTS = array( 'api.freemius.com', 'sandbox-api.freemius.com' );
	private static $registered = false;
	private static $certificates = array();

	public static function register() {
		if ( self::$registered ) { return; }
		self::$registered = true;
		add_filter( 'http_request_args', array( self::class, 'request_args' ), PHP_INT_MAX, 2 );
		add_filter( 'pre_http_request', array( self::class, 'before_request' ), PHP_INT_MAX, 3 );
		// Core applies this after pre_http_request when building Requests options.
		add_filter( 'https_ssl_verify', array( self::class, 'verify_certificate' ), PHP_INT_MAX, 2 );
		// Reject a later TLS filter change before Requests enters its transport.
		add_action( 'requests-requests.before_request', array( self::class, 'final_request' ), PHP_INT_MAX, 5 );
		add_action( 'http_api_debug', array( self::class, 'clear_certificates' ), PHP_INT_MAX, 5 );
	}

	public static function clear_certificates( $response, $context, $class, $args, $url ) {
		if ( 'response' === $context && is_string( $url ) ) {
			$key = self::certificate_key( $url );
			if ( ! empty( self::$certificates[ $key ] ) ) { array_pop( self::$certificates[ $key ] ); }
			if ( empty( self::$certificates[ $key ] ) ) { unset( self::$certificates[ $key ] ); }
		}
	}

	/** Identify the host before checking its scheme, credentials or port. */
	private static function target_parts( $url ) {
		if ( ! is_string( $url ) ) { return null; }
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) ) { return null; }
		if ( self::is_aed_hosted_registration( $parts ) ) { return $parts; }
		return in_array( strtolower( $parts['host'] ), self::HOSTS, true ) ? $parts : null;
	}

	/** Leave unrelated products and hosted WordPress.com flows untouched. */
	private static function is_aed_hosted_registration( array $parts ) {
		return 'wp.freemius.com' === strtolower( $parts['host'] ?? '' )
			&& self::AED_HOSTED_REGISTRATION === ( $parts['path'] ?? '' )
			&& doing_action( 'wp_ajax_' . self::AED_ACTIVATE );
	}

	private static function owner_can_register_aed( array $args ) {
		$body = $args['body'] ?? null;
		$nonce = isset( $_POST['security'] ) && is_string( $_POST['security'] )
			? sanitize_text_field( wp_unslash( $_POST['security'] ) ) : '';
		return wp_doing_ajax() && 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' )
			&& 'POST' === ( $args['method'] ?? '' ) && current_user_can( 'manage_options' )
			&& false !== wp_verify_nonce( $nonce, self::AED_ACTIVATE )
			&& is_array( $body ) && in_array( $body['plugin_id'] ?? null, array( 37250, '37250' ), true );
	}

	private static function has_registration_intent() {
		return false !== get_option( self::AED_REGISTRATION_INTENT, false )
			|| false !== get_option( 'aed_37250_pro_registration_intent', false );
	}

	public static function request_args( $args, $url ) {
		if ( null === self::target_parts( $url ) || ! is_array( $args ) ) { return $args; }
		$args['sslverify'] = true;
		$args['redirection'] = 0;
		$args['_redirection'] = 0;
		return $args;
	}

	public static function before_request( $pre, $args, $url ) {
		// The same held licensed AED registration must not be replayed through
		// a different stock opt-in caller. Other products and nonlicense opt-ins
		// do not inherit this hold.
		$hosted = is_string( $url ) ? wp_parse_url( $url ) : null;
		$body = is_array( $args ) ? ( $args['body'] ?? null ) : null;
		if ( is_array( $hosted ) && 'wp.freemius.com' === strtolower( $hosted['host'] ?? '' )
			&& self::AED_HOSTED_REGISTRATION === ( $hosted['path'] ?? '' ) && 'POST' === ( $args['method'] ?? '' )
			&& is_array( $body ) && in_array( $body['plugin_id'] ?? null, array( 37250, '37250' ), true )
			&& is_string( $body['license_key'] ?? null ) && '' !== $body['license_key'] && self::has_registration_intent() ) {
			return new \WP_Error( 'marr_freemius_registration_pending', __( 'ライセンスの登録結果を確認できません。同じ操作を再送せず、アカウントの状態を確認するか開発者へお問い合わせください。', 'editorial-task-advisor' ) );
		}
		$parts = self::target_parts( $url );
		if ( null === $parts ) { return $pre; }
		if ( 'https' !== strtolower( $parts['scheme'] ?? '' )
			|| array_key_exists( 'user', $parts ) || array_key_exists( 'pass', $parts )
			|| ( isset( $parts['port'] ) && 443 !== $parts['port'] )
			|| ! is_array( $args ) || true !== ( $args['sslverify'] ?? null )
			|| 0 !== ( $args['redirection'] ?? null )
			|| 0 !== ( $args['_redirection'] ?? null ) ) {
			return new \WP_Error( 'marr_freemius_transport_rejected', 'The Freemius API request was blocked because its secure transport settings could not be verified.' );
		}
		if ( self::is_aed_hosted_registration( $parts ) && ! self::owner_can_register_aed( $args ) ) {
			return new \WP_Error( 'marr_freemius_registration_rejected', 'The AED registration request could not be authorized.' );
		}
		if ( false === $pre && ! self::remember_certificates( $args, $url ) ) {
			return new \WP_Error( 'marr_freemius_transport_rejected', 'The Freemius API request was blocked because its secure transport settings could not be verified.' );
		}
		if ( false === $pre && self::is_aed_hosted_registration( $parts ) ) {
			// The option has one constant nonsecret value. WordPress option-key
			// uniqueness keeps competing processes from admitting a second POST.
			// A missing reply is not an observed rejection: never retry or TTL-clear.
			if ( false !== get_option( 'aed_37250_pro_registration_intent', false )
				|| false !== get_option( self::AED_REGISTRATION_INTENT, false )
				|| ! add_option( self::AED_REGISTRATION_INTENT, self::AED_REGISTRATION_INTENT_VALUE, '', false )
				|| self::AED_REGISTRATION_INTENT_VALUE !== get_option( self::AED_REGISTRATION_INTENT, false ) ) {
				return new \WP_Error( 'marr_freemius_registration_pending', __( 'ライセンスの登録結果を確認できません。同じ操作を再送せず、アカウントの状態を確認するか開発者へお問い合わせください。', 'editorial-task-advisor' ) );
			}
		}
		return $pre;
	}

	/** Keep Core's finalized CA bundle; a boolean true would discard its trust path. */
	private static function remember_certificates( array $args, $url ) {
		$key = self::certificate_key( $url );
		$path = $args['sslcertificates'] ?? null;
		if ( ! is_string( $path ) || '' === $path || false !== strpos( $path, "\0" ) || ! is_file( $path ) || ! is_readable( $path ) ) { return false; }
		if ( null === $key ) { return false; }
		self::$certificates[ $key ][] = array( 'path' => $path, 'ready' => false );
		return true;
	}

	private static function certificate_key( $url ) {
		if ( ! is_string( $url ) ) { return null; }
		try {
			// Requests normalizes the IRI before its final hook; use that same identity.
			$iri = new \WpOrg\Requests\Iri( $url );
			$iri->host = \WpOrg\Requests\IdnaEncoder::encode( $iri->ihost );
			return hash( 'sha256', $iri->uri );
		} catch ( \Throwable $failure ) { return null; }
	}

	private static function certificate_matches( $verify, $url ) {
		$key = self::certificate_key( $url );
		$last = null === $key || empty( self::$certificates[ $key ] ) ? null : count( self::$certificates[ $key ] ) - 1;
		if ( null === $last || ! self::$certificates[ $key ][ $last ]['ready'] || ! is_string( $verify )
			|| ! hash_equals( self::$certificates[ $key ][ $last ]['path'], $verify ) ) { return false; }
		self::$certificates[ $key ][ $last ]['ready'] = false;
		return true;
	}

	public static function verify_certificate( $verify, $url ) {
		if ( null === self::target_parts( $url ) ) { return $verify; }
		$key = self::certificate_key( $url );
		if ( null === $key || empty( self::$certificates[ $key ] ) ) { return true; }
		$last = count( self::$certificates[ $key ] ) - 1;
		self::$certificates[ $key ][ $last ]['ready'] = true;
		return self::$certificates[ $key ][ $last ]['path'];
	}

	public static function final_request( $url, $headers, $data, $method, $options ) {
		$parts = self::target_parts( $url );
		if ( null === $parts ) { return; }
		if ( 'https' !== strtolower( $parts['scheme'] ?? '' )
			|| array_key_exists( 'user', $parts ) || array_key_exists( 'pass', $parts )
			|| ( isset( $parts['port'] ) && 443 !== $parts['port'] )
			|| ! is_array( $options ) || ! self::certificate_matches( $options['verify'] ?? null, $url )
			|| true !== ( $options['verifyname'] ?? null )
			|| false !== ( $options['follow_redirects'] ?? null ) ) {
			// Core catches this Requests exception and returns its normal WP_Error.
			throw new \WpOrg\Requests\Exception( 'The Freemius API request was blocked because its secure transport settings could not be verified.', 'marr_freemius_transport_rejected' );
		}
	}
}

Freemius_Transport::register();
