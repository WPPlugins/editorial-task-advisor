<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Commercial edition / entitlement boundary.
 *
 * This class is deliberately Free-safe: it must remain in the WordPress.org
 * package after Freemius strips every premium-only runtime file.
 */
final class Commercial {
	const CONTRACT_VERSION = 'commercial-entitlement-v1';
	const PRODUCT_SLUG = 'ai-editorial-desk-for-wp';
	const TEXT_DOMAIN = 'editorial-task-advisor';
	const SDK_REQUIRED_VERSION = '2.13.4';

	/** Edition facts for the standalone directory package. */
	public static function premium_code_present() { return false; }
	public static function build_channel() { return MARR_BUILD_CHANNEL; }
	public static function is_engineering() { return false; }
	public static function is_free_code() { return true; }

	/**
	 * Return the Freemius SDK instance without assuming the accessor name that the
	 * Developer Dashboard will generate later. The final integration patch may set
	 * MARR_FREEMIUS_ACCESSOR to that generated function name.
	 */
	public static function sdk() {
		$injected = apply_filters( 'marr_freemius_sdk_instance', null );
		if ( is_object( $injected ) ) {
			return $injected;
		}
		if ( defined( 'MARR_FREEMIUS_ACCESSOR' ) ) {
			$accessor = (string) MARR_FREEMIUS_ACCESSOR;
			if ( $accessor !== '' && function_exists( $accessor ) ) {
				$instance = call_user_func( $accessor );
				return is_object( $instance ) ? $instance : null;
			}
		}
		return null;
	}

	public static function entitlement_state() {
		return array( 'code'=>'free', 'label'=>'Free', 'tone'=>'neutral', 'can_generate'=>false );
	}

	/**
	 * Product-owned localized pricing landing page. The Freemius SDK pricing
	 * link is redirected here through its documented product-scoped filter.
	 * No numeric commercial price is stored in this URL or in this class.
	 */
	public static function pricing_landing_url() {
		if ( ! function_exists( 'admin_url' ) ) {
			return '';
		}
		return (string) admin_url( 'admin.php?page=marr-rewriter&marr_view=plans#marr-plans' );
	}

	public static function filter_pricing_url( $url ) {
		$landing = self::pricing_landing_url();
		return $landing !== '' ? $landing : $url;
	}

	/** Register only documented Freemius customization hooks; vendor stays untouched. */
	public static function register_sales_hooks() {
		$sdk = self::sdk();
		if ( ! is_object( $sdk ) || ! method_exists( $sdk, 'add_filter' ) ) {
			return false;
		}
		try {
			$sdk->add_filter( 'pricing_url', array( __CLASS__, 'filter_pricing_url' ) );
			return true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Purchase handoff uses Freemius' checkout URL directly so overriding the
	 * SDK pricing-page link cannot create a loop back to our localized page.
	 */
	public static function upgrade_url() {
		$sdk = self::sdk();
		if ( ! is_object( $sdk ) ) {
			return '';
		}
		if ( method_exists( $sdk, 'checkout_url' ) ) {
			try {
				$url = (string) $sdk->checkout_url();
				if ( $url !== '' ) {
					return $url;
				}
			} catch ( \Throwable $e ) {}
		}
		// Compatibility fallback for injected/older test doubles. If the SDK
		// applies our pricing_url filter, fail closed instead of linking in a loop.
		if ( method_exists( $sdk, 'get_upgrade_url' ) ) {
			try {
				$url = (string) $sdk->get_upgrade_url();
				$landing = self::pricing_landing_url();
				return ( $url !== '' && ( $landing === '' || $url !== $landing ) ) ? $url : '';
			} catch ( \Throwable $e ) {}
		}
		return '';
	}

	/** Japanese buyers are warned before leaving the localized product UI. */
	public static function checkout_language_notice() {
		$locale = function_exists( 'get_user_locale' ) ? (string) get_user_locale() : ( function_exists( 'get_locale' ) ? (string) get_locale() : '' );
		if ( 0 !== strpos( $locale, 'ja' ) ) {
			return '';
		}
		return __( '次の購入・支払い画面はFreemiusが提供します。日本語に対応していない部分は英語で表示される場合があります。', 'editorial-task-advisor' );
	}

	public static function account_url() {
		$sdk = self::sdk();
		if ( is_object( $sdk ) && method_exists( $sdk, 'get_account_url' ) ) {
			try {
				$url = (string) $sdk->get_account_url();
				return $url !== '' ? $url : '';
			} catch ( \Throwable $e ) {}
		}
		return '';
	}

	/** Free-safe scheduled recommendation path. No paid AI class is required. */
	public static function recommendation_tick() {
		if ( ! (int) Settings::get( 'enabled', 0 ) ) {
			return null;
		}
		$now_site = new \DateTimeImmutable( 'now', Settings::site_timezone() );
		$date_key = $now_site->format( 'Y-m-d' );
		$run_minutes = Settings::automatic_start_minutes();
		$now_minutes = (int) $now_site->format( 'G' ) * 60 + (int) $now_site->format( 'i' );
		if ( $now_minutes < $run_minutes ) {
			return null;
		}
		$current = Daily_Brief::for_today();
		if ( ! empty( $current ) ) {
			return array( 'status'=>'recommendation_current', 'action'=>(string)($current['action']??'none'), 'date_key'=>$date_key );
		}
		$synchronized = Corpus::sync();
		if ( empty( $synchronized['complete'] ) ) {
			return new \WP_Error( 'marr_corpus_sync_failed', 'サイト全体の記事情報を最後まで更新できないため、今日のおすすめを確定しません。' );
		}
		$record = Decision::auto_selection_enabled() ? Selector::select() : null;
		$brief = Daily_Brief::decide( $record, true );
		if ( is_wp_error( $brief ) ) {
			return $brief;
		}
		$daily_action = (string) ( $brief['action'] ?? 'none' );
		DB::event( 0, 'info', 'daily_editor_free_recommendation', 'Freeの自動チェックで今日のおすすめタスクを更新しました。原稿生成は開始していません。', array( 'date_key'=>$date_key, 'action'=>$daily_action, 'post_id'=>(int)($brief['post_id']??0) ) );
		return array( 'status'=>'recommendation_ready', 'action'=>$daily_action, 'date_key'=>$date_key );
	}
}
