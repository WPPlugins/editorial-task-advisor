<?php
namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * English presentation boundary for plugin-owned diagnostic/runtime values.
 *
 * The legacy whole-page translator intentionally preserves unknown Japanese to
 * avoid rewriting user-authored content. Diagnostic/preflight values are not
 * user content, so this class gives them a code-aware English fail-closed
 * fallback. That prevents mixed-language technical screens without mutating
 * stored state, provider data, or WordPress' global locale.
 */
final class Admin_Diagnostic_Localization {
	private static function english_selected() {
		return class_exists( __NAMESPACE__ . '\\Admin_UI_Localization' )
			&& Admin_UI_Localization::english_selected();
	}

	private static function has_japanese( $text ) {
		return (bool) preg_match( '/[ぁ-んァ-ヶ一-龠]/u', (string) $text );
	}

	private static function translate_known( $text ) {
		$text = (string) $text;
		if ( '' === $text ) { return $text; }
		if ( ! self::english_selected() ) { return self::localized_japanese( $text ); }
		return class_exists( __NAMESPACE__ . '\\Admin_Legacy_Translator' )
			? Admin_Legacy_Translator::translate_plugin_value( $text )
			: $text;
	}

	public static function check_label( $code, $label ) {
		$label = (string) $label;
		if ( ! self::english_selected() ) { return self::localized_japanese( $label ); }
		$translated = self::translate_known( $label );
		if ( ! self::has_japanese( $translated ) ) { return $translated; }
		$labels = array(
			'host' => 'Site URL',
			'https' => 'Secure connection (HTTPS)',
			'wordpress' => 'WordPress',
			'php' => 'Server PHP',
			'mbstring' => 'Text processing (mbstring)',
			'swell' => 'Article editor compatibility',
			'work_copy' => 'Review-draft workspace',
			'seo_metadata' => 'SEO metadata storage',
			'new_article_yoast' => 'New-article SEO metadata storage',
			'pro_entitlement' => 'Pro entitlement',
			'api_key' => 'AI connection key (OpenAI)',
			'paid_api_emergency_stop' => 'Paid AI processing stop setting',
			'image_renderer' => 'Cover-image generation environment',
			'persistent_font_registered' => 'Cover-image font registration',
			'persistent_font_fingerprint' => 'Cover-image font integrity',
			'persistent_font_readable' => 'Cover-image font readability',
			'font' => 'Cover-image text rendering',
			'cover_staging' => 'Cover-image temporary storage',
			'worker' => 'Review draft',
			'product_edition' => 'Product edition',
			'templates' => 'Article layout adapter',
			'database_schema' => 'Plugin data storage',
			'run_state_integrity' => 'Active-process records',
			'budget_ledger_integrity' => 'Cost records',
			'relational_integrity' => 'Process-record integrity',
			'wp_cron_tick' => 'Daily automatic check: next schedule',
			'corpus' => 'Site article data',
			'google_openssl' => 'Secure Google connection capability',
			'google_credentials' => 'Google data read connection',
			'gsc_site' => 'Google Search Console connection target',
			'gsc_scope' => 'Google Search Console site scope',
			'ga4_property' => 'Google Analytics connection target',
			'decision_freshness' => 'Site improvement data freshness',
			'internal_links_compat' => 'Internal-link compatibility',
			'new_article_internal_links' => 'New-article internal-link environment',
			'pricing' => 'AI pricing baseline',
			'pricing_verified' => 'AI pricing information',
			'budgets' => 'AI cost safety settings',
			'notification_email' => 'Notification email',
			'wp_cron_fallback' => 'Daily automatic check: schedule status',
			'pending_cap' => 'Awaiting-review limit',
		);
		$code = sanitize_key( (string) $code );
		return isset( $labels[ $code ] ) ? $labels[ $code ] : 'Technical check';
	}

	public static function check_detail( $code, $ok, $detail ) {
		$detail = (string) $detail;
		if ( ! self::english_selected() ) { return self::localized_japanese( $detail ); }
		$code = sanitize_key( (string) $code );
		$ok = (bool) $ok;

		$ok_details = array(
			'work_copy' => 'The private Editorial Task Advisor review workspace is available.',
			'pro_entitlement' => 'An active Pro entitlement was confirmed. New draft and image generation can start.',
			'api_key' => 'Configured on the server.',
			'paid_api_emergency_stop' => 'OFF',
			'image_renderer' => 'Cover-image generation is available.',
			'persistent_font_registered' => 'Registration information is present.',
			'persistent_font_fingerprint' => 'The registered file matches the saved fingerprint.',
			'persistent_font_readable' => 'The registered font file is readable.',
			'font' => 'Text rendering is available.',
			'cover_staging' => 'Private temporary cover-image storage is available.',
			'database_schema' => 'The current DB schema, required tables, columns, unique indexes, and transactional storage were verified.',
			'run_state_integrity' => 'Active-process records were verified with no unresolved state mismatch.',
			'budget_ledger_integrity' => 'The append-only budget ledger and Run estimates are consistent.',
			'relational_integrity' => 'Run, artifact, completed-ledger, and new-article references are consistent.',
			'google_openssl' => 'Secure Google connection capability is available.',
			'gsc_scope' => 'The configured Search Console property covers the whole site.',
			'decision_freshness' => "Today's recommendation uses current site-improvement data.",
			'pricing' => 'Configured in the plugin.',
			'pricing_verified' => 'The AI pricing information used for estimates is current.',
			'budgets' => 'The monthly AI budget is configured.',
			'wp_cron_fallback' => 'Verified the five-minute fallback schedule.',
		);
		$bad_details = array(
			'pro_entitlement' => 'Pro entitlement needs review before starting a new paid generation.',
			'api_key' => 'The OpenAI connection key is not configured.',
			'paid_api_emergency_stop' => 'ON: new paid text and image generation stops before provider requests are sent.',
			'image_renderer' => 'The server image-processing environment needs review before creating cover images.',
			'persistent_font_registered' => 'The cover-image font registration needs review.',
			'persistent_font_fingerprint' => 'The registered cover-image font does not match the saved fingerprint.',
			'persistent_font_readable' => 'The registered cover-image font cannot be read.',
			'font' => 'The cover-image text-rendering environment needs review.',
			'cover_staging' => 'The private temporary cover-image storage location needs review.',
			'database_schema' => 'The plugin data schema needs review before new generation starts.',
			'run_state_integrity' => 'Process-state records need review. Do not blindly retry the same operation.',
			'budget_ledger_integrity' => 'Cost-record integrity needs review. Paid generation remains stopped.',
			'relational_integrity' => 'Related process records are inconsistent and need review.',
			'corpus' => 'Incomplete',
			'google_openssl' => 'The secure Google connection capability is unavailable on this server.',
			'gsc_scope' => 'Select the Domain or HTTPS root URL-prefix property that covers this WordPress site.',
			'decision_freshness' => "Data for today's recommendation is missing or stale. Wait for the daily automatic check or refresh the recommendation from Today.",
			'pricing' => 'The AI pricing baseline could not be read. Check the latest Editorial Task Advisor plugin version.',
			'pricing_verified' => 'AI pricing information is out of date. Paid generation is paused until verified pricing is current.',
			'budgets' => 'The monthly AI budget needs review before paid generation can start.',
			'wp_cron_fallback' => 'The five-minute fallback schedule could not be verified.',
		);
		$prefer_code_detail = array(
			'pro_entitlement', 'api_key', 'paid_api_emergency_stop', 'image_renderer',
			'persistent_font_registered', 'persistent_font_fingerprint', 'persistent_font_readable',
			'font', 'cover_staging', 'run_state_integrity', 'budget_ledger_integrity',
			'relational_integrity', 'google_openssl', 'gsc_scope', 'decision_freshness',
			'pricing', 'budgets', 'wp_cron_fallback'
		);
		if ( in_array( $code, $prefer_code_detail, true ) ) {
			if ( $ok && isset( $ok_details[ $code ] ) ) { return $ok_details[ $code ]; }
			if ( ! $ok && isset( $bad_details[ $code ] ) ) { return $bad_details[ $code ]; }
		}

		$translated = self::system_text( $detail );
		if ( ! self::has_japanese( $translated ) ) { return $translated; }
		if ( $ok && isset( $ok_details[ $code ] ) ) { return $ok_details[ $code ]; }
		if ( ! $ok && isset( $bad_details[ $code ] ) ) { return $bad_details[ $code ]; }

		if ( ! $ok && class_exists( __NAMESPACE__ . '\\Error_Catalog' ) ) {
			$guide = Error_Catalog::guidance( $code );
			$next = trim( (string) ( $guide['next'] ?? '' ) );
			if ( '' !== $next && ! self::has_japanese( $next ) ) { return $next; }
		}
		return $ok ? 'Verified.' : 'Needs review. Open Technical Information and review this check before retrying.';
	}

	public static function system_text( $text, $fallback = '' ) {
		$text = (string) $text;
		if ( '' === $text ) { return $text; }
		if ( ! self::english_selected() ) { return self::localized_japanese( $text ); }

		// Prefer whole-value rules before the legacy fragment map. This prevents
		// composites such as "参考約..." or Search Console readiness text from
		// becoming syntactically English but malformed through partial replacement.
		$exact = array(
			'未設定' => 'Not configured',
			'確認中' => 'Checking',
			'待機中' => 'Idle',
			'正常' => 'Healthy',
			'停止疑い' => 'May be stalled',
			'エラー連続' => 'Repeated errors',
			'要確認' => 'Needs review',
			'進行中のAI処理はありません。' => 'No AI processing is currently in progress.',
			'AI編集部が自動管理' => 'Managed automatically by Editorial Task Advisor',
			'Google未接続・手動運転' => 'Google disconnected · manual operation',
			'設定した時刻以降に、サイトを確認して今日のおすすめタスクを更新します。' => "After the configured time, check the site and refresh today's recommended task.",
			'必要な時に手動でおすすめを更新する状態です。' => 'Recommendations are refreshed manually when needed.',
			'上限に達すると新しい生成を停止します。' => 'New generation stops when the limit is reached.',
			'新しい文章・画像の生成は開始しません。' => 'New text and image generation is paused.',
			'事前確認と予算確認を通過した時だけ始めます。' => 'Starts only after preflight and budget checks pass.',
			'費用記録を確認できないため、有料生成を停止します。' => 'Paid generation is stopped because cost records could not be verified.',
		);
		if ( isset( $exact[ $text ] ) ) { return $exact[ $text ]; }

		$patterns = array(
			'/^準備完了（必要な(\d+)日分を取得済み）$/u' => static function ( $m ) { return sprintf( 'Ready (all %d required days collected)', (int) $m[1] ); },
			'/^準備中（必要な(\d+)日分のうち(\d+)日分を取得）$/u' => static function ( $m ) { return sprintf( 'Preparing (%d of %d required days collected)', (int) $m[2], (int) $m[1] ); },
			'/^参考約¥([0-9,]+) \/ ¥([0-9,]+)$/u' => static function ( $m ) { return sprintf( 'Approx. ¥%s / ¥%s', $m[1], $m[2] ); },
			'/^最終起動から約(\d+)分$/u' => static function ( $m ) { return sprintf( '%d minutes since the last run', (int) $m[1] ); },
			'/^スケジューラーは起動していますがエラーが(\d+)回連続しています。$/u' => static function ( $m ) { return sprintf( 'The scheduler is running, but %d consecutive errors have occurred.', (int) $m[1] ); },
			'/^公開記事\s*(\d+)件\s*\/\s*固定ページ\s*(\d+)件\s*\/\s*合計\s*(\d+)件を確認済み$/u' => static function ( $m ) { return sprintf( 'Checked %d published posts / %d pages / %d total', (int) $m[1], (int) $m[2], (int) $m[3] ); },
			'/^active\s*(\d+)件・未解決停止\s*(\d+)件・未知status\s*(\d+)件・未知実行種別\s*(\d+)件・終端不整合\s*(\d+)件・実行ID不整合\s*(\d+)件・stage不整合\s*(\d+)件$/u' => static function ( $m ) { return sprintf( 'active %d / unresolved stopped %d / unknown status %d / unknown execution type %d / terminal mismatches %d / execution-ID mismatches %d / stage mismatches %d', ...array_map( 'intval', array_slice( $m, 1 ) ) ); },
			'/^Run状態が競合または不整合です。active\s*(\d+)件・未解決停止\s*(\d+)件・未知status\s*(\d+)件・未知実行種別\s*(\d+)件・終端不整合\s*(\d+)件・実行ID不整合\s*(\d+)件・stage不整合\s*(\d+)件。自動処理を停止し、DB状態を確認してください。$/u' => static function ( $m ) { return sprintf( 'Process-state records are conflicting or inconsistent. active %d / unresolved stopped %d / unknown status %d / unknown execution type %d / terminal mismatches %d / execution-ID mismatches %d / stage mismatches %d. Stop automatic processing and review the database state.', ...array_map( 'intval', array_slice( $m, 1 ) ) ); },
			'/^DB v([^・]+)・必須(\d+)テーブル\/全必須列\/一意索引確認済み・トランザクション対象InnoDB$/u' => static function ( $m ) { return sprintf( 'DB v%s / %d required tables / all required columns and unique indexes verified / transactional tables use InnoDB', $m[1], (int) $m[2] ); },
			'/^費用見積に使うOpenAI料金情報は\s*(.+?)\s*に確認済みです。$/u' => static function ( $m ) { return 'OpenAI pricing information used for cost estimates was verified on ' . $m[1] . '.'; },
			'/^(\d+)\/(\d+)（削除済み・無効化済み等の古い台帳\s*(\d+)件は上限から除外）$/u' => static function ( $m ) { return sprintf( '%d/%d (%d stale records excluded from the limit)', (int) $m[1], (int) $m[2], (int) $m[3] ); },
			'/^指定タイトル:\s*(.*)$/u' => static function ( $m ) { return 'Specified title: ' . $m[1]; },
		);
		foreach ( $patterns as $regex => $handler ) {
			if ( preg_match( $regex, $text, $m ) ) { return (string) $handler( $m ); }
		}

		$translated = self::translate_known( $text );
		if ( ! self::has_japanese( $translated ) ) { return self::normalize_english_punctuation( $translated ); }

		$fallback = trim( (string) $fallback );
		return '' !== $fallback ? $fallback : $text;
	}

	/**
	 * Exact English catalog translation for a recorded failure detail.
	 *
	 * null means unknown, even when fragment substitution could remove every
	 * Japanese character. Keep the general system_text renderer unchanged;
	 * failure evidence uses this narrower boundary without guessing its source.
	 */
	public static function verified_failure_text( $text ) {
		if ( ! self::english_selected() ) { return null; }
		$text = (string) $text;
		$catalog = Admin_UI_Localization::catalog( 'en_US' );
		if ( array_key_exists( $text, $catalog ) ) { return (string) $catalog[ $text ]; }
		// A product error may already have passed through __(). Recognize only
		// a complete catalog value; unknown ASCII and partial matches stay unknown.
		return in_array( $text, $catalog, true ) ? $text : null;
	}

	public static function user_content_aware_text( $text ) {
		$text = (string) $text;
		if ( ! self::english_selected() ) { return self::localized_japanese( $text ); }
		if ( preg_match( '/^指定タイトル:\s*(.*)$/u', $text, $m ) ) { return 'Specified title: ' . $m[1]; }
		$translated = self::translate_known( $text );
		return $translated;
	}

	public static function english_date_format() {
		return self::english_selected() ? 'M j, Y g:i A' : 'Y年n月j日 G:i';
	}

	public static function format_gmt_datetime( $gmt ) {
		$gmt = trim( (string) $gmt );
		if ( '' === $gmt ) { return ''; }
		$format = self::english_selected()
			? self::english_date_format()
			: 'Y年n月j日 G:i';
		return function_exists( 'get_date_from_gmt' ) ? (string) get_date_from_gmt( $gmt, $format ) : $gmt;
	}

	private static function localized_japanese( $text ) {
		return class_exists( __NAMESPACE__ . '\\Admin_Legacy_Translator' ) ? Admin_Legacy_Translator::translate_plugin_value( (string) $text ) : (string) $text;
	}

	private static function normalize_english_punctuation( $text ) {
		return str_replace( array( '。', '：' ), array( '. ', ': ' ), (string) $text );
	}
}
