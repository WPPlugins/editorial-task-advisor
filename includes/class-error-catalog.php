<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stable product-facing routing for operational errors.
 *
 * Every visible error must answer four questions: what happened, what was
 * protected, what the user should do next, and where to do it. Admin UI must
 * not infer recovery from ad-hoc regular expressions.
 */
final class Error_Catalog {
	const CONTRACT_VERSION = 'error-guidance-v5';

	public static function guidance( $code, $message = '' ) {
		$code = sanitize_key( (string) $code );
		// The recorded cause is evidence, not presentation source. Preserve it
		// before trimming or replacing older product vocabulary.
		$original_message = (string) $message;
		$message = trim( $original_message );
		$message = str_replace( array( '完成原稿', '完成版', '試運転累計見積', '試運転累計予算上限', '試運転上限', '累計安全上限' ), array( '生成原稿', '生成原稿', '累計利用見積', 'AI利用総額の緊急停止', 'AI利用総額の緊急停止', 'AI利用総額の緊急停止' ), $message );
		$route = self::route( $code );
		$what = (string) $route['what'];
		$technical_message = $original_message;
		if ( '' !== $message && empty( $route['authoritative_summary'] ) ) {
			if ( self::english_locale() ) {
				// Only an explicit whole-value catalog entry establishes a known
				// translation. Generic fragments and character-set guesses cannot
				// establish the meaning of a provider/user failure detail.
				$translated_message = class_exists( __NAMESPACE__ . '\\Admin_Diagnostic_Localization' )
					? Admin_Diagnostic_Localization::verified_failure_text( $original_message )
					: null;
				if ( null !== $translated_message ) {
					$what = $translated_message;
				} else {
					// Keep every unknown original unchanged in the explicitly preserved
					// details renderer, including mixed-language and ASCII-only values.
					$what = __( 'The recorded failure detail has no verified English translation. Open Technical Information below to review the original detail.', 'editorial-task-advisor' );
				}
			} else {
				$what = $message;
			}
		}
		return array(
			'what' => $what,
			'technical_message' => $technical_message,
			'impact' => (string) $route['impact'],
			'next' => (string) $route['next'],
			'view' => (string) $route['view'],
			'section' => (string) $route['section'],
			'anchor' => (string) $route['anchor'],
			'setup_step' => (int) ( $route['setup_step'] ?? 0 ),
			'label' => (string) $route['label'],
			'severity' => (string) $route['severity'],
			'retry' => (string) $route['retry'],
		);
	}

	public static function has_guidance( $code ) {
		$route = self::route( sanitize_key( (string) $code ) );
		return ! empty( $route['label'] ) && ! empty( $route['view'] ) && ! empty( $route['next'] );
	}

	private static function route( $code ) {
		if ( in_array( $code, array( 'marr_gsc_detail_save_uncertain', 'marr_gsc_detail_transaction_context', 'marr_gsc_detail_transaction_engine' ), true ) ) {
			$uncertain = 'marr_gsc_detail_save_uncertain' === $code;
			$row = self::row( 'advanced', '', 'marr-maintenance', '', 'error', 'manual_review_required' );
			$row['authoritative_summary'] = true;
			$row['label'] = __( 'GSCキャッシュの状態を確認する', 'editorial-task-advisor' );
			$row['what'] = $uncertain
				? __( 'GSC日次詳細キャッシュの保存結果を確認できません。同じ同期・初期化を繰り返さず、現在の状態を技術情報で確認してください。', 'editorial-task-advisor' )
				: __( 'GSCキャッシュを保存するDBの待機状態を確認できないため、同期・初期化を開始しません。', 'editorial-task-advisor' );
			if ( 'marr_gsc_detail_transaction_engine' === $code ) {
				$row['what'] = __( 'GSCキャッシュの保存先DBが対応するトランザクション形式か確認できないため、同期・初期化を開始しません。', 'editorial-task-advisor' );
			}
			$row['impact'] = $uncertain
				? __( '直前の処理が完了したかの確認が必要です。完了・未完了のどちらとも判断しません。', 'editorial-task-advisor' )
				: __( 'この操作ではGSCキャッシュの同期・初期化を開始していません。', 'editorial-task-advisor' );
			$row['next'] = __( '技術情報でDBの状態を確認し、サイト管理者に現在のGSCキャッシュと準備完了状態の照合を依頼してください。状態が確定するまで、同期・初期化を繰り返さないでください。', 'editorial-task-advisor' );
			return $row;
		}
		if ( in_array( $code, array( 'marr_opportunity_save_uncertain', 'marr_opportunity_transaction_context' ), true ) ) {
			$uncertain = 'marr_opportunity_save_uncertain' === $code;
			$row = self::row( 'advanced', '', 'marr-maintenance', '', 'error', 'manual_review_required' );
			$row['authoritative_summary'] = true;
			$row['label'] = __( '検索需要候補の保存状態を確認する', 'editorial-task-advisor' );
			$row['what'] = $uncertain
				? __( '検索需要候補の保存結果を確認できません。同じ更新を繰り返さず、現在の候補と技術情報を確認してください。', 'editorial-task-advisor' )
				: __( '検索需要候補の置換に使うDBの待機状態を確認できないため、置換を開始しません。技術情報でDBの状態を確認してください。', 'editorial-task-advisor' );
			$row['impact'] = $uncertain
				? __( '直前の処理が完了したかの確認が必要です。完了・未完了のどちらとも判断しません。', 'editorial-task-advisor' )
				: __( 'この操作では検索需要候補の置換を開始していません。', 'editorial-task-advisor' );
			$row['next'] = $uncertain
				? __( '技術情報でDBの状態を確認し、サイト管理者に現在の検索需要候補の照合を依頼してください。状態が確定するまで、同じ更新を繰り返さないでください。', 'editorial-task-advisor' )
				: __( '技術情報でDBの状態を確認し、サイト管理者に進行中の処理の確認を依頼してください。', 'editorial-task-advisor' );
			return $row;
		}
		if ( in_array( $code, array( 'marr_social_preparation_uncertain', 'marr_revenue_persist_uncertain' ), true ) ) {
			$social = 'marr_social_preparation_uncertain' === $code;
			$row = self::row( $social ? 'published' : 'advanced', '', $social ? 'marr-social-preparation' : 'marr-maintenance', '', 'error', 'manual_review_required' );
			$row['authoritative_summary'] = true;
			$row['label'] = $social
				? __( 'SNS下書きの保存内容を確認する', 'editorial-task-advisor' )
				: __( '収益データの取込み状態を確認する', 'editorial-task-advisor' );
			$row['what'] = $social
				? __( 'SNS下書きの保存結果を確認できません。同じ操作を繰り返さず、現在の保存内容を確認してください。外部投稿は行っていません。', 'editorial-task-advisor' )
				: __( '収益CSVの保存結果を確認できません。同じファイルを再送せず、現在の明細と取込履歴を確認してください。', 'editorial-task-advisor' );
			$row['impact'] = __( '直前の処理が完了したかの確認が必要です。完了・未完了のどちらとも判断しません。', 'editorial-task-advisor' );
			$row['next'] = $social
				? __( '公開記事で対象記事を選び、SNS下書きの保存内容を確認してください。状態が確定するまで、保存・再生成を繰り返さないでください。', 'editorial-task-advisor' )
				: __( '技術情報でDBの状態を確認し、サイト管理者に現在の収益明細と取込履歴の照合を依頼してください。状態が確定するまで、同じCSVを再送しないでください。', 'editorial-task-advisor' );
			return $row;
		}
		if ( in_array( $code, array( 'marr_run_session_uncertain', 'marr_importer_preview_uncertain', 'marr_importer_preview_readback', 'marr_importer_test_uncertain', 'marr_importer_test_readback', 'marr_decision_save_uncertain', 'marr_importer_execute_uncertain', 'marr_importer_rollback_uncertain' ), true ) ) {
			$row = self::row( 'logs', '', '', '', 'error', 'manual_review_required' );
			$row['authoritative_summary'] = true;
			$row['label'] = __( '履歴・保守', 'editorial-task-advisor' );
			$row['what'] = __( '処理結果を確定できません。同じ操作を繰り返さず、履歴・保守で現在の状態を確認してください。', 'editorial-task-advisor' );
			$row['impact'] = __( '直前の処理が完了したかの確認が必要です。完了・未完了のどちらとも判断しません。', 'editorial-task-advisor' );
			$row['next'] = __( '履歴・保守で対象の処理と投稿の現在状態を確認してください。状態が確定するまで同じ操作を繰り返さないでください。', 'editorial-task-advisor' );
			return $row;
		}
		if ( in_array( $code, array( 'marr_internal_links_rollback_uncertain', 'marr_internal_links_lease_unverified' ), true ) ) {
			$row = self::row( 'advanced', '', '', '', 'error', 'manual_review_required' );
			$row['authoritative_summary'] = true;
			$row['label'] = __( '内部リンクの状態を確認する', 'editorial-task-advisor' );
			$row['what'] = 'marr_internal_links_rollback_uncertain' === $code
				? __( '内部リンク取消しの状態を確定できません。同じ操作を繰り返さず、ルールと履歴を確認してください。', 'editorial-task-advisor' )
				: __( '内部リンク変更ロックの現在状態を確認できません。操作を繰り返さず履歴を確認してください。', 'editorial-task-advisor' );
			$row['impact'] = __( '現在の内部リンクルールと変更履歴の確認が必要です。追加・取消しが完了したとは判断しません。', 'editorial-task-advisor' );
			$row['next'] = __( '「履歴・保守」で対象の変更記録を確認し、Internal Links Managerで現在のルールを照合してください。状態が確定するまで、追加・取消しの操作を繰り返さないでください。', 'editorial-task-advisor' );
			return $row;
		}
		if ( in_array( $code, array( 'marr_internal_links_source_unreadable', 'marr_internal_links_rollback_unverified' ), true ) ) {
			$rollback = 'marr_internal_links_rollback_unverified' === $code;
			$row = self::row( 'advanced', '', '', '', 'error', 'manual_review_required' );
			$row['label'] = __( '内部リンクの状態を確認する', 'editorial-task-advisor' );
			// These two stable summaries describe the known code boundary. Keep the
			// original, possibly formatted rule identity in Technical Information;
			// do not infer a translation or successful recovery from its contents.
			$row['authoritative_summary'] = true;
			$row['what'] = $rollback
				? __( '追加した内部リンクルールの取消し完了を確認できません。', 'editorial-task-advisor' )
				: __( '内部リンク元の記事情報を再確認できないため、適用を停止しました。記事情報とデータベースの状態を確認してから、dry-runをやり直してください。', 'editorial-task-advisor' );
			$row['impact'] = $rollback
				? __( '追加したルールが残り、内部リンク表示に影響している可能性があります。取消し済みとは判断できません。', 'editorial-task-advisor' )
				: __( 'この候補の内部リンクルールを追加する前に停止しました。', 'editorial-task-advisor' );
			$row['next'] = $rollback
				? __( 'この通知内の「技術情報」を開いてルールIDを控え、Internal Links Managerで現在のルールを確認してください。状態が分かるまで適用操作を繰り返さないでください。', 'editorial-task-advisor' )
				: __( '技術情報で記事情報とデータベースの状態を確認し、問題を解消してからdry-runをやり直してください。', 'editorial-task-advisor' );
			return $row;
		}
		$permission_views = array(
			'marr_review_discard_permission' => 'review',
			'marr_review_revision_permission' => 'review',
			'marr_adopt_edit_permission' => 'update',
			'marr_affiliate_approval_permission' => 'published',
			'marr_human_article_permission' => 'logs',
		);
		if ( isset( $permission_views[ $code ] ) ) {
			$rights = 'marr_review_discard_permission' === $code ? 'delete' : ( 'marr_human_article_permission' === $code ? 'create' : 'edit' );
			return self::permission_row( $permission_views[ $code ], 'marr_affiliate_approval_permission' === $code, $rights );
		}
		$mcp_permissions = array( 'marr_mcp_human_permission' );
		$mcp_manual = array( 'marr_mcp_human_target', 'marr_mcp_human_revoke_unverified', 'marr_mcp_human_credential_readback', 'marr_mcp_human_created_partial', 'marr_mcp_human_partial', 'marr_mcp_prepare_rollback_unverified', 'marr_mcp_setting_unverified', 'marr_mcp_off_credentials_remaining' );
		if ( in_array( $code, $mcp_permissions, true ) || in_array( $code, $mcp_manual, true ) ) {
			$permission = in_array( $code, $mcp_permissions, true );
			$row = self::row( 'connections', '', 'marr-connection-external-ai-settings', 'MCP接続の保存状態と権限を確認する', 'error', $permission ? 'after_permission_change' : 'manual_review_required', '接続準備を繰り返さず、サイト管理者にMCPのON/OFF設定、専用ユーザーの権限、Application Passwordの現在状態を確認してもらってください。' );
			$row['impact'] = __( 'ユーザーや認証情報が変更済みの可能性があります。OFFへの復元を確認できない場合もあるため、現在の接続状態を確認するまで再実行しないでください。', 'editorial-task-advisor' );
			if ( 'marr_mcp_off_credentials_remaining' === $code ) {
				$row['impact'] = __( 'MCPサーバーはOFFです。接続用のApplication Passwordが残っている可能性があるため、WordPressのユーザー画面で確認してください。', 'editorial-task-advisor' );
			}
			return $row;
		}
		$exact = array(
			'marr_workspace_setting' => self::row( 'setup', '', '', '作業ユーザーの登録状態を確認する', 'error', 'manual_review_required', '準備操作を繰り返さず、サイト管理者にWordPressのユーザー一覧と現在選択されている作業ユーザー設定を確認してもらってください。作成された制限付きユーザーは削除していません。', 3 ),
			'marr_human_article_target' => self::row( 'logs', '', '', '停止した原稿処理を確認する', 'warning', 'manual_review_required', '操作対象の原稿を安全に確認できません。処理を再送せず、現在の記事と履歴を確認してください。' ),
			'marr_copy_target_unreadable' => self::row( 'advanced', '', 'marr-maintenance', '保存状態の診断を見る', 'error', 'after_fix', '作業コピーの参照情報を確認できません。新しい生成を繰り返さず、技術情報と記事の保存状態を確認してください。' ),
			// Preflight check codes are intentionally short. They still need the same
			// actionable recovery contract as runtime WP_Error codes.
			'api_key' => self::row( 'setup', '', '', 'AI接続を設定する', 'warning', 'after_setting_change', 'セットアップの「AIをつなぐ」を開き、OpenAI APIキーをサーバーへ設定して接続確認を完了してください。', 2 ),
			'paid_api_emergency_stop' => self::row( 'settings', 'automation', 'marr-paid-generation-setting', '有料AI処理の停止状態を確認する', 'info', 'after_setting_change', '原稿を作る場合は有料AI処理の一時停止をOFFにして設定を保存してください。毎日の確認・おすすめだけならONのままでも構いません。' ),
			'worker' => self::row( 'setup', '', '', '確認用下書きを準備する', 'warning', 'after_setting_change', 'セットアップの「確認用下書きの準備」を開き、準備ボタンを実行してください。通常はWordPressユーザーを手作業で直す必要はありません。', 3 ),
			'work_copy' => self::row( 'setup', '', '', '確認用下書きを確認する', 'warning', 'after_setting_change', 'セットアップの「確認用下書きの準備」を再確認してください。準備完了と表示されているのに失敗する場合は技術情報の保存状態を確認してください。', 3 ),
			'templates' => self::row( 'advanced', '', 'marr-theme-compatibility', '記事作成環境を確認する', 'warning', 'after_fix', '技術情報の「記事作成環境」を開き、現在のテーマで必要なブロック形式を読み取れているか確認してください。' ),
			'swell' => self::row( 'advanced', '', 'marr-theme-compatibility', '記事作成環境を確認する', 'warning', 'after_fix', 'SWELLを使用中なら互換状態を確認してください。SWELL以外ではGutenberg標準出力が利用可能かを技術情報で確認します。' ),
			'google_credentials' => self::row( 'setup', '', '', 'Google接続を設定する', 'warning', 'after_setting_change', 'セットアップの「判断材料を増やす」を開き、Googleを利用する場合だけ読取設定を確認してください。Google未接続だけでは通常利用を止めません。', 4 ),
			'google_openssl' => self::row( 'advanced', '', '', 'Google接続のサーバー環境を確認する', 'warning', 'after_fix', 'Google認証に必要な暗号化機能をサーバーで利用できません。技術情報を確認し、必要ならホスティング会社へOpenSSLの有効化を確認してください。' ),
			'gsc_site' => self::row( 'connections', '', 'marr-connection-google-data', 'Search Consoleの対象サイトを設定する', 'warning', 'after_setting_change', '連携サービスのGoogle検索・アクセスでSearch ConsoleのサイトURLを入力し、設定を保存してください。' ),
			'gsc_scope' => self::row( 'connections', '', 'marr-connection-google-data', 'Search Consoleの対象サイトを直す', 'warning', 'after_setting_change', '設定したSearch ConsoleプロパティがこのWordPressサイトと一致していません。現在のサイトを含むプロパティへ変更して保存してください。' ),
			'ga4_property' => self::row( 'connections', '', 'marr-connection-google-data', 'Google Analyticsを設定する', 'warning', 'after_setting_change', '連携サービスのGoogle検索・アクセスで、このサイトのGoogle AnalyticsプロパティIDを確認して保存してください。' ),
			'decision_freshness' => self::row( 'dashboard', '', '', '今日のおすすめタスクを更新する', 'warning', 'automatic_or_refresh', 'このボタンで保存済みの検索・アクセス・サイト内部データを比較し、今日のおすすめタスクを更新してください。公開記事や確認用原稿は変更せず、有料AI生成も行いません。' ),
			'pricing' => self::row( 'settings', 'cost', 'marr-pricing-status', 'AI料金情報を確認する', 'warning', 'after_setting_change', 'AI費用画面で料金情報の状態を確認してください。料金基準は通常ユーザーが直接編集する項目ではありません。' ),
			'pricing_verified' => self::row( 'settings', 'cost', 'marr-pricing-status', '料金情報の更新方法を見る', 'warning', 'after_setting_change', 'WordPressの更新画面でAI編集部プラグインの最新版を確認してください。検証済み料金基準が更新されるまで有料生成は停止します。' ),
			'budgets' => self::row( 'settings', 'cost', 'marr-budget-status', 'AI予算を確認する', 'warning', 'after_setting_change', 'AI費用画面で「今月のAI予算」を確認してください。必要な場合だけ、詳細設定の「AI利用総額の緊急停止」も見直して保存してください。' ),
			'budget_ledger_integrity' => self::row( 'advanced', '', '', '費用記録の状態を確認する', 'error', 'after_fix', '費用記録の整合性を確認できません。新しい有料生成を繰り返さず、技術情報のDB・費用記録診断を確認してください。' ),
			'pending_cap' => self::row( 'review', '', '', '確認待ちの原稿を整理する', 'warning', 'after_human_review', '確認待ちを開き、不要な原稿を破棄するか、確認後に公開・差し替えを完了してください。' ),
			'pending_state' => self::row( 'advanced', '', 'marr-maintenance', '保存状態の診断を見る', 'error', 'after_fix', '新しい生成を繰り返さず、技術情報でDB・処理状態の診断を確認してください。修復・再開ボタンが表示される場合だけ、その案内に従ってください。' ),
			'marr_cycle_ledger_unreadable' => self::row( 'advanced', '', 'marr-maintenance', '保存状態の診断を見る', 'error', 'after_fix', '新しい生成を繰り返さず、技術情報でDB・処理状態の診断を確認してください。修復・再開ボタンが表示される場合だけ、その案内に従ってください。' ),
			'marr_revenue_import_lookup_unreadable' => self::row( 'advanced', '', 'marr-maintenance', '保存状態の診断を見る', 'error', 'after_fix', 'CSVを再送せず、技術情報のDB診断で取込履歴の状態を確認してください。問題の解消を確認してから取り込んでください。' ),
			'marr_importer_preview_lookup_unreadable' => self::row( 'advanced', '', 'marr-maintenance', '保存状態の診断を見る', 'error', 'after_fix', 'Previewを繰り返し保存せず、技術情報のDB診断で取込履歴の状態を確認してください。問題の解消を確認してからPreviewを実行してください。' ),
			'notification_email' => self::row( 'settings', 'basic', '', '通知先メールを設定する', 'warning', 'after_setting_change', '運営の基本設定で通知先メールアドレスを確認して保存してください。' ),
			'corpus' => self::row( 'advanced', '', '', '公開記事データを確認する', 'warning', 'after_fix', '技術情報で公開記事データの同期状態を確認してください。同期が途中なら完了を待ち、失敗なら再同期の案内に従ってください。' ),
			'internal_links_compat' => self::row( 'advanced', '', '', '内部リンクの状態を確認する', 'warning', 'after_fix', '技術情報で内部リンク連携を確認してください。外部プラグインが利用できなくても標準の内部リンク判断が使えるかを確認します。' ),
			'new_article_internal_links' => self::row( 'advanced', '', '', '新規記事の内部リンク環境を確認する', 'warning', 'after_fix', '技術情報で公開記事一覧と内部リンク検証が利用できる状態か確認してください。' ),
			'persistent_font_registered' => self::row( 'advanced', '', '', 'カバー画像のフォントを確認する', 'warning', 'after_fix', '技術情報でカバー画像用フォントの登録状態を確認し、未登録なら再登録手順に従ってください。' ),
			'persistent_font_fingerprint' => self::row( 'advanced', '', '', 'カバー画像のフォントを確認する', 'warning', 'after_fix', '登録済みフォントの識別情報が一致していません。技術情報でフォント状態を確認し、勝手に上書きせず再登録手順に従ってください。' ),
			'persistent_font_readable' => self::row( 'advanced', '', '', 'カバー画像のフォントを確認する', 'warning', 'after_fix', '登録済みフォントを読み込めません。技術情報でファイル状態・権限を確認してください。' ),
			'font' => self::row( 'advanced', '', '', 'カバー画像のフォントを確認する', 'warning', 'after_fix', '技術情報でフォントと画像描画環境を確認してください。原稿本文の生成をやり直す必要はありません。' ),
			'image_renderer' => self::row( 'advanced', '', '', '画像作成環境を確認する', 'warning', 'after_fix', '技術情報でGD / ImageMagick等の画像作成環境を確認してください。利用できない場合はホスティング環境の設定確認が必要です。' ),
			'cover_staging' => self::row( 'advanced', '', '', 'カバー画像の一時保存先を確認する', 'warning', 'after_fix', '技術情報でカバー画像の一時保存先が安全に利用できるか確認してください。' ),
			'seo_metadata' => self::row( 'advanced', '', '', '検索向け情報の保存先を確認する', 'warning', 'after_fix', '技術情報で利用中のSEO保存先を確認してください。複数SEOプラグインが競合している場合は使用するものを整理してください。' ),
			'new_article_yoast' => self::row( 'advanced', '', '', '検索向け情報の保存先を確認する', 'warning', 'after_fix', '新規記事のSEO保存先を確認してください。現在版ではYoast以外やWordPress標準経路も利用できるため、古い依存状態が残っていないか技術情報で確認します。' ),
			'database_schema' => self::row( 'advanced', '', '', 'データベース更新状態を確認する', 'error', 'after_fix', 'データベース更新が完了していません。新しい生成を開始せず、技術情報でDB更新結果を確認してください。' ),
			'relational_integrity' => self::row( 'advanced', '', '', 'データベース整合性を確認する', 'error', 'after_fix', '保存データの関係に不整合があります。新しい生成を繰り返さず、技術情報の整合性診断を確認してください。' ),
			'run_state_integrity' => self::row( 'advanced', '', '', '処理状態の整合性を確認する', 'error', 'after_fix', '処理状態に矛盾があります。再実行せず、技術情報のRun状態診断を確認してください。' ),
			'wp_cron_fallback' => self::row( 'advanced', '', 'marr-maintenance', '毎日の自動チェックを確認する', 'warning', 'after_fix', '技術情報でWordPressの定期確認が登録されているか確認してください。通常は追加設定なしで動きますが、定期実行が停止・制限されている環境では確認が必要です。' ),
			'wp_cron_tick' => self::row( 'advanced', '', 'marr-maintenance', '毎日の自動チェックを確認する', 'warning', 'after_fix', '技術情報で最終実行時刻を確認してください。指定時刻直後ならWordPressが次に処理できるまで少し待ってから再確認してください。' ),
			'host' => self::row( 'advanced', '', '', 'サイトURLを確認する', 'error', 'after_fix', 'WordPressのサイトURLを確認してください。現在のサイトURLを安全に判定できないため処理を停止しています。' ),
			'https' => self::row( 'advanced', '', '', 'HTTPS設定を確認する', 'error', 'after_fix', 'WordPressサイトがHTTPSで正常に開けるか確認してください。必要ならホスティング会社のSSL設定を確認してください。' ),
			'wordpress' => self::row( 'advanced', '', '', 'WordPressバージョンを確認する', 'warning', 'after_fix', '対応するWordPressバージョンへ更新してから再確認してください。更新前にサイトのバックアップを取ることを推奨します。' ),
			'php' => self::row( 'advanced', '', '', 'PHPバージョンを確認する', 'warning', 'after_fix', '対応するPHPバージョンをホスティング管理画面で選択してください。変更前に他プラグインとの互換性も確認してください。' ),
			'mbstring' => self::row( 'advanced', '', '', 'PHP拡張mbstringを確認する', 'warning', 'after_fix', 'サーバーでPHP mbstring拡張を有効にしてください。方法が分からない場合はホスティング会社へ確認してください。' ),
			'marr_paid_stream_transport_unavailable' => self::row( 'advanced', '', '', '有料APIのサーバー環境を確認する', 'warning', 'after_fix', '有料APIは直接TLS接続を利用できる環境で動作します。ホスティング会社へOpenSSLとPHPストリーム関数の利用可否を確認してください。プロキシ必須・cURL専用の環境では送信しません。' ),
			'marr_paid_api_emergency_stop' => self::row( 'settings', 'automation', 'marr-paid-generation-setting', '有料AI処理の停止状態を確認する', 'info', 'after_setting_change', '原稿を作る場合は「有料AI処理の一時停止」をOFFにして設定を保存してください。意図的に止めている場合は、そのままで構いません。' ),
			'marr_daily_setup_required' => self::row( 'setup', '', '', '未完了のセットアップを確認する', 'warning', 'after_setting_change', 'セットアップを開き、「要設定」と表示されている項目を上から完了してください。' ),
			'marr_pending_cap' => self::row( 'review', '', '', '確認待ちの原稿を整理する', 'warning', 'after_human_review', '確認待ちを開き、不要な原稿を破棄するか、内容確認後に公開・差し替えを完了してください。' ),
			'marr_rewrite_prepare_source_changed' => self::row( 'update', '', '', 'リライト内容をもう一度確認する', 'warning', 'manual_review_required', '準備画面を開いた後に元記事が更新されています。最新の記事を確認し、リライト内容をもう一度開いてから原稿作成を開始してください。' ),
			'marr_rewrite_preparation_required' => self::row( 'update', '', '', 'リライト内容を確認する', 'warning', 'manual_review_required', '手動リライトは、元記事・今回の指示・残す候補を確認した後にだけ開始できます。リライト一覧から対象記事の準備画面を開いてください。' ),
			'marr_new_article_evaluation_stale' => self::row( 'new', '', 'marr-new-article-evaluation', '最新状態でもう一度評価する', 'warning', 'manual_review_required', '編集評価の後に公開記事が変わっています。新規記事画面で「最新状態でもう一度評価」を押し、最新の評価を確認してから原稿作成を選んでください。' ),
			'marr_new_article_evaluation_exists' => self::row( 'new', '', 'marr-new-article-evaluation', '確認待ちの編集評価を見る', 'info', 'manual_review_required', 'すでに確認待ちの新規記事評価があります。新規記事画面で評価内容を確認し、既存記事へ統合するか、新規記事として進むかを決めてください。' ),
			'marr_new_article_run_exists' => self::row( 'logs', '', '', '停止・進行中の処理を確認する', 'warning', 'after_human_review', '先に存在する処理を履歴で確認してください。停止中なら、追加のAI生成なしで破棄して終了するか、必要な復旧操作を人間が選んでから新しい評価を始めてください。' ),
			'marr_new_article_queue_existing' => self::row( 'logs', '', '', '既存の作成記録を確認する', 'info', 'manual_review_required', '同じタイトルの作成記録を履歴で確認してください。既存の原稿や評価結果は保持しています。別の記事を作成する場合は、内容に合った別のタイトルを入力してください。' ),
			'marr_new_article_evaluation_busy' => self::row( 'logs', '', '', '進行中の原稿処理を確認する', 'warning', 'after_human_review', '別の原稿処理が進行中または停止中です。履歴でその処理を完了・再開・破棄してから、新規記事の編集評価をやり直してください。' ),
			'marr_new_article_generation_busy' => self::row( 'logs', '', '', '先に進行中の原稿処理を解決する', 'warning', 'after_human_review', '編集評価はそのまま残っています。履歴で先の原稿処理を解決した後、新規記事画面へ戻って「新規記事の原稿を作成」をもう一度押してください。' ),
			'marr_new_article_generation_preflight_failed' => self::row( 'new', '', 'marr-new-article-evaluation', '原稿作成前の安全確認を見直す', 'warning', 'after_fix', '編集評価は完了していますが、有料原稿生成に必要な安全条件を満たしていません。表示された原因の設定を直した後、新規記事画面からもう一度原稿作成を選んでください。' ),
			'marr_text_launch_uncertain' => self::row( 'logs', '', '', '停止した処理を確認する', 'warning', 'manual_restart_required', '原稿作成の送信開始記録はありますが、確定済みのOpenAI処理IDを照合できません。APIキーを設定し直す問題とは限りません。履歴で、追加のAI生成なしでこの停止処理を破棄して終了するか、追加費用の可能性を承認して原稿を作り直すかを人間が選んでください。' ),
			'marr_text_retry_approval_required' => self::row( 'logs', '', '', '停止した処理を確認する', 'warning', 'manual_restart_required', '送信済みの可能性があるため同じ段階から自動再送しません。履歴で、停止処理を破棄して終了するか、追加費用の可能性を承認して原稿を作り直すかを人間が選んでください。' ),
			'marr_text_restart_required' => self::row( 'logs', '', '', '停止した処理を確認する', 'warning', 'manual_restart_required', '保存済みの生成結果をそのまま再解析しても採用できない状態です。履歴で、停止処理を破棄して終了するか、追加費用を承認して新しい原稿を作るかを人間が選んでください。' ),
			'marr_openai_charge_uncertain' => self::row( 'logs', '', '', '停止した処理を確認する', 'warning', 'manual_restart_required', '直前の外部AI処理で料金が発生したか確定できないため、自動再送せず停止しています。履歴で現在の記録を確認し、追加費用なしで処理を破棄するか、追加費用の可能性を理解したうえで再開・作り直しを選んでください。' ),
			'marr_importer_source_changed' => self::importer_row( 'Previewからやり直す', 'manual_review_required', 'Preview後に元プラグインのデータが変わっています。現在の元データを読み直して、新しいPreviewを作ってから検証し直してください。旧Previewのまま完全取込は行いません。' ),
			'marr_importer_item_changed' => self::importer_row( 'Previewからやり直す', 'manual_review_required', 'Preview後に対象リンクの内容が変わっています。現在の元データからPreviewを作り直し、差分を確認してから検証し直してください。' ),
			'marr_importer_preview_readback' => self::importer_row( 'Importerの保存状態を確認する', 'manual_review_required', 'Preview保存後の読み戻しが一致しません。同じ操作を連続実行せず、Importer画面の状態と表示されたエラーを確認してください。' ),
			'marr_importer_test_readback' => self::importer_row( 'Importerの保存状態を確認する', 'manual_review_required', 'テスト検証後の読み戻しが一致しません。完全取込へ進まず、Importer画面のbatch状態を確認してください。' ),
			'marr_importer_execute_readback' => self::importer_row( 'Importerの保存状態を確認する', 'manual_review_required', '完全取込後の読み戻しを確定できません。自動で再実行せず、Importer画面のbatch状態を確認してください。' ),
			'marr_importer_rollback_readback' => self::importer_row( 'Importerの保存状態を確認する', 'manual_review_required', 'Rollback後の読み戻しを確定できません。自動で再実行せず、Importer画面のbatch状態を確認してください。' ),
			'marr_importer_execute_failed' => self::importer_row( 'Importerの保存状態を確認する', 'manual_review_required', '完全取込のtransactionを確定できません。元プラグインや記事本文は変更せず、AI編集部側の保存処理を停止しています。同じ操作を連打せず状態を確認してください。' ),
			'marr_importer_rollback_failed' => self::importer_row( 'Importerの保存状態を確認する', 'manual_review_required', 'Rollbackのtransactionを確定できません。同じ操作を連打せず、AI編集部所有コピーの現在状態を確認してください。' ),
			'marr_source_changed_after_generation' => self::row( 'update', '', '', '元記事を確認する', 'warning', 'manual_restart_required', '生成開始後に元記事が変更されています。現在の元記事を確認し、必要なら新しいリライトとして開始し直してください。' ),
			'marr_replace_source_changed' => self::row( 'compare', '', '', '元記事とリライト原稿を再比較する', 'warning', 'manual_review_required', '差し替え前に元記事が変更されています。最新の元記事とリライト原稿をもう一度比較し、差し替えるか判断してください。' ),
			'marr_run_budget' => self::row( 'settings', 'ai', 'marr-ai-generation-details', 'AI生成の安全設定を確認する', 'warning', 'after_setting_change', '1件の処理がAI編集部内部の安全停止線に達しました。通常は変更不要です。AI生成の詳細設定で原稿最大長・Web調査上限が極端に大きくないか確認し、解消しない場合は最新版へ更新して技術情報の診断を確認してください。' ),
			'marr_post_text_run_budget' => self::row( 'settings', 'ai', 'marr-ai-generation-details', 'AI生成の安全設定を確認する', 'warning', 'after_setting_change', '文章生成後の安全見積がAI編集部内部の1件安全停止線に達しました。ユーザーが1件上限を設定する必要はありません。AI生成の詳細設定を確認し、解消しない場合は技術情報の診断を確認してください。' ),
			'marr_monthly_budget' => self::row( 'settings', 'cost', 'marr-monthly-budget', '今月のAI予算を見直す', 'warning', 'after_setting_change', '今月も原稿を作る場合は「今月のAI予算」を増やして保存してください。予算を変えない場合は、次の月まで有料生成を待ってください。' ),
			'marr_post_text_monthly_budget' => self::row( 'settings', 'cost', 'marr-monthly-budget', '今月のAI予算を見直す', 'warning', 'after_setting_change', '原稿生成後の見積で今月のAI予算に達しました。予算を見直して保存するか、次の月まで追加の有料処理を待ってください。' ),
			'marr_trial_budget' => self::row( 'settings', 'cost', 'marr-cumulative-budget', 'AI利用総額の緊急停止を見直す', 'warning', 'after_setting_change', '通常運用で不要なら「AI利用総額でも停止する」をOFFにして保存してください。維持する場合は、利用総額の上限を現在の累計利用額より大きくして保存してください。' ),
			'marr_post_text_trial_budget' => self::row( 'settings', 'cost', 'marr-cumulative-budget', 'AI利用総額の緊急停止を見直す', 'warning', 'after_setting_change', 'AI利用総額の緊急停止が追加処理を止めています。通常運用ならOFFにするか、利用総額の上限を現在の累計利用額より大きくして保存してください。' ),
			'marr_retry_cover_trial_budget' => self::row( 'settings', 'cost', 'marr-cumulative-budget', 'AI利用総額の緊急停止を見直す', 'warning', 'after_setting_change', 'カバー再試行の前にAI利用総額の緊急停止を解除するか、現在の累計利用額より大きい金額へ変更して保存してください。' ),
			'marr_restart_cover_trial_budget' => self::row( 'settings', 'cost', 'marr-cumulative-budget', 'AI利用総額の緊急停止を見直す', 'warning', 'after_setting_change', 'カバー作り直しの前にAI利用総額の緊急停止を解除するか、現在の累計利用額より大きい金額へ変更して保存してください。' ),
			'marr_retry_cover_monthly_budget' => self::row( 'settings', 'cost', 'marr-monthly-budget', '今月のAI予算を見直す', 'warning', 'after_setting_change', 'カバー再試行分を含めると今月のAI予算を超えます。予算を増やして保存するか、次の月まで待ってください。' ),
			'marr_restart_cover_monthly_budget' => self::row( 'settings', 'cost', 'marr-monthly-budget', '今月のAI予算を見直す', 'warning', 'after_setting_change', 'カバー作り直し分を含めると今月のAI予算を超えます。予算を増やして保存するか、次の月まで待ってください。' ),
			'marr_retry_cover_budget' => self::row( 'settings', 'ai', 'marr-ai-generation-details', 'AI生成の安全設定を確認する', 'warning', 'after_setting_change', 'カバー再試行を含む1件の処理が内部の安全停止線に達しました。AI生成の詳細設定を確認し、解消しない場合は技術情報の診断を確認してください。' ),
			'marr_restart_cover_budget' => self::row( 'settings', 'ai', 'marr-ai-generation-details', 'AI生成の安全設定を確認する', 'warning', 'after_setting_change', 'カバー作り直しを含む1件の処理が内部の安全停止線に達しました。AI生成の詳細設定を確認し、解消しない場合は技術情報の診断を確認してください。' ),
			'marr_pricing_verification_stale' => self::row( 'settings', 'cost', 'marr-pricing-status', '料金情報の更新方法を見る', 'warning', 'after_setting_change', 'WordPressの更新画面でAI編集部プラグインの最新版を確認してください。料金基準が更新された版へ更新するまで有料生成は開始しません。' ),
			'marr_source_not_searched' => self::row( 'logs', '', '', '停止した処理を確認する', 'warning', 'manual_restart_required', '使用した情報源を現在の検索記録で確認できなかったため原稿を採用していません。履歴で対象処理を確認し、保存済み応答の再回収または原稿の作り直しを選んでください。' ),
			'marr_search_sources_missing' => self::row( 'logs', '', '', '停止した処理を確認する', 'warning', 'manual_restart_required', '検索結果の情報源記録を確認できませんでした。履歴で対象処理を確認し、保存済み応答の再回収が表示される場合はそれを使い、なければ原稿を作り直してください。' ),
	);
		if ( isset( $exact[ $code ] ) ) {
			return $exact[ $code ];
		}

		$families = array(
			array( array( 'marr_budget_', 'marr_pricing_', 'marr_paid_', 'marr_charge_', 'marr_trial_' ), self::row( 'settings', 'cost', 'marr-cost-settings', 'AI費用を確認する', 'warning', 'after_setting_change', 'AI費用画面を開き、今月のAI予算と料金情報を確認してください。警告がある項目を直したら「設定を保存」を押してください。' ) ),
			array( array( 'marr_support_' ), self::row( 'advanced', '', 'marr-support-diagnostics', '診断送信を確認する', 'warning', 'after_fix', '技術情報の「不具合の報告」を確認してください。送信に失敗しても記事や設定は変更しません。' ) ),
			array( array( 'marr_google_', 'marr_gsc_', 'marr_ga4_', 'marr_url_inspection_' ), self::row( 'connections', '', 'marr-connection-google-data', 'Google接続を確認する', 'warning', 'after_setting_change', '連携サービスのGoogle検索・アクセスを開き、未接続・認証切れ・対象サイトの不一致がないか確認して保存してください。' ) ),
			array( array( 'marr_openai_', 'marr_api_key', 'marr_model_', 'marr_text_', 'marr_endpoint_', 'marr_search_' ), self::row( 'setup', '', '', 'AI接続を確認する', 'warning', 'after_setting_change', 'セットアップの「AIをつなぐ」を開き、APIキー設定と接続確認を完了してください。送信済み処理がある場合は、履歴の案内を優先してください。', 2 ) ),
			array( array( 'marr_worker_', 'marr_product_worker_', 'marr_copy_', 'marr_draft_', 'marr_role_', 'marr_workspace_' ), self::row( 'setup', '', '', '確認用下書きを確認する', 'warning', 'after_setting_change', 'セットアップで「確認用下書きの準備」を開き、準備または再確認を実行してください。公開記事は変更せずに修復します。', 3 ) ),
			array( array( 'marr_swell_', 'marr_template_', 'marr_templates_', 'marr_block_', 'marr_faq_', 'marr_balloon_', 'marr_editor_' ), self::row( 'advanced', '', 'marr-theme-compatibility', '記事作成環境を確認する', 'warning', 'after_fix', '技術情報の「記事作成環境」を開き、現在のテーマ・ブロック互換性で警告になっている項目を確認してください。' ) ),
			array( array( 'marr_cover_', 'marr_font_', 'marr_image_', 'marr_gd_', 'marr_imagick_', 'marr_thumbnail_' ), self::row( 'advanced', '', 'marr-theme-compatibility', 'カバー画像の診断を見る', 'warning', 'after_fix', '技術情報で画像処理・フォントの診断を確認してください。修復後、履歴に再試行ボタンがある場合だけ再試行してください。' ) ),
			array( array( 'marr_internal_', 'marr_ilm_' ), self::row( 'advanced', '', '', '内部リンクの診断を見る', 'warning', 'after_fix', '技術情報で内部リンク連携の状態を確認してください。外部連携が使えない場合でも、標準の内部リンク判断が利用できるかを確認します。' ) ),
			array( array( 'marr_new_article_' ), self::row( 'new', '', '', '新規記事の状態を確認する', 'warning', 'manual_review_required', '新規記事画面で入力内容と停止理由を確認し、必要な設定を直してからあなたが再度開始してください。' ) ),
			array( array( 'marr_replace_' ), self::row( 'compare', '', '', '比較・差し替えを確認する', 'warning', 'manual_review_required', '比較画面で元記事と確認用原稿の現在状態を確認してください。内容が変わっている場合は、差し替えを続けず再比較してください。' ) ),
			array( array( 'marr_decision_', 'marr_daily_', 'marr_opportunity_', 'marr_corpus_' ), self::row( 'dashboard', '', '', '今日のおすすめタスクを確認する', 'warning', 'automatic_or_refresh', '「今日」を開いて最新状態を確認してください。自動更新が止まっている場合は、毎日の自動チェック設定または技術情報の状態案内に従ってください。' ) ),
			array( array( 'marr_db_', 'marr_run_', 'marr_artifact_', 'marr_critical_', 'marr_inflight_', 'marr_lock_', 'marr_state_', 'marr_completed_', 'marr_active_', 'marr_blocked_' ), self::row( 'advanced', '', '', '保存状態の診断を見る', 'error', 'after_fix', '新しい生成を繰り返さず、技術情報でDB・処理状態の診断を確認してください。修復・再開ボタンが表示される場合だけ、その案内に従ってください。' ) ),
			array( array( 'marr_cron_', 'marr_scheduler_' ), self::row( 'advanced', '', 'marr-maintenance', '毎日の自動チェックを確認する', 'warning', 'after_fix', '技術情報で定期確認の状態を確認してください。問題が表示されている場合は、その画面の再登録・確認手順に従ってください。' ) ),
			array( array( 'marr_seo_', 'marr_yoast_' ), self::row( 'advanced', '', '', '検索向け情報の保存先を確認する', 'warning', 'after_fix', '技術情報でSEO保存先と競合状態を確認してください。複数のSEOプラグインが同時に有効な場合は、使用するものを1つに整理してください。' ) ),
			array( array( 'marr_importer_' ), self::importer_row( 'Importerを確認する', 'manual_review_required', '他プラグインからの取込画面で現在の検出状態・Preview・batch状態を確認してください。安全確認できない状態では完全取込やRollbackを繰り返しません。' ) ),
			array( array( 'marr_revenue_' ), self::row( 'advanced', '', '', '収益データの取込み状態を確認する', 'warning', 'after_fix', '技術情報で収益データの取込み結果を確認してください。CSVを使っている場合は、列名・日付・金額形式を直して再取込みしてください。' ) ),
			array( array( 'marr_settings_' ), self::row( 'settings', 'basic', '', '設定の保存状態を確認する', 'warning', 'after_setting_change', '設定画面を開き直し、入力値を確認してもう一度保存してください。再度失敗する場合は技術情報の保存状態を確認してください。' ) ),
			array( array( 'marr_source_', 'marr_rewrite_', 'marr_ai_reference_', 'marr_risk_', 'marr_unapproved_', 'marr_unsafe_' ), self::row( 'logs', '', '', '停止した原稿処理を確認する', 'warning', 'manual_restart_required', '履歴で対象処理と停止理由を確認してください。原稿は採用されていません。修正後に再開または作り直しが表示される場合だけ実行してください。' ) ),
	);
		foreach ( $families as $family ) {
			foreach ( $family[0] as $prefix ) {
				if ( 0 === strpos( $code, $prefix ) ) {
					return $family[1];
				}
			}
		}
		return self::row( 'advanced', '', '', '詳しい診断を見る', 'warning', 'after_fix', '同じ操作を何度も繰り返さず、技術情報を開いて現在の状態を確認してください。修復方法が表示される場合は、その案内に従ってください。' );
	}

	private static function permission_row( $view, $new_preview, $rights = 'edit' ) {
		$row = self::row( $view, '', $new_preview ? 'marr-published-article' : '', '', 'warning', 'after_permission_change' );
		$row['label'] = __( '記事の操作権限を確認する', 'editorial-task-advisor' );
		if ( $new_preview ) {
			$row['next'] = __( 'サイト管理者に、このアカウントの記事編集権限を確認してください。権限の確認後、同じアカウントで新しいプレビューを作成してから承認してください。', 'editorial-task-advisor' );
		} elseif ( 'delete' === $rights ) {
			$row['next'] = __( 'サイト管理者に、このアカウントが元記事と作業コピーを編集・削除できるか確認してください。権限の確認後、対象の記事を開き直してください。', 'editorial-task-advisor' );
		} elseif ( 'create' === $rights ) {
			$row['next'] = __( 'サイト管理者に、このアカウントが対象の記事を編集し、新しい下書きを作成できるか確認してください。権限の確認後、対象の記事と履歴を開き直してください。', 'editorial-task-advisor' );
		} else {
			$row['next'] = __( 'サイト管理者に、このアカウントが元記事と作業コピーを編集できるか確認してください。権限の確認後、対象の記事を開き直してください。', 'editorial-task-advisor' );
		}
		return $row;
	}

	private static function importer_row( $label, $retry, $next ) {
		$row = self::row( 'advanced', '', 'marr-importers', $label, 'warning', $retry, $next );
		$row['impact'] = self::english_locale()
			? __( 'Importer safety mode does not modify data or activation state in the source plugin, or article content. An import that cannot be confirmed is stopped on the Editorial Task Advisor side.', 'editorial-task-advisor' )
			: '元プラグインのデータ・有効状態・記事本文は変更しません。確定できないAI編集部側の取込処理は安全のため停止します。';
		return $row;
	}

	private static function english_locale() {
		$locale = function_exists( 'aedfw_effective_admin_ui_locale' )
			? (string) aedfw_effective_admin_ui_locale()
			: ( function_exists( 'determine_locale' ) ? (string) determine_locale() : ( function_exists( 'get_locale' ) ? (string) get_locale() : '' ) );
		return 0 === strpos( strtolower( $locale ), 'en' );
	}

	private static function english_fallback_label( $view, $section, $anchor ) {
		if ( 'cost' === $section ) {
			return __( 'Check AI costs', 'editorial-task-advisor' );
		}
		if ( 'ai' === $section ) {
			return __( 'Check AI generation settings', 'editorial-task-advisor' );
		}
		if ( 'marr-importers' === $anchor ) {
			return __( 'Check Importer', 'editorial-task-advisor' );
		}
		$labels = array(
			'setup'       => __( 'Check setup', 'editorial-task-advisor' ),
			'settings'    => __( 'Check settings', 'editorial-task-advisor' ),
			'connections' => __( 'Check Integrations', 'editorial-task-advisor' ),
			'compare'     => __( 'Review the source article and review draft', 'editorial-task-advisor' ),
			'logs'        => __( 'Review the stopped process', 'editorial-task-advisor' ),
			'new'         => __( 'Review the new article', 'editorial-task-advisor' ),
			'update'      => __( 'Review the rewrite', 'editorial-task-advisor' ),
			'dashboard'   => __( 'Refresh Today', 'editorial-task-advisor' ),
			'advanced'    => __( 'View diagnostics', 'editorial-task-advisor' ),
		);
		return isset( $labels[ $view ] ) ? $labels[ $view ] : __( 'Review this issue', 'editorial-task-advisor' );
	}

	private static function english_fallback_next( $view, $section, $anchor ) {
		if ( 'cost' === $section ) {
			return __( 'Open AI Costs, review the budget and pricing status, and retry only after the warning is resolved.', 'editorial-task-advisor' );
		}
		if ( 'ai' === $section ) {
			return __( 'Open AI generation settings and review the safety checks. Retry only after the warning is resolved.', 'editorial-task-advisor' );
		}
		if ( 'marr-importers' === $anchor ) {
			return __( 'Open Importer and review its current Preview, batch, and validation state. Do not repeat an import or rollback until the state is confirmed.', 'editorial-task-advisor' );
		}
		$messages = array(
			'setup'       => __( 'Open Setup and complete the item marked as requiring attention before retrying.', 'editorial-task-advisor' ),
			'settings'    => __( 'Open Settings, review the indicated values, save any required changes, and retry only after the warning is resolved.', 'editorial-task-advisor' ),
			'connections' => __( 'Open Integrations and confirm the relevant connection and authentication state before retrying.', 'editorial-task-advisor' ),
			'compare'     => __( 'Open Compare and review the current source article and review draft before deciding whether to continue.', 'editorial-task-advisor' ),
			'logs'        => __( 'Open History and review the stopped process and its current state. Restart only when the screen provides a safe restart action.', 'editorial-task-advisor' ),
			'new'         => __( 'Open New Article, review the stopped state and required settings, and start again only after the issue is resolved.', 'editorial-task-advisor' ),
			'update'      => __( 'Review the current source article before starting the rewrite again.', 'editorial-task-advisor' ),
			'dashboard'   => __( 'Open Today and refresh the current site state. This does not publish or replace article content.', 'editorial-task-advisor' ),
			'advanced'    => __( 'Open Technical Information and review the current diagnostics. Do not repeat the same action until the issue is resolved.', 'editorial-task-advisor' ),
		);
		return isset( $messages[ $view ] ) ? $messages[ $view ] : __( 'Review the current state and resolve the displayed checks before retrying.', 'editorial-task-advisor' );
	}

	private static function row( $view, $section, $anchor, $label, $severity, $retry, $next = '', $setup_step = 0 ) {
		$label = (string) $label;
		$next = trim( (string) $next );
		if ( self::english_locale() ) {
			$translated_label = class_exists( __NAMESPACE__ . '\\Admin_UI_Localization' ) ? Admin_UI_Localization::translate_known( $label ) : $label;
			$label = $translated_label !== $label ? $translated_label : self::english_fallback_label( $view, $section, $anchor );
			$translated_next = '' !== $next && class_exists( __NAMESPACE__ . '\\Admin_UI_Localization' ) ? Admin_UI_Localization::translate_known( $next ) : $next;
			$next = ( '' !== $translated_next && $translated_next !== $next ) ? $translated_next : self::english_fallback_next( $view, $section, $anchor );
		} elseif ( '' === $next ) {
			$next = '「' . $label . '」を開き、表示された確認事項を解消してください。';
		}
		return array(
			'view' => $view,
			'section' => $section,
			'anchor' => $anchor,
			'setup_step' => max( 0, (int) $setup_step ),
			'label' => $label,
			'severity' => $severity,
			'retry' => $retry,
			'what' => self::english_locale()
				? __( 'We detected a condition that prevents this process from continuing.', 'editorial-task-advisor' )
				: '処理を続けられない状態を検出しました。',
			'impact' => self::english_locale()
				? __( 'This process has been stopped for safety. Published articles are not changed, and any existing review draft is kept as-is.', 'editorial-task-advisor' )
				: '安全のためこの処理を停止しています。公開中の記事は変更しません。作成済みの確認用原稿がある場合はそのまま残します。',
			'next' => $next,
		);
	}
}
