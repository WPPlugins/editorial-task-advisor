<?php
namespace MARR\Rebuild\Feedback;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Administrator controls for a separately consented, fixed-recipient sharing purpose. */
final class SharingControls {

	/** Only the safe presentation projection is accepted; tokens are never rendered. */
	public static function render( $safe ) {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
		if ( is_wp_error( $safe ) || ! is_array( $safe ) || ! is_bool( $safe['enabled'] ?? null )
			|| ! is_string( $safe['revision'] ?? null ) || ( '' !== $safe['revision'] && ! self::uuid( $safe['revision'] ) )
			|| ! in_array( $safe['phase'] ?? null, array( 'off', 'enroll', 'active', 'erase' ), true )
			|| ( in_array( $safe['phase'], array( 'enroll', 'active' ), true ) !== $safe['enabled'] ) ) {
			echo '<p role="status">' . esc_html__( '外部共有の設定を確認できません。共有・削除の完了として扱いません。', 'editorial-task-advisor' ) . '</p>';
			return;
		}
		$enabled = $safe['enabled'];
		$phase = $safe['phase'];
		$status = is_string( $safe['status'] ?? null ) ? $safe['status'] : '';
		echo '<section class="marr-feedback-sharing" aria-labelledby="marr-feedback-sharing-title"><h3 id="marr-feedback-sharing-title">' . esc_html__( 'COMDECISへの集計共有（任意）', 'editorial-task-advisor' ) . '</h3>';
		echo '<p>' . esc_html__( '外部共有は初期設定でOFFです。上のローカル集計とは別の同意です。共有するには、先にローカル集計を有効にしてください。ローカル集計だけを使うこともできます。サポート診断・Freemiusの同意とは別です。', 'editorial-task-advisor' ) . '</p>';
		echo '<p>' . esc_html__( '共有先はCOMDECISの製品改善用受信先に固定されています。共有先の変更や、サポート用・購入用の認証情報の入力は不要です。', 'editorial-task-advisor' ) . '<br><code>' . esc_html( 'https://aieditorialdesk.com/wp-json/comdecis-feedback/v1/' ) . '</code></p>';
		echo '<p>' . esc_html__( '共有レポートは、形式・製品・製品版・集計定義版・受信先・同意版・用途限定のランダム識別子2つ・版種別・実行環境・開始日・終了日・集計値の13項目です。集計値は決められた8分類までです。記事本文、URL、メールアドレス、IP、ユーザーID、ライセンス情報、認証情報、Cookie、操作内容の自由文はレポートに含めません。', 'editorial-task-advisor' ) . '</p>';
		echo '<p>' . esc_html__( '送信の登録には、製品と用途ごとのランダム識別子と専用キーを使います。購入者本人の確認には使いません。送信先の通常のサーバーログには接続元IPなどの通信情報が記録される場合があり、プラグインから完全には制御できません。', 'editorial-task-advisor' ) . '</p>';
		echo '<p role="status" aria-live="polite">' . esc_html( self::status_text( $enabled, $phase, $status ) ) . '</p>';
		if ( self::uuid( $safe['purpose_id'] ?? null ) ) {
			echo '<p>' . esc_html__( 'この製品の共有用途識別子：', 'editorial-task-advisor' ) . ' <code>' . esc_html( $safe['purpose_id'] ) . '</code></p>';
		}
		if ( ! $enabled && 'off' === $phase ) {
			self::form( 'remote_enable', $safe['revision'], 'この範囲で集計をCOMDECISへ共有する', true );
		}
		if ( $enabled || 'erase' === $phase ) {
			self::form( 'remote_stop', $safe['revision'], '共有を停止し受信済み集計の削除を依頼', false );
		}
		if ( $enabled && in_array( $status, array( 'pending_unknown', 'paused', 'enroll_pending' ), true ) ) {
			self::form( 'remote_retry', $safe['revision'], '同じ共有処理を再確認', false );
		}
		self::preview( $safe );
		echo '<p>' . esc_html__( '停止後は、新しい共有と共有の再試行を止め、受信済み集計の削除を依頼します。すでに送信を開始した通信は完了する場合があります。削除確認までは、削除依頼のためだけに専用キーをサイト内に保持します。通信できない場合は削除完了を表示しません。ローカル集計は別に停止できます。', 'editorial-task-advisor' ) . '</p>';
		echo '<p>' . esc_html__( '受信先の集計データの保存対象は最大30日分です。期限切れの記録は次の受信・保守処理で削除します。再受付防止の最小限のハッシュは、この期間後や削除後も保持します。停止・削除は、手動で書き出したコピーや通常のサーバーログの消去を意味しません。', 'editorial-task-advisor' ) . '</p></section>';
	}

	private static function uuid( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $value );
	}

	private static function status_text( $enabled, $phase, $status ) {
		if ( 'erase' === $phase ) { return __( '外部共有はOFFです。受信済み集計の削除確認を待っています。削除完了とは扱いません。', 'editorial-task-advisor' ); }
		if ( ! $enabled ) {
			if ( 'erased' === $status ) { return __( '外部共有はOFFです。この専用送信キーで受け付けた集計の削除を確認しました。', 'editorial-task-advisor' ); }
			if ( in_array( $status, array( 'erase_unknown', 'pending_unknown', 'conflict', 'expired' ), true ) ) { return __( '外部共有はOFFです。受信先での削除結果は確認できていません。', 'editorial-task-advisor' ); }
			return __( '外部共有はOFFです。', 'editorial-task-advisor' );
		}
		if ( 'enroll' === $phase || 'enroll_pending' === $status ) { return __( '共有への同意を保存しました。受信先への登録確認を待っています。共有完了とは扱いません。', 'editorial-task-advisor' ); }
		if ( in_array( $status, array( 'pending_unknown', 'paused', 'expired', 'conflict' ), true ) ) { return __( '共有設定は有効ですが、直前の処理結果を確認できないか、共有を一時停止しています。共有完了とは扱いません。', 'editorial-task-advisor' ); }
		if ( 'active' === $phase && 'active' === $status ) { return __( '共有設定は有効です。準備した集計を保守処理で共有します。処理中のレポートは、受信確認まで完了として扱いません。', 'editorial-task-advisor' ); }
		return __( '共有設定は有効ですが、処理結果はまだ確認できていません。', 'editorial-task-advisor' );
	}

	private static function form( $operation, $revision, $label, $consent ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="marr-inline"><input type="hidden" name="action" value="marr_usage_feedback"><input type="hidden" name="feedback_op" value="' . esc_attr( $operation ) . '"><input type="hidden" name="feedback_revision" value="' . esc_attr( $revision ) . '">';
		wp_nonce_field( 'marr_usage_feedback' );
		if ( $consent ) {
			echo '<label><input type="checkbox" name="feedback_confirm" value="1" required> ' . esc_html__( '上記の送信先・項目・保存期間と停止時の扱いを確認し、COMDECISへの集計共有に同意します。ローカル集計への同意とは別です。', 'editorial-task-advisor' ) . '</label> ';
		}
		echo '<button type="submit" class="button">' . esc_html( \MARR\Admin_UI_Format::text( $label ) ) . '</button></form>';
	}

	private static function preview( array $safe ) {
		$report = $safe['pending_report'] ?? array();
		if ( ! $report ) { return; }
		if ( ! defined( 'COMDECIS\\Feedback\\V1\\Protocol::IMPLEMENTATION_VERSION' ) || '1' !== \COMDECIS\Feedback\V1\Protocol::IMPLEMENTATION_VERSION
			|| ! \COMDECIS\Feedback\V1\Protocol::valid_report( $report, AEDPolicy::definition() ) || ( $report['purpose_id'] ?? null ) !== ( $safe['purpose_id'] ?? null ) ) {
			echo '<p role="status">' . esc_html__( '準備済み共有レポートを確認できません。共有完了として扱いません。', 'editorial-task-advisor' ) . '</p>';
			return;
		}
		echo '<details><summary>' . esc_html__( '共有対象のレポートを確認', 'editorial-task-advisor' ) . '</summary><p>' . esc_html__( 'このレポートには、製品・版・実行環境・対象期間と用途限定のランダム識別子も含まれます。コピーは共有の再実行や新たな同意にはなりません。', 'editorial-task-advisor' ) . '</p><div data-marr-feedback-copy-scope><textarea class="large-text code" rows="8" readonly data-marr-feedback-export aria-label="' . esc_attr__( '共有する改善用集計レポート', 'editorial-task-advisor' ) . '">' . esc_textarea( \COMDECIS\Feedback\V1\Protocol::canonical( $report ) ) . '</textarea><p><button type="button" class="button" data-marr-copy-feedback>' . esc_html__( '共有レポートをコピー', 'editorial-task-advisor' ) . '</button> <span role="status" aria-live="polite" data-marr-copy-feedback-status></span></p></div></details>';
	}
}
