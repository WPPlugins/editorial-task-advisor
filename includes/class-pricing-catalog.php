<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Release-managed pricing basis used only for MARR's fail-closed cost guard.
 *
 * There is no vendor pricing API in the product contract. Each MARR release
 * therefore ships with a pricing snapshot that was checked against OpenAI's
 * official pricing documentation. If the snapshot becomes older than the
 * safety window, paid generation stops until a newer plugin release refreshes
 * it. Operators set spending limits; they do not transcribe token prices.
 */
final class Pricing_Catalog {
	const VERSION = 'openai-2026-10-23-a';
	const VERIFIED_AT = 1792734399; // 2026-10-23 05:46:39 UTC.
	const SOURCE_URL = 'https://developers.openai.com/api/docs/pricing';

	public static function rates( $model, $image_quality ) {
		$text = array(
			'gpt-5.6-sol'   => array( 'input' => 4.00, 'output' => 20.00 ),
			'gpt-5.6-terra' => array( 'input' => 2.00, 'output' => 12.00 ),
			'gpt-5.6-luna'  => array( 'input' => 0.20, 'output' => 1.20 ),
		);
		$image = array(
			// GPT Image 2 standard pricing: $5/M text input, $30/M image output.
			// Official image-generation calculator: 1536x864 uses 120/1078/4312 output tokens.
			// Input reserves cover 600 scene + 4000 rules characters + 552 fixed ASCII bytes:
			// at most 18952 UTF-8 bytes/tokens ($0.09476), without image inputs or streaming.
			// Rounded above output + input totals: $0.09836/$0.12710/$0.22412.
			'low'    => 0.100,
			'medium' => 0.130,
			'high'   => 0.230,
		);
		$model = isset( $text[ $model ] ) ? $model : 'gpt-5.6-sol';
		$image_quality = isset( $image[ $image_quality ] ) ? $image_quality : 'medium';
		return array(
			'price_input_mtok_usd'  => $text[ $model ]['input'],
			'price_output_mtok_usd' => $text[ $model ]['output'],
			'price_web_search_usd'  => 0.010,
			'price_image_usd'       => $image[ $image_quality ],
			'pricing_verified_at'   => self::VERIFIED_AT,
			'pricing_catalog_version' => self::VERSION,
		);
	}

	public static function apply_to_array( array $settings ) {
		$rates = self::rates(
			(string) ( $settings['text_model'] ?? 'gpt-5.6-sol' ),
			(string) ( $settings['image_quality'] ?? 'medium' )
		);
		foreach ( $rates as $key => $value ) {
			$settings[ $key ] = $value;
		}
		return $settings;
	}

	/**
	 * Apply a new release catalog once. This is intentionally local and does not
	 * make a paid or remote OpenAI request.
	 */
	public static function sync() {
		$current = get_option( Settings::OPTION, array() );
		$current = is_array( $current ) ? $current : array();
		if ( isset( $current['pricing_catalog_version'] ) && hash_equals( self::VERSION, (string) $current['pricing_catalog_version'] ) ) {
			return false;
		}
		$merged = wp_parse_args( $current, Settings::defaults() );
		$merged = self::apply_to_array( $merged );
		update_option( Settings::OPTION, $merged, false );
		return true;
	}
}
