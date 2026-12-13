<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Product-facing budget state derived from the same persisted ledger/settings
 * used by runtime guards. This class never mutates settings, ledger rows or Runs.
 */
final class Budget_Status {
	const CONTRACT_VERSION = 'budget-status-v3';

	public static function snapshot( array $settings = array() ) {
		if ( empty( $settings ) ) {
			$settings = Settings::all();
		}

		$month_result = DB::estimated_cost_total( true );
		$total_result = DB::estimated_cost_total( false );
		$read_ok      = ! is_wp_error( $month_result ) && ! is_wp_error( $total_result );
		$month_cost   = $read_ok ? max( 0.0, (float) $month_result ) : 0.0;
		$total_cost   = $read_ok ? max( 0.0, (float) $total_result ) : 0.0;
		$per_run_cap  = max( 0.0, (float) ( $settings['per_run_budget_usd'] ?? 0 ) );
		$month_cap    = max( 0.0, (float) ( $settings['monthly_budget_usd'] ?? 0 ) );
		$cumulative_on = ! empty( $settings['trial_budget_active'] );
		$cumulative_cap = max( 0.0, (float) ( $settings['trial_budget_usd'] ?? 0 ) );
		$issues = array();

		if ( ! $read_ok ) {
			$issues[] = self::issue(
				'budget_ledger_unavailable',
				'AI利用額を確認できません',
				'費用記録を読み取れないため、新しい有料AI処理は安全側で停止します。',
				'marr-cost-settings',
				'費用記録を確認',
				array( 'next' => 'AI費用画面を開いて再読み込みしてください。解消しない場合は「履歴・保守 → 技術情報」でDB・費用記録の状態を確認してください。' )
			);
		}

		if ( $month_cap <= 0 ) {
			$issues[] = self::issue(
				'monthly_budget_missing',
				'今月のAI予算が未設定です',
				'新しい有料AI処理を始める前に、1か月で使ってよいAI費用の上限を設定してください。',
				'marr-monthly-budget',
				'今月のAI予算を設定する',
				array( 'next' => '「1か月」に使ってよい金額を入力し、「設定を保存」を押してください。' )
			);
		} elseif ( $read_ok && self::reached( $month_cost, $month_cap ) ) {
			$issues[] = self::issue(
				'monthly_budget_reached',
				'今月のAI利用額が予算に達しています',
				'今月の利用額が設定したAI予算に達しているため、新しい有料AI処理は開始しません。',
				'marr-monthly-budget',
				'今月のAI予算を見直す',
				array( 'current_usd' => $month_cost, 'cap_usd' => $month_cap, 'next' => '今月も有料AI処理を使う場合は「今月のAI予算」を増やして「設定を保存」を押してください。予算を変えない場合は次の月まで待ってください。' )
			);
		}

		if ( $cumulative_on ) {
			if ( $cumulative_cap <= 0 ) {
				$issues[] = self::issue(
					'cumulative_budget_missing',
					'AI利用総額の緊急停止がONですが金額が未設定です',
					'AI利用総額でも停止する設定がONです。上限額を設定するか、通常運用で不要ならOFFにしてください。',
					'marr-cumulative-budget',
					'AI利用総額の緊急停止を見直す',
					array( 'next' => '通常運用で不要なら「月間予算とは別に、これまでのAI利用総額でも停止する」のチェックを外して「設定を保存」を押してください。維持する場合は上限額を入力してください。' )
				);
			} elseif ( $read_ok && self::reached( $total_cost, $cumulative_cap ) ) {
				$issues[] = self::issue(
					'cumulative_budget_reached',
					'AI利用総額の緊急停止に達しています',
					'任意の累計停止線に達しているため、新しい有料AI処理は開始しません。通常運用で不要ならAI利用総額の緊急停止をOFFにできます。',
					'marr-cumulative-budget',
					'AI利用総額の緊急停止を見直す',
					array( 'current_usd' => $total_cost, 'cap_usd' => $cumulative_cap, 'next' => '通常運用で不要なら「月間予算とは別に、これまでのAI利用総額でも停止する」のチェックを外して「設定を保存」を押してください。維持する場合は、利用総額の上限を現在の累計利用額より大きい金額へ変更して保存してください。' )
				);
			}
		}


		$month_remaining = $read_ok && $month_cap > 0 ? max( 0.0, $month_cap - $month_cost ) : 0.0;
		$next_run = class_exists( __NAMESPACE__ . '\\Budget_Policy' )
			? Budget_Policy::next_run_status( $settings, $month_remaining )
			: array( 'known' => false, 'can_start' => false, 'reserve_usd' => 0.0, 'shortfall_usd' => 0.0 );
		if ( $read_ok && $month_cap > 0 && ! empty( $next_run['known'] ) && empty( $next_run['can_start'] ) && ! self::reached( $month_cost, $month_cap ) ) {
			$issues[] = self::issue(
				'monthly_budget_next_run_shortfall',
				'次の原稿を始めるには今月の残り予算が足りません',
				'今月の残り予算より、現在のAI設定で開始前に確保する安全枠の方が大きいため、新しい有料生成は開始前に停止します。',
				'marr-monthly-budget',
				'今月のAI予算を見直す',
				array( 'current_usd' => $month_cost, 'cap_usd' => $month_cap, 'required_usd' => (float) $next_run['reserve_usd'], 'shortfall_usd' => (float) $next_run['shortfall_usd'], 'next' => '今月も原稿を作る場合は「今月のAI予算」を増やして保存してください。増やさない場合は次の月まで待ってください。' )
			);
		}

		return array(
			'ok'              => empty( $issues ),
			'read_ok'         => $read_ok,
			'month_cost_usd'  => $month_cost,
			'total_cost_usd'  => $total_cost,
			'per_run_cap_usd' => $per_run_cap,
			'month_cap_usd'   => $month_cap,
			'cumulative_active' => $cumulative_on,
			'cumulative_cap_usd' => $cumulative_cap,
			'month_remaining_usd' => $month_remaining,
			'next_run' => $next_run,
			'cumulative_remaining_usd' => $read_ok && $cumulative_on && $cumulative_cap > 0 ? max( 0.0, $cumulative_cap - $total_cost ) : 0.0,
			'issues'          => $issues,
		);
	}

	public static function primary_issue( array $snapshot ) {
		return ! empty( $snapshot['issues'][0] ) && is_array( $snapshot['issues'][0] ) ? $snapshot['issues'][0] : array();
	}

	private static function reached( $current, $cap ) {
		// Any paid generation has a positive reserve. At exact equality there is no
		// remaining capacity, so report the cap as reached rather than waiting for
		// the next request to fail with a less helpful projected-budget error.
		return (float) $current >= (float) $cap - 0.0000001;
	}

	private static function issue( $code, $label, $detail, $anchor, $action, array $extra = array() ) {
		return array_merge(
			array(
				'code'   => sanitize_key( (string) $code ),
				'label'  => (string) $label,
				'detail' => (string) $detail,
				'anchor' => sanitize_html_class( (string) $anchor ),
				'action' => (string) $action,
			),
			$extra
		);
	}
}
