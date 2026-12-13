<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Product-managed per-Run budget safety policy.
 *
 * The operator chooses the monthly budget. MARR keeps a separate internal
 * ceiling so a single Run/retry chain cannot grow without a bounded stop. The
 * legacy per_run_budget_usd option remains for old Run/settings compatibility,
 * but its effective value is managed by this policy from 0.8.2 onward.
 */
final class Budget_Policy {
	const VERSION = 'budget-policy-v1';
	const GPT56_CONTEXT_WINDOW_TOKENS = 1050000;
	const MAX_FULL_RESERVE_MULTIPLIER = 3.0;
	const ABSOLUTE_PER_RUN_HARD_CAP_USD = 100.0;

	public static function reserve_for_settings( array $settings ) {
		$price_keys = array( 'price_input_mtok_usd', 'price_output_mtok_usd', 'price_web_search_usd', 'price_image_usd' );
		$prices = array();
		foreach ( $price_keys as $key ) {
			$value = $settings[ $key ] ?? 0;
			if ( ! self::finite_number( $value ) || (float) $value <= 0 ) {
				return new \WP_Error( 'marr_pricing_missing', '現在のAI料金を確認できないため、1件分の内部安全枠を計算できません。' );
			}
			$prices[] = (float) $value;
		}
		list( $input_price, $output_price, $search_price, $image_price ) = $prices;

		$search_calls = max( 1, (int) ( $settings['max_web_search_calls'] ?? 10 ) );
		$max_output   = max( 1, (int) ( $settings['max_output_tokens'] ?? 40000 ) );
		$image_attempts = max( 1, min( 3, (int) ( $settings['max_image_attempts'] ?? 2 ) ) );

		// Keep parity with OpenAI::maximum_search_enabled_reserve_cost(). This is
		// intentionally conservative: long-context input is priced at 2x and all
		// input is reserved at the maximum cache-write uplift (1.25x).
		$effective_input_price  = $input_price * 2.0 * 1.25;
		$effective_output_price = $output_price * 1.5;
		$verify_input_price = $input_price * 1.25;
		$verify_per_call = ( 10000 / 1000000 * $verify_input_price )
			+ ( 1200 / 1000000 * $output_price );
		$cover_per_candidate = $image_price + ( 3 * $verify_per_call );
		$cover_reserve = $image_attempts * $cover_per_candidate;

		$reserve = round(
			( self::GPT56_CONTEXT_WINDOW_TOKENS / 1000000 * $effective_input_price )
			+ ( $max_output / 1000000 * $effective_output_price )
			+ ( $search_calls * $search_price )
			+ $cover_reserve,
			6
		);
		if ( ! is_finite( $reserve ) || $reserve <= 0 ) {
			return new \WP_Error( 'marr_pricing_missing', '現在のAI料金を確認できないため、1件分の内部安全枠を計算できません。' );
		}
		return $reserve;
	}

	public static function managed_per_run_cap_usd( array $settings ) {
		$reserve = self::reserve_for_settings( $settings );
		if ( is_wp_error( $reserve ) ) {
			$value = $settings['per_run_budget_usd'] ?? 0;
			$legacy = self::finite_number( $value ) ? max( 0.0, (float) $value ) : 0.0;
			return min( self::ABSOLUTE_PER_RUN_HARD_CAP_USD, $legacy );
		}
		$managed = max( (float) $reserve, (float) $reserve * self::MAX_FULL_RESERVE_MULTIPLIER );
		return round( min( self::ABSOLUTE_PER_RUN_HARD_CAP_USD, $managed ), 6 );
	}

	public static function next_run_status( array $settings, $month_remaining_usd ) {
		$reserve = self::reserve_for_settings( $settings );
		if ( is_wp_error( $reserve ) || ! self::finite_number( $month_remaining_usd ) ) {
			return array( 'known' => false, 'can_start' => false, 'reserve_usd' => 0.0, 'shortfall_usd' => 0.0 );
		}
		$remaining = max( 0.0, (float) $month_remaining_usd );
		return array(
			'known' => true,
			'can_start' => $remaining + 0.0000001 >= (float) $reserve,
			'reserve_usd' => (float) $reserve,
			'shortfall_usd' => max( 0.0, (float) $reserve - $remaining ),
		);
	}

	/** Numeric settings may be legacy strings; malformed shapes and non-finite values are unknown. */
	private static function finite_number( $value ) {
		return ( is_int( $value ) || is_float( $value ) || ( is_string( $value ) && is_numeric( trim( $value ) ) ) )
			&& is_finite( (float) $value );
	}
}
