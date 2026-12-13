<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Schema contract for metadata stored with existing run_artifacts/post meta. */
final class Article_Artifact_Metadata {
	const VERSION = 'article-artifact-metadata-v1';

	public static function schema() {
		return array(
			'schema_version', 'run_id', 'post_id', 'artifact_type', 'lifecycle_state',
			'content_language', 'market_code', 'currency', 'source_hash', 'content_hash',
			'provenance_refs', 'human_approval_state', 'artifact_context', 'created_at',
		);
	}

	public static function normalize( array $metadata ) {
		$language = Language_Context::canonical_tag( (string) ( $metadata['content_language'] ?? 'und' ) );
		$lifecycle = self::key( (string) ( $metadata['lifecycle_state'] ?? 'unknown' ) );
		$approval = self::key( (string) ( $metadata['human_approval_state'] ?? 'unknown' ) );
		return array(
			'schema_version' => self::VERSION,
			'run_id' => max( 0, (int) ( $metadata['run_id'] ?? 0 ) ),
			'post_id' => max( 0, (int) ( $metadata['post_id'] ?? 0 ) ),
			'artifact_type' => self::key( (string) ( $metadata['artifact_type'] ?? '' ) ),
			'lifecycle_state' => '' !== $lifecycle ? $lifecycle : 'unknown',
			'content_language' => '' !== $language ? $language : 'und',
			'market_code' => strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', (string) ( $metadata['market_code'] ?? ( $metadata['market'] ?? '' ) ) ), 0, 2 ) ),
			'currency' => strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', (string) ( $metadata['currency'] ?? '' ) ), 0, 3 ) ),
			'source_hash' => self::safe_hash( (string) ( $metadata['source_hash'] ?? '' ) ),
			'content_hash' => self::safe_hash( (string) ( $metadata['content_hash'] ?? '' ) ),
			'provenance_refs' => array_values( array_filter( array_map( 'strval', (array) ( $metadata['provenance_refs'] ?? array() ) ) ) ),
			'human_approval_state' => '' !== $approval ? $approval : 'unknown',
			'artifact_context' => self::context( $metadata['artifact_context'] ?? array() ),
			'created_at' => trim( (string) ( $metadata['created_at'] ?? '' ) ),
		);
	}

	private static function key( $value ) {
		return function_exists( 'sanitize_key' ) ? sanitize_key( $value ) : strtolower( preg_replace( '/[^a-z0-9_-]/i', '', $value ) );
	}

	private static function context( $value ) {
		if ( ! is_array( $value ) ) { return array(); }
		// Context snapshots are bounded structured data. Never persist obvious secret
		// keys even when an extension injects fields through a context filter.
		$out = array();
		foreach ( $value as $key => $item ) {
			$key = (string) $key;
			if ( preg_match( '/(?:secret|password|private[_-]?key|access[_-]?token|refresh[_-]?token|api[_-]?key)/i', $key ) ) { continue; }
			if ( is_array( $item ) ) {
				$out[ $key ] = self::context( $item );
			} elseif ( is_scalar( $item ) || null === $item ) {
				$out[ $key ] = $item;
			}
		}
		return $out;
	}

	public static function safe_hash( $value ) {
		$value = strtolower( trim( (string) $value ) );
		return 1 === preg_match( '/^[a-f0-9]{64}$/', $value ) ? $value : '';
	}
}
