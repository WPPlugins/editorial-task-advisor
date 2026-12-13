<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Explicitly reused presentation/domain resources from the reference Admin.
 * Route registration, HTTP validation and authorization live in MARR\Rebuild\Admin.
 */
trait Admin_Connections_Commands {
	private function command_save_connections() {
		$result = Settings::save_partial( array(
			'gsc_site_url' => isset( $_POST['gsc_site_url'] ) ? wp_unslash( $_POST['gsc_site_url'] ) : '',
			'ga4_property_id' => isset( $_POST['ga4_property_id'] ) ? wp_unslash( $_POST['ga4_property_id'] ) : '',
		) );
		$this->prepare_context_save_return( 'connections', 'marr-connection-google-data' );
		$this->result_redirect( $result, 'Google検索・アクセスの対象を保存しました。' );
	}

	private function command_save_external_ai() {
		if ( MCP_Bridge::managed_by_constant() ) {
			$this->prepare_context_save_return( 'connections', 'marr-connection-external-ai-settings' );
			$this->result_redirect( new \WP_Error( 'marr_mcp_server_policy_locked', 'MCP連携はサーバー設定で固定されているため、管理画面から変更できません。' ), '' );
			return;
		}
		$enable = empty( $_POST['mcp_external_ai_enabled'] ) ? 0 : 1;
		if ( $enable ) {
			$dependency = MCP_Bridge::dependency_status();
			if ( empty( $dependency['compatible'] ) ) {
				$this->prepare_context_save_return( 'connections', 'marr-connection-external-ai-settings' );
				/* translators: %s: Required WordPress MCP Adapter version. */
				$this->result_redirect( new \WP_Error( 'marr_mcp_dependency_required', sprintf( __( 'WordPress MCP Adapter v%sの標準プラグインが有効で、版と読み込まれた実装が一致することを確認できないため、MCP連携は有効にしません。', 'editorial-task-advisor' ), MCP_Bridge::ACCEPTED_ADAPTER_VERSION ) ), '' );
				return;
			}
			if ( ! current_user_can( 'promote_users' ) ) {
				wp_die( esc_html__( 'MCP接続用ロールを管理する権限がありません。サイト管理者にユーザー権限を確認してください。', 'editorial-task-advisor' ), '', array( 'response' => 403, 'back_link' => true ) );
				return;
			}
		}
		$result = Settings::save_partial( array( 'mcp_external_ai_enabled' => $enable ) );
		// An unverified ON write may already have committed. Verify OFF before reporting it.
		if ( $enable && ! is_array( $result ) ) {
			$off = $this->mcp_restore_disabled();
			$result = ! $off ? $this->mcp_restore_unverified_error() : ( is_wp_error( $result ) ? $result : new \WP_Error( 'marr_mcp_setting_unverified', __( 'MCP設定を保存して読み戻し確認できません。設定の現在状態を確認し、同じ操作を繰り返さないでください。', 'editorial-task-advisor' ) ) );
		}
		if ( ! is_wp_error( $result ) && is_array( $result ) && ! $enable ) {
			if ( MCP_Bridge::enabled() ) {
				$result = new \WP_Error( 'marr_mcp_setting_unverified', __( 'MCP設定を保存して読み戻し確認できません。設定の現在状態を確認し、同じ操作を繰り返さないでください。', 'editorial-task-advisor' ) );
			} else {
				$receipt = array(); $authorization = \MARR\Rebuild\Admin\HumanMCP::authorization( false, $receipt );
				$revoked = is_wp_error( $authorization ) ? $authorization : MCP_Bridge::revoke_managed_credentials( $authorization );
				if ( is_wp_error( $revoked ) ) {
					$result = new \WP_Error( 'marr_mcp_off_credentials_remaining', __( 'MCPサーバーはOFFにしましたが、接続用の認証情報をすべて失効できたか確認できません。サイト管理者にApplication Passwordを確認してもらってください。', 'editorial-task-advisor' ), array( 'mcp_off_verified' => true, 'revocation' => 'HOLD_UNVERIFIED', 'operation' => $receipt ) );
				}
			}
		} elseif ( ! is_wp_error( $result ) && is_array( $result ) && $enable ) {
			$role = MCP_Bridge::ensure_reader_role();
			if ( is_wp_error( $role ) ) {
				$result = $this->mcp_restore_disabled() ? $role : $this->mcp_restore_unverified_error();
			}
		} elseif ( ! is_wp_error( $result ) ) {
			$result = new \WP_Error( 'marr_mcp_setting_unverified', __( 'MCP設定を保存して読み戻し確認できません。設定の現在状態を確認し、同じ操作を繰り返さないでください。', 'editorial-task-advisor' ) );
		}
		$this->prepare_context_save_return( 'connections', 'marr-connection-external-ai-settings' );
		$this->result_redirect( $result, $enable ? '外部AI向けの読み取り専用MCPサーバーを有効にしました。' : '外部AI向けMCPサーバーをOFFにしました。' );
	}

	private function mcp_restore_disabled() {
		try {
			$result = Settings::save_partial( array( 'mcp_external_ai_enabled' => 0 ) );
			return is_array( $result ) && ! MCP_Bridge::enabled();
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) { return false; }
	}

	private function mcp_restore_unverified_error() {
		return new \WP_Error( 'marr_mcp_prepare_rollback_unverified', __( 'MCPの接続準備を完了できず、設定をOFFに戻せたか確認できません。再実行せず、接続設定とユーザーの現在状態を確認してください。', 'editorial-task-advisor' ), array( 'status' => 503 ) );
	}

	/** Plaintext is returned only in the established successful AJAX response. */
	private function command_prepare_mcp_credentials_ajax() {
		$locale_state = Admin_UI_Localization::state();
		$dependency = MCP_Bridge::dependency_status();
		if ( empty( $dependency['compatible'] ) ) {
			wp_send_json_error( array_merge( $locale_state, array( 'message' => $this->plugin_ui_value( '対応するWordPress MCP Adapterを確認できません。' ) ) ), 409 ); return;
		}
		$was_enabled = MCP_Bridge::enabled();
		if ( ! $was_enabled && MCP_Bridge::managed_by_constant() ) {
			wp_send_json_error( array_merge( $locale_state, array( 'message' => $this->plugin_ui_value( 'MCP連携はサーバー設定でOFFに固定されています。' ) ) ), 409 ); return;
		}
		$receipt = array(); $authorization = \MARR\Rebuild\Admin\HumanMCP::authorization( true, $receipt );
		if ( is_wp_error( $authorization ) ) {
			$data = $authorization->get_error_data(); $status = is_array( $data ) && 403 === (int) ( $data['status'] ?? 0 ) ? 403 : 409;
			wp_send_json_error( array_merge( $locale_state, array( 'message' => $this->plugin_ui_value( $authorization->get_error_message() ), 'code' => $authorization->get_error_code(), 'operation' => $receipt ) ), (int) $status ); return;
		}
		if ( ! $was_enabled ) {
			$saved = Settings::save_partial( array( 'mcp_external_ai_enabled' => 1 ) );
			if ( ! is_array( $saved ) ) {
				$off = $this->mcp_restore_disabled(); $error = $off ? ( is_wp_error( $saved ) ? $saved : new \WP_Error( 'marr_mcp_setting_unverified', __( 'MCP設定を保存して読み戻し確認できません。設定の現在状態を確認し、同じ操作を繰り返さないでください。', 'editorial-task-advisor' ) ) ) : $this->mcp_restore_unverified_error();
				wp_send_json_error( array_merge( $locale_state, array( 'message' => $this->plugin_ui_value( $error->get_error_message() ), 'code' => $error->get_error_code(), 'mcp_off_verified' => $off, 'operation' => $receipt ) ), 503 ); return;
			}
		}
		$result = MCP_Bridge::provision_reader_credentials( $authorization );
		if ( is_wp_error( $result ) ) {
			$off = ! $was_enabled && ! MCP_Bridge::managed_by_constant() ? $this->mcp_restore_disabled() : null;
			$error = $result;
			$data = $result->get_error_data(); $original_status = is_array( $data ) && 403 === (int) ( $data['status'] ?? 0 ) ? 403 : 409;
			if ( $receipt['created_user_id'] > 0 ) {
				$error = new \WP_Error( 'marr_mcp_human_created_partial', __( 'MCP接続用ユーザーを作成しましたが、接続準備を完了できません。ユーザーは削除していません。同じ操作を繰り返さず、サイト管理者に権限とWordPressのユーザー・Application Passwordの現在状態を確認してもらってください。', 'editorial-task-advisor' ), array( 'status' => $original_status ) );
			} elseif ( $receipt['role_reconciliation_attempted'] || $receipt['user_update_attempted'] || $receipt['delete_attempts'] || $receipt['credential_create_attempted'] ) {
				$error = new \WP_Error( 'marr_mcp_human_partial', __( 'MCP接続準備を完了できません。ロール・ユーザー・認証情報が変更済みの可能性があります。同じ操作を繰り返さず、サイト管理者に権限と現在の保存状態を確認してもらってください。', 'editorial-task-advisor' ), array( 'status' => $original_status ) );
			}
			if ( false === $off ) { $error = $this->mcp_restore_unverified_error(); }
			$data = $error->get_error_data(); $status = is_array( $data ) && in_array( (int) ( $data['status'] ?? 0 ), array( 403, 409, 503 ), true ) ? (int) $data['status'] : 500;
			wp_send_json_error( array_merge( $locale_state, array( 'message' => $this->plugin_ui_value( $error->get_error_message() ), 'code' => $error->get_error_code(), 'mcp_off_verified' => $off, 'operation' => $receipt ) ), (int) $status ); return;
		}
		wp_send_json_success( array_merge( $locale_state, array(
			'endpoint' => esc_url_raw( (string) $result['endpoint_url'] ),
			'username' => sanitize_user( (string) $result['username'], true ),
			'applicationPassword' => (string) $result['application_password'],
			'allowlistCount' => (int) $result['allowlist_count'],
			'message' => $this->plugin_ui_value( '読み取り専用の接続情報を準備しました。Application Passwordはこの画面を離れる前に外部AIへ設定してください。' ),
		) ) );
	}

	private function command_test_google() {
		$credential = Google::credential_status();
		if ( is_wp_error( $credential ) ) {
			$this->result_redirect( $credential, '' );
		}
		$ranges = array( 'startDate' => gmdate( 'Y-m-d', time() - 10 * DAY_IN_SECONDS ), 'endDate' => gmdate( 'Y-m-d', time() - 3 * DAY_IN_SECONDS ), 'dimensions' => array( 'page' ), 'dimensionFilterGroups' => Settings::gsc_page_filter_groups(), 'type' => 'web', 'rowLimit' => 1, 'dataState' => 'final' );
		$gsc = Google::gsc_query( (string) Settings::get( 'gsc_site_url', '' ), $ranges );
		if ( is_wp_error( $gsc ) ) {
			$this->result_redirect( $gsc, '' );
		}
		$ga4 = Google::ga4_run_report( (string) Settings::get( 'ga4_property_id', '' ), array( 'dateRanges' => array( array( 'startDate' => '7daysAgo', 'endDate' => '3daysAgo' ) ), 'dimensions' => array( array( 'name' => 'landingPage' ) ), 'metrics' => array( array( 'name' => 'sessions' ) ), 'limit' => '1' ) );
		$this->result_redirect( $ga4, 'Google検索データとアクセス解析データを読み取れることを確認しました。' );
	}

	private function command_save_ui_language() {
		$value = isset( $_POST['marr_ui_language'] ) ? sanitize_text_field( wp_unslash( $_POST['marr_ui_language'] ) ) : 'auto';
		if ( ! in_array( $value, array( 'auto', 'ja', 'en_US' ), true ) ) { $value = 'auto'; }
		$user_id = (int) get_current_user_id();
		$previous = (string) get_user_meta( $user_id, 'aedfw_admin_ui_language', true );
		if ( 'auto' === $value ) {
			delete_user_meta( $user_id, 'aedfw_admin_ui_language' );
		} else {
			update_user_meta( $user_id, 'aedfw_admin_ui_language', $value );
		}
		if ( (string) get_user_meta( $user_id, 'aedfw_admin_ui_language', true ) !== ( 'auto' === $value ? '' : $value ) ) {
			wp_die( esc_html( Admin_UI_Format::text( '表示言語を保存できませんでした。もう一度お試しください。' ) ) );
		}
		if ( ! Admin_UI_Localization::rotate_preference_epoch() ) {
			if ( '' === $previous ) { delete_user_meta( $user_id, 'aedfw_admin_ui_language' ); }
			else { update_user_meta( $user_id, 'aedfw_admin_ui_language', $previous ); }
			wp_die( esc_html( Admin_UI_Format::text( '表示言語を保存できませんでした。もう一度お試しください。' ) ) );
		}
		$view = isset( $_POST['marr_return_view'] ) ? sanitize_key( wp_unslash( $_POST['marr_return_view'] ) ) : 'dashboard';
		wp_safe_redirect( $this->ui_language_return_url( $view ) );
		exit;
	}
}
