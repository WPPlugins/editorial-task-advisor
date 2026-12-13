<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Explicitly reused presentation/domain resources from the reference Admin.
 * Route registration, HTTP validation and authorization live in MARR\Rebuild\Admin.
 */

trait Admin_Published_Commands {

	private function command_affiliate_rollback() { $result=Affiliate_Record_Store::rollback(absint($_POST['post_id']??0),isset($_POST['record_id'])?wp_unslash($_POST['record_id']):'',array('human_approved'=>true,'approved_by_user_id'=>get_current_user_id())); $this->result_redirect($result,'AI編集部所有の収益化記録をロールバックしました。'); }

	private function command_refresh_article_health() {
		// Refresh persists per-article checks. Require an explicit editable object,
		// not the ambient post that get_post( 0 ) would otherwise use.
		$raw_post_id = isset( $_POST['post_id'] ) && is_string( $_POST['post_id'] ) ? wp_unslash( $_POST['post_id'] ) : '';
		$post_id = (int) $raw_post_id;
		if ( $post_id < 1 || (string) $post_id !== $raw_post_id || ! get_post( $post_id ) instanceof \WP_Post || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( '対象の記事が存在しないか、編集する権限がありません。記事とアカウントの編集権限を確認してください。', 'editorial-task-advisor' ), '', array( 'response' => 403 ) );
			return;
		}
		$result = Published_Article_Health::refresh( $post_id, true );
		$this->result_redirect( $result, '公開後の記事状態を更新しました。記事本文や外部サービスは変更していません。' );
	}
}
