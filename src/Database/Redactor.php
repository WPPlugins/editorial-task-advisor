<?php
namespace MARR\Rebuild\Database;

/** Pure log redaction, retaining the vetted v13 patterns and replacement text. */
final class Redactor {
	public static function text( $text ) {
		$text = (string) $text;
		$patterns = array(
			'/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i',
			'/\bsk-[A-Za-z0-9_-]{12,}\b/',
			'/\bya29\.[A-Za-z0-9._-]+\b/',
			'/\bAIza[A-Za-z0-9_-]{20,}\b/',
			'/\beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\b/',
			'/-----BEGIN(?: [A-Z0-9]+)? PRIVATE KEY-----.*?-----END(?: [A-Z0-9]+)? PRIVATE KEY-----/s',
			'/("(?:private_key|client_secret|access_token|refresh_token|id_token|api_key|password|authorization|assertion)"\s*:\s*")[^"]+(")/i',
		);
		$replacements = array(
			'Bearer [REDACTED]',
			'[REDACTED_OPENAI_KEY]',
			'[REDACTED_GOOGLE_TOKEN]',
			'[REDACTED_GOOGLE_API_KEY]',
			'[REDACTED_JWT]',
			'[REDACTED_PRIVATE_KEY]',
			'$1[REDACTED]$2',
		);
		$redacted = preg_replace( $patterns, $replacements, $text );
		return is_string( $redacted ) ? $redacted : '[REDACTION_FAILED]';
	}

	public static function value( $value, $key = '' ) {
		$key = strtolower( (string) $key );
		if ( $key !== '' && preg_match( '/(?:^|_)(?:api_?key|access_?token|refresh_?token|id_?token|auth_?token|client_?secret|secret|password|private_?key|authorization|credential|assertion)(?:$|_)/i', $key ) ) {
			return '[REDACTED]';
		}
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $child_key => $child_value ) {
				$out[ $child_key ] = self::value( $child_value, (string) $child_key );
			}
			return $out;
		}
		if ( is_string( $value ) ) {
			return self::text( $value );
		}
		if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) || null === $value ) {
			return $value;
		}
		return '[UNSUPPORTED_LOG_VALUE]';
	}
}
