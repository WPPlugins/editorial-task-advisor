<?php
namespace MARR;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Read-only registry for the "連携サービス" control center.
 * It aggregates authoritative state; it does not become another credential store.
 */
final class Integration_Registry {
	const VERSION = 'integration-registry-v2';

	public static function all() {
		$items = array();
		$items[] = self::google();
		$items[] = self::external_ai();
		$items[] = self::editor();
		$items[] = self::seo();
		$items[] = self::internal_links();
		return $items;
	}

	public static function get( $id ) {
		$id = sanitize_key( (string) $id );
		foreach ( self::all() as $item ) {
			if ( $id === (string) ( $item['id'] ?? '' ) ) { return $item; }
		}
		return array();
	}

	private static function base( $id, $label, $category, $state, $purpose, $cost_note ) {
		return array(
			'id' => $id,
			'label' => $label,
			'category' => $category,
			'state' => $state,
			'state_label' => Connection_State::label( $state ),
			'state_tone' => Connection_State::tone( $state ),
			'purpose' => $purpose,
			'cost_note' => $cost_note,
			'data_sent' => array(),
			'data_received' => array(),
			'privacy_note' => '',
			'service_links' => array(),
			'automatic_detection' => false,
			'requires_opt_in' => false,
			'manage_url' => '',
			'technical' => array(),
		);
	}

	private static function google() {
		$conn = Service_Connection::google();
		$settings = Settings::all();
		$has_gsc = trim( (string) ( $settings['gsc_site_url'] ?? '' ) ) !== '';
		$has_ga = trim( (string) ( $settings['ga4_property_id'] ?? '' ) ) !== '';
		$state = (string) ( $conn['state'] ?? Connection_State::NOT_CONNECTED );
		$out = self::base( 'google-data', __( 'Google検索・アクセス', 'editorial-task-advisor' ), 'recommended', $state, __( '検索表示・クリック・順位とアクセス実績を、記事の優先順位を決める判断材料にします。', 'editorial-task-advisor' ), __( 'このプラグインによる追加料金はありません。', 'editorial-task-advisor' ) );
		$out['data_received'] = array( __( 'Search Consoleの検索指標', 'editorial-task-advisor' ), __( 'Google Analyticsのアクセス指標', 'editorial-task-advisor' ) );
		$out['service_links'] = array(
			array( 'label'=>__( 'Google 利用規約', 'editorial-task-advisor' ), 'url'=>'https://policies.google.com/terms' ),
			array( 'label'=>__( 'Google プライバシー', 'editorial-task-advisor' ), 'url'=>'https://policies.google.com/privacy' ),
		);
		$out['requires_opt_in'] = true;
		$out['manage_url'] = add_query_arg( array( 'page'=>'marr-rewriter', 'marr_view'=>'connections' ), admin_url( 'admin.php' ) ) . '#marr-google-settings-fields';
		$out['manage_label'] = __( 'Google設定へ移動', 'editorial-task-advisor' );
		$out['technical'] = array(
			'method' => (string) ( $conn['method'] ?? 'not-connected' ),
			'gsc_configured' => $has_gsc,
			'ga_configured' => $has_ga,
			'detail' => (string) ( $conn['detail'] ?? '' ),
			'service_account_email' => (string) ( $conn['client_email'] ?? '' ),
		);
		return $out;
	}

	private static function external_ai() {
		$status = External_AI_Registry::status();
		$mcp = isset( $status['transports']['mcp'] ) && is_array( $status['transports']['mcp'] ) ? $status['transports']['mcp'] : array();
		$state = (string) ( $mcp['state'] ?? Connection_State::OFF );
		$out = self::base( 'external-ai', __( '外部AI連携', 'editorial-task-advisor' ), 'optional', $state, __( 'MCP対応の外部AIから、今日のおすすめ・判断材料・レビュー状況など、許可した情報だけを読み取り参照できるようにします。', 'editorial-task-advisor' ), __( 'このプラグインによる追加料金はありません。利用する外部AIサービス側で料金が発生する場合があります。', 'editorial-task-advisor' ) );
		if ( Connection_State::OFF === $state ) {
			$out['state_label'] = 'OFF';
		} elseif ( Connection_State::ATTENTION === $state ) {
			$out['state_label'] = __( '確認が必要', 'editorial-task-advisor' );
		} else {
			$out['state_label'] = __( 'MCPサーバー準備済み・接続待ち', 'editorial-task-advisor' );
		}
		$out['data_received'] = array( __( '外部AIからの読み取り要求', 'editorial-task-advisor' ) );
		$out['data_sent'] = array( __( '許可したAI編集部の読み取り情報のみ', 'editorial-task-advisor' ) );
		$out['privacy_note'] = __( '公開・差し替え・削除・設定変更・予算変更・無条件の有料生成は外部AIへ許可しません。接続方式を将来追加しても、この安全境界を共通で適用します。', 'editorial-task-advisor' );
		$out['requires_opt_in'] = true;
		$out['facts'] = array(
			__( '現在の対応方式', 'editorial-task-advisor' ) => __( 'MCP（外部AIと機能をつなぐ共通方式）', 'editorial-task-advisor' ),
			__( '外部AIから読める情報', 'editorial-task-advisor' ) => __( '今日のおすすめ・判断材料・レビュー状況など10種類', 'editorial-task-advisor' ),
			__( '外部AIに渡さない権限', 'editorial-task-advisor' ) => __( '公開・差し替え・削除・設定変更・予算変更', 'editorial-task-advisor' ),
		);
		if ( ! empty( $mcp['bridge']['dependency_version'] ) ) {
			$out['facts']['MCP Adapter'] = 'v' . (string) $mcp['bridge']['dependency_version'];
		}
		$out['manage_url'] = add_query_arg( array( 'page'=>'marr-rewriter', 'marr_view'=>'connections' ), admin_url( 'admin.php' ) ) . '#marr-connection-external-ai-settings';
		$out['manage_label'] = __( 'MCP設定を見る', 'editorial-task-advisor' );
		$out['service_links'] = array(
			array( 'label'=>'WordPress MCP Adapter', 'url'=>'https://github.com/WordPress/mcp-adapter/releases/latest' ),
			array( 'label'=>__( 'WordPress公式 MCP解説', 'editorial-task-advisor' ), 'url'=>'https://developer.wordpress.org/news/2026/02/from-abilities-to-ai-agents-introducing-the-wordpress-mcp-adapter/' ),
		);
		$out['technical'] = $status;
		return $out;
	}

	private static function editor() {
		$status = Editor_Adapter::status();
		$label = ! empty( $status['swell_available'] ) ? __( 'SWELL / WordPress標準エディター', 'editorial-task-advisor' ) : __( 'WordPress標準エディター', 'editorial-task-advisor' );
		$out = self::base( 'editor', __( '記事エディター', 'editorial-task-advisor' ), 'automatic', Connection_State::ACTIVE, __( 'お使いのテーマとWordPressの記事編集方式に合わせて、安全な形式で原稿を保存します。', 'editorial-task-advisor' ), __( '追加料金なし', 'editorial-task-advisor' ) );
		$out['facts'] = array( __( '現在の保存方式', 'editorial-task-advisor' ) => $label );
		$out['automatic_detection'] = true;
		$out['technical'] = $status;
		return $out;
	}

	private static function seo() {
		$inventory = SEO::inventory();
		$active = array_values( array_filter( $inventory, static function( $row ) { return ! empty( $row['active'] ); } ) );
		$supported = array_values( array_filter( $active, static function( $row ) { return ! empty( $row['write_supported'] ); } ) );
		$unsupported = array_values( array_filter( $active, static function( $row ) { return empty( $row['write_supported'] ); } ) );
		$provider = SEO::provider();
		if ( 'conflict' === $provider ) {
			$state = Connection_State::ATTENTION;
			$state_label = __( '複数の保存先を検出・確認が必要', 'editorial-task-advisor' );
			$purpose = __( '複数の対応SEOプラグインを検出しました。SEO情報の保存先を安全に決められないため確認が必要です。', 'editorial-task-advisor' );
		} elseif ( count( $supported ) === 1 ) {
			$state = Connection_State::ACTIVE;
			/* translators: %s: active SEO integration label. */
			$state_label = sprintf( __( '利用中：%s', 'editorial-task-advisor' ), (string) $supported[0]['label'] );
			/* translators: %s: active SEO integration label. */
			$purpose = sprintf( __( '%sへSEO情報を保存します。新規記事では検索向けタイトルと検索結果の説明文、既存記事のリライトでは検索結果の説明文を保存します。', 'editorial-task-advisor' ), (string) $supported[0]['label'] );
		} elseif ( count( $unsupported ) > 0 ) {
			$state = Connection_State::ATTENTION;
			$state_label = __( '検出済み・保存連携は未対応', 'editorial-task-advisor' );
			$purpose = __( 'SEOプラグインを検出しましたが、AI編集部からSEO情報を書き込む連携はまだ対応していません。記事本文はWordPress標準の範囲で安全に作成できます。', 'editorial-task-advisor' );
		} else {
			$state = Connection_State::CONNECTED_INACTIVE;
			$state_label = __( 'SEOプラグイン未検出（操作不要）', 'editorial-task-advisor' );
			$purpose = __( '対応するSEOプラグインがなくても、WordPress標準の範囲で記事を完成できます。', 'editorial-task-advisor' );
		}
		$out = self::base( 'seo', __( 'SEO情報の保存先', 'editorial-task-advisor' ), 'automatic', $state, $purpose, __( '追加料金なし', 'editorial-task-advisor' ) );
		$out['state_label'] = $state_label;
		$out['automatic_detection'] = true;
		$active_labels = array_values( array_map( static function( $row ) { return (string) $row['label']; }, $active ) );
		$out['facts'] = array(
			__( '検出したSEOプラグイン', 'editorial-task-advisor' ) => empty( $active_labels ) ? __( 'なし', 'editorial-task-advisor' ) : implode( ' / ', $active_labels ),
			__( 'SEO情報の保存先', 'editorial-task-advisor' ) => count( $supported ) === 1 ? (string) $supported[0]['label'] : ( 'conflict' === $provider ? __( '確認が必要', 'editorial-task-advisor' ) : __( 'WordPress標準＋AI編集部の保管情報', 'editorial-task-advisor' ) ),
		);
		if ( count( $supported ) === 1 ) {
			$out['facts'][__( '新規記事で保存するSEO情報', 'editorial-task-advisor' )] = __( '検索向けタイトル・検索結果の説明文', 'editorial-task-advisor' );
			$out['facts'][__( 'リライトで保存するSEO情報', 'editorial-task-advisor' )] = __( '検索結果の説明文', 'editorial-task-advisor' );
			$out['facts'][__( '既存記事のタイトル・URL', 'editorial-task-advisor' )] = __( '変更しません', 'editorial-task-advisor' );
			$out['facts'][__( 'URLの正規化設定', 'editorial-task-advisor' )] = __( 'AI編集部から個別指定せず、SEOプラグイン側の通常動作に任せます', 'editorial-task-advisor' );
		}
		$out['technical'] = array( 'provider' => $provider, 'inventory' => $inventory );
		return $out;
	}

	private static function internal_links() {
		$status = Internal_Links::read_only_status();
		$current = isset( $status['current'] ) && is_array( $status['current'] ) ? $status['current'] : array();
		$reason = (string) ( $current['reason'] ?? 'plugin_not_found' );
		$detected = '' !== trim( (string) ( $current['plugin_file'] ?? '' ) );
		$compatible = ! empty( $status['ok'] );
		if ( $compatible ) {
			$state = Connection_State::ACTIVE;
			$state_label = __( '検出済み・利用可能', 'editorial-task-advisor' );
		} elseif ( ! $detected ) {
			$state = Connection_State::CONNECTED_INACTIVE;
			$state_label = __( '未検出（操作不要）', 'editorial-task-advisor' );
		} elseif ( 'plugin_inactive' === $reason ) {
			$state = Connection_State::CONNECTED_INACTIVE;
			$state_label = __( '検出済み・停止中', 'editorial-task-advisor' );
		} else {
			$state = Connection_State::ATTENTION;
			$state_label = __( '検出済み・互換性を確認', 'editorial-task-advisor' );
		}
		$out = self::base( 'internal-links', __( '内部リンク連携', 'editorial-task-advisor' ), 'automatic', $state, __( '原稿内の内部リンクはAI編集部が選定・検証します。既存の公開記事へ内部リンクを自動追加する機能はOFFです。Internal Links Managerを検出した場合も、検出しただけでは書き込みません。', 'editorial-task-advisor' ), __( 'このプラグインによる追加料金なし', 'editorial-task-advisor' ) );
		$out['state_label'] = $state_label;
		$out['automatic_detection'] = true;
		$out['service_links'] = array( array( 'label'=>'Internal Links Manager', 'url'=>'https://wordpress.org/plugins/seo-automated-link-building/' ) );
		$out['privacy_note'] = __( 'プラグインを検出しただけではルールを書き込みません。現在の通常製品設定では既存公開記事への自動追加はOFFです。過去にAI編集部が追加したルールの安全なロールバック経路は保守用に残します。', 'editorial-task-advisor' );
		$out['technical'] = array(
			'live' => $current,
			'stored' => Internal_Links::compatibility(),
			'observation_enabled' => ! empty( $status['observation_enabled'] ),
			'automatic_apply_enabled' => ! empty( $status['automatic_apply_enabled'] ),
		);
		return $out;
	}
}
