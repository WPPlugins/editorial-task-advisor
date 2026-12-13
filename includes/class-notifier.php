<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Notifier {
	public static function test() {
		$email = (string) Settings::get( 'notification_email', '' );
		if ( ! is_email( $email ) ) {
			return new \WP_Error( 'marr_notification_email_missing', '設定欄へ有効な通知メールアドレスを保存してください。' );
		}

		$subject = '【AI編集部 通知テスト】' . Site_Profile::brand_name();
		$body    = "WordPressから通知メールを送信できました。\n\nこのテストではOpenAI APIを呼んでいないため、API費用は発生していません。\nサイト: " . home_url( '/' ) . "\n送信時刻: " . DB::now_mysql() . ' UTC';
		$sent    = wp_mail( $email, $subject, $body, array( 'Content-Type: text/plain; charset=UTF-8' ) );
		if ( ! $sent ) {
			DB::event( 0, 'warning', 'mail_test_failed', '通知メールの試験送信に失敗しました。' );
			return new \WP_Error( 'marr_notification_test_failed', 'WordPressは通知メールを送信できませんでした。メール設定またはサーバー側の送信制限を確認してください。' );
		}

		DB::event( 0, 'info', 'mail_test_sent', '通知メールの試験送信に成功しました。' );
		return true;
	}

	public static function success( array $run, array $record, array $saved, array $result ) {
		$subject = '【AIリライト完成】' . $record['title'];
		$body = array(
			'確認用のリライト原稿ができました。公開中の記事はまだ変更されていません。',
			'',
			'記事: ' . $record['title'],
			'公開URL（変更なし）: ' . $record['url'],
			'巡回: ' . (int) $run['cycle'],
			'文字数: ' . (int) $result['assembled']['character_count'],
			'推定API費用: $' . number_format( (float) $run['estimated_cost_usd'], 4 ),
			'編集画面: ' . $saved['edit_url'],
			'プレビュー: ' . $saved['preview_url'],
			'カバー画像: ' . $saved['media_url'],
			'',
			'確認後、AI編集部の比較画面から「この内容に差し替える」を押すと、タイトル・URLを維持したまま公開記事へ反映できます。',
			'タイトル・公開URL・元記事IDは変更していません。',
		);
		self::send( $subject, implode( "\n", $body ), 'success', (int) $run['id'] );
	}

	public static function paused( array $run, $message ) {
		$subject = '【AIリライト停止】記事ID ' . (int) $run['source_post_id'];
		$body    = "安全確認のため処理を停止しました。元記事は変更していません。\n\n段階: " . $run['stage'] . "\n理由: " . wp_strip_all_tags( DB::redact_log_text( $message ) ) . "\n実行ID: " . (int) $run['id'];
		self::send( $subject, $body, 'error', (int) $run['id'] );
	}

	public static function scheduler_stale( array $health ) {
		$age = isset( $health['age_seconds'] ) ? max( 0, (int) $health['age_seconds'] ) : 0;
		$last = isset( $health['last_tick'] ) && is_array( $health['last_tick'] ) ? $health['last_tick'] : array();
		$subject = '【AI編集部 自動チェックの確認】長時間起動を確認できません';
		$body = "AI編集部の毎日の自動チェックを長時間確認できません。原稿作成や公開が勝手に始まることはありません。\n\n経過: 約" . (int) floor( $age / 60 ) . "分\n最終起動: " . (string) ( $last['created_at'] ?? '不明' ) . " UTC\n起動元: " . (string) ( $last['source'] ?? '不明' ) . "\n状態: " . (string) ( $last['status'] ?? '不明' ) . "\n管理画面の「履歴・保守」で自動チェックの状態を確認してください。技術情報ではWordPressの定期実行状態も確認できます。";
		self::send( $subject, $body, 'error', 0 );
	}


	public static function scheduler_degraded( array $health ) {
		$last = isset( $health['last_tick'] ) && is_array( $health['last_tick'] ) ? $health['last_tick'] : array();
		$count = max( 0, (int) ( $health['consecutive_errors'] ?? ( $last['consecutive_errors'] ?? 0 ) ) );
		$subject = '【AI編集部 自動チェック連続エラー】' . $count . '回連続';
		$body = "AI編集部の定期確認自体は起動していますが、処理結果が連続してエラーになっています。原稿作成や公開が勝手に始まることはありません。\n\n連続エラー: " . $count . "回\n最終起動: " . (string) ( $last['created_at'] ?? '不明' ) . " UTC\n起動元: " . (string) ( $last['source'] ?? '不明' ) . "\nエラー: " . wp_strip_all_tags( DB::redact_log_text( (string) ( $last['message'] ?? '不明' ) ) ) . "\n管理画面の「履歴・保守」で定期実行の状態を確認してください。";
		self::send( $subject, $body, 'error', 0 );
	}


	public static function is_scheduler_problem_notice( $notice ) {
		if ( ! is_array( $notice ) || 'error' !== (string) ( $notice['type'] ?? '' ) || 0 !== (int) ( $notice['run_id'] ?? 0 ) ) {
			return false;
		}
		$message = (string) ( $notice['message'] ?? '' );
		return 0 === strpos( $message, '【AI編集部 自動チェック' );
	}

	public static function scheduler_recovered( array $last_tick ) {
		$subject = '【AI編集部 自動チェック復旧】定期確認を確認';
		$body = "AI編集部の毎日の自動チェックが正常状態へ戻りました。原稿作成や公開が勝手に始まることはありません。\n\n最終起動: " . (string) ( $last_tick['created_at'] ?? '不明' ) . " UTC\n起動元: " . (string) ( $last_tick['source'] ?? '不明' ) . "\n状態: " . (string) ( $last_tick['status'] ?? '不明' );
		self::send( $subject, $body, 'success', 0 );
	}

	public static function republished( $source_id, $title, $url ) {
		$subject = '【再公開を確認】' . $title;
		$body    = "WordPress上で人が行った再公開を記録しました。\n\n記事: $title\nURL: $url\n元記事ID: " . (int) $source_id;
		self::send( $subject, $body, 'success', 0 );
	}

	private static function send( $subject, $body, $type, $run_id ) {
		$subject = trim( preg_replace( '/[\r\n]+/u', ' ', wp_strip_all_tags( (string) $subject ) ) );
		if ( function_exists( 'mb_substr' ) ) {
			$subject = mb_substr( $subject, 0, 250, 'UTF-8' );
		} else {
			$subject = substr( $subject, 0, 250 );
		}
		$notice = array(
			'type'       => sanitize_key( (string) $type ),
			'message'    => $subject,
			'run_id'     => (int) $run_id,
			'created_at' => DB::now_mysql(),
		);
		if ( ! DB::write_state_option_verified( 'marr_last_notice', $notice ) ) {
			DB::event( (int) $run_id, 'warning', 'notice_state_write_failed', '直近通知の管理画面表示状態を保存・読み戻し確認できませんでした。メール送信可否とは分離して扱います。' );
		}
		$email = Settings::get( 'notification_email', '' );
		if ( is_email( $email ) ) {
			$sent = wp_mail( $email, $subject, (string) $body, array( 'Content-Type: text/plain; charset=UTF-8' ) );
			if ( ! $sent ) {
				DB::event( $run_id, 'warning', 'mail_failed', '通知メールを送信できませんでした。' );
			}
		}
	}
}
