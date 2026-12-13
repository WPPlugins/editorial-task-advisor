<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only market data used only for friendly display conversions.
 * USD budget enforcement remains denominated in USD and never depends on this feed.
 */
final class Market_Data {
	const OPTION = 'marr_market_data';
	const REFRESH_LOCK = 'marr_market_data_refresh_lock';
	const MAX_AGE = DAY_IN_SECONDS;

	public static function usd_jpy() {
		$state = get_option( self::OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		$rate = isset( $state['usd_jpy'] ) ? (float) $state['usd_jpy'] : 0.0;
		$updated_at = isset( $state['updated_at'] ) ? max( 0, (int) $state['updated_at'] ) : 0;
		$fresh = $rate > 0 && $updated_at > 0 && ( time() - $updated_at ) <= self::MAX_AGE;
		$external_enabled = 1 === (int) Settings::get( 'market_data_external_enabled', 0 );

		// WordPress.org privacy boundary: never contact the ECB unless an administrator
		// explicitly opted in. The saved/manual display rate is sufficient for all
		// budget enforcement because runtime safety remains USD-denominated.
		if ( $external_enabled && ! $fresh && false === get_transient( self::REFRESH_LOCK ) ) {
			$updated = null;
			$owner = wp_generate_uuid4();
			if ( DB::acquire_named_lock( self::REFRESH_LOCK, $owner, 60 ) ) {
				try {
					if ( false === get_transient( self::REFRESH_LOCK ) ) {
						if ( set_transient( self::REFRESH_LOCK, 1, 10 * MINUTE_IN_SECONDS ) ) {
							$updated = self::refresh();
						}
					}
				} finally {
					DB::release_named_lock( self::REFRESH_LOCK, $owner );
				}
			}
			if ( is_array( $updated ) ) {
				$state = $updated;
				$rate = (float) ( $state['usd_jpy'] ?? 0 );
				$updated_at = max( 0, (int) ( $state['updated_at'] ?? 0 ) );
				$fresh = $rate > 0 && $updated_at > 0 && ( time() - $updated_at ) <= self::MAX_AGE;
			}
		}

		if ( $rate <= 0 ) {
			$rate = max( 1.0, (float) Settings::get( 'budget_jpy_per_usd', 160.0 ) );
		}

		return array(
			'rate'       => $rate,
			'fresh'      => $fresh,
			'updated_at' => $updated_at,
			'source'     => (string) ( $state['source'] ?? ( $updated_at > 0 ? 'ECB' : '保存済み表示レート' ) ),
			'detail'     => (string) ( $state['detail'] ?? '' ),
			'external_enabled' => $external_enabled,
		);
	}

	private static function refresh() {
		if ( ! function_exists( 'wp_remote_get' ) ) {
			return null;
		}
		$url = 'https://data-api.ecb.europa.eu/service/data/EXR/D.USD+JPY.EUR.SP00.A?lastNObservations=1&format=csvdata';
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 2,
				'redirection' => 0,
				'limit_response_size' => 65536,
				'headers'     => array( 'Accept' => 'text/csv' ),
				'user-agent'  => 'MARR-AI-Editorial-Desk/' . ( defined( 'MARR_VERSION' ) ? MARR_VERSION : 'unknown' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$body = (string) wp_remote_retrieve_body( $response );
		if ( '' === trim( $body ) ) {
			return null;
		}
		$lines = preg_split( '/\r\n|\r|\n/', trim( $body ) );
		if ( ! is_array( $lines ) || count( $lines ) < 2 ) {
			return null;
		}
		$header = str_getcsv( array_shift( $lines ), ',', '"', '' );
		$header_map = array();
		foreach ( $header as $index => $name ) {
			$header_map[ strtoupper( trim( (string) $name ) ) ] = $index;
		}
		if ( ! isset( $header_map['CURRENCY'], $header_map['OBS_VALUE'] ) ) {
			return null;
		}
		$values = array();
		$periods = array();
		foreach ( $lines as $line ) {
			if ( '' === trim( $line ) ) { continue; }
			$row = str_getcsv( $line, ',', '"', '' );
			$currency = strtoupper( trim( (string) ( $row[ $header_map['CURRENCY'] ] ?? '' ) ) );
			$value = (float) ( $row[ $header_map['OBS_VALUE'] ] ?? 0 );
			if ( in_array( $currency, array( 'USD', 'JPY' ), true ) && $value > 0 ) {
				$values[ $currency ] = $value;
				if ( isset( $header_map['TIME_PERIOD'] ) ) {
					$periods[ $currency ] = trim( (string) ( $row[ $header_map['TIME_PERIOD'] ] ?? '' ) );
				}
			}
		}
		if ( empty( $values['USD'] ) || empty( $values['JPY'] ) ) {
			return null;
		}
		// ECB reference rates are quoted as currency units per EUR.
		$usd_jpy = $values['JPY'] / $values['USD'];
		if ( ! is_finite( $usd_jpy ) || $usd_jpy < 50 || $usd_jpy > 500 ) {
			return null;
		}
		$period = '';
		if ( ! empty( $periods['USD'] ) && ! empty( $periods['JPY'] ) && hash_equals( $periods['USD'], $periods['JPY'] ) ) {
			$period = $periods['USD'];
		}
		$state = array(
			'usd_jpy'    => round( $usd_jpy, 4 ),
			'updated_at' => time(),
			'source'     => 'ECB',
			'detail'     => $period !== '' ? 'ECB reference rates ' . $period : 'ECB reference rates',
		);
		update_option( self::OPTION, $state, false );
		$readback = get_option( self::OPTION, array() );
		return is_array( $readback ) && (float) ( $readback['usd_jpy'] ?? 0 ) > 0 ? $readback : null;
	}
}
