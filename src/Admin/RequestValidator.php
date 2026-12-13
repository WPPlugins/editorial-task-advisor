<?php

namespace MARR\Rebuild\Admin;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** One boundary for method, WordPress permissions, nonce, input shape and entitlement. */
final class RequestValidator {
	public function authorize_view() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( '権限がありません。', 'editorial-task-advisor' ), '', array( 'response' => 403 ) );
		}
		if ( ! is_array( $_GET ) ) { $this->reject_shape( 400 ); }
		foreach ( array( 'marr_back_draft_id', 'marr_back_post_id', 'marr_back_setup_step', 'marr_back_view', 'marr_draft_id', 'marr_group', 'marr_include', 'marr_post_id', 'marr_settings_section', 'marr_setup_step', 'marr_swell_section', 'marr_title', 'marr_topic', 'marr_view', 'page', 'post_id' ) as $key ) {
			if ( isset( $_GET[ $key ] ) && ! is_scalar( $_GET[ $key ] ) ) { $this->reject_shape( 400 ); }
		}
	}

	/** Returns an entitlement error for the controller's established plans redirect. */
	public function authorize( array $route ) {
		if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			wp_die( esc_html__( 'POSTリクエストだけを受け付けます。', 'editorial-task-advisor' ), '', array( 'response' => 405 ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( '権限がありません。', 'editorial-task-advisor' ), '', array( 'response' => 403 ) );
		}
		$this->verify_post( $route['action'] );
		// Display language is a WordPress user preference, independent of licensing.
		if ( $route['preference_only'] ) { return true; }
		$capability = \MARR\Capability_Registry::admin_action_capability( $route['action'] );
		if ( '' === $capability ) {
			wp_die( esc_html__( 'この操作の権限境界を確認できません。', 'editorial-task-advisor' ), '', array( 'response' => 403 ) );
		}
		$context = array();
		if ( in_array( $capability, array( 'article.review.existing', 'internal_link.rollback', 'affiliate.rollback', 'importer.rollback' ), true ) ) {
			$context['existing_resource'] = true;
		}
		$gate = \MARR\Entitlement_Resolver::gate( $capability, 'admin_post', $context );
		if ( is_wp_error( $gate ) ) { return $gate; }
		foreach ( $route['additional_capabilities'] as $additional ) {
			$gate = \MARR\Entitlement_Resolver::gate( $additional, 'admin_post' );
			if ( is_wp_error( $gate ) ) { return $gate; }
		}
		$this->authorize_post_target( $route['action'] );
		$target = HumanTargets::authorize_action( $route['action'], $_POST );
		if ( is_wp_error( $target ) ) {
			$data = $target->get_error_data();
			$status = is_array( $data ) && 403 === (int) ( $data['status'] ?? 0 ) ? 403 : 409;
			wp_die( esc_html( $target->get_error_message() ), '', array( 'response' => (int) $status, 'back_link' => true ) );
		}
		return true;
	}

	/** These human actions write post-owned metadata; site settings rights do not suffice. */
	private function authorize_post_target( $action ) {
		if ( ! in_array( $action, array( 'marr_affiliate_preview', 'marr_affiliate_rollback', 'marr_social_prepare', 'marr_social_save', 'marr_youtube_evidence_add' ), true ) ) { return; }
		$post_id = absint( $_POST['post_id'] ?? 0 );
		if ( $post_id < 1 || ! get_post( $post_id ) instanceof \WP_Post || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( '対象の記事が存在しないか、編集する権限がありません。記事とアカウントの編集権限を確認してください。', 'editorial-task-advisor' ), '', array( 'response' => 403, 'back_link' => true ) );
		}
	}

	private function verify_post( $action ) {
		if ( ! is_array( $_POST ) || ! is_array( $_REQUEST ) ) { $this->reject_shape( 400 ); }
		// Validate Core-consumed values before asking Core to read them.
		foreach ( array( '_wpnonce', '_wp_http_referer' ) as $key ) {
			if ( isset( $_REQUEST[ $key ] ) && ! is_scalar( $_REQUEST[ $key ] ) ) { $this->reject_shape( 403 ); }
		}
		check_admin_referer( $action );
		$fields = RequestFields::REQUEST_ACTION_SCALARS[ $action ] ?? array();
		if ( 'marr_save_ui_language' !== $action ) { $fields = array_merge( $fields, RequestFields::REQUEST_RETURN_SCALARS ); }
		foreach ( array_merge( $fields, array( 'action', '_wpnonce', '_wp_http_referer' ) ) as $key ) {
			if ( isset( $_POST[ $key ] ) && ! is_scalar( $_POST[ $key ] ) ) { $this->reject_shape( 400 ); }
		}
		if ( isset( $_POST['action'] ) && $action !== (string) $_POST['action'] ) { $this->reject_shape( 400 ); }
		if ( 'marr_queue_run' === $action ) {
			foreach ( array( 'rewrite_preserve_selected', 'rewrite_preserve_text' ) as $key ) {
				if ( ! isset( $_POST[ $key ] ) ) { continue; }
				if ( ! is_array( $_POST[ $key ] ) ) { $this->reject_shape( 400 ); }
				foreach ( $_POST[ $key ] as $value ) {
					if ( null !== $value && ! is_scalar( $value ) ) { $this->reject_shape( 400 ); }
				}
			}
		}
	}

	private function reject_shape( $response ) {
		wp_die( esc_html( \MARR\Admin_UI_Format::text( '入力の形式を確認できません。画面を再読み込みし、内容を確認してもう一度操作してください。この操作による変更は行っていません。' ) ), '', array( 'response' => (int) $response, 'back_link' => true ) );
	}

	/** AJAX retains its native JSON response and locale-state envelope. */
	public function authorize_ajax( $action, $post_only, array $state = array() ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			$this->ajax_error( 'この操作を行う権限がありません。', 403, $state );
		}
		if ( $post_only && 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			$this->ajax_error( __( '接続情報を準備するには、設定画面のMCP接続情報ボタンからもう一度実行してください。', 'editorial-task-advisor' ), 405, $state );
		}
		if ( ! is_array( $_REQUEST ) ) { $this->ajax_error( '入力の形式を確認できません。', 400, $state ); }
		foreach ( array( '_ajax_nonce', '_wpnonce', 'action' ) as $key ) {
			if ( isset( $_REQUEST[ $key ] ) && ! is_scalar( $_REQUEST[ $key ] ) ) {
				$this->ajax_error( '入力の形式を確認できません。', in_array( $key, array( '_ajax_nonce', '_wpnonce' ), true ) ? 403 : 400, $state );
			}
		}
		check_ajax_referer( $action );
		return true;
	}

	private function ajax_error( $message, $status, array $state ) {
		if ( class_exists( '\MARR\Admin_Legacy_Translator' ) ) { $message = \MARR\Admin_Legacy_Translator::translate_plugin_value( $message ); }
		wp_send_json_error( array_merge( $state, array( 'message' => $message ) ), $status );
	}
}
