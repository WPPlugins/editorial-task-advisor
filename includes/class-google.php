<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Minimal read-only Google API client.
 *
 * Service-account credentials and API keys are read only from server-side
 * constants/environment variables and are never persisted by this plugin.
 */
final class Google {
	private static $token = '';
	private static $credentials = null;

	public static function credential_status() {
		if ( class_exists( __NAMESPACE__ . '\\Google_OAuth' ) && Google_OAuth::connected() ) {
			if ( ! Google_OAuth::configured() ) {
				return new \WP_Error( 'marr_google_oauth_client_missing', 'Google OAuthの接続情報がサーバーから外れているため、Googleをもう一度接続できる状態に戻してください。' );
			}
			return array( 'client_email'=>'Google OAuth', 'project_id'=>'', 'source'=>'oauth', 'method'=>'oauth' );
		}
		$credentials = self::credentials();
		if ( is_wp_error( $credentials ) ) { return $credentials; }
		return array(
			'client_email'=>(string)$credentials['client_email'],
			'project_id'=>isset($credentials['project_id'])?(string)$credentials['project_id']:'',
			'source'=>isset($credentials['_marr_source'])?(string)$credentials['_marr_source']:'server',
			'method'=>'service-account',
		);
	}


	public static function crypto_available() {
		return function_exists( 'openssl_sign' ) && function_exists( 'openssl_pkey_get_private' );
	}

	private static function normalize_real_path( $path ) {
		if ( ! is_string( $path ) || trim( $path ) === '' || 1 === preg_match( '/[\x00-\x1F\x7F]/', $path ) ) {
			return '';
		}
		$real = realpath( $path );
		return false === $real ? '' : untrailingslashit( wp_normalize_path( $real ) );
	}

	private static function path_is_within( $path, $root ) {
		$path = untrailingslashit( wp_normalize_path( (string) $path ) );
		$root = untrailingslashit( wp_normalize_path( (string) $root ) );
		if ( $path === '' || $root === '' ) {
			return false;
		}
		return $path === $root || 0 === strpos( $path . '/', trailingslashit( $root ) );
	}

	private static function public_roots() {
		$roots = array();
		foreach ( array( ABSPATH, defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : '' ) as $candidate ) {
			$real = self::normalize_real_path( $candidate );
			if ( $real !== '' ) {
				$roots[] = $real;
			}
		}
		$upload = wp_upload_dir();
		if ( empty( $upload['error'] ) && ! empty( $upload['basedir'] ) ) {
			$real = self::normalize_real_path( $upload['basedir'] );
			if ( $real !== '' ) {
				$roots[] = $real;
			}
		}
		if ( array_key_exists( 'DOCUMENT_ROOT', $_SERVER ) && '' !== $_SERVER['DOCUMENT_ROOT'] ) {
			// A malformed configured root is not equivalent to an absent CLI root.
			if ( ! is_string( $_SERVER['DOCUMENT_ROOT'] ) ) {
				return new \WP_Error( 'marr_google_document_root_invalid', __( 'Web公開領域を安全に確認できないため、認証ファイルを使用しません。', 'editorial-task-advisor' ) );
			}
			$root = wp_unslash( $_SERVER['DOCUMENT_ROOT'] );
			// A changed path must not silently remove a public root from the private-key check.
			if ( sanitize_text_field( $root ) !== $root ) {
				return new \WP_Error( 'marr_google_document_root_invalid', __( 'Web公開領域を安全に確認できないため、認証ファイルを使用しません。', 'editorial-task-advisor' ) );
			}
			$root = wp_normalize_path( $root );
			$absolute = 0 === strpos( $root, '/' ) || 1 === preg_match( '~^[A-Za-z]:/~', $root );
			$real = $absolute ? self::normalize_real_path( $root ) : '';
			if ( '' === $real || ! is_dir( $real ) ) {
				return new \WP_Error( 'marr_google_document_root_invalid', __( 'Web公開領域を安全に確認できないため、認証ファイルを使用しません。', 'editorial-task-advisor' ) );
			}
			$roots[] = $real;
		}
		return array_values( array_unique( $roots ) );
	}

	private static function credential_file_is_private( $file ) {
		$file = trim( (string) $file );
		if ( $file === '' ) {
			return new \WP_Error( 'marr_google_credentials_file_empty', 'GoogleサービスアカウントJSONのファイルパスが空です。' );
		}
		$absolute = 0 === strpos( $file, '/' ) || 1 === preg_match( '~^[A-Za-z]:[\\/]~', $file );
		if ( ! $absolute ) {
			return new \WP_Error( 'marr_google_credentials_file_relative', 'GoogleサービスアカウントJSONは相対パスではなく、Web公開領域外の絶対パスで指定してください。' );
		}
		if ( is_link( $file ) ) {
			return new \WP_Error( 'marr_google_credentials_file_symlink', 'GoogleサービスアカウントJSONがシンボリックリンクのため使用しません。' );
		}
		$real = self::normalize_real_path( $file );
		if ( $real === '' || ! is_file( $real ) || ! is_readable( $real ) ) {
			return new \WP_Error( 'marr_google_credentials_file_unreadable', 'GoogleサービスアカウントJSONを安全に読み取れません。' );
		}
		$lexical = wp_normalize_path( $file );
		$public_roots = self::public_roots();
		if ( is_wp_error( $public_roots ) ) { return $public_roots; }
		foreach ( $public_roots as $root ) {
			if ( self::path_is_within( $lexical, $root ) || self::path_is_within( $real, $root ) ) {
				return new \WP_Error( 'marr_google_credentials_file_public', 'GoogleサービスアカウントJSONがWeb公開領域内です。公開領域外へ移動してから設定してください。' );
			}
		}
		$perms = @fileperms( $real );
		if ( false === $perms ) {
			return new \WP_Error( 'marr_google_credentials_file_permissions_unknown', 'GoogleサービスアカウントJSONのファイル権限を確認できないため使用しません。' );
		}
		if ( ( (int) $perms & 0077 ) !== 0 ) {
			return new \WP_Error( 'marr_google_credentials_file_permissions_open', 'GoogleサービスアカウントJSONを他ユーザーが読める可能性があります。サーバー側で所有者以外が読めない権限（例: 600または400相当）へ制限してください。' );
		}
		return true;
	}

	public static function access_token() {
		if ( class_exists( __NAMESPACE__ . '\\Google_OAuth' ) && Google_OAuth::connected() ) { return Google_OAuth::access_token(); }
		if ( self::$token !== '' ) {
			return self::$token;
		}
		$credentials = self::credentials();
		if ( is_wp_error( $credentials ) ) {
			return $credentials;
		}
		if ( ! self::crypto_available() ) {
			return new \WP_Error( 'marr_google_openssl_missing', 'Googleサービスアカウント認証に必要なOpenSSL署名・秘密鍵機能を利用できません。' );
		}

		$now    = time();
		$header = self::base64url( wp_json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) );
		$claims = self::base64url(
			wp_json_encode(
				array(
					'iss'   => (string) $credentials['client_email'],
					'scope' => 'https://www.googleapis.com/auth/webmasters.readonly https://www.googleapis.com/auth/analytics.readonly',
					'aud'   => 'https://oauth2.googleapis.com/token',
					'iat'   => $now - 30,
					'exp'   => $now + 3300,
				)
			)
		);
		$unsigned  = $header . '.' . $claims;
		$signature = '';
		$key       = openssl_pkey_get_private( (string) $credentials['private_key'] );
		if ( ! $key || ! openssl_sign( $unsigned, $signature, $key, OPENSSL_ALGO_SHA256 ) ) {
			return new \WP_Error( 'marr_google_sign_failed', 'GoogleサービスアカウントJWTへ署名できません。秘密鍵の形式を確認してください。' );
		}
		$jwt = $unsigned . '.' . self::base64url( $signature );

		$response = wp_safe_remote_post(
			'https://oauth2.googleapis.com/token',
			array(
				'timeout' => 25,
				'redirection' => 0,
				'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
				'body'    => array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $jwt,
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'marr_google_token_transport', 'Google OAuthトークン取得に失敗しました: ' . $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 || ! is_array( $data ) || empty( $data['access_token'] ) || ! is_string( $data['access_token'] ) ) {
			$message = is_array( $data ) && isset( $data['error_description'] ) && is_string( $data['error_description'] ) ? wp_strip_all_tags( (string) $data['error_description'] ) : 'HTTP ' . $code;
			return new \WP_Error( 'marr_google_token_failed', 'Google OAuthトークンを取得できません: ' . $message );
		}
		self::$token = (string) $data['access_token'];
		return self::$token;
	}

	public static function request_json( $method, $url, ?array $body = null, $timeout = 35 ) {
		$method = strtoupper( trim( (string) $method ) );
		$url    = trim( (string) $url );
		if ( ! self::api_route_allowed( $method, $url ) ) {
			return new \WP_Error( 'marr_google_endpoint_blocked', '許可されていないGoogle APIエンドポイントまたはHTTPメソッドです。認証情報を送信せず停止しました。' );
		}
		if ( null === $body ) {
			return new \WP_Error( 'marr_google_body_missing', 'Google読取APIのPOST本文がありません。認証情報を送信せず停止しました。' );
		}
		$encoded_body = wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $encoded_body ) || '' === $encoded_body ) {
			return new \WP_Error( 'marr_google_body_encode', 'Google APIへ送るJSON本文を安全に生成できません。認証情報を送信せず停止しました。' );
		}

		$token = self::access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$args = array(
			'timeout'     => max( 10, (int) $timeout ),
			'redirection' => 0,
			'headers'     => array(
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/json',
				'Content-Type'  => 'application/json',
			),
			'body'        => $encoded_body,
			'method'      => $method,
		);
		$response = null;
		$code = 0;
		$data = null;
		for ( $attempt = 0; $attempt < 3; ++$attempt ) {
			$response = wp_safe_remote_request( $url, $args );
			if ( is_wp_error( $response ) ) {
				return new \WP_Error( 'marr_google_transport', 'Google APIとの通信に失敗しました: ' . $response->get_error_message() );
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			$data = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( in_array( $code, array( 500, 503 ), true ) && $attempt < 2 ) {
				// Google recommends bounded exponential backoff for transient 500/503 responses.
				usleep( 250000 * ( 1 << $attempt ) );
				continue;
			}
			break;
		}
		if ( $code < 200 || $code >= 300 ) {
			$message = is_array( $data ) && isset( $data['error']['message'] ) && is_string( $data['error']['message'] ) ? wp_strip_all_tags( $data['error']['message'] ) : 'HTTP ' . $code;
			$status = is_array( $data ) && isset( $data['error']['status'] ) && is_string( $data['error']['status'] ) ? sanitize_key( strtolower( $data['error']['status'] ) ) : '';
			return new \WP_Error( 'marr_google_http_' . $code, $message, array( 'http_status' => $code, 'google_status' => $status ) );
		}
		if ( ! is_array( $data ) ) {
			return new \WP_Error( 'marr_google_invalid_json', 'Google API応答をJSONとして解析できません。' );
		}
		return $data;
	}


	/**
	 * Bearer tokens may only leave the process toward the allowlisted read-only Google
	 * reporting/inspection APIs MARR actually uses. Keep redirects disabled as well so an
	 * unexpected 3xx cannot move Authorization to another origin.
	 */
	private static function api_route_allowed( $method, $url ) {
		if ( 'POST' !== strtoupper( trim( (string) $method ) ) ) {
			return false;
		}
		$parts = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'], $parts['path'] ) ) {
			return false;
		}
		if ( 'https' !== strtolower( (string) $parts['scheme'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}
		$host = strtolower( rtrim( (string) $parts['host'], '.' ) );
		$path = (string) $parts['path'];
		if ( 'www.googleapis.com' === $host ) {
			return (bool) preg_match( '~^/webmasters/v3/sites/[^/]+/searchAnalytics/query$~', $path );
		}
		if ( 'analyticsdata.googleapis.com' === $host ) {
			return (bool) preg_match( '~^/v1beta/properties/[0-9]+:(?:runReport|checkCompatibility)$~', $path );
		}
		if ( 'searchconsole.googleapis.com' === $host ) {
			return '/v1/urlInspection/index:inspect' === $path;
		}
		return false;
	}

	public static function gsc_query( $site_url, array $body ) {
		$site_url = trim( (string) $site_url );
		if ( $site_url === '' ) {
			return new \WP_Error( 'marr_gsc_site_missing', 'Search Consoleプロパティを設定してください。' );
		}
		$url = 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode( $site_url ) . '/searchAnalytics/query';
		return self::request_json( 'POST', $url, $body, 45 );
	}

	public static function url_inspect( $inspection_url, $site_url ) {
		$inspection_url = trim( (string) $inspection_url );
		$site_url = trim( (string) $site_url );
		$parts = wp_parse_url( $inspection_url );
		$host = is_array( $parts ) && isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';
		$scheme = is_array( $parts ) && isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
		if ( $inspection_url === '' || $site_url === '' || 'https' !== $scheme || ! Settings::host_matches_site( $host, false ) ) {
			return new \WP_Error( 'marr_url_inspection_scope_mismatch', 'GoogleのURL検査はこのWordPressサイトの正規HTTPSホストだけを対象にします。' );
		}
		if ( ! Settings::gsc_property_matches_site( $site_url ) ) {
			return new \WP_Error( 'marr_url_inspection_property_mismatch', 'GoogleのURL検査用Search Consoleプロパティがこのサイトと一致しません。' );
		}
		$data = self::request_json(
			'POST',
			'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect',
			array(
				'inspectionUrl' => $inspection_url,
				'siteUrl'       => $site_url,
				'languageCode'  => 'ja-JP',
			),
			45
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		return isset( $data['inspectionResult'] ) && is_array( $data['inspectionResult'] )
			? $data['inspectionResult']
			: new \WP_Error( 'marr_url_inspection_invalid', 'GoogleのURL検査応答に必要な検査結果がありません。' );
	}

	public static function ga4_run_report( $property_id, array $body ) {
		$property_id = preg_replace( '/\D+/', '', (string) $property_id );
		if ( $property_id === '' ) {
			return new \WP_Error( 'marr_ga4_property_missing', 'GA4プロパティIDを設定してください。' );
		}
		$url = 'https://analyticsdata.googleapis.com/v1beta/properties/' . rawurlencode( $property_id ) . ':runReport';
		return self::request_json( 'POST', $url, $body, 45 );
	}

	public static function ga4_check_compatibility( $property_id, array $body ) {
		$property_id = preg_replace( '/\D+/', '', (string) $property_id );
		if ( $property_id === '' ) {
			return new \WP_Error( 'marr_ga4_property_missing', 'GA4プロパティIDを設定してください。' );
		}
		$url = 'https://analyticsdata.googleapis.com/v1beta/properties/' . rawurlencode( $property_id ) . ':checkCompatibility';
		$data = self::request_json( 'POST', $url, $body, 45 );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$incompatible = array();
		$seen = array();
		foreach ( array( 'dimensionCompatibilities', 'metricCompatibilities' ) as $group ) {
			foreach ( isset( $data[ $group ] ) && is_array( $data[ $group ] ) ? $data[ $group ] : array() as $item ) {
				$metadata_key = 'dimensionCompatibilities' === $group ? 'dimensionMetadata' : 'metricMetadata';
				$name = isset( $item[ $metadata_key ]['apiName'] ) ? (string) $item[ $metadata_key ]['apiName'] : '';
				if ( '' !== $name ) {
					$seen[ $name ] = true;
				}
				if ( 'COMPATIBLE' !== (string) ( $item['compatibility'] ?? '' ) ) {
					$incompatible[] = $name !== '' ? $name : $group;
				}
			}
		}
		$requested = array();
		foreach ( array( 'dimensions', 'metrics' ) as $group ) {
			foreach ( isset( $body[ $group ] ) && is_array( $body[ $group ] ) ? $body[ $group ] : array() as $item ) {
				if ( is_array( $item ) && ! empty( $item['name'] ) ) {
					$requested[] = (string) $item['name'];
				}
			}
		}
		$missing = array_values( array_diff( array_values( array_unique( $requested ) ), array_keys( $seen ) ) );
		if ( ! empty( $missing ) ) {
			return new \WP_Error( 'marr_ga4_schema_unconfirmed', 'GA4互換性応答で要求dimension/metricを確認できません: ' . implode( '、', $missing ) );
		}
		if ( ! empty( $incompatible ) ) {
			return new \WP_Error( 'marr_ga4_schema_incompatible', 'GA4の現行スキーマで組み合わせ不可能なdimension/metricがあります: ' . implode( '、', $incompatible ) );
		}
		return $data;
	}


	private static function credentials() {
		if ( is_array( self::$credentials ) ) {
			return self::$credentials;
		}
		$raw    = '';
		$source = '';
		if ( defined( 'MARR_GOOGLE_SERVICE_ACCOUNT_JSON' ) && is_string( MARR_GOOGLE_SERVICE_ACCOUNT_JSON ) && trim( MARR_GOOGLE_SERVICE_ACCOUNT_JSON ) !== '' ) {
			$raw    = trim( MARR_GOOGLE_SERVICE_ACCOUNT_JSON );
			$source = 'constant-json';
		} else {
			$env_json = getenv( 'MARR_GOOGLE_SERVICE_ACCOUNT_JSON' );
			if ( is_string( $env_json ) && trim( $env_json ) !== '' ) {
				$raw    = trim( $env_json );
				$source = 'env-json';
			}
		}

		if ( $raw === '' ) {
			$file = '';
			if ( defined( 'MARR_GOOGLE_SERVICE_ACCOUNT_FILE' ) && is_string( MARR_GOOGLE_SERVICE_ACCOUNT_FILE ) ) {
				$file = trim( MARR_GOOGLE_SERVICE_ACCOUNT_FILE );
			} else {
				$env_file = getenv( 'MARR_GOOGLE_SERVICE_ACCOUNT_FILE' );
				$file     = is_string( $env_file ) ? trim( $env_file ) : '';
			}
			if ( $file === '' ) {
				return new \WP_Error( 'marr_google_credentials_missing', __( 'GoogleサービスアカウントJSONをサーバー側定数または環境変数で設定してください。', 'editorial-task-advisor' ) );
			}
			$file_check = self::credential_file_is_private( $file );
			if ( is_wp_error( $file_check ) ) {
				return $file_check;
			}
			$raw = file_get_contents( $file );
			if ( false === $raw ) {
				return new \WP_Error( 'marr_google_credentials_file_read', 'GoogleサービスアカウントJSONの読み取りに失敗しました。' );
			}
			$raw    = (string) $raw;
			$source = 'file';
		}

		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) || ( isset( $data['type'] ) && $data['type'] !== 'service_account' ) || empty( $data['client_email'] ) || ! is_string( $data['client_email'] ) || empty( $data['private_key'] ) || ! is_string( $data['private_key'] ) || ( isset( $data['project_id'] ) && ! is_string( $data['project_id'] ) ) ) {
			return new \WP_Error( 'marr_google_credentials_invalid', 'GoogleサービスアカウントJSONの必須項目を確認できません。' );
		}
		$data['_marr_source'] = $source;
		self::$credentials    = $data;
		return self::$credentials;
	}

	private static function base64url( $value ) {
		return rtrim( strtr( base64_encode( (string) $value ), '+/', '-_' ), '=' );
	}
}
