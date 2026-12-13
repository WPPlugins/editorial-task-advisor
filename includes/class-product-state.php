<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Product-state migration layer for non-table WordPress state.
 *
 * DB::maybe_upgrade() owns MARR tables. This class owns the pieces that live
 * outside those tables: the dedicated worker role, product-managed setting
 * semantics, stale daily UI state, and a durable product-state version marker.
 * Every migration is idempotent and verified by readback before the marker is
 * advanced. Operational hooks stay closed when this layer cannot prove success.
 */
final class Product_State {
	const OPTION = 'marr_product_state_version';
	const REPORT_OPTION = 'marr_product_state_report';
	const VERSION = 5;

	public static function maybe_upgrade() {
		$current = max( 0, (int) get_option( self::OPTION, 0 ) );
		$report = array(
			'from' => $current,
			'to' => self::VERSION,
			'role_reconciled' => false,
			'settings_normalized' => false,
			'daily_state_reset' => false,
			'schedule_migrated' => false,
			'automation_policy_reset' => false,
			'budget_policy_migrated' => false,
			'obsolete_setting_keys_removed' => 0,
			'completed_at_utc' => '',
		);

		// The role is a MARR-owned namespace. Reconcile it even after the version
		// marker is current so a stale capability added by an older release or a
		// third-party role editor cannot force the site owner to repair it manually.
		$role = self::reconcile_worker_role();
		if ( is_wp_error( $role ) ) {
			return $role;
		}
		$report['role_reconciled'] = true;
		// A current marker already proves the migration completed. Keep its
		// original report and timestamp; role reconciliation above still runs.
		// Missing legacy reports are diagnostic data, not a new migration.
		if ( self::VERSION === $current ) {
			return true;
		}

		if ( $current < 1 ) {
			$normalized = self::normalize_settings();
			if ( is_wp_error( $normalized ) ) {
				return $normalized;
			}
			$report['settings_normalized'] = ! empty( $normalized['changed'] );
			if ( ! empty( $normalized['changed'] ) ) {
				// A setup_required daily brief created under the old two-switch model
				// must not survive the migration. The deterministic decision snapshot
				// itself may remain valid; only the day-level instruction/cache resets.
				delete_option( 'marr_daily_brief' );
				delete_transient( 'marr_decision_scheduler_freshness' );
				$report['daily_state_reset'] = true;
			}
		}

		if ( $current < 2 ) {
			$migrated = self::migrate_schedule_time();
			if ( is_wp_error( $migrated ) ) {
				return $migrated;
			}
			$report['schedule_migrated'] = ! empty( $migrated['changed'] );
		}

		if ( $current < 3 ) {
			// 0.7.0 changes scheduled operation from automatic paid generation to
			// recommendation-only. Old day-level/defer state must not carry the
			// previous meaning across the upgrade. Active pre-send legacy Runs are
			// handled separately by Runner and require explicit human approval.
			if ( ! self::delete_verified_option( 'marr_daily_brief' ) || ! self::delete_verified_option( 'marr_auto_defer' ) ) {
				return new \WP_Error( 'marr_product_automation_policy_reset', '旧自動運営の状態を新しい「提案まで自動」方針へ安全に移行できないため、定期確認を開始しません。' );
			}
			delete_transient( 'marr_decision_scheduler_freshness' );
			$report['automation_policy_reset'] = true;
			$report['daily_state_reset'] = true;
		}


		if ( $current < 4 ) {
			$raw_settings = get_option( Settings::OPTION, array() );
			$raw_settings = is_array( $raw_settings ) ? wp_parse_args( $raw_settings, Settings::defaults() ) : Settings::defaults();
			if ( class_exists( __NAMESPACE__ . '\\Pricing_Catalog' ) ) {
				$raw_settings = Pricing_Catalog::apply_to_array( $raw_settings );
			}
			if ( ! class_exists( __NAMESPACE__ . '\\Budget_Policy' ) ) {
				return new \WP_Error( 'marr_product_budget_policy_missing', 'AI費用の内部安全設定を更新できないため、自動処理を開始しません。' );
			}
			$raw_settings['per_run_budget_usd'] = number_format( Budget_Policy::managed_per_run_cap_usd( $raw_settings ), 6, '.', '' );
			if ( ! self::write_verified_option( Settings::OPTION, $raw_settings ) ) {
				return new \WP_Error( 'marr_product_budget_policy_migration', 'AI費用の内部安全設定を更新して読み戻し確認できないため、自動処理を開始しません。' );
			}
			$report['budget_policy_migrated'] = true;
		}

		if ( $current < 5 ) {
			$raw_settings = get_option( Settings::OPTION, array() );
			$raw_settings = is_array( $raw_settings ) ? $raw_settings : array();
			// Rebuild migration preserves unrecognized extension/future keys. They are not execution permissions.
			$unknown_settings = array_diff_key( $raw_settings, Settings::defaults() );
			$report['obsolete_setting_keys_removed'] = 0;
			$report['unrecognized_setting_keys_preserved'] = count( $unknown_settings );
			delete_transient( 'marr_decision_scheduler_freshness' );
		}

		$report['completed_at_utc'] = gmdate( 'Y-m-d H:i:s' );
		if ( ! self::write_verified_option( self::REPORT_OPTION, $report ) ) {
			return new \WP_Error( 'marr_product_state_report_write', '製品状態の更新結果を保存・読み戻し確認できないため、自動処理を開始しません。' );
		}
		if ( ! self::write_verified_option( self::OPTION, self::VERSION ) ) {
			return new \WP_Error( 'marr_product_state_marker_write', '製品状態の更新完了番号を保存・読み戻し確認できないため、自動処理を開始しません。' );
		}
		return true;
	}

	public static function ready() {
		return (int) get_option( self::OPTION, 0 ) === self::VERSION && Preflight::worker_role_is_exact( get_role( 'marr_rewriter' ) );
	}

	public static function report() {
		$value = get_option( self::REPORT_OPTION, array() );
		return is_array( $value ) ? $value : array();
	}

	public static function reconcile_worker_role() {
		$required = array_values( Preflight::worker_required_caps() );
		$role = get_role( 'marr_rewriter' );
		if ( ! $role ) {
			$caps = array();
			foreach ( $required as $cap ) {
				$caps[ $cap ] = true;
			}
			$role = add_role( 'marr_rewriter', 'AI編集部 作業領域（公開・削除不可）', $caps );
			if ( ! $role ) {
				return new \WP_Error( 'marr_product_worker_role_create', '安全な作業領域の権限を準備できません。' );
			}
		}
		foreach ( array_keys( (array) $role->capabilities ) as $cap ) {
			if ( ! in_array( (string) $cap, $required, true ) ) {
				$role->remove_cap( (string) $cap );
			}
		}
		foreach ( $required as $cap ) {
			$role->add_cap( $cap, true );
		}
		$readback = get_role( 'marr_rewriter' );
		if ( ! Preflight::worker_role_is_exact( $readback ) ) {
			return new \WP_Error( 'marr_product_worker_role_readback', '安全な作業領域の権限を更新して読み戻し確認できません。' );
		}
		return $readback;
	}

	private static function normalize_settings() {
		$raw = get_option( Settings::OPTION, array() );
		$raw = is_array( $raw ) ? $raw : array();
		$had_run_time = isset( $raw['run_time_local'] ) && preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', trim( (string) $raw['run_time_local'] ) );
		$legacy_hour = max( 0, min( 23, (int) ( $raw['run_hour_jst'] ?? 6 ) ) );
		$settings = wp_parse_args( $raw, Settings::defaults() );
		if ( ! $had_run_time ) {
			$settings['run_time_local'] = sprintf( '%02d:00', $legacy_hour );
		}
		$managed = Settings::managed_decision_state( $settings );
		$changed = ! $had_run_time
			|| (int) ( $settings['decision_engine_enabled'] ?? 0 ) !== $managed
			|| (int) ( $settings['decision_auto_selection_enabled'] ?? 0 ) !== $managed
			|| (int) ( $settings['use_wp_cron_fallback'] ?? 0 ) !== 1
			|| (int) ( $settings['internal_links_observation_enabled'] ?? 0 ) !== 0
			|| (int) ( $settings['internal_links_auto_apply_enabled'] ?? 0 ) !== 0;
		$settings['decision_engine_enabled'] = $managed;
		$settings['decision_auto_selection_enabled'] = $managed;
		$settings['use_wp_cron_fallback'] = 1;
		$settings['internal_links_observation_enabled'] = 0;
		$settings['internal_links_auto_apply_enabled'] = 0;
		$settings['internal_links_url_inspection_enabled'] = 0;
		if ( $changed && ! self::write_verified_option( Settings::OPTION, $settings ) ) {
			return new \WP_Error( 'marr_product_settings_migration', '更新後のAI編集部設定を保存・読み戻し確認できないため、自動処理を開始しません。' );
		}
		return array( 'changed' => $changed );
	}

	private static function migrate_schedule_time() {
		$raw = get_option( Settings::OPTION, array() );
		$raw = is_array( $raw ) ? $raw : array();
		$current_time = trim( (string) ( $raw['run_time_local'] ?? '' ) );
		if ( preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $current_time ) ) {
			return array( 'changed' => false );
		}
		$legacy_hour = max( 0, min( 23, (int) ( $raw['run_hour_jst'] ?? 6 ) ) );
		$raw['run_time_local'] = sprintf( '%02d:00', $legacy_hour );
		if ( ! self::write_verified_option( Settings::OPTION, $raw ) ) {
			return new \WP_Error( 'marr_product_schedule_migration', '毎日の自動チェック時刻をサイト時刻へ移行して読み戻し確認できないため、定期確認を開始しません。' );
		}
		return array( 'changed' => true );
	}

	private static function delete_verified_option( $name ) {
		delete_option( (string) $name );
		return null === get_option( (string) $name, null );
	}

	private static function write_verified_option( $name, $value ) {
		update_option( (string) $name, $value, false );
		$stored = get_option( (string) $name, null );
		return hash_equals(
			hash( 'sha256', maybe_serialize( $value ) ),
			hash( 'sha256', maybe_serialize( $stored ) )
		);
	}
}
