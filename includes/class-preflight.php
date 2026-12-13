<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Preflight {
	public static function run( $for_writes = true, $new_article = false, $cover_required = true ) {
		global $wp_version;
		$checks = array();
		$host   = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		self::add( $checks, 'host', Settings::host_matches_site( $host, true ), 'サイトURL', $host ?: '不明' );
		self::add( $checks, 'https', is_ssl() || 0 === strpos( home_url( '/' ), 'https://' ), '安全な通信（HTTPS）', home_url( '/' ) );
		self::add( $checks, 'wordpress', version_compare( $wp_version, '6.8', '>=' ), 'WordPress本体', $wp_version );
		self::add( $checks, 'php', version_compare( PHP_VERSION, '7.4', '>=' ), 'サーバーのPHP', PHP_VERSION );
		self::add( $checks, 'mbstring', extension_loaded( 'mbstring' ), '文字処理（mbstring）', extension_loaded( 'mbstring' ) ? '利用可' : '未導入' );

		$editor = Editor_Adapter::status();
		self::add( $checks, 'swell', 'unsupported' !== (string) ( $editor['provider'] ?? 'unsupported' ), '記事エディター互換性', (string) ( $editor['theme_name'] ?? '' ) . ' / Adapter: ' . (string) ( $editor['provider'] ?? 'unsupported' ) );

		// MARR 0.4.7 owns the normal work-copy path. Yoast Duplicate Post is an
		// optional legacy integration, not a prerequisite for safe replacement drafts.
		$work_copy_ok = function_exists( 'wp_insert_post' ) && function_exists( 'wp_update_post' ) && function_exists( 'wp_delete_post' );
		self::add( $checks, 'work_copy', $work_copy_ok, '確認用作業コピー', $work_copy_ok ? 'AI編集部の非公開作業コピーを利用できます。' : 'WordPressの投稿保存APIを確認できません。' );

		$seo_status = $new_article ? SEO::new_article_preflight_status() : SEO::preflight_status();
		self::add( $checks, 'seo_metadata', ! empty( $seo_status['ok'] ), '検索向け情報の保存先', (string) $seo_status['detail'] );
		if ( $new_article ) {
			$new_seo = SEO::new_article_preflight_status();
			self::add( $checks, 'new_article_yoast', ! empty( $new_seo['ok'] ), '新規記事の検索向け情報の保存先', (string) $new_seo['detail'] );
		}

		self::add( $checks, 'product_edition', true, '製品エディション', 'サイト分析、タイトル案、構成案とリライト計画を利用できます。' );

		$template_ok = ! empty( $editor['ok'] );
		self::add( $checks, 'templates', $template_ok, '記事レイアウトAdapter', (string) ( $editor['detail'] ?? '互換性を確認できません。' ) );

		$schema = self::database_schema_status();
		self::add( $checks, 'database_schema', ! empty( $schema['ok'] ), 'プラグインの保存データ', (string) $schema['detail'] );
		$run_integrity = DB::run_state_integrity();
		self::add( $checks, 'run_state_integrity', ! empty( $run_integrity['ok'] ), '進行中処理の記録', (string) $run_integrity['detail'] );
		$budget_integrity = DB::budget_ledger_integrity();
		self::add( $checks, 'budget_ledger_integrity', ! empty( $budget_integrity['ok'] ), '費用記録', (string) $budget_integrity['detail'] );
		$relational_integrity = DB::relational_integrity();
		self::add( $checks, 'relational_integrity', ! empty( $relational_integrity['ok'] ), '処理記録どうしの整合性', (string) $relational_integrity['detail'] );

		if ( (int) Settings::get( 'use_wp_cron_fallback', 0 ) ) {
			$next_tick = wp_next_scheduled( 'marr_tick' );
			self::add( $checks, 'wp_cron_tick', false !== $next_tick, '毎日の自動チェック：次回予約', false !== $next_tick ? gmdate( 'Y-m-d H:i:s', (int) $next_tick ) . ' UTC' : '有効設定ですがmarr_tickが未登録です。' );
		}

		$corpus = Corpus::status();
		$freshness = Corpus::freshness();
		$corpus_ok = ! empty( $corpus['complete'] ) && ! empty( $corpus['retrieved'] ) && ! empty( $freshness['fresh'] );
		self::add( $checks, 'corpus', $corpus_ok, 'サイトの記事データ', $corpus_ok ? sprintf( '%d/%d件・%s', $corpus['retrieved'], $corpus['expected'], $corpus['synchronized'] ) : '未完了' );

		if ( (int) Settings::get( 'decision_engine_enabled', 0 ) || $new_article ) {
			// Unconfigured analytics are optional; a selected but broken connection
			// remains a blocking error. Other freshness and write gates still run.
			if ( Decision::google_sources_configured() ) {
				$oauth_active = class_exists( __NAMESPACE__ . '\\Google_OAuth' ) && Google_OAuth::connected();
				$google_crypto_ok = $oauth_active ? Google_OAuth::configured() : Google::crypto_available();
				$google_crypto_detail = $oauth_active
					? ( $google_crypto_ok ? 'Google OAuthの読取接続を安全に利用できます。' : 'Google OAuthの接続情報がサーバーから外れています。セットアップから接続を確認してください。' )
					: ( $google_crypto_ok ? 'サービスアカウント接続に必要な暗号処理を利用できます。' : 'サービスアカウント接続に必要な暗号機能を利用できません。技術情報: openssl_sign / openssl_pkey_get_private' );
				self::add( $checks, 'google_openssl', $google_crypto_ok, 'Googleへ安全に接続するための機能', $google_crypto_detail );
				$google = Google::credential_status();
				$google_ok = ! is_wp_error( $google );
				$google_detail = $google_ok ? (string) $google['client_email'] : $google->get_error_message();
				self::add( $checks, 'google_credentials', $google_ok, 'Googleデータの読取接続', $google_detail );
				$gsc_site = trim( (string) Settings::get( 'gsc_site_url', '' ) );
				self::add( $checks, 'gsc_site', $gsc_site !== '', 'Google検索データ（Google Search Console）の接続先', $gsc_site !== '' ? $gsc_site : '未設定' );
				$gsc_scope_ok = Settings::gsc_property_matches_site( $gsc_site );
				self::add( $checks, 'gsc_scope', $gsc_scope_ok, 'Google検索データの対象サイト', $gsc_scope_ok ? '当サイト全体のプロパティです。' : '当サイト全体のドメインまたはHTTPSルートのURLプレフィックスプロパティを指定してください。' );
				$ga4_id = preg_replace( '/\D+/', '', (string) Settings::get( 'ga4_property_id', '' ) );
				self::add( $checks, 'ga4_property', $ga4_id !== '', 'Googleアクセス解析（Google Analytics）の接続先', $ga4_id !== '' ? $ga4_id : '未設定' );
			}
			if ( Decision::auto_selection_enabled() ) {
				$decision_freshness = Decision::freshness();
				self::add( $checks, 'decision_freshness', ! empty( $decision_freshness['fresh'] ), 'サイト改善データの更新状態', ! empty( $decision_freshness['fresh'] ) ? '最新の改善データを、今日のおすすめタスク判断に使用します。' : '今日のおすすめタスクに使うデータが未作成または古くなっています。毎日の自動チェックを待つか、「今日」画面からおすすめを更新してください。' );
			}
			if ( (int) Settings::get( 'internal_links_auto_apply_enabled', 0 ) && class_exists( __NAMESPACE__ . '\\Internal_Links' ) ) {
				$ilm = Internal_Links::preflight_status();
				self::add( $checks, 'internal_links_compat', ! empty( $ilm['ok'] ), '内部リンクの自動追加機能', (string) ( $ilm['detail'] ?? '互換状態を確認できません。' ) );
			}
			if ( $new_article && class_exists( __NAMESPACE__ . '\Internal_Links' ) ) {
				$link_context = Internal_Links::new_article_context();
				self::add( $checks, 'new_article_internal_links', ! empty( $link_context['ok'] ), '新規記事の内部リンク', (string) $link_context['detail'] );
			}
		}

		$notification_email = (string) Settings::get( 'notification_email', '' );
		$notification_ok    = (bool) is_email( $notification_email );
		self::add( $checks, 'notification_email', $notification_ok, '通知メール', $notification_ok ? $notification_email : '有効なメールアドレスが未設定' );

		if ( (int) Settings::get( 'use_wp_cron_fallback', 0 ) ) {
			$cron_event = wp_get_scheduled_event( 'marr_tick' );
			$cron_ok = is_object( $cron_event )
				&& isset( $cron_event->schedule, $cron_event->interval )
				&& 'marr_five_minutes' === (string) $cron_event->schedule
				&& 5 * MINUTE_IN_SECONDS === (int) $cron_event->interval;
			self::add( $checks, 'wp_cron_fallback', $cron_ok, '毎日の自動チェック：予約状態', $cron_ok ? '5分間隔の予約を読み戻し確認済み' : 'フォールバックONですが5分間隔のAI編集部予約を確認できません。' );
		}

		$pending_status = Selector::pending_status();
		$pending        = (int) $pending_status['active'];
		$pending_detail = $pending . '/' . (int) Settings::get( 'pending_cap', 7 );
		if ( ! empty( $pending_status['stale'] ) ) {
			$pending_detail .= '（削除済み・無効化済み等の古い台帳 ' . (int) $pending_status['stale'] . '件は上限から除外）';
		}
		if ( ! empty( $pending_status['unreadable'] ) ) {
			self::add( $checks, 'pending_state', false, Selector::PENDING_READ_LABEL, Selector::PENDING_READ_ERROR_MESSAGE );
		} else {
			self::add( $checks, 'pending_cap', $pending < (int) Settings::get( 'pending_cap', 7 ), '確認待ち上限', $pending_detail );
		}

		$failures = array_values( array_filter( $checks, static function ( $item ) { return ! $item['ok']; } ) );
		return array(
			'ok'       => empty( $failures ) || ! $for_writes,
			'checks'   => $checks,
			'failures' => $failures,
			'versions' => self::versions(),
		);
	}

	public static function run_new_article( $for_writes = true, $cover_required = true ) {
		return self::run( $for_writes, true, $cover_required );
	}

	public static function worker_required_caps() {
		return array( 'read', 'edit_posts', 'upload_files' );
	}

	public static function worker_forbidden_caps() {
		return array(
			// Published/source-post mutation and access beyond the worker's own unpublished copy.
			'publish_posts',
			'delete_posts',
			'delete_published_posts',
			'delete_others_posts',
			'delete_private_posts',
			'edit_published_posts',
			'edit_others_posts',
			'edit_private_posts',
			'read_private_posts',

			// Pages are outside the rewrite worker's scope.
			'edit_pages',
			'publish_pages',
			'delete_pages',
			'delete_published_pages',
			'delete_others_pages',
			'delete_private_pages',
			'edit_published_pages',
			'edit_others_pages',
			'edit_private_pages',
			'read_private_pages',

			// Site, plugin/theme and user administration must never be available to the worker.
			'manage_options',
			'manage_categories',
			'moderate_comments',
			'manage_links',
			'import',
			'export',
			'update_core',
			'edit_files',
			'edit_dashboard',
			'customize',
			'manage_privacy_options',
			'erase_others_personal_data',
			'export_others_personal_data',
			'activate_plugins',
			'install_plugins',
			'update_plugins',
			'edit_plugins',
			'delete_plugins',
			'upload_plugins',
			'resume_plugins',
			'switch_themes',
			'install_themes',
			'update_themes',
			'edit_themes',
			'delete_themes',
			'upload_themes',
			'resume_themes',
			'install_languages',
			'update_languages',
			'create_users',
			'edit_users',
			'delete_users',
			'promote_users',
			'list_users',
			'remove_users',
			'add_users',
			'edit_theme_options',
			'unfiltered_upload',
			'delete_site',
			'create_sites',
			'delete_sites',
			'manage_network',
			'manage_sites',
			'manage_network_users',
			'manage_network_plugins',
			'manage_network_themes',
			'manage_network_options',
			'upgrade_network',
			'setup_network',
			'unfiltered_html',
		);
	}

	public static function worker_role_is_exact( $role ) {
		if ( ! ( $role instanceof \WP_Role ) ) {
			return false;
		}
		$expected = array_values( self::worker_required_caps() );
		$actual = array();
		foreach ( (array) $role->capabilities as $cap => $granted ) {
			if ( $granted ) {
				$actual[] = (string) $cap;
			}
		}
		sort( $expected, SORT_STRING );
		sort( $actual, SORT_STRING );
		return $actual === $expected;
	}

	public static function safe_worker() {
		$worker_id = (int) Settings::get( 'worker_user_id', 0 );
		$worker    = $worker_id > 0 ? get_user_by( 'id', $worker_id ) : false;
		if ( ! $worker instanceof \WP_User ) {
			return new \WP_Error( 'marr_worker_missing', '確認用下書きの保存先を準備できていません。セットアップの「確認用下書きの準備」から修復してください。' );
		}
		$roles = array_values( array_filter( array_map( 'strval', (array) $worker->roles ) ) );
		if ( $roles !== array( 'marr_rewriter' ) ) {
			return new \WP_Error( 'marr_worker_roles_unsafe', '確認用原稿の保存用ユーザーに想定外のWordPressロールがあります。技術情報: marr_rewriter だけを使用する安全構成へ戻してください。' );
		}
		$direct_caps = array();
		foreach ( (array) $worker->caps as $cap => $granted ) {
			if ( $granted ) {
				$direct_caps[] = (string) $cap;
			}
		}
		sort( $direct_caps, SORT_STRING );
		if ( $direct_caps !== array( 'marr_rewriter' ) ) {
			return new \WP_Error( 'marr_worker_direct_caps_unsafe', '確認用原稿の保存用ユーザーに想定外の個別権限があります。セットアップから保存先を修復してください。' );
		}
		$role = get_role( 'marr_rewriter' );
		if ( ! self::worker_role_is_exact( $role ) ) {
			return new \WP_Error( 'marr_worker_role_caps_unsafe', '確認用下書きの保存用ロールが安全な権限セットと一致しません。セットアップの「確認用下書きの準備」から自動修復してください。技術情報: marr_rewriter。' );
		}
		foreach ( self::worker_required_caps() as $cap ) {
			if ( ! user_can( $worker, $cap ) ) {
				return new \WP_Error( 'marr_worker_capabilities_unsafe', '確認用下書きの保存先に必要な閲覧・編集・アップロード権限が不足しています。セットアップの「確認用下書きの準備」から修復してください。' );
			}
		}
		foreach ( self::worker_forbidden_caps() as $cap ) {
			if ( user_can( $worker, $cap ) ) {
				return new \WP_Error( 'marr_worker_capabilities_unsafe', '確認用原稿の保存用ユーザーに不要な強い権限が検出されました。安全のため原稿作成を停止します。セットアップから保存先を修復してください。' );
			}
		}
		return $worker;
	}

	public static function versions() {
		global $wp_version;
		return array(
			'plugin'               => MARR_VERSION,
			'wordpress'            => $wp_version,
			'php'                  => PHP_VERSION,
			'swell'                => Templates::swell_version(),
			'yoast_duplicate_post' => Yoast::duplicate_post_version(),
			'seo_provider'         => SEO::label(),
			'seo_version'          => SEO::version(),
			'text_model'           => Settings::get( 'text_model' ),
			'reasoning_effort'     => Settings::get( 'reasoning_effort' ),
			'max_output_tokens'    => (int) Settings::get( 'max_output_tokens' ),
			'max_web_search_calls' => (int) Settings::get( 'max_web_search_calls' ),
			'image_model'          => Settings::get( 'image_model' ),
			'image_quality'        => Settings::get( 'image_quality' ),
			'prompt_policy'        => Settings::get( 'prompt_policy_version' ),
		);
	}

	private static function database_schema_status() {
		$structure = DB::schema_structure_status();
		$stored    = (string) get_option( 'marr_db_version', '' );
		$version_ok = hash_equals( (string) DB::VERSION, $stored );
		$ok = ! empty( $structure['ok'] ) && $version_ok;
		$detail = $ok ? 'DB v' . DB::VERSION . '・必須' . count( DB::table_names() ) . 'テーブル/全必須列/一意索引確認済み・トランザクション対象InnoDB' : 'DB期待v' . DB::VERSION . ' / 保存v' . ( $stored !== '' ? $stored : 'なし' );
		if ( ! empty( $structure['missing_tables'] ) ) {
			$detail .= '・不足テーブル: ' . implode( ', ', $structure['missing_tables'] );
		}
		if ( ! empty( $structure['missing_columns'] ) ) {
			$parts = array();
			foreach ( $structure['missing_columns'] as $table => $columns ) {
				$parts[] = $table . '=' . implode( '|', $columns );
			}
			$detail .= '・不足列: ' . implode( ', ', $parts );
		}
		if ( ! empty( $structure['missing_indexes'] ) ) {
			$parts = array();
			foreach ( $structure['missing_indexes'] as $table => $indexes ) {
				$parts[] = $table . '=' . implode( '|', $indexes );
			}
			$detail .= '・不足一意索引: ' . implode( ', ', $parts );
		}
		$engines = isset( $structure['transaction_engines'] ) && is_array( $structure['transaction_engines'] ) ? $structure['transaction_engines'] : array();
		if ( empty( $engines['ok'] ) ) {
			$parts = array();
			foreach ( isset( $engines['unsupported'] ) && is_array( $engines['unsupported'] ) ? $engines['unsupported'] : array() as $name => $engine ) {
				$parts[] = $name . '=' . $engine;
			}
			$detail .= '・InnoDB必須: ' . implode( ', ', $parts );
		}
		return array(
			'ok' => $ok,
			'detail' => $detail,
			'missing' => isset( $structure['missing_tables'] ) ? $structure['missing_tables'] : array(),
			'missing_columns' => isset( $structure['missing_columns'] ) ? $structure['missing_columns'] : array(),
			'missing_indexes' => isset( $structure['missing_indexes'] ) ? $structure['missing_indexes'] : array(),
			'stored_version' => $stored,
			'transaction_engines' => $engines,
		);
	}

	private static function add( array &$checks, $code, $ok, $label, $detail ) {
		$checks[] = array( 'code' => $code, 'ok' => (bool) $ok, 'label' => $label, 'detail' => (string) $detail );
	}
}
