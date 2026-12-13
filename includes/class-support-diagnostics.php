<?php
namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Explicit, human-started support diagnostics sender.
 *
 * This is deliberately separate from any usage tracking/telemetry. Nothing is
 * sent on cron, page load, activation, or background hooks. A manage_options
 * user must press the support-send button for each report.
 */
final class Support_Diagnostics {
	const VERSION = 'support-diagnostics-v2';
	const PROTOCOL = 'aed-support-v1';
	const API_BASE = 'https://diagnostics.aieditorialdesk.com/api/v1/diagnostics';
	const OPTION_CLIENT = 'marr_support_diagnostics_client_v1';
	const OPTION_LAST = 'marr_support_diagnostics_last_v1';
	const MAX_NOTE_BYTES = 2000;
	const MAX_SCREENSHOTS = 3;
	const MAX_SCREENSHOT_BYTES = 2097152;
	const MAX_SCREENSHOT_TOTAL_BYTES = 5242880;
	const MAX_PAYLOAD_BYTES = 8388608;

	public static function summary() {
		$client = self::client_record();
		$last = get_option( self::OPTION_LAST, array() );
		$last = is_array( $last ) ? $last : array();
		return array(
			'version' => self::VERSION,
			'endpoint' => self::API_BASE,
			'registered' => ! empty( $client ),
			'last_receipt_id' => self::valid_receipt( $last['receipt_id'] ?? '' ) ? (string) $last['receipt_id'] : '',
			'last_status' => sanitize_key( (string) ( $last['status'] ?? '' ) ),
			'last_sent_at' => sanitize_text_field( (string) ( $last['sent_at'] ?? '' ) ),
			'last_checked_at' => sanitize_text_field( (string) ( $last['checked_at'] ?? '' ) ),
			'last_duplicate' => ! empty( $last['duplicate'] ),
		);
	}

	/**
	 * Send one support report after an explicit human action.
	 *
	 * @return array|\WP_Error
	 */
	public static function send( $user_note = '', $screenshot_files = array() ) {
		$note = self::sanitize_note( $user_note );
		if ( is_wp_error( $note ) ) { return $note; }
		$screenshots = self::sanitize_screenshots( $screenshot_files );
		if ( is_wp_error( $screenshots ) ) { return $screenshots; }

		$client = self::ensure_client();
		if ( is_wp_error( $client ) ) { return $client; }

		$payload = array(
			'protocol' => self::PROTOCOL,
			'diagnostics' => Diagnostics::snapshot(),
		);
		if ( '' !== $note ) { $payload['user_note'] = $note; }
		if ( ! empty( $screenshots ) ) { $payload['screenshots'] = $screenshots; }
		$body = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $body ) || '' === $body ) {
			return new \WP_Error( 'marr_support_encode_failed', '診断情報を安全な送信形式へ変換できませんでした。送信していません。' );
		}
		if ( strlen( $body ) > self::MAX_PAYLOAD_BYTES ) {
			return new \WP_Error( 'marr_support_payload_too_large', '診断情報と添付画像が送信上限を超えたため送信していません。画像を減らすか、技術情報をコピーして手動で共有してください。' );
		}

		$result = self::signed_request( 'POST', '/reports', $body, $client );
		if ( is_wp_error( $result ) && in_array( $result->get_error_code(), array( 'marr_support_unknown_installation', 'marr_support_signature_mismatch' ), true ) ) {
			// A restored/rotated receiver can invalidate a previously stored client.
			// Rotate once, then retry this same explicit user action. Never loop.
			self::delete_client_verified();
			$client = self::ensure_client();
			if ( is_wp_error( $client ) ) { return $client; }
			$result = self::signed_request( 'POST', '/reports', $body, $client );
		}
		if ( is_wp_error( $result ) ) { return $result; }

		$receipt = (string) ( $result['receipt_id'] ?? '' );
		if ( ! self::valid_receipt( $receipt ) ) {
			return new \WP_Error( 'marr_support_invalid_receipt', '診断サーバーから受付番号を確認できなかったため、送信完了として扱いません。' );
		}
		$status = sanitize_key( (string) ( $result['status'] ?? 'received' ) );
		$last = array(
			'receipt_id' => $receipt,
			'status' => '' !== $status ? $status : 'received',
			'duplicate' => ! empty( $result['duplicate'] ),
			'sent_at' => gmdate( 'Y-m-d H:i:s' ),
			'checked_at' => '',
		);
		if ( ! self::write_option_verified( self::OPTION_LAST, $last ) ) {
			return new \WP_Error( 'marr_support_receipt_save_failed', '診断サーバーは受付しましたが、このWordPressに受付番号を保存・読み戻し確認できませんでした。受付番号: ' . $receipt );
		}
		return $last;
	}

	/** @return array|\WP_Error */
	public static function check_last_status() {
		$last = get_option( self::OPTION_LAST, array() );
		$last = is_array( $last ) ? $last : array();
		$receipt = (string) ( $last['receipt_id'] ?? '' );
		if ( ! self::valid_receipt( $receipt ) ) {
			return new \WP_Error( 'marr_support_no_receipt', '確認できる受付番号がまだありません。先に診断結果を送信してください。' );
		}
		$client = self::client_record();
		if ( empty( $client ) ) {
			return new \WP_Error( 'marr_support_client_missing', 'この受付番号を確認するための送信元情報が見つかりません。新しい診断報告を送信すると再登録できます。' );
		}
		$result = self::signed_request( 'GET', '/reports/' . rawurlencode( $receipt ), '', $client );
		if ( is_wp_error( $result ) ) { return $result; }
		$status = sanitize_key( (string) ( $result['status'] ?? '' ) );
		if ( '' === $status ) {
			return new \WP_Error( 'marr_support_invalid_status', '診断サーバーから受付状態を確認できませんでした。' );
		}
		$last['status'] = $status;
		$last['checked_at'] = gmdate( 'Y-m-d H:i:s' );
		if ( isset( $result['duplicate_count'] ) ) { $last['duplicate_count'] = max( 0, (int) $result['duplicate_count'] ); }
		if ( ! self::write_option_verified( self::OPTION_LAST, $last ) ) {
			return new \WP_Error( 'marr_support_status_save_failed', '受付状態は確認できましたが、このWordPressへ確認結果を保存・読み戻し確認できませんでした。' );
		}
		return $last;
	}

	/** @return array|\WP_Error */
	private static function ensure_client() {
		$client = self::client_record();
		if ( ! empty( $client ) ) { return $client; }

		$installation_id = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : self::uuid4();
		if ( ! self::valid_uuid4( $installation_id ) ) {
			return new \WP_Error( 'marr_support_installation_id_failed', '診断送信用の一時的な識別子を安全に作成できませんでした。送信していません。' );
		}
		$body = wp_json_encode( array(
			'protocol' => self::PROTOCOL,
			'installation_id' => $installation_id,
			'plugin_version' => defined( 'MARR_VERSION' ) ? (string) MARR_VERSION : '',
			'consent' => true,
		), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $body ) || '' === $body ) {
			return new \WP_Error( 'marr_support_register_encode_failed', '診断送信の初回登録情報を作成できませんでした。送信していません。' );
		}
		$response = wp_remote_post( self::API_BASE . '/register', array(
			'timeout' => 15,
			'redirection' => 0,
			'headers' => array( 'Content-Type' => 'application/json', 'Accept' => 'application/json' ),
			'body' => $body,
			'data_format' => 'body',
		) );
		$result = self::decode_response( $response, 'register' );
		if ( is_wp_error( $result ) ) { return $result; }
		$secret = (string) ( $result['client_secret'] ?? '' );
		if ( ! self::valid_b64url_secret( $secret ) ) {
			return new \WP_Error( 'marr_support_register_secret_invalid', '診断サーバーから安全な送信情報を受け取れなかったため、登録完了として扱いません。' );
		}
		$client = array(
			'installation_id' => $installation_id,
			'client_secret' => $secret,
			'protocol' => self::PROTOCOL,
			'registered_at' => gmdate( 'Y-m-d H:i:s' ),
		);
		if ( ! self::write_option_verified( self::OPTION_CLIENT, $client ) ) {
			return new \WP_Error( 'marr_support_client_save_failed', '診断送信の登録情報をこのWordPressへ保存・読み戻し確認できないため、診断は送信しません。' );
		}
		return $client;
	}

	/** @return array|\WP_Error */
	private static function signed_request( $method, $suffix, $body, array $client ) {
		$method = strtoupper( (string) $method );
		$path = '/api/v1/diagnostics' . (string) $suffix;
		$timestamp = (string) time();
		$nonce = self::b64url_encode( random_bytes( 18 ) );
		$secret = self::b64url_decode( (string) ( $client['client_secret'] ?? '' ) );
		if ( ! is_string( $secret ) || 32 !== strlen( $secret ) ) {
			return new \WP_Error( 'marr_support_client_secret_invalid', '診断送信用の保存情報を確認できません。新しい送信登録が必要です。' );
		}
		$canonical = $method . "\n" . $path . "\n" . $timestamp . "\n" . $nonce . "\n" . hash( 'sha256', (string) $body );
		$signature = hash_hmac( 'sha256', $canonical, $secret );
		$headers = array(
			'Accept' => 'application/json',
			'X-AED-Installation' => (string) $client['installation_id'],
			'X-AED-Timestamp' => $timestamp,
			'X-AED-Nonce' => $nonce,
			'X-AED-Signature' => $signature,
		);
		$url = self::API_BASE . (string) $suffix;
		if ( 'POST' === $method ) {
			$headers['Content-Type'] = 'application/json';
			$response = wp_remote_post( $url, array(
				'timeout' => 20,
				'redirection' => 0,
				'headers' => $headers,
				'body' => (string) $body,
				'data_format' => 'body',
			) );
		} else {
			$response = wp_remote_get( $url, array( 'timeout' => 15, 'redirection' => 0, 'headers' => $headers ) );
		}
		return self::decode_response( $response, 'request' );
	}

	/** @return array|\WP_Error */
	private static function decode_response( $response, $context ) {
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'marr_support_network_error', '診断サーバーへ接続できませんでした。記事や設定は変更していません。時間をおいて再度送信してください。' );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );
		$data = is_array( $data ) ? $data : array();
		if ( $code >= 200 && $code < 300 && ! empty( $data['ok'] ) ) { return $data; }
		$error = sanitize_key( (string) ( $data['error'] ?? '' ) );
		$mapped = array(
			'rate_limited' => array( 'marr_support_rate_limited', '短時間に診断送信が集中したため受付を一時制限しています。時間をおいて再度送信してください。' ),
			'sensitive_data_detected' => array( 'marr_support_sensitive_data', '秘密情報らしい文字列を検出したため、診断情報を送信していません。任意入力欄からAPIキーや認証情報を削除してください。' ),
			'unknown_installation' => array( 'marr_support_unknown_installation', '診断サーバーでこの送信元を確認できません。安全に再登録してから一度だけ再送します。' ),
			'signature_mismatch' => array( 'marr_support_signature_mismatch', '診断送信の署名を確認できません。安全に再登録してから一度だけ再送します。' ),
			'stale_request' => array( 'marr_support_clock_skew', 'サーバー時刻との差が大きいため診断送信を受け付けられません。WordPressサーバーの時刻設定を確認してください。' ),
			'replayed_request' => array( 'marr_support_replayed_request', '同じ診断リクエストの再送を検出したため重複受付していません。新しい送信操作を行ってください。' ),
			'not_found' => array( 'marr_support_receipt_not_found', 'この受付番号の状態を診断サーバーで確認できませんでした。' ),
			'installation_already_registered' => array( 'marr_support_registration_conflict', '診断送信の初回登録が重複しました。新しい識別子で再登録する必要があります。' ),
			'explicit_consent_required' => array( 'marr_support_consent_required', '明示的な送信操作を確認できないため診断サーバーは受付しませんでした。' ),
		);
		if ( isset( $mapped[ $error ] ) ) {
			return new \WP_Error( $mapped[ $error ][0], $mapped[ $error ][1], array( 'http_status' => $code, 'receiver_error' => $error, 'context' => $context ) );
		}
		return new \WP_Error( 'marr_support_receiver_error', '診断サーバーが受付を完了できませんでした。記事や設定は変更していません。時間をおいて再度送信してください。', array( 'http_status' => $code, 'receiver_error' => $error, 'context' => $context ) );
	}

	/** @return array */
	private static function client_record() {
		$client = get_option( self::OPTION_CLIENT, array() );
		if ( ! is_array( $client ) ) { return array(); }
		$id = (string) ( $client['installation_id'] ?? '' );
		$secret = (string) ( $client['client_secret'] ?? '' );
		if ( ! self::valid_uuid4( $id ) || ! self::valid_b64url_secret( $secret ) ) { return array(); }
		return array(
			'installation_id' => $id,
			'client_secret' => $secret,
			'protocol' => self::PROTOCOL,
			'registered_at' => sanitize_text_field( (string) ( $client['registered_at'] ?? '' ) ),
		);
	}

	private static function sanitize_note( $note ) {
		$note = is_string( $note ) ? wp_unslash( $note ) : '';
		$note = sanitize_textarea_field( $note );
		if ( strlen( $note ) > self::MAX_NOTE_BYTES ) {
			return new \WP_Error( 'marr_support_note_too_long', '症状メモは2,000バイト以内にしてください。診断情報は送信していません。' );
		}
		$patterns = array(
			'/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----/i',
			'/\bsk-[A-Za-z0-9_-]{20,}\b/',
			'/\bBearer\s+[A-Za-z0-9._~+\/-]{20,}\b/i',
			'/"private_key"\s*:/i',
			'/\bAIza[0-9A-Za-z_-]{30,}\b/',
			'/\bgh[pousr]_[A-Za-z0-9]{20,}\b/',
		);
		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, $note ) ) {
				return new \WP_Error( 'marr_support_sensitive_note', '任意入力欄にAPIキー・トークン・秘密鍵らしい文字列があります。削除してから送信してください。' );
			}
		}
		return $note;
	}


	/**
	 * Validate only screenshots explicitly supplied by the current form upload.
	 * This method never captures the screen, scans the media library, or searches
	 * the filesystem for images. The browser/user remains the sole attachment source.
	 *
	 * @return array|\WP_Error
	 */
	private static function sanitize_screenshots( $files ) {
		if ( ! is_array( $files ) || empty( $files ) ) { return array(); }

		$names = $files['name'] ?? array();
		$types = $files['type'] ?? array();
		$tmp_names = $files['tmp_name'] ?? array();
		$errors = $files['error'] ?? array();
		$sizes = $files['size'] ?? array();
		if ( ! is_array( $names ) ) {
			$names = array( $names );
			$types = array( $types );
			$tmp_names = array( $tmp_names );
			$errors = array( $errors );
			$sizes = array( $sizes );
		}
		foreach ( array( $names, $types, $tmp_names, $errors, $sizes ) as $values ) {
			if ( ! is_array( $values ) ) {
				return new \WP_Error( 'marr_support_screenshot_upload', 'スクリーンショットのアップロードを完了できませんでした。画像を選び直してください。' );
			}
		}

		$items = array();
		foreach ( $names as $i => $raw_name ) {
			if ( isset( $errors[ $i ] ) && ! is_scalar( $errors[ $i ] ) ) {
				return new \WP_Error( 'marr_support_screenshot_upload', 'スクリーンショットのアップロードを完了できませんでした。画像を選び直してください。' );
			}
			$error = isset( $errors[ $i ] ) ? (int) $errors[ $i ] : UPLOAD_ERR_NO_FILE;
			if ( UPLOAD_ERR_NO_FILE === $error ) { continue; }
			foreach ( array( $raw_name, $types[ $i ] ?? '', $tmp_names[ $i ] ?? '', $sizes[ $i ] ?? 0 ) as $value ) {
				if ( ! is_scalar( $value ) ) {
					return new \WP_Error( 'marr_support_screenshot_upload', 'スクリーンショットのアップロードを完了できませんでした。画像を選び直してください。' );
				}
			}
			$items[] = array(
				'name' => (string) $raw_name,
				'client_type' => isset( $types[ $i ] ) ? (string) $types[ $i ] : '',
				'tmp_name' => isset( $tmp_names[ $i ] ) ? (string) $tmp_names[ $i ] : '',
				'error' => $error,
				'client_size' => isset( $sizes[ $i ] ) ? (int) $sizes[ $i ] : 0,
			);
		}
		if ( count( $items ) > self::MAX_SCREENSHOTS ) {
			return new \WP_Error( 'marr_support_screenshot_count', 'スクリーンショットは3枚までです。画像を減らしてから送信してください。' );
		}

		$allowed = array(
			'png' => 'image/png',
			'jpg' => 'image/jpeg',
			'jpeg' => 'image/jpeg',
			'webp' => 'image/webp',
		);
		$total = 0;
		$out = array();
		foreach ( $items as $item ) {
			if ( UPLOAD_ERR_OK !== $item['error'] ) {
				return new \WP_Error( 'marr_support_screenshot_upload', 'スクリーンショットのアップロードを完了できませんでした。画像を選び直してください。' );
			}
			$tmp = $item['tmp_name'];
			if ( '' === $tmp || ! is_uploaded_file( $tmp ) || ! is_file( $tmp ) || ! is_readable( $tmp ) ) {
				return new \WP_Error( 'marr_support_screenshot_upload', 'スクリーンショットの一時ファイルを安全に確認できないため送信していません。' );
			}
			$actual_size = filesize( $tmp );
			if ( false === $actual_size || $actual_size < 1 || $actual_size > self::MAX_SCREENSHOT_BYTES ) {
				return new \WP_Error( 'marr_support_screenshot_size', 'スクリーンショットは1枚2MBまでです。画像サイズを確認してください。' );
			}
			$total += (int) $actual_size;
			if ( $total > self::MAX_SCREENSHOT_TOTAL_BYTES ) {
				return new \WP_Error( 'marr_support_screenshot_total_size', 'スクリーンショットの合計は5MBまでです。画像を減らしてください。' );
			}

			$name = function_exists( 'sanitize_file_name' ) ? sanitize_file_name( $item['name'] ) : preg_replace( '/[^A-Za-z0-9._-]+/', '-', basename( $item['name'] ) );
			$name = is_string( $name ) && '' !== $name ? $name : 'screenshot';
			$ext = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
			if ( ! isset( $allowed[ $ext ] ) ) {
				return new \WP_Error( 'marr_support_screenshot_extension', 'スクリーンショットはPNG・JPEG・WebPだけ送信できます。' );
			}

			$image_info = @getimagesize( $tmp );
			$actual_mime = is_array( $image_info ) && isset( $image_info['mime'] ) ? strtolower( (string) $image_info['mime'] ) : '';
			if ( '' === $actual_mime || ! in_array( $actual_mime, array_values( $allowed ), true ) ) {
				return new \WP_Error( 'marr_support_screenshot_mime', '画像の実データをPNG・JPEG・WebPとして確認できないため送信していません。' );
			}
			if ( $allowed[ $ext ] !== $actual_mime ) {
				return new \WP_Error( 'marr_support_screenshot_mime', '画像の拡張子と実際の形式が一致しないため送信していません。' );
			}
			if ( function_exists( 'wp_check_filetype_and_ext' ) ) {
				$checked = wp_check_filetype_and_ext( $tmp, $name, array( 'png' => 'image/png', 'jpg|jpeg|jpe' => 'image/jpeg', 'webp' => 'image/webp' ) );
				$checked_type = is_array( $checked ) ? (string) ( $checked['type'] ?? '' ) : '';
				if ( '' === $checked_type || $checked_type !== $actual_mime ) {
					return new \WP_Error( 'marr_support_screenshot_mime', 'WordPressが画像形式を確認できないため送信していません。' );
				}
			}

			$bytes = file_get_contents( $tmp );
			if ( ! is_string( $bytes ) || strlen( $bytes ) !== (int) $actual_size ) {
				return new \WP_Error( 'marr_support_screenshot_read', 'スクリーンショットを安全に読み取れないため送信していません。' );
			}
			$out[] = array(
				'name' => $name,
				'mime' => $actual_mime,
				'size' => (int) $actual_size,
				'sha256' => hash( 'sha256', $bytes ),
				'data_base64' => base64_encode( $bytes ),
			);
		}
		return $out;
	}

	private static function write_option_verified( $name, array $value ) {
		update_option( $name, $value, false );
		$stored = get_option( $name, null );
		if ( ! is_array( $stored ) ) { return false; }
		return hash_equals( hash( 'sha256', maybe_serialize( $value ) ), hash( 'sha256', maybe_serialize( $stored ) ) );
	}

	private static function delete_client_verified() {
		delete_option( self::OPTION_CLIENT );
		return false === get_option( self::OPTION_CLIENT, false );
	}

	private static function valid_uuid4( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value );
	}

	private static function uuid4() {
		$bytes = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		$hex = bin2hex( $bytes );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20, 12 );
	}

	private static function valid_b64url_secret( $value ) {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{40,64}$/', $value ) ) { return false; }
		$decoded = self::b64url_decode( $value );
		return is_string( $decoded ) && 32 === strlen( $decoded );
	}

	private static function b64url_encode( $value ) {
		return rtrim( strtr( base64_encode( (string) $value ), '+/', '-_' ), '=' );
	}

	private static function b64url_decode( $value ) {
		$value = strtr( (string) $value, '-_', '+/' );
		$padding = strlen( $value ) % 4;
		if ( $padding ) { $value .= str_repeat( '=', 4 - $padding ); }
		$decoded = base64_decode( $value, true );
		return is_string( $decoded ) ? $decoded : false;
	}

	private static function valid_receipt( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^AED-[0-9]{8}-[A-F0-9]{12}$/', $value );
	}
}
