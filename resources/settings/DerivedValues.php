<?php
namespace MARR;
/** Reused pure/time/host/credential access contracts. No credential values are stored here. */
if (!defined('ABSPATH')) { exit; }
trait SettingsDerivedValues {
	public static function site_timezone() {
		if ( function_exists( 'wp_timezone' ) ) {
			return wp_timezone();
		}
		return new \DateTimeZone( 'UTC' );
	}

	public static function site_timezone_label() {
		if ( function_exists( 'wp_timezone_string' ) ) {
			$label = trim( (string) wp_timezone_string() );
			if ( '' !== $label ) {
				return $label;
			}
		}
		return self::site_timezone()->getName();
	}

	public static function site_date_key() {
		return ( new \DateTimeImmutable( 'now', self::site_timezone() ) )->format( 'Y-m-d' );
	}

	public static function automatic_start_time() {
		$value = trim( (string) self::get( 'run_time_local', '' ) );
		if ( preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value ) ) {
			return $value;
		}
		$legacy = max( 0, min( 23, (int) self::get( 'run_hour_jst', 6 ) ) );
		return sprintf( '%02d:00', $legacy );
	}

	public static function automatic_start_minutes() {
		list( $hour, $minute ) = array_map( 'intval', explode( ':', self::automatic_start_time(), 2 ) );
		return $hour * 60 + $minute;
	}

	public static function custom_cover_rules_hash() {
		$rules = trim( (string) self::get( 'custom_cover_rules', '' ) );
		$rules = preg_replace( '/\r\n?|\n/u', "\n", $rules );
		return hash( 'sha256', (string) $rules );
	}

	public static function managed_decision_state( array $settings ) {
		// Deterministic recommendations remain available to manual users without
		// Google. The independent `enabled` setting still controls scheduled work.
		return 1;
	}

	public static function custom_editorial_rules_hash() {
		$rules = trim( (string) self::get( 'custom_editorial_rules', '' ) );
		$rules = preg_replace( '/\r\n?|\n/u', "\n", $rules );
		return hash( 'sha256', (string) $rules );
	}

	public static function editorial_context_hash() {
		$keys = array( 'editorial_site_purpose', 'editorial_audience', 'editorial_operator_background', 'editorial_site_history', 'editorial_reader_outcome', 'editorial_values_promises', 'editorial_never_do', 'editorial_seo_ai_search_stance', 'editorial_monetization_stance', 'custom_editorial_rules', 'research_source_rules', 'reference_display_rules' );
		$data = array();
		foreach ( $keys as $key ) {
			$value = trim( (string) self::get( $key, '' ) );
			$data[ $key ] = preg_replace( '/\r\n?|\n/u', "\n", $value );
		}
		$encoded = wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return hash( 'sha256', is_string( $encoded ) ? $encoded : maybe_serialize( $data ) );
	}

	public static function expected_site_host() {
		$host = function_exists( 'home_url' ) ? (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) : '';
		$host = self::normalize_host( $host );
		/**
		 * Allow unusual WordPress network/reverse-proxy installations to override
		 * the canonical site host without baking a hosting company or domain into MARR.
		 */
		$filtered = function_exists( 'apply_filters' ) ? apply_filters( 'marr_expected_site_host', $host ) : $host;
		return self::normalize_host( (string) $filtered );
	}

	public static function host_matches_site( $host, $allow_www_alias = false ) {
		$host     = self::normalize_host( $host );
		$expected = self::expected_site_host();
		if ( $host === '' || $expected === '' ) {
			return false;
		}
		if ( hash_equals( $expected, $host ) ) {
			return true;
		}
		if ( ! $allow_www_alias ) {
			return false;
		}
		$expected_bare = preg_replace( '/^www\./', '', $expected );
		$host_bare     = preg_replace( '/^www\./', '', $host );
		return $expected_bare !== '' && hash_equals( $expected_bare, $host_bare );
	}

	public static function ga4_allowed_hosts() {
		$expected = self::expected_site_host();
		if ( $expected === '' ) {
			return array();
		}
		$bare = preg_replace( '/^www\./', '', $expected );
		$hosts = array( $expected );
		if ( $bare !== '' ) {
			$hosts[] = $bare;
			$hosts[] = 'www.' . $bare;
		}
		return array_values( array_unique( array_filter( $hosts ) ) );
	}

	public static function gsc_page_filter_groups() {
		$expected = self::expected_site_host();
		if ( $expected === '' ) {
			return array();
		}
		// normalize_host() limits the host to alphanumerics, dots and hyphens.
		// Dots are the only characters that need escaping in this RE2 context.
		$host_pattern = str_replace( '.', '\\.', $expected );
		return array(
			array(
				'groupType' => 'and',
				'filters' => array(
					array(
						'dimension'  => 'page',
						'operator'   => 'includingRegex',
						'expression' => '^https://' . $host_pattern . '(/|$)',
					),
				),
			),
		);
	}

	public static function gsc_property_matches_site( $value ) {
		$value    = trim( (string) $value );
		$expected = self::expected_site_host();
		if ( $value === '' || $expected === '' ) {
			return false;
		}
		if ( 0 === stripos( $value, 'sc-domain:' ) ) {
			$domain = self::normalize_host( substr( $value, strlen( 'sc-domain:' ) ) );
			return $domain !== '' && hash_equals( $expected, $domain );
		}
		$parts = wp_parse_url( $value );
		if ( ! is_array( $parts ) ) {
			return false;
		}
		$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
		$host   = isset( $parts['host'] ) ? self::normalize_host( $parts['host'] ) : '';
		$path   = isset( $parts['path'] ) ? (string) $parts['path'] : '';
		if ( $scheme !== 'https' || $host === '' || ! hash_equals( $expected, $host ) ) {
			return false;
		}
		if ( $path !== '' && $path !== '/' ) {
			return false;
		}
		return empty( $parts['port'] ) && empty( $parts['query'] ) && empty( $parts['fragment'] );
	}

	private static function normalize_host( $host ) {
		$host = strtolower( trim( (string) $host ) );
		$host = rtrim( $host, '.' );
		return preg_replace( '/[^a-z0-9.-]/', '', $host );
	}

	public static function pricing_verification_status( $now = null ) {
		$now         = null === $now ? time() : max( 0, (int) $now );
		$verified_at = max( 0, (int) self::get( 'pricing_verified_at', 0 ) );
		$max_age     = 30 * DAY_IN_SECONDS;
		$future_skew = $verified_at > $now ? $verified_at - $now : 0;
		$age         = $verified_at > 0 ? max( 0, $now - $verified_at ) : PHP_INT_MAX;
		// Small server-clock differences must not make a newly bundled catalog
		// look stale. A catalog more than one day in the future still fails closed.
		$fresh       = $verified_at > 0 && $future_skew <= DAY_IN_SECONDS && $age <= $max_age;
		return array(
			'fresh'       => $fresh,
			'verified_at' => $verified_at,
			'expires_at'  => $verified_at > 0 ? $verified_at + $max_age : 0,
			'age_seconds' => $age,
			'future_skew_seconds' => $future_skew,
			'max_age_days'=> 30,
		);
	}

	public static function api_key_source() {
		if ( defined( 'MARR_OPENAI_API_KEY' ) && is_string( MARR_OPENAI_API_KEY ) && trim( MARR_OPENAI_API_KEY ) !== '' ) {
			return 'constant';
		}
		$value = getenv( 'MARR_OPENAI_API_KEY' );
		return is_string( $value ) && trim( $value ) !== '' ? 'environment' : 'missing';
	}

	public static function api_key() {
		if ( defined( 'MARR_OPENAI_API_KEY' ) && is_string( MARR_OPENAI_API_KEY ) && MARR_OPENAI_API_KEY !== '' ) {
			return MARR_OPENAI_API_KEY;
		}

		$value = getenv( 'MARR_OPENAI_API_KEY' );
		return is_string( $value ) ? trim( $value ) : '';
	}

	public static function openai_project() {
		if ( defined( 'MARR_OPENAI_PROJECT' ) && is_string( MARR_OPENAI_PROJECT ) ) {
			return trim( MARR_OPENAI_PROJECT );
		}

		$value = getenv( 'MARR_OPENAI_PROJECT' );
		return is_string( $value ) ? trim( $value ) : '';
	}
}
