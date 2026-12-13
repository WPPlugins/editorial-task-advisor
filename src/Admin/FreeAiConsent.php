<?php
namespace MARR\Rebuild\Admin;

defined( 'ABSPATH' ) || exit;

/** One outstanding review per administrator and site. Options contain hashes only. */
final class FreeAiConsent {
	private static function option(): string {
		return 'eta_free_ai_consent_v1_' . get_current_user_id();
	}

	private static function binding( string $selection, string $source ): string {
		return hash_hmac( 'sha256', wp_json_encode( array( get_current_blog_id(), wp_get_session_token(), $selection, $source ) ), wp_salt( 'auth' ) );
	}

	public static function stage( string $selection, string $source ): ?string {
		$token = bin2hex( random_bytes( 32 ) );
		$record = wp_json_encode( array(
			'token'   => hash( 'sha256', $token ),
			'binding' => self::binding( $selection, $source ),
			'expires' => time() + 10 * MINUTE_IN_SECONDS,
		) );
		// A new preview supersedes the prior one. Even simultaneous previews leave at most one valid review.
		return update_option( self::option(), $record, false ) ? $token : null;
	}

	public static function consume( string $token, string $selection, string $source ): bool {
		global $wpdb;
		$name = self::option();
		$raw = get_option( $name, null );
		$record = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $record ) || ! is_string( $record['token'] ?? null ) || ! hash_equals( $record['token'], hash( 'sha256', $token ) ) ) {
			return false;
		}
		// Compare-and-delete on the database, never a separate get/delete_option pair.
		// The affected row count is the one-shot authorization even with a stale persistent cache.
		$claimed = $wpdb->delete( $wpdb->options, array( 'option_name' => $name, 'option_value' => $raw ), array( '%s', '%s' ) );
		wp_cache_delete( $name, 'options' );
		return 1 === $claimed && is_int( $record['expires'] ?? null ) && time() < $record['expires'] &&
			is_string( $record['binding'] ?? null ) && hash_equals( $record['binding'], self::binding( $selection, $source ) );
	}
}
