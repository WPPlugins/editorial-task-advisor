<?php
namespace MARR;
/** Reused audited domain normalization rules, separated from new persistence/orchestration. */
if (!defined('ABSPATH')) { exit; }
trait SettingsValidationRules {
	private static function normalize_input( array $raw, array $provided_keys ) {
		// Validate supplied property fields before coercion, cache invalidation or writes.
		foreach ( array( 'gsc_site_url', 'ga4_property_id' ) as $property_key ) {
			if ( in_array( $property_key, $provided_keys, true ) && isset( $raw[ $property_key ] ) && ! is_scalar( $raw[ $property_key ] ) ) {
				return new \WP_Error( 'marr_settings_google_input_invalid', 'Google連携設定を保存しませんでした。Search ConsoleプロパティとGA4プロパティIDは、それぞれ1つの値で入力してください。画面を再読み込みして保存し直してください。以前の設定は保持しています。' );
			}
		}
		if ( in_array( 'notification_email', $provided_keys, true ) && isset( $raw['notification_email'] ) && ! is_scalar( $raw['notification_email'] ) ) {
			return new \WP_Error( 'marr_settings_notification_email_input_invalid', '通知先メールアドレスの入力形式を確認できません。画面を再読み込みし、メールアドレスを1件入力して保存し直してください。以前の設定は保持しています。' );
		}
		$current = self::all();
		$clean   = $current;
		if ( in_array( 'article_presentation', $provided_keys, true ) ) {
			$presentation = null === ( $raw['article_presentation'] ?? null ) ? null : Content_Rules::presentation_input( $raw['article_presentation'], true );
			if ( is_wp_error( $presentation ) ) { return $presentation; }
			$clean['article_presentation'] = $presentation;
		}

		$clean['enabled']              = empty( $raw['enabled'] ) ? 0 : 1;
		if ( array_key_exists( 'paid_generation_enabled', $raw ) ) {
			// Positive UI: checked means generation is allowed. Internally the historical
			// fail-safe flag remains inverted so paid code paths keep their tested contract.
			$clean['emergency_paid_api_stop'] = empty( $raw['paid_generation_enabled'] ) ? 1 : 0;
		} elseif ( array_key_exists( 'emergency_paid_api_stop', $raw ) ) {
			$clean['emergency_paid_api_stop'] = empty( $raw['emergency_paid_api_stop'] ) ? 0 : 1;
		} else {
			$clean['emergency_paid_api_stop'] = (int) $current['emergency_paid_api_stop'];
		}
		// Product behavior: keep WP-Cron as an automatic fallback. The operator no
		// longer has to understand or maintain this implementation detail.
		$clean['use_wp_cron_fallback'] = 1;
		$clean['trial_budget_active']  = empty( $raw['trial_budget_active'] ) ? 0 : 1;
		if ( array_key_exists( 'market_data_external_enabled', $raw ) ) {
			$clean['market_data_external_enabled'] = empty( $raw['market_data_external_enabled'] ) ? 0 : 1;
		} else {
			$clean['market_data_external_enabled'] = (int) ( $current['market_data_external_enabled'] ?? 0 );
		}
		// Search/access analysis is product-managed. Operators decide whether the
		// editor may act automatically, not whether its internal recommendation
		// engine exists. The managed state is finalized after Google settings below.
		// Existing-post internal-link automation is intentionally omitted from the
		// normal product UI. Generated drafts may still use read-only internal-link
		// context, but this plugin will not autonomously add links to published posts.
		$clean['internal_links_observation_enabled'] = 0;
		$clean['internal_links_auto_apply_enabled'] = 0;
		$clean['internal_links_url_inspection_enabled'] = 0;
		$clean['source_server_link_check_enabled'] = empty( $raw['source_server_link_check_enabled'] ) ? 0 : 1;
		if ( array_key_exists( 'mcp_external_ai_enabled', $raw ) ) {
			$clean['mcp_external_ai_enabled'] = empty( $raw['mcp_external_ai_enabled'] ) ? 0 : 1;
		} else {
			$clean['mcp_external_ai_enabled'] = (int) ( $current['mcp_external_ai_enabled'] ?? 0 );
		}
		$run_time = isset( $raw['run_time_local'] ) ? trim( sanitize_text_field( wp_unslash( $raw['run_time_local'] ) ) ) : (string) ( $current['run_time_local'] ?? '' );
		if ( ! preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $run_time ) ) {
			$legacy_hour = self::bounded_int( $raw, 'run_hour_jst', 0, 23, (int) ( $current['run_hour_jst'] ?? 6 ) );
			$run_time = sprintf( '%02d:00', $legacy_hour );
		}
		$clean['run_time_local'] = $run_time;
		$clean['run_hour_jst'] = (int) substr( $run_time, 0, 2 ); // Legacy readback only.
		// Free settings forms omit this field. Keep that selection without changing
		// the established normalization of an explicitly supplied value (even null).
		$worker_fallback = array_key_exists( 'worker_user_id', $raw ) ? 0 : (int) ( $current['worker_user_id'] ?? 0 );
		$clean['worker_user_id']       = self::bounded_int( $raw, 'worker_user_id', 0, PHP_INT_MAX, $worker_fallback );
		$clean['pending_cap']          = self::bounded_int( $raw, 'pending_cap', 1, 30, 7 );
		$clean['minimum_months']       = self::bounded_int( $raw, 'minimum_months', 1, 24, 5 );
		$clean['max_output_tokens']    = self::bounded_int( $raw, 'max_output_tokens', 8000, 100000, 40000 );
		$clean['max_web_search_calls'] = self::bounded_int( $raw, 'max_web_search_calls', 1, 30, 10 );
		$clean['max_image_attempts']   = self::bounded_int( $raw, 'max_image_attempts', 1, 3, 2 );
		$clean['decision_lookback_days'] = self::bounded_int( $raw, 'decision_lookback_days', 7, 90, (int) ( $current['decision_lookback_days'] ?? 28 ) );
		$clean['decision_data_lag_days'] = self::bounded_int( $raw, 'decision_data_lag_days', 2, 7, (int) ( $current['decision_data_lag_days'] ?? 3 ) );
		$clean['decision_max_age_days']  = self::bounded_int( $raw, 'decision_max_age_days', 1, 30, (int) ( $current['decision_max_age_days'] ?? 8 ) );
		$clean['opportunity_min_impressions'] = self::bounded_int( $raw, 'opportunity_min_impressions', 10, 10000, (int) ( $current['opportunity_min_impressions'] ?? 50 ) );
		$clean['opportunity_query_cap'] = self::bounded_int( $raw, 'opportunity_query_cap', 50, 2000, (int) ( $current['opportunity_query_cap'] ?? 500 ) );
		$clean['gsc_detail_days_per_tick'] = self::bounded_int( $raw, 'gsc_detail_days_per_tick', 1, 14, (int) ( $current['gsc_detail_days_per_tick'] ?? 4 ) );
		$clean['internal_links_per_run_limit'] = self::bounded_int( $raw, 'internal_links_per_run_limit', 1, 3, 1 );
		$clean['internal_links_daily_limit'] = self::bounded_int( $raw, 'internal_links_daily_limit', 1, 10, 2 );
		$clean['internal_links_recent_days'] = self::bounded_int( $raw, 'internal_links_recent_days', 1, 45, 14 );
		$clean['internal_links_inspection_per_run'] = self::bounded_int( $raw, 'internal_links_inspection_per_run', 1, 5, 3 );
		$clean['internal_links_min_confidence'] = number_format( self::bounded_float( $raw, 'internal_links_min_confidence', 0.70, 0.99, 0.85 ), 3, '.', '' );

		$models = array( 'gpt-5.6-sol', 'gpt-5.6-terra', 'gpt-5.6-luna' );
		$model  = isset( $raw['text_model'] ) ? sanitize_text_field( wp_unslash( $raw['text_model'] ) ) : '';
		$clean['text_model'] = in_array( $model, $models, true ) ? $model : 'gpt-5.6-sol';

		$efforts = array( 'low', 'medium', 'high', 'xhigh', 'max' );
		$effort  = isset( $raw['reasoning_effort'] ) ? sanitize_key( wp_unslash( $raw['reasoning_effort'] ) ) : '';
		$clean['reasoning_effort'] = in_array( $effort, $efforts, true ) ? $effort : 'high';

		$qualities = array( 'low', 'medium', 'high' );
		$quality   = isset( $raw['image_quality'] ) ? sanitize_key( wp_unslash( $raw['image_quality'] ) ) : '';
		$clean['image_quality'] = in_array( $quality, $qualities, true ) ? $quality : 'medium';
		$clean['image_model']   = 'gpt-image-2';

		// Operators choose a familiar display/input currency; enforcement remains USD.
		// When JPY is selected, the entered limits are converted once at save time using
		// the current display FX rate. Runtime budget checks never depend on the FX feed.
		$invalid_budget = static function () {
			return new \WP_Error( 'marr_settings_budget_invalid', '予算の入力を確認できないため、設定を保存しません。通貨はJPYまたはUSD、金額は0以上の通常の10進数（小数6桁以内）で入力してください。符号・指数表記・桁区切り・上限を超える金額は使えません。以前の設定は保持しています。' );
		};
		$provided = array_fill_keys( $provided_keys, true );
		$currency = strtoupper( (string) ( $current['budget_display_currency'] ?? 'JPY' ) );
		if ( isset( $provided['budget_display_currency'] ) ) {
			if ( ! isset( $raw['budget_display_currency'] ) || ! is_string( $raw['budget_display_currency'] ) ) { return $invalid_budget(); }
			$currency = strtoupper( trim( $raw['budget_display_currency'] ) );
			if ( ! in_array( $currency, array( 'JPY', 'USD' ), true ) ) { return $invalid_budget(); }
		}
		$clean['budget_display_currency'] = in_array( $currency, array( 'JPY', 'USD' ), true ) ? $currency : 'JPY';
		$primary_fields = array(
			'monthly_budget_primary' => array( 'target' => 'monthly_budget_usd', 'max_usd' => 10000.0 ),
			'trial_budget_primary'   => array( 'target' => 'trial_budget_usd', 'max_usd' => 10000.0 ),
		);
		$money_limits = array( 'per_run_budget_usd' => 1000.0, 'monthly_budget_usd' => 10000.0, 'trial_budget_usd' => 10000.0 );
		$money_values = array();
		foreach ( array_merge( array_keys( $primary_fields ), array_keys( $money_limits ) ) as $field ) {
			if ( ! isset( $provided[ $field ] ) ) { continue; }
			$max_value = isset( $primary_fields[ $field ] ) ? ( 'JPY' === $clean['budget_display_currency'] ? PHP_FLOAT_MAX : $primary_fields[ $field ]['max_usd'] ) : $money_limits[ $field ];
			$value = self::normalize_money_value( $raw[ $field ] ?? null, $max_value );
			if ( '' === $value ) { return $invalid_budget(); }
			$money_values[ $field ] = $value;
		}
		$fx_rate = max( 1.0, (float) ( $current['budget_jpy_per_usd'] ?? 160.0 ) );
		if ( 'JPY' === $clean['budget_display_currency'] && class_exists( __NAMESPACE__ . '\\Market_Data' ) ) {
			$fx_state = Market_Data::usd_jpy();
			$fx_rate = max( 1.0, (float) ( $fx_state['rate'] ?? $fx_rate ) );
		}
		if ( 'JPY' === $clean['budget_display_currency'] && array_intersect_key( $money_values, $primary_fields ) && ! is_finite( $fx_rate ) ) {
			return new \WP_Error( 'marr_settings_budget_fx_invalid', '予算の換算レートを安全な有限値として確認できないため、設定を保存しません。画面を再読み込みし、解消しない場合は「技術情報」の診断結果を確認してください。以前の設定は保持しています。' );
		}
		$clean['budget_jpy_per_usd'] = number_format( $fx_rate, 4, '.', '' );
		$used_primary = false;
		foreach ( $primary_fields as $input => $spec ) {
			if ( ! isset( $money_values[ $input ] ) ) { continue; }
			$used_primary = true;
			$value = $money_values[ $input ];
			if ( 'JPY' === $clean['budget_display_currency'] ) {
				if ( '' === self::normalize_money_value( $value, $spec['max_usd'] * $fx_rate ) ) { return $invalid_budget(); }
				$value = number_format( (float) $value / $fx_rate, 4, '.', '' );
			}
			$value = self::normalize_money_value( $value, $spec['max_usd'] );
			if ( '' === $value ) { return $invalid_budget(); }
			$clean[ $spec['target'] ] = $value;
		}
		if ( ! $used_primary ) {
			foreach ( $money_limits as $field => $max_value ) {
				if ( isset( $money_values[ $field ] ) ) { $clean[ $field ] = $money_values[ $field ]; }
			}
		}
		if ( class_exists( __NAMESPACE__ . '\\Pricing_Catalog' ) ) {
			$clean = Pricing_Catalog::apply_to_array( $clean );
		}
		if ( class_exists( __NAMESPACE__ . '\\Budget_Policy' ) ) {
			$clean['per_run_budget_usd'] = number_format( Budget_Policy::managed_per_run_cap_usd( $clean ), 6, '.', '' );
		}

		$email = isset( $raw['notification_email'] ) ? sanitize_email( wp_unslash( $raw['notification_email'] ) ) : (string) ( $current['notification_email'] ?? '' );
		$clean['notification_email'] = is_email( $email ) ? $email : '';
		$clean['template_source_post_id'] = self::bounded_int( $raw, 'template_source_post_id', 0, PHP_INT_MAX, (int) ( $current['template_source_post_id'] ?? 0 ) );
		$faq_page_id = array_key_exists( 'faq_page_id', $raw ) ? (int) wp_unslash( $raw['faq_page_id'] ) : (int) ( $current['faq_page_id'] ?? 0 );
		if ( $faq_page_id < -1 ) { $faq_page_id = -1; }
		if ( $faq_page_id > 0 ) {
			$page = get_post( $faq_page_id );
			if ( ! $page || 'page' !== (string) $page->post_type || 'publish' !== (string) $page->post_status ) {
				return new \WP_Error( 'marr_faq_page_invalid', 'FAQ導線に選んだ固定ページを公開ページとして確認できません。別のページを選ぶか、自動検出・使わないを選んでください。' );
			}
		}
		$clean['faq_page_id'] = $faq_page_id;
		$content_language_mode = isset( $raw['content_language_mode'] ) ? sanitize_text_field( wp_unslash( $raw['content_language_mode'] ) ) : (string) ( $current['content_language_mode'] ?? 'auto' );
		$clean['content_language_mode'] = class_exists( __NAMESPACE__ . '\Language_Registry' ) ? Language_Registry::normalize_mode( $content_language_mode ) : 'auto';
		$content_language_custom = isset( $raw['content_language_custom'] ) ? sanitize_text_field( wp_unslash( $raw['content_language_custom'] ) ) : (string) ( $current['content_language_custom'] ?? '' );
		if ( class_exists( __NAMESPACE__ . '\Language_Registry' ) ) {
			$content_language_custom = Language_Registry::normalize_custom( $content_language_custom );
		}
		if ( 'custom' === $clean['content_language_mode'] && '' === $content_language_custom ) {
			return new \WP_Error( 'marr_content_language_invalid', '記事の言語コードを確認できません。例: ar、hi、nl-NL、sw のような言語コードを入力してください。' );
		}
		$clean['content_language_custom'] = $content_language_custom;
		$rule_modes = array( 'auto', 'always', 'never' );
		$faq_mode = isset( $raw['article_faq_mode'] ) ? sanitize_key( wp_unslash( $raw['article_faq_mode'] ) ) : (string) ( $current['article_faq_mode'] ?? 'auto' );
		$clean['article_faq_mode'] = in_array( $faq_mode, $rule_modes, true ) ? $faq_mode : 'auto';
		$reference_mode = isset( $raw['reference_links_mode'] ) ? sanitize_key( wp_unslash( $raw['reference_links_mode'] ) ) : (string) ( $current['reference_links_mode'] ?? 'auto' );
		$clean['reference_links_mode'] = in_array( $reference_mode, $rule_modes, true ) ? $reference_mode : 'auto';
		foreach ( array( 'research_source_rules', 'reference_display_rules' ) as $rule_key ) {
			$rule_value = isset( $raw[ $rule_key ] ) ? sanitize_textarea_field( $raw[ $rule_key ] ) : (string) ( $current[ $rule_key ] ?? '' );
			$clean[ $rule_key ] = function_exists( 'mb_substr' ) ? mb_substr( $rule_value, 0, 6000, 'UTF-8' ) : substr( $rule_value, 0, 6000 );
		}
		$custom_editorial_rules = isset( $raw['custom_editorial_rules'] ) ? sanitize_textarea_field( $raw['custom_editorial_rules'] ) : (string) ( $current['custom_editorial_rules'] ?? '' );
		$clean['custom_editorial_rules'] = function_exists( 'mb_substr' ) ? mb_substr( $custom_editorial_rules, 0, 6000, 'UTF-8' ) : substr( $custom_editorial_rules, 0, 6000 );
		$editorial_context_keys = array( 'editorial_site_purpose', 'editorial_audience', 'editorial_operator_background', 'editorial_site_history', 'editorial_reader_outcome', 'editorial_values_promises', 'editorial_never_do', 'editorial_seo_ai_search_stance', 'editorial_monetization_stance' );
		foreach ( $editorial_context_keys as $editorial_key ) {
			$editorial_value = isset( $raw[ $editorial_key ] ) ? sanitize_textarea_field( $raw[ $editorial_key ] ) : (string) ( $current[ $editorial_key ] ?? '' );
			$clean[ $editorial_key ] = function_exists( 'mb_substr' ) ? mb_substr( $editorial_value, 0, 4000, 'UTF-8' ) : substr( $editorial_value, 0, 4000 );
		}
		// Confirmation metadata is not editable through normal settings forms.
		$clean['editorial_understanding_confirmed_signature'] = (string) ( $current['editorial_understanding_confirmed_signature'] ?? '' );
		$clean['editorial_understanding_confirmed_at'] = (string) ( $current['editorial_understanding_confirmed_at'] ?? '' );
		$clean['internal_link_presentation'] = class_exists( __NAMESPACE__ . '\\Internal_Link_Presentation' ) ? Internal_Link_Presentation::sanitize_mode( $raw['internal_link_presentation'] ?? ( $current['internal_link_presentation'] ?? 'auto' ) ) : 'auto';
		$custom_cover_rules = isset( $raw['custom_cover_rules'] ) ? sanitize_textarea_field( $raw['custom_cover_rules'] ) : (string) ( $current['custom_cover_rules'] ?? '' );
		$clean['custom_cover_rules'] = function_exists( 'mb_substr' ) ? mb_substr( $custom_cover_rules, 0, 4000, 'UTF-8' ) : substr( $custom_cover_rules, 0, 4000 );

		// The main settings form omits connection fields; only supplied values edit them.
		$gsc_site_changed = false;
		if ( array_key_exists( 'gsc_site_url', $raw ) ) {
			$gsc_site_url = self::normalize_gsc_setting( $raw['gsc_site_url'] ?? '' );
			if ( is_wp_error( $gsc_site_url ) ) { return $gsc_site_url; }
			$clean['gsc_site_url'] = $gsc_site_url;
			$gsc_site_changed = (string) $clean['gsc_site_url'] !== (string) $current['gsc_site_url'];
		}
		if ( in_array( 'ga4_property_id', $provided_keys, true ) ) {
			$ga4_property_id = trim( (string) ( $raw['ga4_property_id'] ?? '' ), ' ' );
			if ( '' !== $ga4_property_id && ( 1 !== preg_match( '/\A[0-9]{1,32}\z/', $ga4_property_id ) || '' === ltrim( $ga4_property_id, '0' ) ) ) {
				return new \WP_Error( 'marr_settings_ga4_property_invalid', __( 'GA4の数値のプロパティIDを1件だけ入力してください。接続先を解除する場合は空欄にしてください。以前の設定は保持しています。', 'editorial-task-advisor' ) );
			}
			$clean['ga4_property_id'] = $ga4_property_id;
		}
		$managed_decision = self::managed_decision_state( $clean );
		$clean['decision_engine_enabled'] = $managed_decision;
		$clean['decision_auto_selection_enabled'] = $managed_decision;

		if ( ! empty( $clean['internal_links_auto_apply_enabled'] ) ) {
			$compat_ok = false;
			if ( class_exists( __NAMESPACE__ . '\\Internal_Links' ) ) {
				$preflight = Internal_Links::preflight_status();
				$compat_ok = is_array( $preflight ) && ! empty( $preflight['ok'] );
			}
			if ( ! $compat_ok ) {
				$clean['internal_links_auto_apply_enabled'] = 0;
			}
		}

		return array( $current, $clean, $gsc_site_changed, self::decision_inputs_changed( $current, $clean ) );
	}

	/** Validate a complete Search Console property; malformed values must not clear existing settings. */
	private static function normalize_gsc_setting( $value ) {
		$invalid = static function() {
			return new \WP_Error( 'marr_settings_gsc_property_invalid', __( 'Search Consoleプロパティの形式を確認できません。以前の設定は保持しています。', 'editorial-task-advisor' ) );
		};
		if ( ! is_string( $value ) ) { return $invalid(); }
		$value = trim( $value );
		if ( '' === $value ) { return ''; }
		if ( strlen( $value ) > 255 || preg_match( '/[\x00-\x20\x7f]/', $value ) ) { return $invalid(); }
		if ( 0 === stripos( $value, 'sc-domain:' ) ) {
			$domain = strtolower( substr( $value, strlen( 'sc-domain:' ) ) );
			if ( '.' === substr( $domain, -1 ) ) { $domain = substr( $domain, 0, -1 ); }
			if ( false === strpos( $domain, '.' ) || filter_var( $domain, FILTER_VALIDATE_IP )
				|| ! filter_var( $domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) ) {
				return $invalid();
			}
			return 'sc-domain:' . $domain;
		}
		$url = esc_url_raw( $value, array( 'http', 'https' ) );
		$parts = wp_parse_url( $url );
		if ( '' === $url || ! is_array( $parts ) || empty( $parts['host'] )
			|| ! in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] )
			|| ! filter_var( $parts['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) ) {
			return $invalid();
		}
		return $url;
	}

	private static function normalize_money_value( $value, $max_value ) {
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) { return ''; }
		if ( is_float( $value ) && ! is_finite( $value ) ) { return ''; }
		$value = trim( (string) $value );
		if ( '' === $value || ! preg_match( '/^(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,6})?$/', $value ) ) {
			return '';
		}
		$number = (float) $value;
		$max    = max( 0.0, (float) $max_value );
		if ( ! is_finite( $number ) || $number < 0 || $number > $max ) {
			return '';
		}
		return number_format( $number, 6, '.', '' );
	}

	private static function decision_inputs_changed( array $current, array $clean ) {
		$keys = array(
			'decision_engine_enabled',
			'gsc_site_url',
			'ga4_property_id',
			'decision_lookback_days',
			'decision_data_lag_days',
			'opportunity_min_impressions',
			'opportunity_query_cap',
		);
		foreach ( $keys as $key ) {
			if ( (string) ( $current[ $key ] ?? '' ) !== (string) ( $clean[ $key ] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	private static function bounded_float( array $raw, $key, $min, $max, $fallback ) {
		$value = isset( $raw[ $key ] ) ? (float) $raw[ $key ] : (float) $fallback;
		if ( ! is_finite( $value ) ) {
			$value = (float) $fallback;
		}
		return max( (float) $min, min( (float) $max, $value ) );
	}

	private static function bounded_int( array $raw, $key, $min, $max, $fallback ) {
		$value = isset( $raw[ $key ] ) ? (int) $raw[ $key ] : $fallback;
		return max( $min, min( $max, $value ) );
	}
}
