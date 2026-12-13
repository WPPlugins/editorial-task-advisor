<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-admin-ui-localization.php';

/**
 * Read-only presentation helper for human-readable explanations.
 *
 * It decodes already stored analysis snapshots and summarizes which local or
 * connected data sources contributed to a recommendation. It performs no HTTP
 * requests and no WordPress/database writes.
 */
final class Explainability {
	const CONTRACT_VERSION = 'user-explainability-v8';

	public static function source_snapshot( array $settings, array $decision_status, array $decision_freshness, array $gsc_detail_status, array $revenue_import_status, array $internal_links_compat ) {
		$corpus = Corpus::freshness();
		$content_counts = self::public_content_counts( (int) ( $corpus['current_count'] ?? 0 ) );
		$analysis_ready = ! empty( $decision_freshness['fresh'] );
		$analysis_time = trim( (string) ( $decision_freshness['created_at'] ?? '' ) );
		$gsc_configured = trim( (string) ( $settings['gsc_site_url'] ?? '' ) ) !== '';
		$ga4_configured = trim( (string) ( $settings['ga4_property_id'] ?? '' ) ) !== '';
		$internal_links_enabled = ! empty( $settings['internal_links_observation_enabled'] );

		return array(
			'contract' => self::CONTRACT_VERSION,
			'content_counts' => $content_counts,
			'analysis_ready' => $analysis_ready,
			'analysis_time' => $analysis_time,
			'items' => array(
				array(
					'label' => 'WordPressの記事データ',
					'status' => ! empty( $corpus['fresh'] ) ? Connection_State::label( Connection_State::ACTIVE ) : Connection_State::label( Connection_State::ATTENTION ),
					'tone' => ! empty( $corpus['fresh'] ) ? 'good' : 'warn',
					'purpose' => '記事本文、更新日、見出し、カテゴリ、既存リンクなどを確認します。',
					'detail' => Admin_UI_Format::text( '確認済みの公開記事: {posts} / 固定ページ: {pages} / 合計: {total}。記事情報: {status}', array( 'posts'=>array( 'type'=>'count', 'value'=>$content_counts['posts'], 'unit'=>'post' ), 'pages'=>array( 'type'=>'count', 'value'=>$content_counts['pages'], 'unit'=>'page' ), 'total'=>array( 'type'=>'count', 'value'=>$content_counts['total'], 'unit'=>'item' ), 'status'=>array( 'type'=>'ui', 'value'=>! empty( $corpus['fresh'] ) ? '最新です。' : '更新が必要です。' ) ) ),
				),
				array(
					'label' => 'Google検索データ（Google Search Console）',
					'status' => $gsc_configured ? ( ! empty( $gsc_detail_status['complete'] ) ? Connection_State::label( Connection_State::ACTIVE ) : Connection_State::label( Connection_State::PREPARING ) ) : Connection_State::label( Connection_State::NOT_CONNECTED ),
					'tone' => $gsc_configured ? ( ! empty( $gsc_detail_status['complete'] ) ? 'good' : 'warn' ) : 'neutral',
					'purpose' => 'Google検索で、記事が何回表示され、何回クリックされ、どのくらいの順位にいるかを確認します。',
					'detail' => $gsc_configured ? self::gsc_coverage_detail( $gsc_detail_status ) : 'Google検索データ（Google Search Console）が未設定です。',
				),
				array(
					'label' => 'Googleアクセス解析（Google Analytics）',
					'status' => $ga4_configured ? Connection_State::label( Connection_State::ACTIVE ) : Connection_State::label( Connection_State::NOT_CONNECTED ),
					'tone' => $ga4_configured ? 'good' : 'neutral',
					'purpose' => 'Google Analyticsを使い、訪問数、読まれ方、滞在時間、スクロール状況などを確認します。',
					'detail' => $ga4_configured ? '取得できたGoogle Analyticsのアクセスデータを判断材料に含めます。技術情報ではGA4と表示する場合があります。' : 'Googleアクセス解析（Google Analytics）が未設定です。',
				),
				array(
					'label' => 'サイト内部の品質チェック',
					'status' => ! empty( $corpus['fresh'] ) ? Connection_State::label( Connection_State::ACTIVE ) : Connection_State::label( Connection_State::ATTENTION ),
					'tone' => ! empty( $corpus['fresh'] ) ? 'good' : 'neutral',
					'purpose' => '情報の古さ、重複、見出し、メタ情報、内部リンク不足などを確認します。',
					'detail' => '外部AIではなく、サイト内データを使った決められたルールで確認します。',
				),

				array(
					'label' => '内部リンク情報',
					'status' => $internal_links_enabled ? Connection_State::label( Connection_State::ACTIVE ) : Connection_State::label( Connection_State::OFF ),
					'tone' => $internal_links_enabled ? 'good' : 'neutral',
					'purpose' => 'どの記事からどの記事へリンクされているかを確認し、リンク不足の候補を探します。',
					'detail' => Commercial::is_free_code() ? Admin_UI_Format::text( 'Freeではサイト内のリンクを確認できます。リンクは追加・変更しません。' ) : ( $internal_links_enabled ? ( ! empty( $internal_links_compat['write_ready'] ) ? 'まず候補を探し、リンク元・リンク先・理由を確認します。条件を満たした候補は、内部リンク画面から追加できます。現在の自サイト版では実際の追加にInternal Links Managerを利用します。' : 'まず候補を探して一覧を確認します。候補を見るだけでは記事は変わりません。実際に追加するには内部リンク画面で次の操作を行います。' ) : '現在の版では、内部リンク候補を改善おすすめの順位付けには使用していません。原稿作成時の内部リンク処理は別に行います。' ),
				),
			),
			'pipeline' => array(
				array( 'step' => 1, 'title' => 'サイトの状態を確認する', 'detail' => '公開中の記事全体をこのサイト内で確認して文体・構成の傾向をつかみます。Google Search Console・Google Analyticsは接続されている場合だけ追加の判断材料として確認し、内部リンク情報は有効な範囲だけを使います。' ),
				array( 'step' => 2, 'title' => '今日の候補を比べる', 'detail' => '検索状況、読まれ方、記事の古さ、既存記事との重なりなどを、それぞれ独立したルールで確認します。' ),
				array( 'step' => 3, 'title' => '理由付きでおすすめする', 'detail' => '既存記事のリライト、新規記事、今日は何もしない、から優先候補を示します。この段階では原稿を作りません。' ),
				array( 'step' => 4, 'title' => 'あなたが内容を確認して決める', 'detail' => 'リライトは準備画面で元記事・今回の指示・残す候補を確認します。新規記事は見込み、判断材料、サイトとの相性、既存記事との重なり、AI編集部のおすすめを確認します。編集上のおすすめは、安全上の問題でない限り人間が最終判断できます。' ),
				array( 'step' => 5, 'title' => '原稿作成前の安全確認を行う', 'detail' => 'あなたが原稿作成を選んだ後、AI接続、予算、保存先、権限、実行状態などを確認します。安全条件を満たさない場合は、有料生成を始める前に停止します。' ),
				array( 'step' => 6, 'title' => '確認用原稿を作り、人間へ返す', 'detail' => '安全確認を通過した実行だけWeb調査と原稿作成へ進みます。完成後は確認待ちで止まり、公開・差し替えは人間が判断します。' ),
			),
			'search_ai_evidence' => array(
				'contract' => 'search-ai-evidence-v1',
				'official_guidance_version' => 'google-ai-features-current',
				'official_guidance_url' => 'https://developers.google.com/search/docs/appearance/ai-features?hl=ja',
				'principle' => Editorial_Understanding::text( 'Googleの生成AI検索でも通常のSEOの基礎を分断せず、読者に役立つ固有の内容、クロール・インデックス可能性、内部リンク、ページ体験、Search Console等の確認できる根拠を使います。' ),
				'used' => array(
					array( 'source'=>'Search Console', 'kind'=>Editorial_Understanding::text( '実測' ), 'detail'=>$gsc_configured ? Editorial_Understanding::text( '通常のGoogle検索データを判断材料に含めます。' ) : Editorial_Understanding::text( '未接続のため現在は使用していません。' ) ),
					array( 'source'=>'Google Analytics', 'kind'=>Editorial_Understanding::text( '実測' ), 'detail'=>$ga4_configured ? Editorial_Understanding::text( '取得済みのアクセスデータを判断材料に含めます。' ) : Editorial_Understanding::text( '未接続のため現在は使用していません。' ) ),
					array( 'source'=>Editorial_Understanding::text( 'WordPress / サイト観測' ), 'kind'=>Editorial_Understanding::text( '内部実測' ), 'detail'=>Editorial_Understanding::text( '公開記事、更新日、構造、内部リンク等をサイト内で確認します。' ) ),
					array( 'source'=>Editorial_Understanding::text( '編集プロファイル' ), 'kind'=>Editorial_Understanding::text( '運営者方針' ), 'detail'=>( Commercial::is_free_code() ? Admin_UI_Format::text( '無料版のAI送信には保存済みの編集プロファイルを自動で含めません。' ) : Editorial_Understanding::text( '運営者が明示したサイト目的・編集方針を原稿生成へ反映します。現在は「今日のおすすめ」の順位決定には使用しません。' ) ) ),
					array( 'source'=>'Google Search Central', 'kind'=>Editorial_Understanding::text( '公式基準' ), 'detail'=>Editorial_Understanding::text( 'Google Search Centralの最新公式ガイドを説明上の基準にします。' ) ),
				),
				'not_used' => array(
					Editorial_Understanding::text( '独自AIOスコア' ),
					Editorial_Understanding::text( 'Google内部の非公開ランキング指標' ),
					Editorial_Understanding::text( 'ChatGPT・Perplexity・Copilotの引用監視' ),
					Editorial_Understanding::text( 'Search ConsoleのGenerative AI専用レポートをAPIで分離取得したデータ' ),
					Editorial_Understanding::text( 'AI掲載を保証する特殊なschema・llms.txt・AI専用マークアップ' ),
				),
				'dedicated_genai_report_note' => Editorial_Understanding::text( 'Search ConsoleのGenerative AI performance reportは一部サイトへ段階提供されていますが、このプラグインは現時点で専用レポートをAPI取得して分離表示しません。通常のSearch Console検索データを既存SEO判断に使用します。' ),
			),
			'generation_items' => array(
				array( 'label' => 'このサイトの文体・記事構成', 'detail' => Admin_UI_Format::text( '原稿作成前に、このサイトの{posts}を確認し、文体・見出し構成・記事長・リストなどの代表サンプルを参考にします。{pages}はサイトの文脈情報として確認し、記事の文体サンプルには含めません。すべての記事全文を外部AIへ送信せず、運営者が編集プロファイルで明示した方針を、公開記事から観測した傾向より優先します。', array( 'posts'=>array( 'type'=>'count', 'value'=>$content_counts['posts'], 'unit'=>'post' ), 'pages'=>array( 'type'=>'count', 'value'=>$content_counts['pages'], 'unit'=>'page' ) ) ) ),
				array( 'label' => '生成AIとWeb調査', 'detail' => '改善候補の順位付けでは生成AIへ丸投げせず、保存済みの検索・アクセス・サイト内部データを決められたルールで比較します。人間が原稿作成を開始した後は、必要に応じてWebで最新情報を確認し、原稿作成・情報源確認・品質確認にAIを使います。実際に確認したページを記録し、必要な根拠を確認できない場合は記事を書き換えず停止します。' ),
				array( 'label' => '既存記事を更新するときのルール', 'detail' => 'リライト準備で、元記事・今回だけ追加したいこと・残したい内容を人間が確認できます。元のタイトルや公開URLなど技術上必ず守る項目は変更できない安全ルールとして固定し、更新案は確認用の作業コピーへ作ります。最終確認と公開は人間が行います。' ),
				array( 'label' => '人間の最終確認', 'detail' => '完成後は確認用の下書きで停止します。公開・予約公開は人間が判断します。' ),
			),
			'output_map' => array(
				'existing' => array(
					'title' => '既存記事を更新するとき',
					'changes' => array( '本文', '検索結果などに使う記事説明文（メタディスクリプション）', 'カバー画像', '画像の説明文', '確認用作業コピーの代表画像（アイキャッチ）' ),
					'keeps' => array( '元の記事タイトル', '元の記事URL', '投稿者', '元記事のカテゴリ', '公開中の元記事そのもの' ),
					'note' => 'まず確認用の作業コピーへ反映します。元の公開記事へ直接上書きせず、人間が確認できる状態で止まります。',
				),
				'new' => array(
					'title' => '新しい記事を作るとき',
					'creates' => array( '本文', '検索向けの記事タイトル（SEOタイトル）', 'URL用の文字列（スラッグ）', '記事の短い説明（抜粋）', '検索結果などに使う記事説明文（メタディスクリプション）', 'カバー画像', '画像の説明文' ),
					'sets' => array( 'すでにあるカテゴリから1つ選択', '記事の代表画像（アイキャッチ）を設定', '確認用の下書きとして保存' ),
					'never' => array( '新しいカテゴリを勝手に作る', '自動で公開する', '自動で予約公開する' ),
					'note' => '最初に編集評価を行い、新規記事としての見込み、判断材料、サイトとの相性、既存記事との重なりを表示します。既存記事への統合をおすすめする場合も、原稿作成を始めるかは人間が決めます。',
				),
			),
			'plan_preview' => array(
				'note' => 'Freeでも、自分のAPIキーで新規本文とリライトができます。追加の編集・画像機能は別配布のProにあります。',
				'comparison' => array(
					array( 'label' => 'サイト全体を分析', 'free' => true, 'pro' => true ),
					array( 'label' => '編集プロファイルでサイト方針を指定', 'free' => true, 'pro' => true ),
					array( 'label' => '今日のおすすめタスクと判断理由', 'free' => true, 'pro' => true ),
					array( 'label' => 'Search Console・Analyticsを判断材料に利用', 'free' => true, 'pro' => true ),
					array( 'label' => '毎日の自動チェックとおすすめ更新', 'free' => true, 'pro' => true ),
					array( 'label' => '必要な時に不具合を開発者へ報告', 'free' => true, 'pro' => true ),
					array( 'label' => 'リライト原稿を作成', 'free' => true, 'pro' => true ),
					array( 'label' => '新規記事の原稿を作成', 'free' => true, 'pro' => true ),
					array( 'label' => '原稿生成時にカバー画像・SEO情報・内部リンクも作成・設定', 'free' => false, 'pro' => true ),
					array( 'label' => '完成原稿をレビュー待ちへ届ける', 'free' => false, 'pro' => true ),
				),
			),
			'latest_analysis' => array(
				'status' => $analysis_ready ? '最新' : ( ! empty( $decision_status['in_progress'] ) ? '更新中' : '要更新' ),
				'created_at' => $analysis_time,
				'post_count' => (int) ( $decision_freshness['post_count'] ?? 0 ),
			),
		);
	}

	public static function decision_explanation( array $row ) {
		$metrics = self::decode_array( $row['metrics_json'] ?? '' );
		$audit = self::decode_array( $row['audit_json'] ?? '' );
		$quality = self::decode_array( $row['quality_json'] ?? '' );
		$raw_reasons = self::decode_array( $row['reasons_json'] ?? '' );
		$gsc = isset( $metrics['gsc'] ) && is_array( $metrics['gsc'] ) ? $metrics['gsc'] : array();
		$ga4 = isset( $metrics['ga4'] ) && is_array( $metrics['ga4'] ) ? $metrics['ga4'] : array();
		$gsc_now = isset( $gsc['current'] ) && is_array( $gsc['current'] ) ? $gsc['current'] : array();
		$gsc_prev = isset( $gsc['previous'] ) && is_array( $gsc['previous'] ) ? $gsc['previous'] : array();
		$ga_now = isset( $ga4['current'] ) && is_array( $ga4['current'] ) ? $ga4['current'] : array();
		$ga_prev = isset( $ga4['previous'] ) && is_array( $ga4['previous'] ) ? $ga4['previous'] : array();
		$findings = isset( $audit['findings'] ) && is_array( $audit['findings'] ) ? array_values( array_map( 'strval', $audit['findings'] ) ) : array();
		$action = (string) ( $row['action'] ?? '' );
		$gsc_available = ! empty( $gsc_now ) && ( ! array_key_exists( 'available', $gsc ) || true === $gsc['available'] );
		$ga4_available = ! empty( $ga_now ) && ( ! array_key_exists( 'available', $ga4 ) || true === $ga4['available'] );
		$internal_available = ! empty( $audit );
		$friendly_reasons = is_array( $raw_reasons ) ? array_values( array_map( array( __CLASS__, 'friendly_reason' ), array_slice( $raw_reasons, 0, 12 ) ) ) : array();
		$primary_reason = self::primary_reason( $action, $audit, $friendly_reasons );
		$supporting_reasons = self::supporting_reasons( $action, $friendly_reasons, $primary_reason );

		$gsc_metrics = array();
		if ( $gsc_available ) {
			$gsc_metrics = array(
				self::metric( '表示', (float) ( $gsc_now['impressions'] ?? 0 ), array_key_exists( 'impressions', $gsc_prev ) ? (float) $gsc_prev['impressions'] : null, 'count' ),
				self::metric( 'クリック', (float) ( $gsc_now['clicks'] ?? 0 ), array_key_exists( 'clicks', $gsc_prev ) ? (float) $gsc_prev['clicks'] : null, 'count' ),
				self::metric( 'CTR', (float) ( $gsc_now['ctr'] ?? 0 ) * 100, array_key_exists( 'ctr', $gsc_prev ) ? (float) $gsc_prev['ctr'] * 100 : null, 'percent' ),
				self::metric( '平均順位', (float) ( $gsc_now['position'] ?? 0 ), array_key_exists( 'position', $gsc_prev ) ? (float) $gsc_prev['position'] : null, 'position', true ),
			);
		}

		$ga4_metrics = array();
		if ( $ga4_available ) {
			$ga4_metrics = array(
				self::metric( 'セッション', (float) ( $ga_now['sessions'] ?? 0 ), array_key_exists( 'sessions', $ga_prev ) ? (float) $ga_prev['sessions'] : null, 'count' ),
				self::metric( 'エンゲージメント', (float) ( $ga_now['engagement_rate'] ?? 0 ) * 100, array_key_exists( 'engagement_rate', $ga_prev ) ? (float) $ga_prev['engagement_rate'] * 100 : null, 'percent' ),
				self::metric( '平均滞在', (float) ( $ga_now['average_session_duration'] ?? 0 ), null, 'seconds' ),
				self::metric( '90%スクロール', (float) ( $ga_now['scroll_rate'] ?? 0 ) * 100, null, 'percent' ),
			);
		}

		$internal_metrics = array();
		if ( $internal_available ) {
			$internal_metrics = array(
				self::metric( '最終更新から', (float) ( $audit['age_days'] ?? 0 ), null, 'days' ),
				self::metric( '被リンク元', (float) ( $audit['internal_inbound_sources'] ?? $audit['internal_inbound'] ?? 0 ), null, 'articles' ),
				self::metric( '他記事への内部リンク', (float) ( $audit['internal_outbound'] ?? 0 ), null, 'links' ),
				self::metric( '要確認度', (float) ( $audit['score'] ?? 0 ), null, 'risk_score', true ),
			);
		}

		return array(
			'action_title' => self::friendly_action_title( $action ),
			'action_detail' => self::friendly_action_detail( $action ), // Backward-compatible alias for older readers.
			'policy_detail' => self::friendly_action_detail( $action ),
			'primary_reason' => $primary_reason,
			'primary_reason_presentation' => self::primary_reason_presentation( $action, $audit ),
			'change_effect' => self::change_effect( $action ),
			'confidence_label' => self::confidence_label( (float) ( $row['confidence'] ?? 0 ) ),
			'reasons' => $supporting_reasons,
			'sources' => array(
				array(
					'label' => 'Google検索データ（Google Search Console）',
					'available' => $gsc_available,
					'score' => (float) ( $row['search_score'] ?? 0 ),
					'score_label' => self::signal_label( (float) ( $row['search_score'] ?? 0 ), $gsc_available ),
					'current' => $gsc_available ? self::gsc_summary( $gsc_now ) : '判断材料なし',
					'previous' => $gsc_available && ! empty( $gsc_prev ) ? self::gsc_summary( $gsc_prev, true ) : '',
					'metrics' => $gsc_metrics,
					'notes' => array(),
				),
				array(
					'label' => 'Googleアクセス解析（Google Analytics）',
					'available' => $ga4_available,
					'score' => (float) ( $row['ux_score'] ?? 0 ),
					'score_label' => self::signal_label( (float) ( $row['ux_score'] ?? 0 ), $ga4_available ),
					'current' => $ga4_available ? Admin_UI_Format::text( 'セッション: {sessions} / エンゲージメント: {engagement} / 平均滞在: {duration} / 90%スクロール: {scroll}', array( 'sessions'=>Admin_UI_Format::number( $ga_now['sessions'] ?? 0 ), 'engagement'=>Admin_UI_Format::metric_value( $ga_now['engagement_rate'] ?? 0, 'rate' ), 'duration'=>array( 'type'=>'unit', 'value'=>$ga_now['average_session_duration'] ?? 0, 'unit'=>'second', 'decimals'=>0 ), 'scroll'=>Admin_UI_Format::metric_value( $ga_now['scroll_rate'] ?? 0, 'rate' ) ) ) : '判断材料なし',
					'previous' => $ga4_available && ! empty( $ga_prev ) ? Admin_UI_Format::text( '前期間: セッション: {sessions} / エンゲージメント: {engagement}', array( 'sessions'=>Admin_UI_Format::number( $ga_prev['sessions'] ?? 0 ), 'engagement'=>Admin_UI_Format::metric_value( $ga_prev['engagement_rate'] ?? 0, 'rate' ) ) ) : '',
					'metrics' => $ga4_metrics,
					'notes' => array(),
				),
				array(
					'label' => 'サイト内部の状態',
					'available' => $internal_available,
					'score' => (float) ( $row['internal_score'] ?? 0 ),
					'score_label' => self::signal_label( (float) ( $row['internal_score'] ?? 0 ), $internal_available ),
					'current' => $internal_available ? Admin_UI_Format::text( '最終更新から: {days} / 被リンク元: {articles} / 他記事への内部リンク: {links} / 要確認度: {risk}', array( 'days'=>array( 'type'=>'count', 'value'=>$audit['age_days'] ?? 0, 'unit'=>'day' ), 'articles'=>array( 'type'=>'count', 'value'=>$audit['internal_inbound_sources'] ?? $audit['internal_inbound'] ?? 0, 'unit'=>'article' ), 'links'=>array( 'type'=>'count', 'value'=>$audit['internal_outbound'] ?? 0, 'unit'=>'link' ), 'risk'=>Admin_UI_Format::metric_value( $audit['score'] ?? 0, 'risk_score' ) ) ) : '判断材料なし',
					'previous' => '',
					'metrics' => $internal_metrics,
					'notes' => $findings,
				),
			),
			'quality_notes' => self::quality_notes( $quality ),
		);
	}

	public static function friendly_action_title( $action ) {
		$labels = array(
			'rewrite' => 'この記事を優先して更新',
			'review_high_value' => '重要記事なので人が確認',
			'review_freshness' => '最新情報を確認',
			'consolidate' => '似た記事との統合を検討',
			'improve_ux' => '読まれ方・使いやすさを改善',
			'improve_revenue' => '記事内の導線を見直す',
			'improve_internal_links' => '内部リンクを改善',
			'hold' => '今は大きく触らない',
		);
		return isset( $labels[ $action ] ) ? $labels[ $action ] : (string) $action;
	}

	public static function friendly_action_detail( $action ) {
		$details = array(
			'rewrite' => '検索状況などに改善余地があるため、全面リライト候補として優先します。',
			'review_high_value' => '重要度が高い記事として保護対象になっています。自動全面改稿より先に、人が内容を確認します。',
			'review_freshness' => '法律・健康・料金など、時間とともに変わる情報を含む可能性があります。自動全面更新より先に、現在の情報が正しいか人の確認をおすすめします。',
			'consolidate' => '別記事との重複や検索競合が強いため、記事を増やす・書き直す前に統合を検討します。',
			'improve_ux' => 'アクセスはあるものの読まれ方に弱いシグナルがあるため、構成や表示を見直す候補です。',
			'improve_revenue' => '記事内の導線を見直す候補です。',
			'improve_internal_links' => '他の記事からのリンクが少ないため、関連ページから自然につなげる候補です。',
			'hold' => '現在のデータでは、大きな変更を優先する根拠が十分ではありません。',
		);
		return isset( $details[ $action ] ) ? $details[ $action ] : '保存済みデータと評価ルールから判断しています。';
	}

	public static function change_effect( $action ) {
		if ( 'improve_internal_links' === $action ) {
			return 'このおすすめ表示だけでは記事を変更しません。内部リンクの追加も、別の確認・設定を通過した場合だけ行います。';
		}
		return 'このおすすめ表示だけでは公開記事を変更しません。原稿作成へ進んでも、公開は人間の確認が必要です。';
	}

	public static function friendly_reason( $reason ) {
		$reason = (string) $reason;
		$replacements = array(
			'GSC' => 'Google検索データ（Google Search Console）',
			'GA4' => 'Googleアクセス解析（Google Analytics）',
			'内部リンクグラフ' => 'サイト内のリンク構造',
			'ASP正規化CSV' => '補助的な重要度データ',
			'アフィリエイト外部リンク送客' => '外部リンクの送客',
			'アフィリエイト送客' => '外部リンクの送客',
			'アフィリエイト導線' => '外部サービスへの導線',
		);
		return strtr( $reason, $replacements );
	}


	private static function primary_reason( $action, array $audit, array $reasons ) {
		$action = (string) $action;
		if ( 'review_freshness' === $action ) {
			$age = max( 0, (int) ( $audit['age_days'] ?? 0 ) );
			$hits = isset( $audit['risk_hits'] ) && is_array( $audit['risk_hits'] ) ? array_values( array_filter( array_map( 'strval', $audit['risk_hits'] ) ) ) : array();
			$area = ! empty( $hits ) ? implode( Admin_UI_Localization::english_selected() ? ', ' : '、', array_map( array( Admin_UI_Localization::class, 'translate_known' ), $hits ) ) : Admin_UI_Localization::translate_known( '法律・健康・料金など変更されやすい情報' );
			return $age > 0
				? Admin_UI_Format::text( '{area}に関わる時間依存情報があり、最終更新から{days}経過しています。', array( 'area'=>array( 'type'=>'ui', 'value'=>$area ), 'days'=>array( 'type'=>'count', 'value'=>$age, 'unit'=>'day' ) ) )
				: Admin_UI_Format::text( '{area}に関わる時間依存情報が含まれるため、まず現在の情報を確認します。', array( 'area'=>$area ) );
		}
		if ( 'improve_internal_links' === $action ) {
			$inbound = (int) ( $audit['internal_inbound_sources'] ?? $audit['internal_inbound'] ?? 0 );
			return 0 === $inbound
				? '他の公開記事・固定ページから、このページへの内部リンクを確認できません。'
				: Admin_UI_Format::text( '他の公開記事・固定ページから、このページへのリンク元: {articles}。', array( 'articles'=>array( 'type'=>'count', 'value'=>$inbound, 'unit'=>'article' ) ) );
		}
		if ( 'consolidate' === $action ) {
			$overlap = isset( $audit['top_overlap'] ) && is_array( $audit['top_overlap'] ) ? $audit['top_overlap'] : array();
			$title = trim( (string) ( $overlap['title'] ?? '' ) );
			if ( '' !== $title ) {
				return sprintf( '「%s」と内容の重なりが強いため、別々に直す前に統合するか確認します。', $title );
			}
		}
		$preferred_terms = array(
			'rewrite' => array( '検索', '表示', 'クリック', '順位', 'CTR' ),
			'review_high_value' => array( '報酬', '収益', 'キーイベント', '送客' ),
			'improve_ux' => array( 'アクセス', 'エンゲージ', 'スクロール', '滞在' ),
			'improve_revenue' => array( '報酬', '収益', 'キーイベント', '送客', '導線' ),
		);
		if ( isset( $preferred_terms[ $action ] ) ) {
			foreach ( $reasons as $reason ) {
				foreach ( $preferred_terms[ $action ] as $term ) {
					if ( false !== strpos( (string) $reason, $term ) ) {
						return (string) $reason;
					}
				}
			}
		}
		foreach ( $reasons as $reason ) {
			if ( '' !== trim( (string) $reason ) ) {
				return (string) $reason;
			}
		}
		return self::friendly_action_detail( $action );
	}

	/** Keep article titles as typed data through the final owned HTML renderer. */
	private static function primary_reason_presentation( $action, array $audit ) {
		if ( 'consolidate' !== (string) $action ) { return array(); }
		$overlap = isset( $audit['top_overlap'] ) && is_array( $audit['top_overlap'] ) ? $audit['top_overlap'] : array();
		$title = trim( (string) ( $overlap['title'] ?? '' ) );
		return '' === $title ? array() : array(
			'template'=>'「{title}」と内容の重なりが強いため、別々に直す前に統合するか確認します。',
			'arguments'=>array( 'title'=>array( 'type'=>'user', 'value'=>$title ) ),
		);
	}

	private static function supporting_reasons( $action, array $reasons, $primary_reason ) {
		$out = array();
		$seen = array();
		$primary_key = self::reason_key( $primary_reason );
		foreach ( $reasons as $reason ) {
			$reason = trim( (string) $reason );
			if ( '' === $reason ) { continue; }
			if ( 'review_freshness' === (string) $action && ( false !== strpos( $reason, '時間依存' ) || false !== strpos( $reason, '180日' ) || false !== strpos( $reason, '情報鮮度' ) || false !== strpos( $reason, '変更されやすい' ) ) ) {
				continue;
			}
			$key = self::reason_key( $reason );
			if ( '' === $key || $key === $primary_key || isset( $seen[ $key ] ) ) { continue; }
			$seen[ $key ] = true;
			$out[] = $reason;
			if ( count( $out ) >= 5 ) { break; }
		}
		return $out;
	}

	private static function reason_key( $text ) {
		$text = preg_replace( '/[\\s　、。・：:／\\/（）()「」『』【】\\[\\]！？!?]+/u', '', (string) $text );
		return is_string( $text ) ? $text : '';
	}

	private static function metric( $label, $current, $previous, $format, $lower_is_better = false ) {
		$current = (float) $current;
		$has_previous = null !== $previous;
		$previous_value = $has_previous ? (float) $previous : null;
		$units = array( '表示'=>'impression', 'クリック'=>'click', 'セッション'=>'item', 'articles'=>'article', 'links'=>'link' );
		$unit = $units[ (string) $label ] ?? ( $units[ (string) $format ] ?? null );
		$change = Admin_UI_Format::metric_change( $current, $previous_value, (string) $format, (bool) $lower_is_better, $unit );
		return array(
			'label' => (string) $label,
			'current_value' => $current,
			'previous_value' => $previous_value,
			'current_label' => self::metric_value_label( $current, (string) $format ),
			'previous_label' => $has_previous ? self::metric_value_label( (float) $previous_value, (string) $format ) : '',
			'change_label' => (string) $change['label'],
			'change_tone' => (string) $change['tone'],
			'comparable' => $has_previous && ( 'position' !== (string) $format || ( $current > 0 && (float) $previous_value > 0 ) ),
			'format' => (string) $format,
			'lower_is_better' => (bool) $lower_is_better,
			'unit' => $unit,
		);
	}

	private static function metric_value_label( $value, $format ) {
		return Admin_UI_Format::metric_value( $value, $format );
	}

	private static function metric_change( $current, $previous, $format, $lower_is_better ) {
		return Admin_UI_Format::metric_change( $current, $previous, $format, $lower_is_better );
	}



	private static function public_content_counts( $fallback_total = 0 ) {
		$records = Corpus::active_records();
		if ( ! is_array( $records ) ) {
			return array( 'posts' => 0, 'pages' => 0, 'total' => max( 0, (int) $fallback_total ) );
		}
		$posts = 0;
		$pages = 0;
		foreach ( $records as $row ) {
			$type = (string) ( $row['post_type'] ?? '' );
			if ( 'post' === $type ) {
				++$posts;
			} elseif ( 'page' === $type ) {
				++$pages;
			}
		}
		$total = $posts + $pages;
		if ( 0 === $total && $fallback_total > 0 ) {
			$total = (int) $fallback_total;
		}
		return array( 'posts' => $posts, 'pages' => $pages, 'total' => $total );
	}

	private static function gsc_coverage_detail( array $status ) {
		$completed = max( 0, (int) ( $status['completed_days'] ?? 0 ) );
		$expected  = max( 0, (int) ( $status['expected_days'] ?? 0 ) );
		if ( $expected > 0 && $completed >= $expected ) {
			return Admin_UI_Format::text( '分析に必要なGoogle検索データを取得済み: {days}。', array( 'days'=>array( 'type'=>'count', 'value'=>$expected, 'unit'=>'day' ) ) );
		}
		if ( $expected > 0 ) {
			return Admin_UI_Format::text( '分析に必要な{expected}のうち、{completed}を取得済みです。', array( 'expected'=>array( 'type'=>'count', 'value'=>$expected, 'unit'=>'day' ), 'completed'=>array( 'type'=>'count', 'value'=>$completed, 'unit'=>'day' ) ) );
		}
		return 'Google検索データの準備状況を確認中です。';
	}

	private static function confidence_label( $confidence ) {
		if ( $confidence >= 0.75 ) { return '根拠が比較的そろっています'; }
		if ( $confidence >= 0.55 ) { return '参考にできる根拠があります'; }
		return 'データ不足があるため慎重に扱います';
	}

	private static function signal_label( $score, $available ) {
		if ( ! $available ) { return '判断材料なし'; }
		$score = (float) $score;
		if ( $score >= 60 ) { return '改善の必要度：高'; }
		if ( $score >= 30 ) { return '改善の必要度：中'; }
		if ( $score > 0 ) { return '改善の必要度：低'; }
		return '大きな単独シグナルはありません';
	}

	private static function quality_notes( array $quality ) {
		$notes = array();
		if ( ! empty( $quality['gsc_page_row_limit_saturated'] ) ) { $notes[] = 'Google Search Consoleの記事別データが取得上限に達した期間があります。'; }
		if ( ! empty( $quality['gsc_query_truncated'] ) || ! empty( $quality['gsc_query_previous_truncated'] ) ) { $notes[] = '検索クエリ詳細の一部を安全上限で打ち切っています。'; }
		if ( ! empty( $quality['ga4_subject_to_thresholding'] ) ) { $notes[] = 'Googleアクセス解析（Google Analytics）でしきい値処理が発生しています。'; }
		if ( ! empty( $quality['ga4_sampled'] ) ) { $notes[] = 'Googleアクセス解析（Google Analytics）のデータにサンプリングがあります。'; }
		if ( ! empty( $quality['ga4_rows_truncated'] ) || ! empty( $quality['ga4_schema_restricted'] ) ) { $notes[] = 'Googleアクセス解析（Google Analytics）のデータに取得制限があります。'; }
		return $notes;
	}

	private static function decode_array( $json ) {
		$value = json_decode( (string) $json, true );
		return is_array( $value ) ? $value : array();
	}

	private static function gsc_summary( array $metrics, $previous = false ) {
		return Admin_UI_Format::text( $previous ? '前期間: 表示: {impressions} / クリック: {clicks} / CTR: {ctr} / 平均順位: {position}' : '表示: {impressions} / クリック: {clicks} / CTR: {ctr} / 平均順位: {position}', array(
			'impressions'=>Admin_UI_Format::number( $metrics['impressions'] ?? 0 ),
			'clicks'=>Admin_UI_Format::number( $metrics['clicks'] ?? 0 ),
			'ctr'=>Admin_UI_Format::metric_value( $metrics['ctr'] ?? 0, 'rate' ),
			'position'=>Admin_UI_Format::metric_value( $metrics['position'] ?? 0, 'position' ),
		) );
	}

}
