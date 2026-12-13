<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

final class Privacy {
	public static function register() {
		add_action( 'admin_init', array( __CLASS__, 'suggest_policy_text' ) );
	}

	public static function suggest_policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) { return; }
		$text = '<p>' . esc_html__( 'AI編集部は、サイト運営支援のため、設定に応じてGoogle Search ConsoleおよびGoogle Analyticsから検索・アクセス指標を取得する場合があります。', 'editorial-task-advisor' ) . '</p>';
		$text .= '<p>' . esc_html__( '記事の構成案とリライト計画はサイト内で作成します。AI送信先のプレビューとキーの保存では、記事も認証情報もプロバイダーに送信しません。改善用の利用状況集計は初期OFFです。管理者が別途同意した場合のみ、決められた操作要求件数とエラー分類をこのサイト内で最大30日分集計します。期限切れ記録は次回のプラグイン実行時に削除し、ローカル集計の停止では集計と書き出し用識別子を削除しますが、外部共有の削除確認に必要な専用キーは別に保持します。外部共有は初期OFFで、別の管理者同意がある場合だけCOMDECISの固定HTTPS受信先へ集計を送ります。書き出すレポートには集計値と製品・版・実行環境の大きな版番号・対象日・用途限定のランダム識別子が含まれます。記事・URL・メールアドレス・IP・ユーザーID・認証情報は含めません。外部共有には製品・共有先・同意版と用途に限定した専用のランダム送信キーを使い、WordPress・サポート・Freemiusの認証情報を使いません。停止すると先に共有をOFFにし、専用キーで受け付けた集計の削除確認まで、その削除依頼にだけキーを保持します。通信結果不明やオフラインでは削除完了を表示しません。すでに送信許可済みの通信は完了する場合があります。通常のホスティングログには接続元IPなどが記録される場合があります。共有済みデータの削除と、重複再受付を防ぐ最小限のハッシュ記録の保持は区別します。', 'editorial-task-advisor' ) . '</p>';
		$text .= '<p>' . esc_html__( '管理者が不具合報告画面から送信すると、diagnostics.aieditorialdesk.com に診断情報、入力した症状メモ、選んだ画像が送られます。自動で作成する診断情報はバージョン、接続状態、安全設定などに限り、記事本文、APIキー、Googleトークン、メールアドレス、秘密鍵、WordPress管理者パスワードを含みません。サービスは受付番号を返し、診断本文を暗号化して保存します。初期設定では90日を過ぎると削除処理の対象になります。送信元IDと署名用情報はこのサイトのデータベースに保存します。', 'editorial-task-advisor' ) . '</p>';
		$text .= '<p>' . esc_html__( '有効な送信元登録がない場合、報告時にランダムなインストールID、プラグインと通信方式のバージョン、送信への同意を診断サービスに登録します。サービスがIDまたは署名を拒否した場合に限り、その操作内で再登録し、同じ報告を1回だけ再送します。', 'editorial-task-advisor' ) . '</p>';
		$text .= '<p>' . esc_html__( '管理者が受付状況を確認すると、保存済みの受付番号と登録情報を使って署名付きの照会を送ります。診断情報、症状メモ、添付画像は再送しません。', 'editorial-task-advisor' ) . '</p>';
		$text .= '<p>' . esc_html__( '不具合報告には、利用者が自分で選んだPNG・JPEG・WebP画像を最大3枚まで任意添付できます。画面の自動撮影やメディアライブラリからの自動収集は行いません。添付画像は送信前にプレビューして削除できます。画像内のAPIキー、Application Password、メールアドレスなどを自動的に検出・消去する機能はないため、秘密情報や個人情報が写っていないことを送信前に確認してください。', 'editorial-task-advisor' ) . '</p>';
		$text .= '<p>' . esc_html__( '外部AI連携（MCP）は初期状態で無効です。有効にした場合も、MARRが明示的に許可した読み取り情報だけを公開し、公開・差し替え・削除・設定変更・予算変更の権限は外部AIへ渡しません。', 'editorial-task-advisor' ) . '</p>';
		$text .= '<p>' . esc_html__( '基本設定で管理者が明示的に有効化した場合だけ、欧州中央銀行（ECB）の公開Data Portal APIからUSD/JPY参考為替レートを取得します。初期状態はOFFで、取得値は表示用の参考換算にだけ使います。', 'editorial-task-advisor' ) . '</p>';
		$text .= '<p>' . esc_html__( '販売版ではFreemius WordPress SDKを、Free版の任意の利用情報共有、Proライセンス認証、アカウント管理、購入および有料版更新配布に使用します。Free版の情報共有はFreemius標準の同意画面でスキップでき、スキップしてもFree機能は利用できます。Pro版では利用権確認と更新配布のためFreemiusとの通信が必要です。', 'editorial-task-advisor' ) . '</p>';
		$text .= '<p>' . esc_html__( '現在版は、プラグイン削除時にMARRの設定・履歴・専用テーブルを自動削除しません。公開記事も削除しません。必要な保持期間と削除方針は、サイトの実際の運用に合わせて決めてください。', 'editorial-task-advisor' ) . '</p>';
		$text .= '<p>' . wp_kses_post( __( '外部サービスの条件も確認してください: <a href="https://openai.com/policies/services-agreement/">OpenAI Services Agreement</a> / <a href="https://openai.com/policies/privacy-policy/">OpenAI Privacy Policy</a> / <a href="https://policies.google.com/terms">Google 利用規約</a> / <a href="https://policies.google.com/privacy">Google プライバシーポリシー</a> / <a href="https://freemius.com/privacy/">Freemius Privacy Policy</a> / <a href="https://freemius.com/terms/">Freemius Terms</a> / <a href="https://data.ecb.europa.eu/help/api/overview">ECB Data Portal API</a>。サイトの実際の利用方法に合わせてこの文面を編集してください。', 'editorial-task-advisor' ) ) . '</p>';
		wp_add_privacy_policy_content( 'ほぼ自動AI編集部' , wp_kses_post( wpautop( $text ) ) );
	}
}
