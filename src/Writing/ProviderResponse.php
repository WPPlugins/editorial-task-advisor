<?php
namespace MARR\Rebuild\Writing;

defined( 'ABSPATH' ) || exit;

/** Admit only a normally finished plain-text answer, never a tool action or refusal. */
final class ProviderResponse {
	public static function text( string $provider, int $http_status, string $wire ): ?string {
		if ( 200 !== $http_status || '' === $wire || strlen( $wire ) > 262144 ) {
			return null;
		}
		$r = json_decode( $wire, true, 20 );
		if ( ! is_array( $r ) || isset( $r['error'] ) ) {
			return null;
		}
		$out = array();
		if ( 'openai' === $provider ) {
			if ( 'completed' !== ( $r['status'] ?? null ) || ! is_array( $r['output'] ?? null ) ) {
				return null;
			}
			foreach ( $r['output'] as $item ) {
				if ( 'reasoning' === ( $item['type'] ?? null ) ) { continue; }
				if ( 'message' !== ( $item['type'] ?? null ) || 'assistant' !== ( $item['role'] ?? null ) ||
					'completed' !== ( $item['status'] ?? null ) || ! is_array( $item['content'] ?? null ) ) {
					return null;
				}
				foreach ( $item['content'] as $part ) {
					if ( 'output_text' !== ( $part['type'] ?? null ) || ! is_string( $part['text'] ?? null ) ) {
						return null;
					}
					$out[] = $part['text'];
				}
			}
		} elseif ( 'gemini' === $provider ) {
			if ( ! is_array( $r['candidates'] ?? null ) || 1 !== count( $r['candidates'] ) ||
				! empty( $r['promptFeedback']['blockReason'] ) ) {
				return null;
			}
			$only = $r['candidates'][0] ?? array();
			if ( 'STOP' !== ( $only['finishReason'] ?? null ) || 'model' !== ( $only['content']['role'] ?? null ) ||
				! is_array( $only['content']['parts'] ?? null ) ) {
				return null;
			}
			foreach ( $only['content']['parts'] as $part ) {
				if ( ! is_array( $part ) || array_diff( array_keys( $part ), array( 'text','thought','thoughtSignature' ) ) ) {
					return null;
				}
				if ( true === ( $part['thought'] ?? false ) ) { continue; }
				if ( ! is_string( $part['text'] ?? null ) ) {
					return null;
				}
				$out[] = $part['text'];
			}
		} elseif ( 'claude' === $provider ) {
			if ( 'message' !== ( $r['type'] ?? null ) || 'assistant' !== ( $r['role'] ?? null ) ||
				'end_turn' !== ( $r['stop_reason'] ?? null ) || ! is_array( $r['content'] ?? null ) ) {
				return null;
			}
			foreach ( $r['content'] as $part ) {
				$type = $part['type'] ?? null;
				if ( in_array( $type, array( 'thinking','redacted_thinking' ), true ) ) { continue; }
				if ( 'text' !== $type || ! is_string( $part['text'] ?? null ) ) {
					return null;
				}
				$out[] = $part['text'];
			}
		} else {
			return null;
		}
		$answer = trim( implode( "\n", $out ) );
		if ( '' === $answer || strlen( $answer ) > 48000 || preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $answer ) ) {
			return null;
		}
		return $answer;
	}
}
