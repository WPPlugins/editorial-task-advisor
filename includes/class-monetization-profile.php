<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Read-only projection over existing editorial settings; never a second profile store. */
final class Monetization_Profile {
	const VERSION = 'monetization-profile-v1';

	public static function snapshot( array $task = array() ) {
		$settings = Settings::all();
		$market = Market_Context::snapshot( $task );
		$out = array(
			'profile_version' => self::VERSION,
			'canonical_source' => Settings::OPTION,
			'editorial_stance' => trim( (string) ( $settings['editorial_monetization_stance'] ?? '' ) ),
			'disclosure_policy' => 'human_review_required',
			'provider_selection' => 'adapter_registry',
			'automatic_replacement' => false,
			'market' => $market,
			'manual_provider_supported_by_contract' => true,
		);
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'marr_monetization_profile', $out, $task );
			if ( is_array( $filtered ) ) { $out = $filtered; }
		}
		return $out;
	}
}
