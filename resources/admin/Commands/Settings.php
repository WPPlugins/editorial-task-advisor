<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Explicitly reused presentation/domain resources from the reference Admin.
 * Route registration, HTTP validation and authorization live in MARR\Rebuild\Admin.
 */
trait Admin_Settings_Commands {
	private function command_save_settings() {
		$raw = wp_unslash( $_POST );
		// MCP changes belong to the dedicated connection command, which enforces
		// server policy, dependencies, role rights and credential revocation.
		unset( $raw['mcp_external_ai_enabled'] );

		// Since 0.7.0, the daily automatic switch only schedules observation,
		// judgment and recommendation. It does not authorize paid generation, so
		// generation preflight belongs to the explicit human start action instead.
		$saved = Settings::save( $raw );
		if ( is_wp_error( $saved ) ) {
			$this->redirect( $saved->get_error_message(), 'error' );
		}
		$section = isset( $_POST['marr_return_settings_section'] ) ? sanitize_key( wp_unslash( $_POST['marr_return_settings_section'] ) ) : '';
		$section_labels = array( 'basic'=>'運営の基本', 'ai'=>'記事生成AI', 'cost'=>'AI費用', 'automation'=>'毎日の自動チェック', 'google'=>'連携サービス', 'editorial'=>'編集プロファイル' );
		$message = isset( $section_labels[ $section ] ) ? $this->typed_notice( '%sの設定を保存しました。', array( $section_labels[ $section ] ) ) : '動作設定を保存しました。';
		$save_and_back = ! empty( $_POST['marr_save_and_back'] );
		$back_view = isset( $_POST['marr_back_view'] ) ? sanitize_key( wp_unslash( $_POST['marr_back_view'] ) ) : '';
		if ( $save_and_back && $this->valid_context_view( $back_view ) && 'settings' !== $back_view ) {
			$_POST['marr_return_view'] = $back_view;
			if ( isset( $_POST['marr_back_post_id'] ) ) { $_POST['marr_return_post_id'] = absint( $_POST['marr_back_post_id'] ); }
			if ( isset( $_POST['marr_back_draft_id'] ) ) { $_POST['marr_return_draft_id'] = absint( $_POST['marr_back_draft_id'] ); }
			if ( isset( $_POST['marr_back_setup_step'] ) ) { $_POST['marr_return_setup_step'] = absint( $_POST['marr_back_setup_step'] ); }
		}
		$this->redirect( $message );
	}

	private function command_save_rules() {
		$keys = array( 'content_language_mode', 'content_language_custom', 'article_faq_mode', 'reference_links_mode', 'research_source_rules', 'reference_display_rules', 'custom_editorial_rules', 'editorial_site_purpose', 'editorial_audience', 'editorial_operator_background', 'editorial_site_history', 'editorial_reader_outcome', 'editorial_values_promises', 'editorial_never_do', 'editorial_seo_ai_search_stance', 'editorial_monetization_stance', 'internal_link_presentation', 'faq_page_id', 'custom_cover_rules', 'template_source_post_id', 'article_presentation' );
		$raw = array();
		foreach ( $keys as $key ) { if ( array_key_exists( $key, $_POST ) ) { $raw[ $key ] = wp_unslash( $_POST[ $key ] ); } }
		$result = Settings::save_partial( $raw );
		$this->prepare_context_save_return( 'rules', 'marr-article-rules' );
		$this->result_redirect( $result, '編集プロファイルを保存しました。' );
	}

	private function command_refresh_editorial_understanding() {
		if ( ! class_exists( __NAMESPACE__ . '\\Editorial_Understanding' ) ) {
			$this->prepare_context_save_return( 'rules', 'marr-editorial-understanding' );
			$this->result_redirect( new \WP_Error( 'marr_editorial_understanding_unavailable', '現在のサイト理解を作る機能を読み込めないため、確認状態を変更しません。' ), '' );
		}
		$result = Editorial_Understanding::confirm_current();
		$this->prepare_context_save_return( 'rules', 'marr-editorial-understanding' );
		$this->result_redirect( $result, '現在のサイト理解を確認済みにしました。' );
	}

	private function command_test_notification() {
		$result = Notifier::test();
		$this->result_redirect( $result, '通知メールを送信しました。受信トレイと迷惑メールを確認してください。' );
	}
}
