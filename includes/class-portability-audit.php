<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only inventory of the current site's portability/productization boundary.
 *
 * This class deliberately performs no HTTP requests and no WordPress/database
 * writes. It exists so site-specific coupling is explicit before any behavior is
 * moved into a future commercial/general-purpose plugin.
 */
final class Portability_Audit {
	const CONTRACT_VERSION = 'productization-boundary-v1';

	public static function snapshot() {
		$settings      = Settings::all();
		$theme         = wp_get_theme();
		$actual_host   = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$expected_host = Settings::expected_site_host();
		$theme_slug    = strtolower( (string) $theme->get_template() );
		$seo_label     = SEO::label();

		$items = array(
			array(
				'area' => 'サイト識別',
				'classification' => 'portable-ready',
				'current' => 'home_url()から実行時に判定: ' . ( $actual_host !== '' ? $actual_host : '不明' ),
				'target' => '固定ドメインへ戻さず、WordPressサイトURLを唯一の既定値として維持する',
			),
			array(
				'area' => 'テーマ/記事ブロック',
				'classification' => 'portable-ready',
				'current' => 'theme=' . ( $theme_slug !== '' ? $theme_slug : '不明' ) . ' / Gutenberg標準Adapter + SWELL深度Adapter',
				'target' => 'WordPress core blocksを既定に保ち、テーマ固有機能は任意Adapterとして追加する',
			),
			array(
				'area' => '下書きワークフロー',
				'classification' => 'portable-ready',
				'current' => 'AI編集部自身の非公開作業コピーを使用。旧Yoast Duplicate Postコピーは移行互換のみ',
				'target' => 'WordPress標準post/draft APIを基準にし、外部複製プラグインを必須化しない',
			),
			array(
				'area' => 'SEO',
				'classification' => 'integration',
				'current' => $seo_label,
				'target' => 'SEO provider interfaceへ分離し、Yoast/SEO SIMPLE PACK等を個別Adapter化する',
			),
			array(
				'area' => '内部リンク',
				'classification' => 'integration',
				'current' => 'Internal Links Manager ' . Internal_Links::SUPPORTED_ILM_VERSION . ' 固定互換',
				'target' => 'ILM連携を任意Adapter化し、未導入サイトではWordPress標準の提案機能だけで動くようにする',
			),
			array(
				'area' => 'Google観測',
				'classification' => 'partially-portable',
				'current' => 'GSC=' . ( trim( (string) $settings['gsc_site_url'] ) !== '' ? '設定済み' : '未設定' ) . ' / GA4=' . ( trim( (string) $settings['ga4_property_id'] ) !== '' ? '設定済み' : '未設定' ) . ' / サービスアカウント方式',
				'target' => '販売版ではGoogle OAuth接続とプロパティ自動選択を追加する',
			),
			array(
				'area' => 'スケジューラー',
				'classification' => 'portable-ready',
				'current' => 'WordPress Cron APIを標準スケジューラーとして使用。サイトのタイムゾーンと利用者指定時刻で開始判断',
				'target' => 'WordPress標準だけでホスティング会社を意識せず動く境界を維持する',
			),
			array(
				'area' => 'ファイル保存',
				'classification' => 'portable-ready',
				'current' => 'uploads basedirはWordPress API、非公開一時領域はWordPress一時領域または内部設定で管理',
				'target' => '現行のWordPress API基準を維持し、サーバー固定パスを導入しない',
			),
			array(
				'area' => 'AI/API秘密情報',
				'classification' => 'portable-ready',
				'current' => 'APIキーはwp-config.php定数または環境変数。通常DBへ保存しない',
				'target' => 'BYOKを基本にし、秘密情報を通常設定DBへ保存しない方針を維持する',
			),
			array(
				'area' => '編集方針/言語',
				'classification' => 'partially-portable',
				'current' => 'サイト固有文章・カバールールとブランド/トピック判定をProfileへ分離。UI文字列の全面i18nとテーマ固有テンプレート分離は未完了',
				'target' => '共通編集ルールとサイトProfileを分離し、販売版は英語原文+i18n/生成言語設定へ進める',
			),
		);

		$counts = array();
		foreach ( $items as $item ) {
			$key = (string) $item['classification'];
			$counts[ $key ] = isset( $counts[ $key ] ) ? $counts[ $key ] + 1 : 1;
		}

		return array(
			'contract' => self::CONTRACT_VERSION,
			'read_only' => true,
			'generated_at_utc' => gmdate( 'Y-m-d H:i:s' ),
			'counts' => $counts,
			'items' => $items,
		);
	}
}
