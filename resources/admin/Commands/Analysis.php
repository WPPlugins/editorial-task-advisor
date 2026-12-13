<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Explicitly reused presentation/domain resources from the reference Admin.
 * Route registration, HTTP validation and authorization live in MARR\Rebuild\Admin.
 */
trait Admin_Analysis_Commands {
	private function command_preflight() {
		$result = Preflight::run( true );
		$this->redirect( $result['ok'] ? '「原稿作成前の安全確認」はすべて問題ありません。' : $this->typed_notice( '確認が必要: %s。「原稿作成前の安全確認結果」を確認してください。', array( array( 'type'=>'count', 'value'=>count( $result['failures'] ), 'unit'=>'item' ) ) ), $result['ok'] ? 'success' : 'warning' );
	}

	private function command_sync_corpus() {
		$result = Corpus::sync();
		if ( empty( $result['complete'] ) ) {
			$code = ! empty( $result['error_code'] ) ? (string) $result['error_code'] : 'marr_corpus_sync_failed';
			$message = ! empty( $result['error_message'] ) ? (string) $result['error_message'] : 'サイトの記事データを完全に更新できませんでした。分析データは完了状態として扱いません。';
			$this->result_redirect( new \WP_Error( $code, $message ), '' );
		}
		if ( ! DB::delete_state_option_verified( 'marr_auto_defer' ) ) {
			DB::event( 0, 'warning', 'manual_corpus_auto_defer_clear_failed', '手動でサイト全体の記事情報を更新した後、自動実行の延期状態を正常に解除できたか確認できませんでした。期限切れ後に自動実行側でも再確認します。' );
		}
		Decision::invalidate( 'サイトの記事データを手動更新したため、改善おすすめを再計算します。' );
		$this->result_redirect( $result, $this->typed_notice( 'サイトの記事データ更新: %s / %s。', array( $this->ui_count_argument( $result['retrieved'], 'record' ), $this->ui_count_argument( $result['expected'], 'record' ) ) ) );
	}

	private function command_capture_templates() {
		$result = Templates::capture( (int) Settings::get( 'template_source_post_id', 0 ) );
		$this->result_redirect( $result, '現在のテーマからFAQ・参考リンク・吹き出しテンプレートを取得しました。' );
	}

	private function command_refresh_decisions() {
		$site_url = trim( (string) Settings::get( 'gsc_site_url', '' ) );
		$detail = $site_url !== '' ? GSC_Detail::sync_missing( $site_url ) : array();
		$result = Decision::refresh();
		$message = '';
		if ( ! is_wp_error( $result ) ) {
			if ( 'local' === (string) ( $result['analysis_mode'] ?? '' ) ) {
				$message = $this->typed_notice( 'サイト内データから改善おすすめを更新しました: %s / %s。Google検索・アクセスは未接続のため未評価です。', array( $this->ui_count_argument( (int) $result['post_count'], 'article' ), $this->ui_count_argument( (int) $result['expected_post_count'], 'article' ) ) );
			} else {
			$message = $this->typed_notice( '改善おすすめ更新: %s / %s。検索テーマ候補: %s（新規記事候補: %s）。Google検索・アクセス・サイト内部のデータを確認しました。', array( $this->ui_count_argument( (int) $result['post_count'], 'article' ), $this->ui_count_argument( (int) $result['expected_post_count'], 'article' ), $this->ui_count_argument( (int) ( $result['opportunity_count'] ?? 0 ), 'candidate' ), $this->ui_count_argument( (int) ( $result['new_article_candidate_count'] ?? 0 ), 'candidate' ) ) );
			}
			if ( $site_url !== '' && is_array( $detail ) ) {
				$message['parts'][] = $this->typed_notice( 'Google検索の詳細データ準備済み: %s / %s。', array( $this->ui_count_argument( (int) ( $detail['completed_days'] ?? 0 ), 'day' ), $this->ui_count_argument( (int) ( $detail['expected_days'] ?? 0 ), 'day' ) ) );
			}
			if ( Decision::auto_selection_enabled() ) {
				$brief = Daily_Brief::decide( null, true );
				if ( is_wp_error( $brief ) ) {
					DB::event( 0, 'warning', 'daily_editor_manual_refresh_failed', $brief->get_error_message() );
					// The analysis snapshot may be current while today's brief is unconfirmed.
					// Keep the actual error and its no-retry metadata visible to the user.
					$result = $brief;
					$message = '';
				} elseif ( is_array( $brief ) ) {
					$message['parts'][] = $this->typed_notice( '今日の判断も「%s」へ更新しました。', array( (string) ( $brief['label'] ?? '更新済み' ) ) );
				}
			}
		}
		$this->result_redirect( $result, $message );
	}

	private function command_dry_select() {
		$result = Selector::select();
		$message = '';
		if ( ! is_wp_error( $result ) ) {
			$mode_key = isset( $result['_selection_mode'] ) ? (string) $result['_selection_mode'] : '';
			$mode_labels = array(
				'integrated_rewrite_priority' => '改善おすすめ・全面リライト優先',
				'cycle_guarantee_fallback'   => '全記事巡回保証・残り記事',
				'normal_rotation'             => '通常ローテーション',
			);
			$selection_mode = isset( $mode_labels[ $mode_key ] ) ? $mode_labels[ $mode_key ] : ( Decision::auto_selection_enabled() ? '改善おすすめを使用' : '通常ローテーション' );
			$message = array(
				'template' => '次の候補は記事ID %d「%s」（第%d巡、スコア%.4f、%s）です。候補選定だけを行い、費用見積・予算予約・OpenAI通信・実行ID作成・下書き作成は行っていません。',
				'values' => array( (int) $result['post_id'], (string) $result['title'], (int) $result['_cycle'], (float) $result['_score'], $selection_mode ),
				'user_indices' => array( 1 ),
			);
		}
		$this->result_redirect( $result, $message );
	}

	private function command_internal_links_observe() {
		$result = Internal_Links::observe();
		$message = is_wp_error( $result ) ? '' : $this->typed_notice( '内部リンク候補の確認を完了しました。候補: %s、自動追加の安全条件を満たす候補: %s、今回は候補にしなかった対象: %s。この操作ではInternal Links Managerへの書き込みは行っていません。', array( $this->ui_count_argument( (int) ( $result['proposal_count'] ?? 0 ), 'candidate' ), $this->ui_count_argument( (int) ( $result['auto_eligible_count'] ?? 0 ), 'candidate' ), $this->ui_count_argument( (int) ( $result['blocked_count'] ?? 0 ), 'item' ) ) );
		$this->result_redirect( $result, $message );
	}

	private function command_internal_links_confirm() {
		$result = Internal_Links::confirm_dry_run();
		$this->result_redirect( $result, is_wp_error( $result ) ? '' : '内部リンク候補を人間確認済みにしました。自動追加は別途設定でONにするまで開始しません。' );
	}

	private function command_internal_links_apply() {
		$this->result_redirect( new \WP_Error( 'marr_internal_links_product_disabled', '既存公開記事への内部リンク自動追加は通常運用では無効です。旧追加分を戻す必要がある場合は「履歴・保守」からロールバックしてください。' ), '' );
	}

	private function command_internal_links_rollback() {
		$raw_proposal_id = isset( $_POST['proposal_id'] ) && is_string( $_POST['proposal_id'] ) ? wp_unslash( $_POST['proposal_id'] ) : '';
		$proposal_id = (int) $raw_proposal_id;
		if ( $proposal_id < 1 || (string) $proposal_id !== $raw_proposal_id ) {
			$this->result_redirect( new \WP_Error( 'marr_internal_links_rollback_invalid', 'ロールバック対象として確定したAI編集部作成ルールではありません。' ), '' );
			return;
		}
		$result = Internal_Links::rollback( $proposal_id );
		$this->result_redirect( $result, is_wp_error( $result ) ? '' : 'AI編集部が追加したInternal Links Managerルールをロールバックしました。' );
	}

	private function command_tick() {
		$result = Plugin::instance()->run_tick( 'manual' );
		$message = is_wp_error( $result ) ? '' : ( is_array( $result ) && ! empty( $result['status'] ) ? $this->typed_notice( '1段階実行しました: %s', array( self::friendly_status_label( (string) $result['status'] ) ) ) : 'スケジューラー疎通を確認しました。現在は待機中です。' );
		$this->result_redirect( $result, $message );
	}
}
