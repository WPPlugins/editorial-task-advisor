<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Bounded snapshot of the existing canonical context sources used downstream.
 * This class owns no settings or profile data; it only records a point-in-time
 * projection next to an Article Artifact.
 */
final class Article_Context {
	const VERSION = 'article-context-v2';

	public static function snapshot( array $run, $artifact_type, array $payload = array() ) {
		$task = array();
		foreach ( array( 'language', 'content_language', 'output_locale', 'market', 'currency' ) as $key ) {
			if ( isset( $payload[ $key ] ) && is_scalar( $payload[ $key ] ) ) {
				$task[ $key ] = (string) $payload[ $key ];
			}
		}
		$language = Language_Context::snapshot( $task );
		if ( ! is_array( $language ) ) {
			return new \WP_Error( 'marr_artifact_language_context', '記事成果物の言語コンテキストを安全に取得できません。' );
		}
		if ( 'new_article' === ( $run['execution_type'] ?? null ) && class_exists( Owned_Evidence_Writer::class, false ) ) {
			$owned_plan = New_Article_Automatic_Workflow::plan( $run, false ); if ( is_wp_error( $owned_plan ) ) { return $owned_plan; }
			if ( is_array( $owned_plan ) && Owned_Evidence_Writer::is_plan( $owned_plan ) ) { $language = $owned_plan['owned_language_context']; }
		}
		$task['language_context'] = $language;
		$market = Market_Context::snapshot( $task );
		if ( ! is_array( $market ) ) {
			return new \WP_Error( 'marr_artifact_market_context', '記事成果物の市場コンテキストを安全に取得できません。' );
		}
		$site = array(
			'contract_version' => Site_Profile::CONTRACT_VERSION,
			'brand_name' => Site_Profile::brand_name(),
			'locale' => Site_Profile::locale(),
			'language_tag' => Site_Profile::language_tag(),
		);
		$editorial = method_exists( Editorial_Understanding::class, 'artifact_context_snapshot' )
			? Editorial_Understanding::artifact_context_snapshot()
			: array( 'contract_version' => Editorial_Understanding::CONTRACT_VERSION, 'state' => 'unavailable' );
		$monetization = Monetization_Profile::snapshot( $task );
		$artifact_post_id = max( 0, (int) ( $payload['post_id'] ?? $run['draft_post_id'] ?? $run['source_post_id'] ?? 0 ) );
		$distribution = array(
			'post_id' => $artifact_post_id,
			'affiliate' => $artifact_post_id > 0 && class_exists( __NAMESPACE__ . '\\Affiliate_Record_Store' ) ? Affiliate_Record_Store::summary( $artifact_post_id ) : array(),
			'social' => $artifact_post_id > 0 && class_exists( __NAMESPACE__ . '\\Social_Preparation_Store' ) ? Social_Preparation_Store::summary( $artifact_post_id ) : array(),
			'youtube' => $artifact_post_id > 0 && class_exists( __NAMESPACE__ . '\\YouTube_Article_Evidence' ) ? YouTube_Article_Evidence::snapshot( $artifact_post_id ) : array(),
			'owns_profile' => false,
		);
		return array(
			'context_version' => self::VERSION,
			'artifact_type' => sanitize_key( (string) $artifact_type ),
			'captured_at' => DB::now_mysql(),
			'run_identity' => array(
				'run_id' => max( 0, (int) ( $run['id'] ?? 0 ) ),
				'execution_type' => sanitize_key( (string) ( $run['execution_type'] ?? '' ) ),
			),
			'language' => $language,
			'market' => $market,
			'site_profile' => $site,
			'editorial_understanding' => $editorial,
			'monetization' => $monetization,
			'distribution_evidence' => $distribution,
			'canonical_sources' => array(
				'language' => Language_Context::VERSION,
				'market' => Market_Context::VERSION,
				'site_profile' => Site_Profile::CONTRACT_VERSION,
				'editorial_understanding' => Editorial_Understanding::CONTRACT_VERSION,
				'monetization' => Monetization_Profile::VERSION,
				'affiliate' => Affiliate_Record_Store::VERSION,
				'social' => class_exists( Social_Preparation_Store::class ) ? Social_Preparation_Store::VERSION : null,
				'youtube' => YouTube_Article_Evidence::VERSION,
			),
			'owns_settings' => false,
		);
	}
}
