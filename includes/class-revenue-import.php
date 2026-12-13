<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only-attribution revenue input for affiliate reports.
 *
 * This class never logs into an ASP and never writes to posts. It accepts a
 * small, normalized CSV prepared by the administrator, validates the complete
 * file first, then upserts rows into MARR's private analytics tables.
 */
final class Revenue_Import {
	const MAX_BYTES = 1048576; // 1 MiB.
	const MAX_ROWS  = 10000;
	const CURRENCY  = 'JPY';
	const STATUSES  = array( 'confirmed', 'pending', 'cancelled' );

	public static function date_ranges() {
		$days = max( 7, min( 90, (int) Settings::get( 'decision_lookback_days', 28 ) ) );
		$lag  = max( 2, min( 7, (int) Settings::get( 'decision_data_lag_days', 3 ) ) );
		$end  = new \DateTimeImmutable( 'now', Settings::site_timezone() );
		$end  = $end->modify( '-' . $lag . ' days' );
		$start = $end->modify( '-' . ( $days - 1 ) . ' days' );
		$prev_end = $start->modify( '-1 day' );
		$prev_start = $prev_end->modify( '-' . ( $days - 1 ) . ' days' );
		return array(
			'timezone' => Settings::site_timezone_label(),
			'current'  => array( 'start' => $start->format( 'Y-m-d' ), 'end' => $end->format( 'Y-m-d' ) ),
			'previous' => array( 'start' => $prev_start->format( 'Y-m-d' ), 'end' => $prev_end->format( 'Y-m-d' ) ),
		);
	}

	public static function import_uploaded( array $file, $source, $coverage_start, $coverage_end ) {
		$guard = DB::operational_guard();
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$source = self::normalize_source( $source );
		if ( $source === '' ) {
			return new \WP_Error( 'marr_revenue_source_invalid', '収益データの出典名を入力してください。英数字・ハイフン・アンダースコアだけを使用できます。' );
		}

		$coverage = self::validate_coverage( $coverage_start, $coverage_end );
		if ( is_wp_error( $coverage ) ) {
			return $coverage;
		}
		if ( ! isset( $file['tmp_name'], $file['error'], $file['size'], $file['name'] )
			|| ! is_string( $file['tmp_name'] )
			|| ! is_scalar( $file['error'] )
			|| ! is_scalar( $file['size'] )
			|| ! is_string( $file['name'] )
			|| $file['tmp_name'] === ''
			|| (int) $file['error'] !== UPLOAD_ERR_OK ) {
			return new \WP_Error( 'marr_revenue_upload_failed', 'CSVファイルを正常な単一HTTPアップロードとして受信できませんでした。' );
		}
		$size = (int) $file['size'];
		if ( $size < 1 || $size > self::MAX_BYTES ) {
			return new \WP_Error( 'marr_revenue_file_size', '収益CSVは1MB以下にしてください。' );
		}
		$name = $file['name'];
		if ( strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) !== 'csv' ) {
			return new \WP_Error( 'marr_revenue_file_type', '収益データはCSVファイルだけ受け付けます。' );
		}
		$path = (string) $file['tmp_name'];
		if ( function_exists( 'is_uploaded_file' ) && ! is_uploaded_file( $path ) ) {
			return new \WP_Error( 'marr_revenue_upload_origin_invalid', 'HTTPアップロードとして確認できないCSVは受け付けません。' );
		}
		if ( ! is_readable( $path ) ) {
			return new \WP_Error( 'marr_revenue_file_unreadable', 'アップロードしたCSVを読み取れません。' );
		}
		clearstatcache( true, $path );
		$actual_size = filesize( $path );
		if ( false === $actual_size || (int) $actual_size < 1 || (int) $actual_size > self::MAX_BYTES ) {
			return new \WP_Error( 'marr_revenue_file_size', 'サーバー上の実ファイルサイズを確認できないか、1MBを超えています。' );
		}

		$file_hash = hash_file( 'sha256', $path );
		if ( ! is_string( $file_hash ) || $file_hash === '' ) {
			return new \WP_Error( 'marr_revenue_hash_failed', 'CSVの整合性確認に失敗しました。' );
		}
		$lock_owner = wp_generate_uuid4();
		if ( ! DB::acquire_named_lock( 'marr_revenue_import_lock', $lock_owner, 300 ) ) {
			return new \WP_Error( 'marr_revenue_import_locked', '別の収益CSV取込が進行中です。完了後にもう一度実行してください。' );
		}
		$retain_lock = false;
		try {
			$existing = self::existing_import( $source, $file_hash );
			if ( is_wp_error( $existing ) ) {
				return $existing;
			}
			if ( $existing ) {
				return array(
					'duplicate' => true,
					'row_count' => (int) $existing['row_count'],
					'confirmed_rows' => (int) $existing['confirmed_rows'],
					'confirmed_amount' => (float) $existing['confirmed_amount'],
					'source' => $source,
					'coverage_start' => $coverage['start'],
					'coverage_end' => $coverage['end'],
				);
			}

			$parsed = self::parse_csv( $path, $source, $coverage );
			if ( is_wp_error( $parsed ) ) {
				return $parsed;
			}
			// A lost response may already have committed. Only a verified terminal
			// result permits release of the admission lease.
			$retain_lock = true;
			$result = self::persist( $source, $coverage, $file_hash, $parsed, $lock_owner );
			$data = is_wp_error( $result ) ? $result->get_error_data() : null;
			$retain_lock = is_wp_error( $result ) && is_array( $data ) && ! empty( $data['state_uncertain'] );
			return $result;
		} finally {
			if ( ! $retain_lock && ! DB::release_named_lock( 'marr_revenue_import_lock', $lock_owner ) ) {
				DB::event( 0, 'warning', 'revenue_import_lock_release_failed', '収益CSV取込ロックを正常に解放できませんでした。TTL失効まで新しい取込を停止します。' );
			}
		}
	}

	public static function snapshot( array $ranges ) {
		global $wpdb;
		$current  = isset( $ranges['current'] ) && is_array( $ranges['current'] ) ? $ranges['current'] : array();
		$previous = isset( $ranges['previous'] ) && is_array( $ranges['previous'] ) ? $ranges['previous'] : array();
		foreach ( array( $current, $previous ) as $range ) {
			if ( empty( $range['start'] ) || empty( $range['end'] ) ) {
				return array( 'posts' => array(), 'available' => false, 'last_imported_at' => '', 'ranges' => $ranges );
			}
		}
		$table = DB::table( 'revenue_external' );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, revenue_date, status, amount, currency, source, conversions
				 FROM %i
				 WHERE revenue_date BETWEEN %s AND %s",
				$table,
				$current['start'] < $previous['start'] ? $current['start'] : $previous['start'],
				$current['end'] > $previous['end'] ? $current['end'] : $previous['end']
			),
			ARRAY_A
		);
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return new \WP_Error( 'marr_revenue_snapshot_unreadable', '確定報酬データを読み取れないため、収益0円として意思決定しません。' );
		}
		$posts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$post_id = (int) $row['post_id'];
			$date    = (string) $row['revenue_date'];
			$bucket  = ( $date >= $current['start'] && $date <= $current['end'] ) ? 'current' : ( ( $date >= $previous['start'] && $date <= $previous['end'] ) ? 'previous' : '' );
			if ( $bucket === '' ) {
				continue;
			}
			if ( ! isset( $posts[ $post_id ] ) ) {
				$posts[ $post_id ] = self::empty_post_snapshot();
			}
			$status = (string) $row['status'];
			$amount = max( 0.0, (float) $row['amount'] );
			if ( $status === 'confirmed' ) {
				$posts[ $post_id ][ $bucket ]['confirmed_amount'] += $amount;
				$posts[ $post_id ][ $bucket ]['confirmed_rows']++;
				$posts[ $post_id ][ $bucket ]['conversions'] += max( 0, (int) $row['conversions'] );
			} elseif ( $status === 'pending' ) {
				$posts[ $post_id ][ $bucket ]['pending_amount'] += $amount;
				$posts[ $post_id ][ $bucket ]['pending_rows']++;
			}
			$source = sanitize_key( (string) $row['source'] );
			if ( $source !== '' ) {
				$posts[ $post_id ]['sources'][ $source ] = true;
			}
		}
		foreach ( $posts as &$post ) {
			$post['sources'] = array_keys( $post['sources'] );
		}
		unset( $post );

		$imports = DB::table( 'revenue_imports' );
		$last_raw = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(imported_at) FROM %i', $imports ) );
		if ( ! empty( $wpdb->last_error ) ) {
			return new \WP_Error( 'marr_revenue_import_state_unreadable', '確定報酬の取込状態を読み取れないため、未取込として意思決定しません。' );
		}
		$last = null === $last_raw ? '' : (string) $last_raw;
		return array(
			'posts' => $posts,
			'available' => ! empty( $last ),
			'last_imported_at' => $last,
			'ranges' => $ranges,
		);
	}

	public static function status() {
		global $wpdb;
		$table = DB::table( 'revenue_imports' );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT source, coverage_start, coverage_end, row_count, confirmed_rows, confirmed_amount, currency, imported_at FROM %i ORDER BY id DESC LIMIT 10', $table ), ARRAY_A );
		$read_ok = '' === $wpdb->last_error && is_array( $rows );
		$latest = is_array( $rows ) && ! empty( $rows ) ? $rows[0] : array();
		return array(
			'latest' => $read_ok ? $latest : array(),
			'recent' => $read_ok ? $rows : array(),
			'read_ok' => $read_ok,
			'error_code' => $read_ok ? '' : 'marr_revenue_status_unreadable',
		);
	}

	private static function normalize_source( $source ) {
		$source = strtolower( trim( (string) $source ) );
		$source = preg_replace( '/[^a-z0-9_-]+/', '-', $source );
		return substr( trim( (string) $source, '-' ), 0, 64 );
	}

	private static function validate_coverage( $start, $end ) {
		$start = trim( (string) $start );
		$end   = trim( (string) $end );
		if ( ! self::valid_date( $start ) || ! self::valid_date( $end ) || $start > $end ) {
			return new \WP_Error( 'marr_revenue_coverage_invalid', '対象期間はYYYY-MM-DD形式で、開始日が終了日以前になるよう指定してください。' );
		}
		$from = new \DateTimeImmutable( $start, Settings::site_timezone() );
		$to   = new \DateTimeImmutable( $end, Settings::site_timezone() );
		if ( (int) $from->diff( $to )->days > 366 ) {
			return new \WP_Error( 'marr_revenue_coverage_too_long', '1回の収益CSV対象期間は367日以内にしてください。' );
		}
		return array( 'start' => $start, 'end' => $end );
	}

	private static function valid_date( $date ) {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $date ) ) {
			return false;
		}
		$dt = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $date, Settings::site_timezone() );
		return $dt instanceof \DateTimeImmutable && $dt->format( 'Y-m-d' ) === $date;
	}

	private static function parse_csv( $path, $source, array $coverage ) {
		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- explicit reviewed exception: validated HTTP-upload temp CSV requires streaming fgetcsv semantics.
		if ( ! is_resource( $handle ) ) {
			return new \WP_Error( 'marr_revenue_csv_open_failed', 'CSVを開けません。' );
		}
		try {
			$header = fgetcsv( $handle );
			if ( ! is_array( $header ) ) {
				return new \WP_Error( 'marr_revenue_csv_header_missing', 'CSVのヘッダー行がありません。' );
			}
			$header[0] = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $header[0] );
			foreach ( $header as $value ) {
				if ( ! self::valid_utf8_cell( $value ) ) {
					return new \WP_Error( 'marr_revenue_csv_encoding', '収益CSVはUTF-8で保存してください。ヘッダーにUTF-8ではない文字またはNUL文字があります。' );
				}
			}
			$header = array_map( static function ( $value ) { return strtolower( trim( (string) $value ) ); }, $header );
			if ( count( $header ) !== count( array_unique( $header ) ) ) {
				return new \WP_Error( 'marr_revenue_csv_duplicate_columns', 'CSVヘッダーに同じ列名が複数あります。列名は重複させないでください。' );
			}
			$required = array( 'external_id', 'date', 'post_id_or_url', 'amount', 'status' );
			foreach ( $required as $column ) {
				if ( ! in_array( $column, $header, true ) ) {
					return new \WP_Error( 'marr_revenue_csv_columns', 'CSVには external_id,date,post_id_or_url,amount,status 列が必要です。clicks,conversions は任意です。' );
				}
			}
			$positions = array_flip( $header );
			$seen = array();
			$rows = array();
			$line = 1;
			while ( ( $values = fgetcsv( $handle ) ) !== false ) {
				++$line;
				if ( count( $values ) > count( $header ) ) {
					return new \WP_Error( 'marr_revenue_csv_too_many_columns', sprintf( '%d行目: ヘッダーより多い列があります。', (int) $line ) );
				}
				foreach ( $values as $value ) {
					if ( ! self::valid_utf8_cell( $value ) ) {
						return new \WP_Error( 'marr_revenue_csv_encoding', sprintf( '%d行目: UTF-8ではない文字またはNUL文字があります。', (int) $line ) );
					}
				}
				if ( count( $values ) === 1 && trim( (string) $values[0] ) === '' ) {
					continue;
				}
				if ( count( $rows ) >= self::MAX_ROWS ) {
					return new \WP_Error( 'marr_revenue_csv_too_many_rows', '収益CSVは1回1万行までです。' );
				}
				$row = array();
				foreach ( $positions as $column => $index ) {
					$row[ $column ] = array_key_exists( $index, $values ) ? trim( (string) $values[ $index ] ) : '';
				}
				$normalized = self::normalize_row( $row, $source, $coverage, $line );
				if ( is_wp_error( $normalized ) ) {
					return $normalized;
				}
				$key = $normalized['external_id'];
				if ( isset( $seen[ $key ] ) ) {
					return new \WP_Error( 'marr_revenue_duplicate_external_id', sprintf( 'CSV内でexternal_id「%s」が重複しています（%d行目）。', $key, $line ) );
				}
				$seen[ $key ] = true;
				$rows[] = $normalized;
			}
			return array( 'rows' => $rows );
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- explicit reviewed exception paired with the bounded read-only CSV stream above.
		}
	}

	private static function valid_utf8_cell( $value ) {
		$value = (string) $value;
		if ( false !== strpos( $value, "\0" ) ) {
			return false;
		}
		if ( function_exists( 'wp_is_valid_utf8' ) ) {
			return (bool) wp_is_valid_utf8( $value );
		}
		return 1 === preg_match( '//u', $value );
	}

	private static function normalize_row( array $row, $source, array $coverage, $line ) {
		$external_id = sanitize_text_field( (string) ( $row['external_id'] ?? '' ) );
		if ( $external_id === '' || strlen( $external_id ) > 191 ) {
			return new \WP_Error( 'marr_revenue_external_id_invalid', sprintf( '%d行目: external_idが空か長すぎます。', (int) $line ) );
		}
		$date = trim( (string) ( $row['date'] ?? '' ) );
		if ( ! self::valid_date( $date ) || $date < $coverage['start'] || $date > $coverage['end'] ) {
			return new \WP_Error( 'marr_revenue_date_invalid', sprintf( '%d行目: dateが不正か、指定した対象期間外です。', (int) $line ) );
		}
		$status = strtolower( trim( (string) ( $row['status'] ?? '' ) ) );
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return new \WP_Error( 'marr_revenue_status_invalid', sprintf( '%d行目: statusはconfirmed / pending / cancelled のいずれかにしてください。', (int) $line ) );
		}
		$amount = self::normalize_amount( $row['amount'] ?? '' );
		if ( is_wp_error( $amount ) ) {
			return new \WP_Error( 'marr_revenue_amount_invalid', sprintf( '%d行目: %s', (int) $line, $amount->get_error_message() ) );
		}
		$post_id = self::resolve_post( (string) ( $row['post_id_or_url'] ?? '' ) );
		if ( is_wp_error( $post_id ) ) {
			return new \WP_Error( $post_id->get_error_code(), sprintf( '%d行目: %s', (int) $line, $post_id->get_error_message() ) );
		}
		$clicks = self::nonnegative_int( $row['clicks'] ?? '' );
		$conversions = self::nonnegative_int( $row['conversions'] ?? '' );
		if ( is_wp_error( $clicks ) || is_wp_error( $conversions ) ) {
			return new \WP_Error( 'marr_revenue_count_invalid', sprintf( '%d行目: clicks / conversions は空欄または0以上の整数にしてください。', (int) $line ) );
		}
		$url = get_permalink( $post_id );
		return array(
			'source' => $source,
			'external_id' => $external_id,
			'revenue_date' => $date,
			'post_id' => (int) $post_id,
			'canonical_url' => $url ? esc_url_raw( $url ) : '',
			'status' => $status,
			'amount' => round( (float) $amount, 2 ),
			'currency' => self::CURRENCY,
			'clicks' => (int) $clicks,
			'conversions' => (int) $conversions,
		);
	}

	private static function resolve_post( $value ) {
		$value = trim( (string) $value );
		$post_id = ctype_digit( $value ) ? (int) $value : 0;
		if ( ! $post_id && filter_var( $value, FILTER_VALIDATE_URL ) ) {
			$host = strtolower( (string) wp_parse_url( $value, PHP_URL_HOST ) );
			$expected = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
			if ( $host !== $expected ) {
				return new \WP_Error( 'marr_revenue_url_host_invalid', 'post_id_or_urlはこのサイトの記事URLだけを指定できます。' );
			}
			$post_id = (int) url_to_postid( $value );
			if ( ! $post_id ) {
				$target_path = self::path_key( wp_parse_url( $value, PHP_URL_PATH ) );
				foreach ( Corpus::active_records( 'post' ) as $record ) {
					if ( self::path_key( wp_parse_url( (string) $record['canonical_url'], PHP_URL_PATH ) ) === $target_path ) {
						$post_id = (int) $record['post_id'];
						break;
					}
				}
			}
		}
		$post = $post_id ? get_post( $post_id ) : null;
		if ( ! $post instanceof \WP_Post || $post->post_type !== 'post' || $post->post_status !== 'publish' ) {
			return new \WP_Error( 'marr_revenue_post_invalid', 'post_id_or_urlから公開中の投稿記事を特定できません。' );
		}
		return (int) $post_id;
	}

	private static function path_key( $path ) {
		$path = preg_replace( '/[?#].*$/', '', trim( (string) $path ) );
		if ( $path === '' ) {
			return '';
		}
		if ( $path[0] !== '/' ) {
			$path = '/' . $path;
		}
		return strtolower( untrailingslashit( $path ) ?: '/' );
	}

	private static function normalize_amount( $value ) {
		$value = str_replace( array( ',', '¥', '￥' ), '', trim( (string) $value ) );
		if ( ! preg_match( '/^\d{1,13}(?:\.\d{1,2})?$/', $value ) ) {
			return new \WP_Error( 'marr_revenue_amount_invalid', 'amountは0以上・整数部13桁以内・小数2桁以内の通常表記にしてください。指数表記は使用できません。' );
		}
		return (float) $value;
	}

	private static function nonnegative_int( $value ) {
		$value = trim( (string) $value );
		if ( $value === '' ) {
			return 0;
		}
		if ( ! preg_match( '/^\d+$/', $value ) ) {
			return new \WP_Error( 'marr_revenue_integer_invalid', '0以上の整数ではありません。' );
		}
		$normalized = ltrim( $value, '0' );
		if ( $normalized === '' ) {
			return 0;
		}
		$max = '4294967295'; // MySQL INT UNSIGNED upper bound.
		if ( strlen( $normalized ) > strlen( $max ) || ( strlen( $normalized ) === strlen( $max ) && strcmp( $normalized, $max ) > 0 ) ) {
			return new \WP_Error( 'marr_revenue_integer_invalid', 'clicks / conversions が保存可能な上限を超えています。' );
		}
		return (int) $normalized;
	}

	private static function persist( $source, array $coverage, $file_hash, array $parsed, $lock_owner ) {
		return \MARR\Rebuild\Database\RunSession::execute( static function () use ( $source, $coverage, $file_hash, $parsed, $lock_owner ) {
			return self::persist_on_owned_session( $source, $coverage, $file_hash, $parsed, $lock_owner );
		} );
	}

	private static function persist_on_owned_session( $source, array $coverage, $file_hash, array $parsed, $lock_owner ) {
		global $wpdb;
		$rows_table = DB::table( 'revenue_external' );
		$imports_table = DB::table( 'revenue_imports' );
		$rows = isset( $parsed['rows'] ) && is_array( $parsed['rows'] ) ? $parsed['rows'] : array();
		$confirmed_rows = 0;
		$confirmed_amount = 0.0;
		$now = DB::now_mysql();

		$engine_status = DB::transaction_engine_status( array( 'revenue_external', 'revenue_imports' ) );
		if ( empty( $engine_status['ok'] ) ) {
			return new \WP_Error( 'marr_revenue_transaction_engine', '収益取込テーブルがInnoDBではないため、安全な取込を開始しません。' );
		}
		$options_engine = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $wpdb->options ) ), ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $options_engine ) || (string) ( $options_engine['Name'] ?? '' ) !== $wpdb->options || 'innodb' !== strtolower( (string) ( $options_engine['Engine'] ?? '' ) ) ) {
			return new \WP_Error( 'marr_revenue_transaction_engine', '収益取込テーブルがInnoDBではないため、安全な取込を開始しません。' );
		}
		$transaction_started = false;
		$uncertain = false;
		try {
			if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() || false === $wpdb->query( 'START TRANSACTION' ) || '' !== $wpdb->last_error ) {
				$uncertain = true;
				throw new \RuntimeException( '収益CSV取込のトランザクションを開始できません。' );
			}
			$transaction_started = true;
			if ( false === $wpdb->query( 'SAVEPOINT marr_revenue_import_tx' ) || '' !== $wpdb->last_error ) { $uncertain = true; throw new \RuntimeException( '収益取込のトランザクション状態を固定できません。' ); }
			$locked = $wpdb->get_row( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s FOR UPDATE', $wpdb->options, 'marr_revenue_import_lock' ), ARRAY_A );
			if ( '' !== $wpdb->last_error || ! is_array( $locked ) ) { throw new \RuntimeException( '収益取込ロックを読み取れません。' ); }
			$lease = maybe_unserialize( (string) ( $locked['option_value'] ?? '' ) );
			if ( ! is_array( $lease ) || (string) ( $lease['owner'] ?? '' ) !== $lock_owner || (int) ( $lease['fence'] ?? 0 ) < 1 || (int) ( $lease['expires_at'] ?? 0 ) <= time() ) { throw new \RuntimeException( '収益取込ロックの所有関係を確認できません。' ); }
			$seen = array();
			foreach ( $rows as $row ) {
				$external_id = (string) $row['external_id'];
				if ( isset( $seen[ $external_id ] ) ) {
					throw new \RuntimeException( '収益CSV内のexternal_idが重複しているため、取込を取り消しました。' );
				}
				$seen[ $external_id ] = true;
				// Match using the unique key's real collation, then require exact
				// identity bytes. Case/accent variants must not replace another ID.
				$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT id,source,external_id FROM %i WHERE source = %s AND external_id = %s LIMIT 1 FOR UPDATE', $rows_table, $source, $external_id ), ARRAY_A );
				if ( '' !== $wpdb->last_error || ( null !== $existing && ( ! is_array( $existing ) || empty( $existing['id'] ) || ! isset( $existing['source'], $existing['external_id'] ) ) ) ) {
					throw new \RuntimeException( '収益明細の既存IDを読み取れないため、取込を取り消しました。' );
				}
				if ( is_array( $existing ) && ( (string) $existing['source'] !== (string) $source || (string) $existing['external_id'] !== $external_id ) ) {
					throw new \RuntimeException( 'データベースで同一と判定される別のexternal_idがあるため、取込を取り消しました。出典とexternal_idを確認してください。' );
				}
				if ( $row['status'] === 'confirmed' ) {
					++$confirmed_rows;
					$confirmed_amount += (float) $row['amount'];
				}
				$raw_hash = hash( 'sha256', wp_json_encode( $row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
				$write = array(
					'source' => $source,
					'external_id' => $row['external_id'],
					'revenue_date' => $row['revenue_date'],
					'post_id' => $row['post_id'],
					'canonical_url' => $row['canonical_url'],
					'status' => $row['status'],
					'amount' => $row['amount'],
					'currency' => self::CURRENCY,
					'clicks' => $row['clicks'],
					'conversions' => $row['conversions'],
					'raw_hash' => $raw_hash,
					'imported_at' => $now,
				);
				$formats = array( '%s', '%s', '%s', '%d', '%s', '%s', '%f', '%s', '%d', '%d', '%s', '%s' );
				// A concurrent absent-key insert must fail its unique constraint,
				// never delete the other identity as REPLACE would.
				$ok = is_array( $existing )
					? $wpdb->update( $rows_table, $write, array( 'id' => (int) $existing['id'] ), $formats, array( '%d' ) )
					: $wpdb->insert( $rows_table, $write, $formats );
				if ( false === $ok || '' !== $wpdb->last_error ) {
					throw new \RuntimeException( '収益明細を保存できませんでした。' );
				}
			}
			$ok = $wpdb->insert(
				$imports_table,
				array(
					'source' => $source,
					'coverage_start' => $coverage['start'],
					'coverage_end' => $coverage['end'],
					'row_count' => count( $rows ),
					'confirmed_rows' => $confirmed_rows,
					'confirmed_amount' => round( $confirmed_amount, 2 ),
					'currency' => self::CURRENCY,
					'file_hash' => $file_hash,
					'imported_at' => $now,
				),
				array( '%s', '%s', '%s', '%d', '%d', '%f', '%s', '%s', '%s' )
			);
			if ( false === $ok || '' !== $wpdb->last_error ) {
				throw new \RuntimeException( '収益CSVの取込履歴を保存できませんでした。' );
			}
			$current = DB::named_lock_token( 'marr_revenue_import_lock', $lock_owner );
			if ( ! is_array( $current ) || (int) $current['fence'] !== (int) $lease['fence'] || (int) $current['expires_at'] <= time() || ! \MARR\Rebuild\Database\RunSession::isCurrent() ) { throw new \RuntimeException( '収益取込ロックの現在状態を確認できません。' ); }
			if ( false === $wpdb->query( 'RELEASE SAVEPOINT marr_revenue_import_tx' ) || '' !== $wpdb->last_error ) { $uncertain = true; throw new \RuntimeException( '収益取込のトランザクション状態を確認できません。' ); }
			$uncertain = true;
			if ( false === $wpdb->query( 'COMMIT' ) || '' !== $wpdb->last_error ) {
				throw new \RuntimeException( '収益CSV取込のトランザクションを確定できません。' );
			}
			$transaction_started = false;
			$uncertain = false;
		} catch ( \Throwable $e ) {
			if ( $transaction_started && ! $uncertain ) {
				try {
					if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() || false === $wpdb->query( 'ROLLBACK TO SAVEPOINT marr_revenue_import_tx' ) || '' !== $wpdb->last_error || false === $wpdb->query( 'ROLLBACK' ) || '' !== $wpdb->last_error ) { $uncertain = true; }
				} catch ( \Throwable $rollback_error ) { $uncertain = true; }
			}
			if ( $uncertain ) { return new \WP_Error( 'marr_revenue_persist_uncertain', '収益CSVの保存結果を確認できません。同じファイルを再送せず、現在の明細と取込履歴を確認してください。', array( 'state_uncertain'=>true, 'do_not_retry'=>true ) ); }
			return new \WP_Error( 'marr_revenue_persist_failed', $e->getMessage() );
		}
		Decision::invalidate( '外部収益CSVを更新したため、統合意思決定を再計算します。' );
		DB::event( 0, 'info', 'revenue_import', sprintf( '外部収益CSV取込: %s %d行', $source, count( $rows ) ), array( 'coverage' => $coverage, 'confirmed_rows' => $confirmed_rows, 'confirmed_amount' => round( $confirmed_amount, 2 ) ) );
		return array(
			'duplicate' => false,
			'row_count' => count( $rows ),
			'confirmed_rows' => $confirmed_rows,
			'confirmed_amount' => round( $confirmed_amount, 2 ),
			'source' => $source,
			'coverage_start' => $coverage['start'],
			'coverage_end' => $coverage['end'],
		);
	}

	private static function existing_import( $source, $file_hash ) {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE source = %s AND file_hash = %s LIMIT 1', DB::table( 'revenue_imports' ), $source, $file_hash ),
			ARRAY_A
		);
		$read_ok = '' === $wpdb->last_error;
		if ( $read_ok && null === $row ) {
			return null;
		}
		if ( $read_ok && is_array( $row ) ) {
			foreach ( array( 'row_count', 'confirmed_rows', 'confirmed_amount' ) as $field ) {
				if ( ! isset( $row[ $field ] ) || ! is_numeric( $row[ $field ] ) || ! is_finite( (float) $row[ $field ] ) ) {
					$read_ok = false;
					break;
				}
			}
			if ( $read_ok ) {
				return $row;
			}
		}
		return new \WP_Error( 'marr_revenue_import_lookup_unreadable', __( '収益CSVの取込履歴を確認できないため、取込を停止しました。Diagnosticsでデータベースの状態を確認してください。', 'editorial-task-advisor' ) );
	}

	private static function empty_post_snapshot() {
		return array(
			'current' => array( 'confirmed_amount' => 0.0, 'pending_amount' => 0.0, 'confirmed_rows' => 0, 'pending_rows' => 0, 'conversions' => 0 ),
			'previous' => array( 'confirmed_amount' => 0.0, 'pending_amount' => 0.0, 'confirmed_rows' => 0, 'pending_rows' => 0, 'conversions' => 0 ),
			'sources' => array(),
		);
	}
}
