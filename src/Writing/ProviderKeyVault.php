<?php
namespace MARR\Rebuild\Writing;

defined( 'ABSPATH' ) || exit;

/** Encrypt BYOK credentials at rest with a secret kept outside the options database. */
final class ProviderKeyVault {
	private const CIPHER = 'aes-256-gcm';

	public static function supports( string $provider ): bool {
		return in_array( $provider, array( 'openai', 'gemini', 'claude' ), true );
	}

	public static function available(): bool {
		return null !== self::master() && function_exists( 'openssl_encrypt' )
			&& function_exists( 'openssl_decrypt' ) && function_exists( 'openssl_get_cipher_methods' )
			&& in_array( self::CIPHER, openssl_get_cipher_methods(), true );
	}

	public static function put( string $provider, string $key ): bool {
		if ( ! self::supports( $provider ) || ! self::valid( $key ) || ! self::available() ) { return false; }
		$material = self::material( $provider );
		if ( null === $material ) { return false; }
		try {
			$nonce = random_bytes( 12 );
			$tag = '';
			$encrypted = openssl_encrypt( $key, self::CIPHER, $material['key'], OPENSSL_RAW_DATA, $nonce, $tag, $material['aad'], 16 );
			if ( false === $encrypted || strlen( $tag ) !== 16 ) { return false; }
			$envelope = 'v1.' . base64_encode( $nonce . $tag . $encrypted );
			update_option( self::option( $provider ), $envelope, false );
			$read = self::read( $provider );
			return null !== $read && hash_equals( $envelope, $read['envelope'] ) && hash_equals( $key, $read['value'] );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** Compatible with requesting a local delete even after a change to site salts. */
	public static function remove( string $provider ): bool {
		if ( ! self::supports( $provider ) ) { return false; }
		delete_option( self::option( $provider ) );
		return false === get_option( self::option( $provider ), false );
	}

	public static function status( string $provider ): string {
		if ( ! self::supports( $provider ) ) { return 'invalid'; }
		if ( false === get_option( self::option( $provider ), false ) ) { return 'missing'; }
		return null === self::read( $provider ) ? 'unreadable' : 'saved_unverified';
	}

	/** Changes on replacement, including saving the same key again. Never return the key or its ciphertext. */
	public static function binding( string $provider ): ?string {
		$entry = self::read( $provider );
		return null === $entry ? null : hash( 'sha256', $entry['envelope'] );
	}

	/** The endpoint, headers and body are reconstructed from the fixed provider contract. */
	public static function send_reviewed( string $provider, string $mode, string $title, string $text, int $source, string $expected ): ?string {
		$entry = self::read( $provider );
		if ( null === $entry ) {
			return null;
		}
		$request = FreeProviderBoundary::review( $provider, $mode, $title, $text, $source, hash( 'sha256', $entry['envelope'] ) );
		if ( null === $request || ! hash_equals( $request['selection_sha256'], $expected ) ) {
			return null;
		}
		$headers = $request['headers'];
		if ( 'openai' === $provider ) {
			$headers['Authorization'] = 'Bearer ' . $entry['value'];
		} elseif ( 'gemini' === $provider ) {
			$headers['x-goog-api-key'] = $entry['value'];
		} else {
			$headers['x-api-key'] = $entry['value'];
		}
		$response = wp_safe_remote_post( $request['recipient'], array(
			'headers' => $headers, 'body' => $request['body'], 'timeout' => 45,
			'user-agent' => $request['user_agent'], 'redirection' => 0, 'sslverify' => true,
			'limit_response_size' => 262145, 'data_format' => 'body',
		) );
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$answer = ProviderResponse::text( $provider, (int) wp_remote_retrieve_response_code( $response ), wp_remote_retrieve_body( $response ) );
		return null !== $answer && false === strpos( $answer, $entry['value'] ) ? $answer : null;
	}

	private static function read( string $provider ): ?array {
		if ( ! self::supports( $provider ) || ! self::available() ) { return null; }
		global $wpdb;
		$options = $wpdb->options ?? null;
		if ( ! is_string( $options ) || 1 !== preg_match( '/\\A[A-Za-z0-9_]{1,64}\\z/D', $options ) ) { return null; }
		$envelope = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM %i WHERE option_name = %s", $options, self::option( $provider ) ) );
		if ( '' !== $wpdb->last_error ) { return null; }
		if ( ! is_string( $envelope ) || strlen( $envelope ) > 450 || 0 !== strpos( $envelope, 'v1.' ) ) { return null; }
		$raw = base64_decode( substr( $envelope, 3 ), true );
		$material = self::material( $provider );
		if ( false === $raw || strlen( $raw ) < 48 || null === $material ) { return null; }
		$value = openssl_decrypt( substr( $raw, 28 ), self::CIPHER, $material['key'], OPENSSL_RAW_DATA, substr( $raw, 0, 12 ),
			substr( $raw, 12, 16 ), $material['aad'] );
		return is_string( $value ) && self::valid( $value ) ? array( 'value'=>$value, 'envelope'=>$envelope ) : null;
	}

	private static function option( string $provider ): string {
		return 'eta_free_writing_key_v1_' . $provider;
	}

	private static function valid( string $value ): bool {
		return 1 === preg_match( '/\\A[A-Za-z0-9._-]{20,300}\\z/D', $value );
	}

	private static function material( string $provider ): ?array {
		$master = self::master();
		if ( null === $master ) { return null; }
		$site = hash( 'sha256', (int) get_current_blog_id() . '\n' . (string) get_option( 'home', '' ) );
		$scope = 'eta-wp-writing-v1|' . $site . '|' . $provider;
		return array( 'key'=>hash_hmac( 'sha256', 'vault-key|' . $scope, $master, true ), 'aad'=>$scope );
	}

	private static function master(): ?string {
		if ( defined( 'ETA_WRITING_KEY_SECRET' ) && is_string( ETA_WRITING_KEY_SECRET ) && strlen( ETA_WRITING_KEY_SECRET ) >= 32 &&
			! self::is_placeholder( ETA_WRITING_KEY_SECRET ) ) {
			return ETA_WRITING_KEY_SECRET;
		}
		$key = defined( 'AUTH_KEY' ) ? AUTH_KEY : '';
		$salt = defined( 'AUTH_SALT' ) ? AUTH_SALT : '';
		if ( ! is_string( $key ) || ! is_string( $salt ) || strlen( $key ) < 32 || strlen( $salt ) < 32 ||
			$key === $salt || self::is_placeholder( $key ) || self::is_placeholder( $salt ) ) { return null; }
		return hash( 'sha256', $key . "\0" . $salt, true );
	}

	private static function is_placeholder( string $s ): bool {
		return strlen( count_chars( $s, 3 ) ) < 12 || false !== stripos( $s, 'unique phrase' );
	}
}
