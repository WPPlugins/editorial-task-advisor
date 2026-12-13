<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Language-independent market and currency context. */
final class Market_Context {
	const VERSION = 'market-context-v1';

	public static function snapshot( array $task = array() ) {
		$language = isset( $task['language_context'] ) && is_array( $task['language_context'] ) ? $task['language_context'] : Language_Context::snapshot( $task );
		$explicit = self::region( (string) ( $task['market'] ?? '' ) );
		$site_locale = function_exists( 'get_locale' ) ? (string) get_locale() : '';
		$region = '' !== $explicit ? $explicit : self::region( $site_locale );
		$currencies = array( 'JP'=>'JPY', 'US'=>'USD', 'GB'=>'GBP', 'DE'=>'EUR', 'FR'=>'EUR', 'IT'=>'EUR', 'ES'=>'EUR', 'NL'=>'EUR', 'PL'=>'PLN', 'BR'=>'BRL', 'KR'=>'KRW', 'CN'=>'CNY', 'TW'=>'TWD', 'ID'=>'IDR', 'TH'=>'THB', 'VN'=>'VND', 'CA'=>'CAD', 'AU'=>'AUD' );
		$marketplaces = array( 'JP'=>'amazon.co.jp', 'US'=>'amazon.com', 'GB'=>'amazon.co.uk', 'DE'=>'amazon.de', 'FR'=>'amazon.fr', 'IT'=>'amazon.it', 'ES'=>'amazon.es', 'CA'=>'amazon.ca', 'AU'=>'amazon.com.au' );
		$out = array(
			'context_version' => self::VERSION,
			'language_tag' => (string) ( $language['output_locale'] ?? 'und' ),
			'market_code' => '' !== $region ? $region : 'und',
			'currency' => isset( $currencies[ $region ] ) ? $currencies[ $region ] : '',
			'amazon_marketplace' => isset( $marketplaces[ $region ] ) ? $marketplaces[ $region ] : '',
			'source' => '' !== $explicit ? 'explicit_task' : ( '' !== $region ? 'site_locale_region' : 'unknown' ),
			'ui_locale_independent' => true,
		);
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'marr_market_context', $out, $task );
			if ( is_array( $filtered ) ) { $out = $filtered; }
		}
		return $out;
	}

	private static function region( $tag ) {
		$parts = preg_split( '/[-_]/', trim( (string) $tag ) );
		foreach ( is_array( $parts ) ? array_slice( $parts, 1 ) : array() as $part ) {
			$part = strtoupper( (string) $part );
			if ( 2 === strlen( $part ) && ctype_alpha( $part ) ) { return $part; }
		}
		$only = strtoupper( trim( (string) $tag ) );
		return 2 === strlen( $only ) && ctype_alpha( $only ) ? $only : '';
	}
}
