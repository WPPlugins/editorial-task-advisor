<?php

namespace MARR;

use MARR\Rebuild\Admin\GenerationInput;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Explicitly reused presentation/domain resources from the reference Admin.
 * Route registration, HTTP validation and authorization live in MARR\Rebuild\Admin.
 */
trait Admin_Generation_Commands {
	private function generation_confirmation_allowed_html() {
		return array(
			'h1' => array(), 'p' => array(), 'br' => array(),
			'dl' => array(), 'dt' => array(), 'dd' => array( 'data-aedfw-locale-preserve' => true ),
			'details' => array( 'open' => true ), 'summary' => array(), 'span' => array( 'data-aedfw-locale-preserve' => true ),
			'strong' => array( 'data-aedfw-locale-preserve' => true ),
			'a' => array( 'href' => true, 'rel' => true, 'style' => true, 'data-aedfw-locale-preserve' => true ),
			'textarea' => array( 'readonly' => true, 'rows' => true, 'style' => true, 'aria-label' => true ),
			'form' => array( 'method' => true, 'action' => true ),
			'input' => array( 'type' => true, 'id' => true, 'name' => true, 'value' => true ),
			'button' => array( 'type' => true ),
		);
	}

	private function command_discard_stopped_run() {
		$raw_id = GenerationInput::token( $_POST, 'run_id', '/^[1-9][0-9]*$/D', strlen( (string) PHP_INT_MAX ) );
		if ( ! is_string( $raw_id ) || (string) (int) $raw_id !== $raw_id ) {
			$this->result_redirect( new \WP_Error( 'marr_run_identity', '確認対象の形式が正しくありません。' ), '' );
			return;
		}
		$run_id = (int) $raw_id;
		$_POST['marr_return_view'] = 'logs';
		$_POST['marr_return_anchor'] = 'marr-run-' . $run_id;
		$step = GenerationInput::token( $_POST, 'stopped_run_confirm', '/^1$/D', 1 );
		$version = GenerationInput::token( $_POST, 'stopped_run_state_version', '/^(0|[1-9][0-9]*)$/D', strlen( (string) PHP_INT_MAX ) );
		$nonce = GenerationInput::token( $_POST, 'stopped_run_confirm_nonce', '/^[A-Za-z0-9]{10}$/D', 10 );
		if ( null === $version || null === $nonce || ( '' !== $step && '1' !== $step ) || ( '' === $step && ( '' !== $version || '' !== $nonce ) ) ) {
			$this->result_redirect( new \WP_Error( 'marr_discard_stopped_confirm_step', '停止処理の確認画面から操作してください。' ), '' );
			return;
		}
		$run = $this->stopped_run_confirmation_target( $run_id );
		if ( is_wp_error( $run ) ) { $this->result_redirect( $run, '' ); return; }
		if ( '' === $step ) {
			// Preview only: no recovery call, RunSession, reservation or Run write.
			if ( function_exists( 'nocache_headers' ) ) { nocache_headers(); }
			wp_die( wp_kses( $this->stopped_run_confirmation_html( $run ), $this->generation_confirmation_allowed_html(), array( 'http', 'https' ) ), esc_html( Admin_UI_Format::text( '停止中の処理を終了' ) ), array( 'response'=>200 ) );
			return;
		}
		if ( ! preg_match( '/^(?:0|[1-9][0-9]*)$/D', $version ) || (string) (int) $version !== $version
			|| $version !== (string) $run['state_version'] || '' === $nonce
			|| false === wp_verify_nonce( $nonce, self::stopped_run_confirmation_nonce_action( $run ) ) ) {
			$this->result_redirect( new \WP_Error( 'marr_discard_stopped_confirm_stale', '確認した停止処理の状態が変わったか、確認操作を照合できません。履歴で現在の状態を確認してください。' ), '' );
			return;
		}
		// Recovery checks this same version again under its existing run lock.
		$result = Run_Recovery::discard_stopped( $run_id, (int) $version );
		$this->result_redirect( $result, $this->typed_notice( '実行ID %d の停止処理を追加のAI生成なしで破棄して終了しました。公開中の記事と既存の確認用原稿は変更していません。', array( $run_id ) ) );
	}

	private function stopped_run_confirmation_target( $run_id ) {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) || get_current_user_id() < 1 ) {
			return new \WP_Error( 'marr_discard_stopped_authorization', '権限を持つ人間が明示操作した場合だけ停止中の処理を終了できます。' );
		}
		$guard = DB::operational_guard();
		if ( is_wp_error( $guard ) ) { return $guard; }
		$run = DB::get_run( $run_id );
		if ( is_wp_error( $run ) ) { return $run; }
		if ( ! is_array( $run ) || (int) ( $run['id'] ?? 0 ) !== $run_id || $run_id < 1
			|| ! in_array( (string) ( $run['status'] ?? '' ), array( 'paused', 'failed' ), true )
			|| ! empty( $run['completed_at'] ) || ! isset( $run['state_version'] )
			|| ! preg_match( '/^(?:0|[1-9][0-9]*)$/D', (string) $run['state_version'] )
			|| (string) (int) $run['state_version'] !== (string) $run['state_version'] ) {
			return new \WP_Error( 'marr_discard_stopped_invalid', '終了できる未解決の停止処理ではありません。履歴で現在の状態を確認してください。' );
		}
		if ( 'new_article' === (string) ( $run['execution_type'] ?? '' ) && 'AWAITING_NEW_ARTICLE_DECISION' === (string) ( $run['stage'] ?? '' ) ) {
			return new \WP_Error( 'marr_discard_stopped_new_article_decision', 'この新規記事は編集評価画面の「今回は作らない」から閉じてください。' );
		}
		$active = DB::active_run_checked();
		if ( is_wp_error( $active ) ) { return $active; }
		if ( is_array( $active ) && (int) ( $active['id'] ?? 0 ) !== $run_id ) {
			return new \WP_Error( 'marr_discard_stopped_busy', '別の処理が進行中です。完了後に履歴で現在の状態を確認してください。' );
		}
		return $run;
	}

	private static function stopped_run_confirmation_nonce_action( array $run ) {
		return 'marr_discard_stopped_confirm|' . (int) get_current_blog_id() . '|' . (int) $run['id'] . '|' . (string) $run['state_version'];
	}
}
