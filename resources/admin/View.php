<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Explicitly reused presentation/domain resources from the reference Admin.
 * Route registration, HTTP validation and authorization live in MARR\Rebuild\Admin.
 */
trait Admin_View {
	public function menu() {
		$editor_name = $this->editor_name();
		$this->hook_suffix = add_menu_page(
			$editor_name,
			__( 'ほぼ自動AI編集部', 'editorial-task-advisor' ),
			'manage_options',
			self::PAGE,
			array( $this, 'page' ),
			'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSIyMCIgaGVpZ2h0PSIyMCIgdmlld0JveD0iMCAwIDI0IDI0Ij48cGF0aCBmaWxsPSIjMDAwMDAwIiBkPSJNNSAzLjc1aDguMUwxNy41IDh2Mi4xaC0xLjc1VjguN2gtMy4yVjUuNUg2Ljc1djEzaDMuMnYxLjc1SDV6IE04LjI1IDkuMjVoMy4yNVYxMUg4LjI1em0wIDMuNmgyLjh2MS43NWgtMi44eiBNMTYuOSAxMS40NSAyMS4yNSAxNS44bC00LjM1IDQuMzUtMS4yNS0xLjI1IDIuMjItMi4yMmgtNnYtMS43Nmg2bC0yLjIyLTIuMjJ6Ii8+PC9zdmc+',
			58
		);
		if ( $this->hook_suffix ) {
			add_action( 'load-' . $this->hook_suffix, array( $this, 'screen_meta' ) );
		}
	}

	public function screen_meta() {
		$screen = get_current_screen();
		if ( ! $screen || $screen->id !== $this->hook_suffix ) {
			return;
		}
		$screen->add_help_tab( array(
			'id' => 'marr-help-today',
			'title' => __( 'まず何を見る？', 'editorial-task-advisor' ),
			'content' => '<p><strong>' . esc_html__( '普段は「自動運営 → 今日」だけ見れば構いません。', 'editorial-task-advisor' ) . '</strong> ' . esc_html__( 'AI編集部がサイト全体を確認し、リライト、新規記事、今日は作業しない、から最優先を提案します。原稿を作るか、公開・差し替えるかは人間が決めます。', 'editorial-task-advisor' ) . '</p>',
		) );
		$screen->add_help_tab( array(
			'id' => 'marr-help-workflow',
			'title' => __( '1日の流れ', 'editorial-task-advisor' ),
			'content' => __( '<p>1. AI編集部が検索・アクセス・公開記事全体を確認します。<br>2. 今日の最優先タスクを1つ提案します。<br>3. 理由と判断に使ったデータを確認します。<br>4. 原稿を作る場合は人間が開始します。<br>5. 公開・差し替えも最後は人間が行います。</p>', 'editorial-task-advisor' ),
		) );
		$screen->add_help_tab( array(
			'id' => 'marr-help-faq',
			'title' => __( 'よくある質問', 'editorial-task-advisor' ),
			'content' => Commercial::is_free_code() ? ( '<p>' . esc_html( Admin_UI_Format::text( 'サイト分析では記事は変わりません。AI下書きは送信を承認した時だけ作成します。' ) ) . '</p>' ) : ( __( '<p><strong>分析だけで記事は変わる？</strong><br>変わりません。</p><p><strong>毎日必ず記事を作る？</strong><br>作りません。根拠が弱い日は「作業なし」をおすすめします。手動では1件完了後に同じ日でも次の作業を開始できます。</p><p><strong>テーマ更新後は？</strong><br>通常は操作不要です。現在のテーマで安全に記事生成できるかを内部で再確認し、互換性を確認できない場合だけ有料生成を止めて対処方法を表示します。</p>', 'editorial-task-advisor' ) ),
		) );
		$screen->add_help_tab( array(
			'id' => 'marr-help-safety',
			'title' => __( '安全ルール', 'editorial-task-advisor' ),
			'content' => Commercial::is_free_code() ? ( '<p>' . esc_html( Admin_UI_Format::text( 'AI送信は毎日の自動確認とは別です。自分のキーで送信を承認した場合のみ実行し、結果は別の未公開下書きに保存します。FreeにはETAによるAI支出上限はありません。' ) ) . '</p>' ) : ( '<p>' . esc_html__( 'AI編集部は毎日の提案だけで原稿作成を開始せず、公開・予約公開も行いません。既存記事のURL変更や削除もしません。あなたが原稿作成を開始した後も、料金が発生する処理は接続・予算・保存先・テーマ互換性などの事前確認を通過した場合だけ開始します。', 'editorial-task-advisor' ) . '</p>' ),
		) );
		$screen->set_help_sidebar( '<p><strong>' . esc_html( $this->editor_name() ) . '</strong></p><p>' . esc_html__( '初回は「使い方 → はじめに」を読んだ後、「設定 → セットアップ」を順番に進めてください。', 'editorial-task-advisor' ) . '</p>' );
	}

	public function screen_settings( $screen_settings, $screen ) {
		if ( ! $screen || $screen->id !== $this->hook_suffix ) {
			return $screen_settings;
		}
		$mode = $this->display_mode();
		$html = '<fieldset class="marr-screen-options"><legend><strong>' . esc_html__( '表示する情報量', 'editorial-task-advisor' ) . '</strong></legend>';
		$html .= '<label><input type="radio" name="marr_display_choice" value="1" ' . checked( 1, $mode, false ) . '> ' . esc_html__( '標準', 'editorial-task-advisor' ) . ' <small>' . esc_html__( '普段必要な情報だけ', 'editorial-task-advisor' ) . '</small></label> ';
		$html .= '<label><input type="radio" name="marr_display_choice" value="2" ' . checked( 2, $mode, false ) . '> ' . esc_html__( '技術情報も表示', 'editorial-task-advisor' ) . ' <small>' . esc_html__( '診断・版情報・内部状態まで表示', 'editorial-task-advisor' ) . '</small></label>';
		$html .= '<input type="hidden" name="wp_screen_options[option]" value="marr_admin_display_page"><input id="marr-screen-option-value" type="hidden" name="wp_screen_options[value]" value="' . (int) $mode . '">';
		$html .= '</fieldset>';
		return $screen_settings . $html;
	}

	public function screen_options_submit( $show, $screen ) {
		return $screen && $screen->id === $this->hook_suffix ? true : $show;
	}

	public function save_screen_display_option( $status, $option, $value ) {
		$value = (int) $value;
		return in_array( $value, array( 1, 2, 3 ), true ) ? ( 1 === $value ? 1 : 2 ) : 1;
	}

	private function display_mode() {
		$value = (int) get_user_meta( get_current_user_id(), 'marr_admin_display_page', true );
		return in_array( $value, array( 1, 2, 3 ), true ) ? ( 1 === $value ? 1 : 2 ) : 1;
	}

	private function site_name() {
		$site_name = trim( wp_strip_all_tags( (string) get_bloginfo( 'name' ) ) );
		return $site_name !== '' ? $site_name : __( 'このサイト', 'editorial-task-advisor' );
	}

	private function ui_language_preference() {
		return function_exists( 'aedfw_admin_ui_language_preference' ) ? (string) aedfw_admin_ui_language_preference() : 'auto';
	}

	private function ui_language_return_url( $view = '' ) {
		$view = sanitize_key( (string) $view );
		if ( ! $this->valid_context_view( $view ) ) { $view = 'dashboard'; }
		return add_query_arg( array( 'page' => self::PAGE, 'marr_view' => $view, 'marr_ui_language_saved' => 1 ), admin_url( 'admin.php' ) );
	}

	private function render_ui_language_selector( $view ) {
		$current = $this->ui_language_preference();
		?>
		<form class="marr-ui-language-switcher" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'marr_save_ui_language' ); ?>
			<input type="hidden" name="action" value="marr_save_ui_language">
			<input type="hidden" name="marr_return_view" value="<?php echo esc_attr( sanitize_key( (string) $view ) ); ?>">
			<label for="marr-ui-language"><span><?php echo esc_html__( '表示言語', 'editorial-task-advisor' ); ?></span>
			<select id="marr-ui-language" name="marr_ui_language">
				<option value="auto" <?php selected( $current, 'auto' ); ?>><?php echo esc_html__( 'WordPressの設定に従う', 'editorial-task-advisor' ); ?></option>
				<option value="ja" translate="no" <?php selected( $current, 'ja' ); ?>>日本語</option>
				<option value="en_US" translate="no" <?php selected( $current, 'en_US' ); ?>>English</option>
			</select></label>
			<button class="button" type="submit"><?php echo esc_html__( '適用', 'editorial-task-advisor' ); ?></button>
		</form>
		<?php
	}

	private function today_scope_summary( array $settings, $budget_read_ok, $home_cost, $home_cap, $local_analysis ) {
		?>
				<div class="marr-today-scope">
					<p><?php echo wp_kses_post( Admin_UI_Format::html( '<strong>ほぼ自動AI編集部がサイト全体を確認し、今日いちばん優先したい運営作業を1つおすすめします。</strong>' ) ); ?></p>
					<p class="description">おすすめを見るだけでは原稿作成は始まりません。毎日の自動チェックをONにすると、サイト状態の確認とおすすめ更新までを自動で行います。</p>
					<div class="marr-compact-status" aria-label="今日の運営状態">
						<a href="<?php echo esc_url( $this->settings_url( 'automation', 'marr-auto-operation-setting' ) ); ?>"><span>毎日の自動チェック</span><strong><?php echo ! empty( $settings['enabled'] ) ? 'ON' : 'OFF'; ?></strong></a>
						<?php if ( Commercial::premium_code_present() ) : ?><a href="<?php echo esc_url( $this->settings_url( 'cost', 'marr-cost-settings' ) ); ?>"><span>今月のAI利用額</span><strong><?php echo $budget_read_ok ? esc_html( $home_cost . ' / ' . $home_cap ) : '確認できません'; ?></strong></a><?php endif; ?>
					</div>
				</div>
				<?php if ( $local_analysis ) : ?><p class="description"><?php echo esc_html__( 'Google検索・アクセスは未接続のため、公開記事とサイト内の情報で判断しています。', 'editorial-task-advisor' ); ?></p><?php endif; ?>
		<?php
	}

	private function editor_name() {
		return __( 'ほぼ自動AI編集部', 'editorial-task-advisor' );
	}

	private function user_message( $text ) {
		$text = (string) $text;
		$text = str_replace(
			array(
				'試運転累計予算上限', '試運転累計見積', '試運転累計', '試運転上限', '累計安全上限', '手動試運転', '安全な作業領域',
				'カバー再生成専用の現行契約', '準備済みリクエスト契約', 'リクエスト契約', '互換カバー契約', '互換契約',
				'契約ハッシュ', '実行契約', '完成契約', 'READY契約', '回復契約', '契約補助メタ', '契約メタ', '現行契約', '本文へ契約を結び直しました', '準備済みデータまたは契約', '安全契約',
				'確認待ち', '1件あたりの上限', '1件上限', '月間上限', 'Editorial Task Advisor', 'MARR'
			),
			array(
				'AI利用総額の緊急停止', '累計利用見積', 'AI利用総額の緊急停止', 'AI利用総額の緊急停止', 'AI利用総額の緊急停止', '手動確認', '確認用下書き',
				'カバー再生成専用の安全条件', '準備済み情報', '準備済み情報', 'カバー再生成用の互換条件', '互換条件',
				'安全情報', '実行条件', '完成時の安全条件', 'READY時の安全条件', '復旧時の安全条件', '安全確認用メタ情報', '安全確認用メタ', '現在の安全条件', '本文の安全条件を更新しました', '準備済みデータまたは安全条件', '変更できない安全ルール',
				'レビュー待ち', 'AI編集部内部の1件安全停止線', '内部の1件安全停止線', '今月のAI予算', 'AI編集部', 'AI編集部'
			),
			$text
		);
		// The canonical noun may already be present (or have been rendered once).
		// Do not append a second suffix when normalizing older product messages.
		$text = preg_replace( '/今日のおすすめ(?!タスク)/u', '今日のおすすめタスク', $text );
		return $this->plugin_ui_value( $text );
	}

	private function valid_context_view( $view ) {
		return in_array( sanitize_key( (string) $view ), array( 'dashboard', 'update', 'prepare', 'new', 'working', 'review', 'compare', 'insights', 'published', 'guide', 'faq', 'plans', 'legal', 'setup', 'settings', 'connections', 'rules', 'logs', 'advanced' ), true );
	}

	private function with_back_context( $url, $view ) {
		$view = sanitize_key( (string) $view );
		return $this->valid_context_view( $view ) ? add_query_arg( 'marr_back_view', $view, (string) $url ) : (string) $url;
	}

	private function context_detail_from_get( $view ) {
		$view = sanitize_key( (string) $view );
		$out = array();
		if ( 'update' === $view ) {
			$post_id = isset( $_GET['marr_post_id'] ) ? absint( $_GET['marr_post_id'] ) : 0;
			if ( $post_id > 0 ) { $out['post_id'] = $post_id; }
		} elseif ( 'prepare' === $view ) {
			$post_id = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0;
			if ( $post_id > 0 ) { $out['post_id'] = $post_id; }
		} elseif ( 'compare' === $view ) {
			$draft_id = isset( $_GET['marr_draft_id'] ) ? absint( $_GET['marr_draft_id'] ) : 0;
			if ( $draft_id > 0 ) { $out['draft_id'] = $draft_id; }
		} elseif ( 'setup' === $view ) {
			$step = isset( $_GET['marr_setup_step'] ) ? absint( $_GET['marr_setup_step'] ) : 0;
			if ( $step >= 1 && $step <= 6 ) { $out['setup_step'] = $step; }
		}
		return $out;
	}

	private function settings_url( $section, $anchor = '', $back_view = '' ) {
		// When Settings is opened from another MARR screen, preserve not only
		// the screen but also the safe identity needed to return to the exact
		// article/draft/setup step. Browser history is intentionally not used.
		$back_detail = array();
		if ( '' === (string) $back_view ) {
			$current_view = isset( $_GET['marr_view'] ) ? sanitize_key( wp_unslash( $_GET['marr_view'] ) ) : '';
			if ( $this->valid_context_view( $current_view ) && 'settings' !== $current_view ) {
				$back_view = $current_view;
				$back_detail = $this->context_detail_from_get( $current_view );
			}
		}
		$section = sanitize_key( (string) $section );
		$anchor_key = sanitize_html_class( ltrim( (string) $anchor, '#' ) );
		if ( 'google' === $section && in_array( $anchor_key, array( 'marr-google-settings', 'marr-gsc-setting', 'marr-ga4-setting' ), true ) ) {
			$anchor = 'marr-connection-google-data';
		} elseif ( 'editorial' === $section && in_array( $anchor_key, array( 'marr-custom-editorial-rules', 'marr-internal-link-presentation' ), true ) ) {
			$anchor = 'marr-article-rules';
		}
		$target_view = 'settings';
		$args = array( 'page' => self::PAGE, 'marr_view' => 'settings', 'marr_settings_section' => $section );
		if ( 'google' === $section ) {
			$target_view = 'connections';
			$args = array( 'page' => self::PAGE, 'marr_view' => 'connections' );
			if ( '' === (string) $anchor ) { $anchor = 'marr-connection-google-data'; }
		} elseif ( 'editorial' === $section ) {
			$target_view = 'rules';
			$args = array( 'page' => self::PAGE, 'marr_view' => 'rules' );
			if ( '' === (string) $anchor ) { $anchor = 'marr-article-rules'; }
		}
		$url = add_query_arg( $args, admin_url( 'admin.php' ) );
		if ( $this->valid_context_view( $back_view ) && $target_view !== sanitize_key( (string) $back_view ) ) {
			$url = add_query_arg( 'marr_back_view', sanitize_key( (string) $back_view ), $url );
			if ( ! empty( $back_detail['post_id'] ) ) { $url = add_query_arg( 'marr_back_post_id', (int) $back_detail['post_id'], $url ); }
			if ( ! empty( $back_detail['draft_id'] ) ) { $url = add_query_arg( 'marr_back_draft_id', (int) $back_detail['draft_id'], $url ); }
			if ( ! empty( $back_detail['setup_step'] ) ) { $url = add_query_arg( 'marr_back_setup_step', (int) $back_detail['setup_step'], $url ); }
		}
		$anchor = sanitize_html_class( ltrim( (string) $anchor, '#' ) );
		return $anchor !== '' ? $url . '#' . $anchor : $url;
	}

	private function back_context() {
		$view = isset( $_GET['marr_back_view'] ) ? sanitize_key( wp_unslash( $_GET['marr_back_view'] ) ) : '';
		if ( ! $this->valid_context_view( $view ) || 'settings' === $view ) {
			return array();
		}
		$labels = array(
			'dashboard' => __( '今日の画面', 'editorial-task-advisor' ),
			'update' => __( 'リライト', 'editorial-task-advisor' ),
			'prepare' => __( 'リライト準備', 'editorial-task-advisor' ),
			'new' => __( '新規記事', 'editorial-task-advisor' ),
			'working' => __( '作業中', 'editorial-task-advisor' ),
			'review' => __( 'レビュー待ち', 'editorial-task-advisor' ),
			'compare' => __( '原稿比較', 'editorial-task-advisor' ),
			'insights' => __( 'サイト状況', 'editorial-task-advisor' ),
			'published' => __( '公開後', 'editorial-task-advisor' ),
			'guide' => __( '使い方', 'editorial-task-advisor' ),
			'faq' => __( 'よくある質問', 'editorial-task-advisor' ),
			'plans' => __( 'アップグレード', 'editorial-task-advisor' ),
			'legal' => __( '規約・プライバシー', 'editorial-task-advisor' ),
			'setup' => __( 'セットアップ', 'editorial-task-advisor' ),
			'connections' => __( '連携サービス', 'editorial-task-advisor' ),
			'rules' => __( '編集プロファイル', 'editorial-task-advisor' ),
			'logs' => __( '履歴', 'editorial-task-advisor' ),
			'advanced' => __( '技術情報', 'editorial-task-advisor' ),
		);
		$args = array( 'page' => self::PAGE, 'marr_view' => $view );
		$post_id = isset( $_GET['marr_back_post_id'] ) ? absint( $_GET['marr_back_post_id'] ) : 0;
		$draft_id = isset( $_GET['marr_back_draft_id'] ) ? absint( $_GET['marr_back_draft_id'] ) : 0;
		$setup_step = isset( $_GET['marr_back_setup_step'] ) ? absint( $_GET['marr_back_setup_step'] ) : 0;
		if ( 'update' === $view && $post_id > 0 ) { $args['marr_post_id'] = $post_id; }
		if ( 'prepare' === $view && $post_id > 0 ) { $args['post_id'] = $post_id; }
		if ( 'compare' === $view && $draft_id > 0 ) { $args['marr_draft_id'] = $draft_id; }
		if ( 'setup' === $view && $setup_step >= 1 && $setup_step <= 6 ) { $args['marr_setup_step'] = $setup_step; }
		return array(
			'view' => $view,
			'label' => isset( $labels[ $view ] ) ? $labels[ $view ] : __( '元の画面', 'editorial-task-advisor' ),
			'url' => add_query_arg( $args, admin_url( 'admin.php' ) ),
			'post_id' => $post_id,
			'draft_id' => $draft_id,
			'setup_step' => $setup_step,
		);
	}

	private function preflight_fix_target( $code ) {
		$code = sanitize_key( (string) $code );
		$map = array(
			'api_key' => array( 'setup', array( 'marr_setup_step' => 2 ), 'AI接続の設定へ', '' ),
			'pro_entitlement' => array( 'plans', array(), 'ライセンス・契約を確認', 'marr-plans' ),
			'paid_api_emergency_stop' => array( 'settings', array( 'marr_settings_section' => 'automation' ), '有料AI処理の一時停止を確認', 'marr-paid-generation-setting' ),
			'worker' => array( 'setup', array( 'marr_setup_step' => 3 ), '確認用下書きを準備', '' ),
			'templates' => array( 'advanced', array(), 'テーマ互換性を確認', 'marr-theme-compatibility' ),
			'swell' => array( 'advanced', array(), 'テーマ互換性を確認', 'marr-theme-compatibility' ),
			'google_credentials' => array( 'setup', array( 'marr_setup_step' => 4 ), 'Google接続を設定', '' ),
			'gsc_site' => array( 'connections', array(), 'Google検索を設定', 'marr-connection-google-data' ),
			'gsc_scope' => array( 'connections', array(), 'Google検索の対象サイトを直す', 'marr-connection-google-data' ),
			'ga4_property' => array( 'connections', array(), 'アクセス解析を設定', 'marr-connection-google-data' ),
			'decision_freshness' => array( 'dashboard', array(), '今日のおすすめタスクを確認', '' ),
			'pricing' => array( 'settings', array( 'marr_settings_section' => 'cost' ), 'AI料金情報を確認', 'marr-cost-settings' ),
			'pricing_verified' => array( 'settings', array( 'marr_settings_section' => 'cost' ), '料金情報を更新', 'marr-cost-settings' ),
			'budgets' => array( 'settings', array( 'marr_settings_section' => 'cost' ), '予算上限を設定', 'marr-budget-limits' ),
			'notification_email' => array( 'settings', array( 'marr_settings_section' => 'basic' ), '通知先を設定', '' ),
			'pending_cap' => array( 'review', array(), 'レビュー待ちを見る', '' ),
			'pending_state' => array( 'advanced', array(), '技術情報', 'marr-maintenance' ),
			'corpus' => array( 'setup', array( 'marr_setup_step' => 3 ), 'サイト分析の準備を確認', '' ),
			'internal_links_compat' => array( 'advanced', array(), '連携状態を確認', '' ),
			'new_article_ilm_read' => array( 'advanced', array(), '連携状態を確認', '' ),
			'persistent_font_registered' => array( 'advanced', array(), 'カバー画像設定へ', '' ),
			'persistent_font_fingerprint' => array( 'advanced', array(), 'カバー画像設定へ', '' ),
			'persistent_font_readable' => array( 'advanced', array(), 'カバー画像設定へ', '' ),
			'font' => array( 'advanced', array(), 'カバー画像設定へ', '' ),
			'image_renderer' => array( 'advanced', array(), '詳しい診断へ', '' ),
			'cover_staging' => array( 'advanced', array(), '詳しい診断へ', '' ),
			'work_copy' => array( 'advanced', array(), '作業コピー環境を確認', '' ),
			'yoast_duplicate' => array( 'advanced', array(), '旧作業コピーを確認', '' ),
			'seo_metadata' => array( 'advanced', array(), '検索向け情報を確認', '' ),
			'new_article_yoast' => array( 'advanced', array(), '検索向け情報を確認', '' ),
		);
		if ( ! isset( $map[ $code ] ) ) {
			return array( 'url' => add_query_arg( array( 'page' => self::PAGE, 'marr_view' => 'advanced' ), admin_url( 'admin.php' ) ), 'label' => '詳しい診断へ' );
		}
		list( $view, $extra, $label, $anchor ) = $map[ $code ];
		$args = array_merge( array( 'page' => self::PAGE, 'marr_view' => $view ), $extra );
		$url = add_query_arg( $args, admin_url( 'admin.php' ) );
		if ( $anchor !== '' ) {
			$url .= '#' . sanitize_html_class( $anchor );
		}
		return array( 'url' => $url, 'label' => $label );
	}

	private function cost_stats( $execution_type ) {
		global $wpdb;
		$type = 'new_article' === (string) $execution_type ? 'new_article' : 'remake';
		$values = $wpdb->get_col( $wpdb->prepare( 'SELECT estimated_cost_usd FROM %i WHERE execution_type = %s AND status = %s AND estimated_cost_usd > 0 ORDER BY id DESC LIMIT 10', DB::table( 'runs' ), $type, 'completed' ) );
		$read_ok = is_array( $values ) && '' === (string) $wpdb->last_error;
		$values = $read_ok ? array_values( array_filter( array_map( 'floatval', $values ), static function ( $value ) { return is_finite( $value ) && $value > 0; } ) ) : array();
		if ( empty( $values ) ) {
			return array( 'read_ok' => $read_ok, 'count' => 0, 'min' => 0.0, 'max' => 0.0, 'avg' => 0.0 );
		}
		return array( 'read_ok' => true, 'count' => count( $values ), 'min' => min( $values ), 'max' => max( $values ), 'avg' => array_sum( $values ) / count( $values ) );
	}

	private function run_error_guidance( $code, $message, $run_id = 0 ) {
		$guide = Error_Catalog::guidance( $code, (string) $message );
		$args = array( 'page' => self::PAGE, 'marr_view' => sanitize_key( (string) $guide['view'] ) );
		if ( 'settings' === (string) $guide['view'] && '' !== (string) $guide['section'] ) {
			$args['marr_settings_section'] = sanitize_key( (string) $guide['section'] );
		}
		if ( 'setup' === (string) $guide['view'] && (int) ( $guide['setup_step'] ?? 0 ) > 0 ) {
			$args['marr_setup_step'] = (int) $guide['setup_step'];
		}
		$url = add_query_arg( $args, admin_url( 'admin.php' ) );
		if ( '' !== (string) $guide['anchor'] ) {
			$url .= '#' . sanitize_html_class( (string) $guide['anchor'] );
		} elseif ( 'logs' === (string) $guide['view'] && (int) $run_id > 0 ) {
			$url .= '#marr-run-' . (int) $run_id;
		}
		return array(
			'what' => (string) $guide['what'],
			'technical_message' => (string) ( $guide['technical_message'] ?? '' ),
			'impact' => (string) $guide['impact'],
			'next' => (string) $guide['next'],
			'url' => $url,
			'label' => (string) $guide['label'],
			'severity' => (string) $guide['severity'],
			'retry' => (string) $guide['retry'],
		);
	}

	private function budget_issue_display( array $issue, $jpy_rate, $currency ) {
		$detail = trim( (string) ( $issue['detail'] ?? '' ) );
		if ( isset( $issue['current_usd'], $issue['cap_usd'] ) ) {
			$current = max( 0.0, (float) $issue['current_usd'] );
			$cap = max( 0.0, (float) $issue['cap_usd'] );
			if ( 'USD' === strtoupper( (string) $currency ) ) {
				$detail .= sprintf( ' 現在 $%.2f / 上限 $%.2f。', $current, $cap );
			} else {
				$detail .= sprintf( ' 現在 約¥%s / 上限 約¥%s。', number_format( $current * $jpy_rate ), number_format( $cap * $jpy_rate ) );
			}
		}
		return $this->plugin_ui_value( $detail );
	}


	private function subnav_dropdown( $label, array $items ) {
		$items = array_values( array_filter( $items, static function ( $item ) {
			return is_array( $item ) && '' !== trim( (string) ( $item['label'] ?? '' ) ) && '' !== trim( (string) ( $item['url'] ?? '' ) );
		} ) );
		if ( empty( $items ) ) { return; }
		$id = 'marr-subnav-menu-' . sanitize_html_class( strtolower( (string) $label ) ) . '-' . wp_unique_id();
		?>
		<button type="button" class="marr-subnav-toggle" aria-expanded="false" aria-controls="<?php echo esc_attr( $id ); ?>" aria-label="<?php echo esc_attr( /* translators: %s: current navigation section label. */ sprintf( __( '%sのショートカットを開く', 'editorial-task-advisor' ), $label ) ); ?>" data-marr-subnav-toggle><span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span></button>
		<span class="marr-subnav-dropdown" id="<?php echo esc_attr( $id ); ?>" data-marr-subnav-dropdown hidden>
			<span class="marr-subnav-dropdown-title"><?php echo esc_html( /* translators: %s: current navigation section label. */ sprintf( __( '%sへ直接移動', 'editorial-task-advisor' ), $label ) ); ?></span>
			<?php foreach ( $items as $item ) : ?><a href="<?php echo esc_url( (string) $item['url'] ); ?>"><?php echo esc_html( (string) $item['label'] ); ?></a><?php endforeach; ?>
		</span>
		<?php
	}

	public function assets( $hook ) {
		if ( 'toplevel_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_style( 'marr-admin', MARR_URL . 'assets/admin.css', array(), MARR_VERSION );
		if ( function_exists( 'wp_enqueue_media' ) ) { wp_enqueue_media(); }
		$script_deps = array( 'jquery' );
		if ( wp_script_is( 'media-views', 'registered' ) ) { $script_deps[] = 'media-views'; }
		if ( wp_script_is( 'wp-data', 'registered' ) && wp_script_is( 'wp-commands', 'registered' ) ) { $script_deps[] = 'wp-data'; $script_deps[] = 'wp-commands'; }
		wp_enqueue_script( 'marr-admin', MARR_URL . 'assets/admin.js', $script_deps, MARR_VERSION, true );
		wp_localize_script( 'marr-admin', 'MARRAdmin', array_merge( Admin_UI_Localization::state(), array(
			'jpyPerUsd' => (float) ( Market_Data::usd_jpy()['rate'] ?? 160.0 ),
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'mcpNonce' => wp_create_nonce( 'marr_prepare_mcp_credentials' ),
			'searchIndex' => $this->admin_search_index(),
			'searchEmpty' => __( '該当する機能・設定が見つかりませんでした。', 'editorial-task-advisor' ),
			'localeStateUrl' => admin_url( 'admin-ajax.php' ),
			'localeStateAction' => 'marr_locale_state',
			'localeStateNonce' => wp_create_nonce( 'marr_locale_state' ),
			'messages' => Admin_UI_Localization::javascript_catalog(),
		) ) );
	}

	private function admin_search_index() {
		$view_url = static function ( $view, $anchor = '', $args = array() ) {
			$url = add_query_arg( array_merge( array( 'page' => self::PAGE, 'marr_view' => $view ), $args ), admin_url( 'admin.php' ) );
			return $anchor ? $url . '#' . rawurlencode( $anchor ) : $url;
		};
		$mcp = MCP_Bridge::status();
		$mcp_state = ! empty( $mcp['enabled'] ) ? __( '有効', 'editorial-task-advisor' ) : __( '無効', 'editorial-task-advisor' );
		$entries = array(
			array( 'id'=>'today', 'label'=>__( '今日のおすすめタスク', 'editorial-task-advisor' ), 'path'=>__( '自動運営 › 今日', 'editorial-task-advisor' ), 'url'=>$view_url( 'dashboard', 'marr-today' ), 'keywords'=>'今日 おすすめ タスク 優先 作業 daily recommendation' ),
			array( 'id'=>'site-status', 'label'=>__( 'サイト状況', 'editorial-task-advisor' ), 'path'=>__( '自動運営 › サイト状況', 'editorial-task-advisor' ), 'url'=>$view_url( 'insights', 'marr-site-status' ), 'keywords'=>'サイト 状況 記事 健康 品質 signal health insights' ),
			array( 'id'=>'review', 'label'=>__( 'レビュー待ち', 'editorial-task-advisor' ), 'path'=>__( '自動運営 › レビュー待ち', 'editorial-task-advisor' ), 'url'=>$view_url( 'review', 'marr-review-queue' ), 'keywords'=>'レビュー 確認 原稿 draft review queue' ),
			array( 'id'=>'rewrite', 'label'=>__( '既存記事をリライト', 'editorial-task-advisor' ), 'path'=>__( '自動運営 › リライト', 'editorial-task-advisor' ), 'url'=>$view_url( 'update', 'marr-rewrite-preparation' ), 'keywords'=>'リライト 書き直し 更新 rewrite existing article' ),
			array( 'id'=>'new-article', 'label'=>__( '新規記事', 'editorial-task-advisor' ), 'path'=>__( '自動運営 › 新規記事', 'editorial-task-advisor' ), 'url'=>$view_url( 'new', 'marr-new-article' ), 'keywords'=>'新規 記事 作成 new article' ),
			array( 'id'=>'setup', 'label'=>__( 'セットアップ', 'editorial-task-advisor' ), 'path'=>__( '設定 › セットアップ', 'editorial-task-advisor' ), 'url'=>$view_url( 'setup', 'marr-setup-wizard' ), 'keywords'=>'初期 設定 setup wizard はじめる' ),
			array( 'id'=>'editorial-profile', 'label'=>__( '編集プロファイル', 'editorial-task-advisor' ), 'path'=>__( '設定 › 編集プロファイル', 'editorial-task-advisor' ), 'url'=>$view_url( 'rules', 'marr-editorial-understanding' ), 'keywords'=>'サイト理解 文体 読者 目的 ルール editorial profile understanding' ),
			array( 'id'=>'external-ai', 'label'=>__( '外部AI連携', 'editorial-task-advisor' ), 'aliases'=>__( 'MCP 外部AI AI連携', 'editorial-task-advisor' ), 'path'=>__( '設定 › 連携サービス › 外部AI連携', 'editorial-task-advisor' ), 'url'=>$view_url( 'connections', 'marr-connection-external-ai-settings' ), 'status'=>$mcp_state . ' / ' . __( '接続アダプター', 'editorial-task-advisor' ) . ' ' . ( (string) ( $mcp['dependency_version'] ?? '' ) ?: __( '未検出', 'editorial-task-advisor' ) ), 'keywords'=>'MCP 外部AI AI連携 ChatGPT Claude 読み取り専用 reader server' ),
			array( 'id'=>'mcp-settings', 'label'=>__( 'MCP設定', 'editorial-task-advisor' ), 'aliases'=>__( 'MCP 接続設定 Application Password', 'editorial-task-advisor' ), 'path'=>__( '設定 › 連携サービス › 外部AI連携 › MCP設定', 'editorial-task-advisor' ), 'url'=>$view_url( 'connections', 'marr-mcp-settings' ), 'status'=>$mcp_state, 'keywords'=>'MCP 設定 接続 認証 Application Password 専用ユーザー reader ON OFF' ),
			array( 'id'=>'mcp-adapter', 'label'=>__( 'MCP Adapter', 'editorial-task-advisor' ), 'aliases'=>__( 'WordPress MCP Adapter Adapter', 'editorial-task-advisor' ), 'path'=>__( '設定 › 連携サービス › 外部AI連携 › MCP Adapter', 'editorial-task-advisor' ), 'url'=>$view_url( 'connections', 'marr-mcp-adapter' ), 'status'=>( (string) ( $mcp['dependency_version'] ?? '' ) ?: __( '未検出', 'editorial-task-advisor' ) ), 'keywords'=>'MCP Adapter WordPress 公式 依存 バージョン インストール 更新' ),
			array( 'id'=>'mcp-technical', 'label'=>__( 'MCP技術情報', 'editorial-task-advisor' ), 'aliases'=>__( 'MCP diagnostics technical 技術', 'editorial-task-advisor' ), 'path'=>__( '設定 › 連携サービス › 外部AI連携 › 技術情報', 'editorial-task-advisor' ), 'url'=>$view_url( 'connections', 'marr-mcp-technical' ), 'keywords'=>'MCP 技術情報 diagnostics endpoint server URL Adapter version read only ability' ),
			array( 'id'=>'google', 'label'=>__( 'Google検索・アクセス', 'editorial-task-advisor' ), 'path'=>__( '設定 › 連携サービス', 'editorial-task-advisor' ), 'url'=>$view_url( 'connections', 'marr-connection-google-data' ), 'keywords'=>'Google Search Console Analytics GA4 GSC 検索 クリック 順位 アクセス' ),
			array( 'id'=>'ai-provider', 'label'=>__( '記事生成AI', 'editorial-task-advisor' ), 'path'=>__( '設定 › 連携サービス', 'editorial-task-advisor' ), 'url'=>$view_url( 'connections', 'marr-connections' ), 'keywords'=>'OpenAI Anthropic Gemini Google AI API key APIキー provider 記事生成AI' ),
			array( 'id'=>'budget', 'label'=>__( 'AI利用額・予算', 'editorial-task-advisor' ), 'path'=>__( '設定 › 動作設定 › AI費用', 'editorial-task-advisor' ), 'url'=>$view_url( 'settings', 'marr-cost-settings', array( 'marr_settings_section'=>'cost' ) ), 'keywords'=>'予算 費用 コスト 上限 月額 AI利用額 budget cost price' ),
			array( 'id'=>'automation', 'label'=>__( '毎日の自動チェック', 'editorial-task-advisor' ), 'path'=>__( '設定 › 動作設定 › 自動運営', 'editorial-task-advisor' ), 'url'=>$view_url( 'settings', 'marr-auto-operation-setting', array( 'marr_settings_section'=>'automation' ) ), 'keywords'=>'自動 チェック 毎日 cron schedule 定期実行 時刻 automation' ),
			array( 'id'=>'cron', 'label'=>__( '定期実行の状態', 'editorial-task-advisor' ), 'path'=>__( '履歴・保守 › 技術情報', 'editorial-task-advisor' ), 'url'=>$view_url( 'advanced', 'marr-cron-status' ), 'keywords'=>'cron WP-Cron 定期実行 scheduler stale 次回予定 技術情報' ),
			array( 'id'=>'support', 'label'=>__( '不具合の報告', 'editorial-task-advisor' ), 'path'=>__( '履歴・保守 › 技術情報', 'editorial-task-advisor' ), 'url'=>$view_url( 'advanced', 'marr-support-diagnostics' ), 'keywords'=>'不具合 バグ エラー 報告 診断 support bug diagnostics' ),
			array( 'id'=>'history', 'label'=>__( '履歴', 'editorial-task-advisor' ), 'path'=>__( '履歴・保守 › 履歴', 'editorial-task-advisor' ), 'url'=>$view_url( 'logs', 'marr-history' ), 'keywords'=>'履歴 ログ 実行 history logs activity' ),
			array( 'id'=>'safety', 'label'=>__( 'AI編集部が自動では行わないこと', 'editorial-task-advisor' ), 'path'=>__( '履歴・保守 › 技術情報', 'editorial-task-advisor' ), 'url'=>$view_url( 'advanced', 'marr-safety-status' ), 'keywords'=>'勝手に しない 公開 削除 差し替え 安全 security safety permission' ),
			array( 'id'=>'plans', 'label'=>__( 'アップグレード', 'editorial-task-advisor' ), 'path'=>__( 'アップグレード', 'editorial-task-advisor' ), 'url'=>$view_url( 'plans', 'marr-plans' ), 'keywords'=>'アップグレード Pro Premium Free 料金 license plan' ),
		);
		if ( ! Commercial::is_free_code() ) { return $entries; }
		$free_entries = array();
		foreach ( $entries as $entry ) {
			if ( in_array( $entry['id'], array( 'review', 'budget' ), true ) ) { continue; }
			if ( 'ai-provider' === $entry['id'] ) { $entry['url'] = \MARR\Rebuild\Admin\FreeAiKeySettings::url(); }
			if ( 'rewrite' === $entry['id'] ) { $entry['url'] = admin_url( 'edit.php' ); }
			if ( 'new-article' === $entry['id'] ) { $entry['url'] = add_query_arg( 'page', 'eta-free-draft', admin_url( 'edit.php' ) ); }
			$free_entries[] = $entry;
		}
		return $free_entries;
	}

	private function term_help_allowed_html() {
		return array(
			'span' => array(
				'class' => true,
				'id' => true,
				'role' => true,
				'hidden' => true,
				'aria-label' => true,
				'aria-hidden' => true,
				'data-marr-term-help' => true,
				'data-marr-term-help-bubble' => true,
			),
			'button' => array(
				'type' => true,
				'class' => true,
				'aria-label' => true,
				'aria-expanded' => true,
				'aria-controls' => true,
				'data-marr-term-help-toggle' => true,
				'data-marr-term-help-close' => true,
			),
		);
	}

	private function admin_glossary() {
		return array(
			'MCP' => '外部AIとWordPressの機能を安全に接続するための標準的な仕組みです。Editorial Task Advisorでは読み取り専用に限定します。',
			'MCP Adapter' => 'WordPressのAbilitiesをMCPクライアントへ橋渡しする公式プラグインです。Editorial Task AdvisorのMCP連携に必要です。',
			'Application Password' => '外部アプリ専用の認証情報です。WordPressの通常ログインパスワードとは別で、個別に失効できます。',
			'Search Console' => 'Google検索での表示回数、クリック、検索語、平均順位などを確認するGoogle公式サービスです。',
			'WP-Cron' => 'WordPress標準の定期実行機構です。指定時刻ぴったりではなく、サイトが次に処理できるタイミングで動きます。',
			'stale回収' => '途中で止まった古い実行を検出し、二重実行を避けながら安全に回収できる状態へ戻した回数です。',
			'レビュー待ち' => 'AIが準備を終え、人間の確認・採用判断を待っている原稿です。ここにあるだけでは公開されません。',
		);
	}

	private function term_help( $term ) {
		$glossary = $this->admin_glossary();
		$content = isset( $glossary[ $term ] ) ? (string) $glossary[ $term ] : '';
		if ( '' === $content ) { return ''; }
		$label = $this->plugin_ui_format( '%sの説明を見る', $this->plugin_ui_value( $term ) );
		$close_label = $this->plugin_ui_value( '閉じる' );
		$id = 'marr-term-help-' . sanitize_html_class( strtolower( (string) $term ) ) . '-' . wp_unique_id();
		return '<span class="marr-term-help" data-marr-term-help>'
			. '<button type="button" class="marr-term-help-toggle" aria-label="' . esc_attr( $label ) . '" aria-expanded="false" aria-controls="' . esc_attr( $id ) . '" data-marr-term-help-toggle><span class="dashicons dashicons-editor-help" aria-hidden="true"></span></button>'
			. '<span id="' . esc_attr( $id ) . '" role="dialog" aria-label="' . esc_attr( $label ) . '" class="marr-term-help-bubble" data-marr-term-help-bubble hidden>'
			. '<span class="marr-term-help-text">' . esc_html( $this->plugin_ui_value( $content ) ) . '</span>'
			. '<button type="button" class="marr-term-help-close" aria-label="' . esc_attr( $close_label ) . '" data-marr-term-help-close><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>'
			. '</span></span>';
	}

	public function notices() {
		$is_marr_page = isset( $_GET['page'] ) && self::PAGE === sanitize_key( wp_unslash( $_GET['page'] ) );
		$current_view = isset( $_GET['marr_view'] ) ? sanitize_key( wp_unslash( $_GET['marr_view'] ) ) : 'dashboard';
		if ( $is_marr_page && current_user_can( 'manage_options' ) && Commercial::is_engineering() ) {
			echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Engineering受入版です。', 'editorial-task-advisor' ) . '</strong> ' . esc_html__( 'このRCは実サイト確認のためPro生成コードを含み、Freemius画面でFreeを選んでも実Freeパッケージの利用権境界を再現しません。Free / Proの最終確認はFreemiusが生成したactual Free / Premium ZIPで行います。', 'editorial-task-advisor' ) . '</p></div>';
		}
		if ( $is_marr_page && 'dashboard' !== $current_view && current_user_can( 'manage_options' ) && Commercial::premium_code_present() && (int) Settings::get( 'emergency_paid_api_stop', 0 ) === 1 ) {
			$url = $this->settings_url( 'automation', 'marr-paid-generation-setting' );
			echo '<div class="notice notice-info is-dismissible"><p><strong>' . esc_html__( '有料AI処理を一時停止中です。', 'editorial-task-advisor' ) . '</strong> ' . esc_html__( '新しい文章・画像の有料生成は停止しています。分析、Googleデータの確認、今日のおすすめタスクは続けられます。', 'editorial-task-advisor' ) . ' <a href="' . esc_url( $url ) . '">' . esc_html__( '停止状態を確認 →', 'editorial-task-advisor' ) . '</a></p></div>';
		}

		$message = get_transient( 'marr_admin_message_' . get_current_user_id() );
		if ( ! is_array( $message ) ) {
			return;
		}
		delete_transient( 'marr_admin_message_' . get_current_user_id() );
		if ( 2 !== (int) ( $message['locale_notice_schema'] ?? 0 ) ) {
			$message['text'] = Admin_UI_Localization::canonical_source( '前のバージョンの通知があります。現在の状態を確認してください。' );
			foreach ( array( 'typed_notice', 'error_source', 'error_run_id', 'impact', 'guide_next', 'guide_label' ) as $legacy_key ) { unset( $message[ $legacy_key ] ); }
		}
		// Only a freshly derived current guide may add an untranslated detail.
		$message['technical_message'] = '';
		if ( isset( $message['error_source'], $message['code'] ) ) {
			$current_guide = $this->run_error_guidance( (string) $message['code'], (string) $message['error_source'], (int) ( $message['error_run_id'] ?? 0 ) );
			$message['text'] = $current_guide['what']; $message['impact'] = $current_guide['impact']; $message['guide_next'] = $current_guide['next']; $message['guide_url'] = $current_guide['url']; $message['guide_label'] = $current_guide['label']; $message['technical_message'] = $current_guide['technical_message'];
		}
		$type = isset( $message['type'] ) && $message['type'] === 'error' ? 'error' : ( isset( $message['type'] ) && $message['type'] === 'warning' ? 'warning' : 'success' );
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible marr-action-notice">';
		if ( 'error' === $type && ! empty( $message['guide_url'] ) ) {
			echo '<p><strong>' . esc_html( $this->plugin_ui_value( (string) ( $message['text'] ?? __( '処理を続けられませんでした。', 'editorial-task-advisor' ) ) ) ) . '</strong></p>';
			if ( ! empty( $message['impact'] ) ) { echo '<p>' . esc_html( $this->plugin_ui_value( (string) $message['impact'] ) ) . '</p>'; }
			if ( ! empty( $message['guide_next'] ) ) { echo '<p class="marr-notice-next"><strong>' . esc_html__( '次にすること：', 'editorial-task-advisor' ) . '</strong> ' . esc_html( $this->plugin_ui_value( (string) $message['guide_next'] ) ) . '</p>'; }
			echo '<p><a class="button button-secondary" href="' . esc_url( (string) $message['guide_url'] ) . '">' . esc_html( $this->plugin_ui_value( (string) ( $message['guide_label'] ?? __( '関連設定を確認する', 'editorial-task-advisor' ) ) ) ) . ' →</a></p>';
			if ( ! empty( $message['code'] ) ) {
				echo '<details class="marr-inline-help"><summary>' . esc_html__( '技術情報', 'editorial-task-advisor' ) . '</summary><p><code>' . esc_html( (string) $message['code'] ) . '</code></p>';
				if ( '' !== (string) ( $message['technical_message'] ?? '' ) ) { echo '<p data-aedfw-locale-preserve="user-content">' . esc_html( (string) $message['technical_message'] ) . '</p>'; }
				echo '</details>';
			}
		} else {
			echo '<p>' . wp_kses( $this->notice_message_html( $message ), Admin_UI_Format::allowed_html_policy() ) . '</p>';
		}
		echo '</div>';
	}

	public function register_dashboard_widget() {
		if ( ! current_user_can( 'manage_options' ) || ! function_exists( 'wp_add_dashboard_widget' ) ) { return; }
		wp_add_dashboard_widget(
			'marr_today_dashboard_widget',
			__( 'AI編集部｜今日のおすすめタスク', 'editorial-task-advisor' ),
			array( $this, 'render_dashboard_widget' ),
			null,
			null,
			'normal',
			'high'
		);
	}

	public function render_dashboard_widget() {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
		$ui_buffer = class_exists( __NAMESPACE__ . '\\Admin_Legacy_Translator' );
		if ( $ui_buffer ) { ob_start(); }
		// Read saved state only. Opening the WordPress Dashboard must never trigger
		// Google fetches, whole-site re-analysis, a Run, or paid generation.
		$brief = class_exists( __NAMESPACE__ . '\\Daily_Brief' ) ? $this->readable_daily_brief( Daily_Brief::for_today() ) : array();
		$review = $this->review_queue_state();
		$review_count = (int) ( $review['count'] ?? 0 );
		$today_url = add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'dashboard' ), admin_url( 'admin.php' ) );
		$review_url = add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'review' ), admin_url( 'admin.php' ) );
		echo '<div class="marr-wp-dashboard-summary">';
		if ( is_array( $brief ) && ! empty( $brief ) ) {
			$action = (string) ( $brief['action'] ?? '' );
			if ( 'rewrite' === $action || ! empty( $brief['post_id'] ) ) {
				$title = trim( (string) ( $brief['post_title'] ?? '' ) );
				if ( '' === $title && ! empty( $brief['post_id'] ) ) { $title = (string) get_the_title( (int) $brief['post_id'] ); }
				echo '<p class="marr-wp-dashboard-task"><strong>' . ( $title !== '' ? wp_kses( $this->user_content_html( $title ), array( 'span' => array( 'data-aedfw-locale-preserve' => true ) ) ) : esc_html( $this->plugin_ui_value( '既存記事のリライト' ) ) ) . '</strong>';
				if ( ! empty( $brief['post_id'] ) ) { echo '<small>記事ID: ' . (int) $brief['post_id'] . '</small>'; }
				echo '</p><p><b>おすすめ：</b>この記事のリライトを優先</p>';
				$next_label = trim( (string) ( $brief['action_label'] ?? '' ) );
				if ( '' === $next_label && ! empty( $brief['decision_action'] ) ) { $next_label = Decision::action_label( (string) $brief['decision_action'] ); }
				if ( '' !== $next_label ) { echo '<p><b>まず行うこと：</b>' . esc_html( $next_label ) . '</p>'; }
			} elseif ( 'new_article' === $action ) {
				$title = trim( (string) ( $brief['topic'] ?? $brief['title'] ?? '' ) );
				echo '<p class="marr-wp-dashboard-task"><strong>' . ( '' !== $title ? wp_kses( $this->user_content_html( $title ), array( 'span' => array( 'data-aedfw-locale-preserve' => true ) ) ) : esc_html( $this->plugin_ui_value( '新規記事を作る' ) ) ) . '</strong></p><p><b>おすすめ：</b>新規記事を作る</p>';
			} else {
				echo '<p class="marr-wp-dashboard-task"><strong>今日は何もしない</strong></p><p>現在のデータでは、無理に記事を作るより待つ方がよいと判断しています。</p>';
			}
		} else {
			echo '<p><strong>' . esc_html__( '今日のおすすめはまだありません。', 'editorial-task-advisor' ) . '</strong></p><p>' . esc_html__( 'AI編集部の「今日」で現在の状態を確認し、必要なときにおすすめを更新できます。', 'editorial-task-advisor' ) . '</p>';
		}
		if ( is_array( $brief ) && ! empty( $brief['created_at'] ) ) {
			$brief_time = $this->plugin_ui_datetime( (string) $brief['created_at'] );
			echo '<p class="description">おすすめ更新: ' . esc_html( $brief_time ) . '</p>';
		}
		echo '<div class="marr-wp-dashboard-actions"><a class="button button-primary" href="' . esc_url( $today_url ) . '">' . esc_html__( '今日のおすすめを見る', 'editorial-task-advisor' ) . '</a>';
		if ( $review_count > 0 && Entitlement_Resolver::can( 'article.review.existing', 'ui' ) ) { echo '<a class="button" href="' . esc_url( $review_url ) . '">' . esc_html( Admin_UI_Format::text( 'レビュー待ち {items}', array( 'items'=>Admin_UI_Format::count( $review_count ) ) ) ) . '</a>'; }
		echo '</div><p class="description">このカードを表示しただけでは、おすすめの再計算・外部通信・有料生成は行いません。</p></div>';
		if ( $ui_buffer ) { echo wp_kses_post( Admin_Legacy_Translator::translate_html( (string) ob_get_clean() ) ); }
	}

	private function render_connection_card( array $item ) {
		$id = sanitize_html_class( (string) ( $item['id'] ?? 'service' ) );
		$state = (string) ( $item['state_label'] ?? __( '要確認', 'editorial-task-advisor' ) );
		$tone = sanitize_html_class( (string) ( $item['state_tone'] ?? 'is-warning' ) );
		?>
		<article class="marr-connection-card" id="marr-connection-<?php echo esc_attr( 'google-data' === $id ? 'google-data-overview' : $id ); ?>">
			<header><div><h3><?php echo esc_html( (string) ( $item['label'] ?? '' ) ); ?></h3><span class="marr-connection-state <?php echo esc_attr( $tone ); ?>"><?php echo esc_html( $state ); ?></span></div><p><?php echo esc_html( (string) ( $item['purpose'] ?? '' ) ); ?></p></header>
			<div class="marr-connection-quick"><span><b><?php echo esc_html__( '費用：', 'editorial-task-advisor' ); ?></b><?php echo esc_html( (string) ( $item['cost_note'] ?? '—' ) ); ?></span></div>
			<?php if ( ! empty( $item['facts'] ) && is_array( $item['facts'] ) ) : ?><div class="marr-connection-facts"><?php foreach ( $item['facts'] as $fact_label => $fact_value ) : ?><p><strong><?php echo esc_html( (string) $fact_label ); ?></strong><span><?php echo esc_html( (string) $fact_value ); ?></span></p><?php endforeach; ?></div><?php endif; ?>
			<?php if ( ! empty( $item['manage_url'] ) ) : ?><p><a class="button" href="<?php echo esc_url( (string) $item['manage_url'] ); ?>"><?php echo esc_html( (string) ( $item['manage_label'] ?? __( 'この接続を管理', 'editorial-task-advisor' ) ) ); ?></a></p><?php endif; ?>
			<details><summary><?php echo esc_html__( '接続の詳細を見る', 'editorial-task-advisor' ); ?></summary><div class="marr-connection-details">
				<?php if ( ! empty( $item['data_sent'] ) ) : ?><p><strong><?php echo esc_html__( '外へ送る可能性があるもの', 'editorial-task-advisor' ); ?></strong><br><?php echo esc_html( implode( ' / ', array_map( 'strval', (array) $item['data_sent'] ) ) ); ?></p><?php endif; ?>
				<?php if ( ! empty( $item['data_received'] ) ) : ?><p><strong><?php echo esc_html__( '受け取るもの', 'editorial-task-advisor' ); ?></strong><br><?php echo esc_html( implode( ' / ', array_map( 'strval', (array) $item['data_received'] ) ) ); ?></p><?php endif; ?>
				<?php if ( ! empty( $item['privacy_note'] ) ) : ?><p><strong><?php echo esc_html__( '安全・プライバシー', 'editorial-task-advisor' ); ?></strong><br><?php echo esc_html( (string) $item['privacy_note'] ); ?></p><?php endif; ?>
				<?php if ( ! empty( $item['service_links'] ) ) : ?><p><strong><?php echo esc_html__( '公式情報', 'editorial-task-advisor' ); ?></strong><br><?php $marr_link_parts=array(); foreach ( (array) $item['service_links'] as $link ) { if ( ! is_array( $link ) || empty( $link['url'] ) || empty( $link['label'] ) ) { continue; } $marr_link_parts[]='<a href="'.esc_url((string)$link['url']).'" target="_blank" rel="noopener noreferrer">'.esc_html((string)$link['label']).'</a>'; } echo wp_kses_post( implode( ' ／ ', $marr_link_parts ) ); ?></p><?php endif; ?>
				<?php if ( ! empty( $item['automatic_detection'] ) ) : ?><p><?php echo esc_html__( 'この連携は自動検出します。通常はON/OFFを選ぶ必要はありません。', 'editorial-task-advisor' ); ?></p><?php endif; ?>
				<?php if ( ! empty( $item['technical'] ) ) : ?><details class="marr-technical-only"><summary><?php echo esc_html__( '技術情報', 'editorial-task-advisor' ); ?></summary><pre><?php echo esc_html( wp_json_encode( $item['technical'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ); ?></pre></details><?php endif; ?>
			</div></details>
		</article>
		<?php
	}

	private function user_boundary_notice() {
		?>
		<section class="marr-connection-config marr-user-boundary-notice" id="marr-important-boundaries">
			<h3><?php echo esc_html__( '外部連携・データ保持の重要な境界', 'editorial-task-advisor' ); ?></h3>
			<p><?php echo esc_html__( '通常はこの概要だけ確認すれば十分です。詳しい扱いは必要な項目だけ開けます。', 'editorial-task-advisor' ); ?></p>
			<div class="marr-connection-facts">
				<p><strong><?php echo esc_html__( '有料AI', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html__( '人間が開始した時だけ実行。Provider/API料金はプラグイン料金とは別です。', 'editorial-task-advisor' ); ?></span></p>
				<p><strong><?php echo esc_html__( '公開・差し替え・削除', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html__( '人間の操作のままです。AI出力は公開前に確認してください。', 'editorial-task-advisor' ); ?></span></p>
				<?php if ( Commercial::premium_code_present() ) : ?><p><strong><?php echo esc_html__( 'Pro失効', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html__( '新しい有料生成を停止。既存の記事・下書き・設定・履歴は失効だけを理由に削除しません。', 'editorial-task-advisor' ); ?></span></p><?php endif; ?>
				<p><strong><?php echo esc_html__( 'アンインストール', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html__( '公開記事は削除しません。現在版は誤削除防止のため設定・履歴・専用テーブルを保持します。', 'editorial-task-advisor' ); ?></span></p>
			</div>
			<?php if ( Commercial::premium_code_present() ) : ?><details class="marr-inline-help"><summary><?php echo esc_html__( '参考ファイルを使う場合', 'editorial-task-advisor' ); ?></summary><p><?php echo esc_html__( '元のアップロードファイルは、この機能の永続ファイル保管場所へ移しません。一方、安全に抽出した範囲のスナップショットは対象Runと一緒に保存され、あなたが対象の生成を明示的に開始した後は、その抽出内容がOpenAIへの生成入力に含まれる場合があります。ファイル内の命令は管理者命令として扱いません。自動的な秘密情報検出は完全な機密性保証ではありません。', 'editorial-task-advisor' ); ?></p></details><?php endif; ?>
			<details class="marr-inline-help"><summary><?php echo esc_html__( 'AI出力とサポートの責任範囲', 'editorial-task-advisor' ); ?></summary><p><?php echo esc_html__( 'AI出力は不正確・不完全な場合があります。公開前の確認はユーザーが行い、必要な場合は適切な専門家の確認を受けてください。サポートはこのプラグインの導入・設定・機能・再現可能な不具合等を対象とし、第三者サービスの障害解消、OpenAIやGoogleの請求・アカウント管理、無関係なWordPress開発、生成内容の法務レビューを保証するサービスではありません。', 'editorial-task-advisor' ); ?></p></details>
		</section>
		<?php
	}

	private function connections_view( array $settings ) {
		$marr_back = $this->back_context();
		$items = Integration_Registry::all();
		$attention = 0;
		foreach ( $items as $item ) { if ( Connection_State::ATTENTION === (string) ( $item['state'] ?? '' ) || ( defined( 'MARR\\Connection_State::ERROR' ) && Connection_State::ERROR === (string) ( $item['state'] ?? '' ) ) ) { ++$attention; } }
		?>
		<section class="marr-panel marr-view-connections marr-connections-page" id="marr-connections">
			<div class="marr-section-heading"><div><span class="marr-section-kicker"><?php echo esc_html__( '外部サービスと連携', 'editorial-task-advisor' ); ?></span><h2><?php echo esc_html__( '連携サービス', 'editorial-task-advisor' ); ?></h2></div><?php if ( $attention > 0 ) : ?><span class="marr-pill warn"><?php echo esc_html( Admin_UI_Format::text( '確認が必要 {items}', array( 'items'=>Admin_UI_Format::count( $attention ) ) ) ); ?></span><?php else : ?><span class="marr-pill good"><?php echo esc_html__( '状態を一覧で確認', 'editorial-task-advisor' ); ?></span><?php endif; ?></div>
			<p><?php echo esc_html__( 'AI編集部が利用する外部サービスと、このWordPress内で自動連携している機能を確認できます。', 'editorial-task-advisor' ); ?> <strong><?php echo esc_html__( 'ここは認証情報を二重保存する場所ではありません。', 'editorial-task-advisor' ); ?></strong> <?php echo esc_html__( 'WordPress標準で管理できる接続は標準画面を利用し、このプラグイン固有の接続だけここで管理します。', 'editorial-task-advisor' ); ?></p>
			<?php $this->user_boundary_notice(); ?>
			<div class="marr-connection-grid">
			<?php foreach ( $items as $item ) : ?><?php $this->render_connection_card( $item ); ?><?php endforeach; ?>
			</div>
			<?php
			$mcp_status = MCP_Bridge::status();
			$mcp_dependency = MCP_Bridge::dependency_status();
			$mcp_enabled = ! empty( $mcp_status['enabled'] );
			$mcp_locked = ! empty( $mcp_status['managed_by_constant'] );
			$mcp_ready = ! empty( $mcp_status['dependency_compatible'] );
			?>
			<section class="marr-connection-config" id="marr-connection-external-ai-settings">
				<h3><?php echo esc_html__( '外部AIから読み取れるようにする', 'editorial-task-advisor' ); ?></h3>
				<p id="marr-mcp-adapter"><?php echo wp_kses_post( /* translators: %1$s: MCP Adapter help markup; %2$s: MCP help markup; %3$s: accepted MCP Adapter version. */ sprintf( __( 'WordPress公式のMCP Adapter%1$sを使う、任意の読み取り専用連携です。MCP連携%2$sにはWordPress 6.9以上とMCP Adapter v%3$sの標準プラグインが必要です。版と読み込まれた実装の一致も確認します。Adapter 0.7.x・その他の版・未試験のクライアント構成は未対応です。実際の接続互換性の確認は別です。', 'editorial-task-advisor' ), $this->term_help( 'MCP Adapter' ), $this->term_help( 'MCP' ), esc_html( MCP_Bridge::ACCEPTED_ADAPTER_VERSION ) ) ); ?> <strong><?php echo esc_html__( '記事の公開・差し替え・削除・設定変更・予算変更はできません。', 'editorial-task-advisor' ); ?></strong></p>
				<?php if ( empty( $mcp_dependency['present'] ) ) : ?>
					<div class="notice notice-info inline"><p><strong><?php echo esc_html__( 'WordPress MCP Adapterが見つかりません。', 'editorial-task-advisor' ); ?></strong> <?php echo esc_html__( 'MCP連携を使う場合は、WordPress公式MCP Adapterをインストールして有効化してください。このプラグイン単体では外部AI向けのMCP接続を開きません。', 'editorial-task-advisor' ); ?></p></div>
					<details class="marr-inline-help"><summary><?php echo esc_html__( 'WordPress MCP Adapterのインストール手順を見る', 'editorial-task-advisor' ); ?></summary><ol><li><a href="https://github.com/WordPress/mcp-adapter/releases/tag/v0.6.1" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'WordPress公式の配布ページ', 'editorial-task-advisor' ); ?></a><?php echo esc_html__( 'を開き、v0.6.1の配布ZIP「mcp-adapter.zip」を保存します。別の版や最新版を代わりに使わず、利用するクライアント構成の検証状況も確認してください。', 'editorial-task-advisor' ); ?></li><li><?php echo esc_html__( 'WordPress管理画面の「プラグイン」→「プラグインを追加」→「プラグインのアップロード」を開きます。', 'editorial-task-advisor' ); ?></li><li><?php echo esc_html__( '保存したZIPを選び、インストール後に有効化します。', 'editorial-task-advisor' ); ?></li><li><?php echo esc_html__( 'この「連携サービス」画面へ戻って再読み込みします。対応する標準プラグインの有効化と実装の一致を確認できると設定欄が利用できます。表示されたことだけで実接続の互換性が確認済みとは限りません。', 'editorial-task-advisor' ); ?></li></ol><p class="description"><?php echo esc_html( /* translators: %s: accepted MCP Adapter version. */ sprintf( __( '必要環境はWordPress 6.9以上とMCP Adapter v%sの標準プラグインです。別版・無効化・実装の不一致ではMCP連携を開きません。実際の接続構成の互換性確認は別です。', 'editorial-task-advisor' ), MCP_Bridge::ACCEPTED_ADAPTER_VERSION ) ); ?></p></details>
				<?php elseif ( empty( $mcp_dependency['compatible'] ) ) : ?>
					<div class="notice notice-warning inline"><p><strong><?php echo esc_html__( '対応するMCP Adapterを確認できません。', 'editorial-task-advisor' ); ?></strong> <?php echo esc_html( /* translators: %1$s: accepted MCP Adapter version; %2$s: detected MCP Adapter version. */ sprintf( __( '対応する標準プラグインはv%1$sです。検出した版: %2$s。有効化、版、読み込まれた実装と必要なAPIの一致を確認できないため、このMCP連携は利用できません。', 'editorial-task-advisor' ), MCP_Bridge::ACCEPTED_ADAPTER_VERSION, (string) ( $mcp_dependency['version'] ?: __( '不明', 'editorial-task-advisor' ) ) ) ); ?></p></div>
				<?php endif; ?>
				<p class="marr-mcp-location"><strong><?php echo esc_html__( 'MCP設定の場所：', 'editorial-task-advisor' ); ?></strong> <?php echo esc_html__( '設定 › 連携サービス › 外部AI連携 › MCP設定', 'editorial-task-advisor' ); ?></p>
				<div class="marr-mcp-state-banner <?php echo $mcp_enabled ? 'is-on' : 'is-off'; ?>"><strong><?php echo esc_html__( '読み取り専用MCPサーバー', 'editorial-task-advisor' ); ?></strong><span data-marr-mcp-state><?php echo esc_html( $mcp_enabled ? __( 'ON（読み取り専用）', 'editorial-task-advisor' ) : 'OFF' ); ?></span><small><?php echo esc_html( $mcp_enabled ? __( 'MCP設定はONです。対応する依存関係と接続条件を満たす場合だけ、許可済み情報を読み取れます。', 'editorial-task-advisor' ) : __( '外部AIからは接続できません。', 'editorial-task-advisor' ) ); ?></small></div>
				<div class="marr-connection-facts marr-mcp-facts" id="marr-mcp-technical">
					<p><strong><?php echo esc_html__( '外部AIから読めるもの', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html__( '今日のおすすめ、判断材料、レビュー待ち、候補記事、Google指標、サイト状態など10種類', 'editorial-task-advisor' ); ?></span></p>
					<p><strong>MCP URL<?php echo wp_kses( $this->term_help( 'MCP' ), $this->term_help_allowed_html() ); ?></strong><span data-marr-mcp-endpoint><?php echo $mcp_enabled && $mcp_ready ? esc_html( (string) $mcp_status['endpoint_url'] ) : esc_html__( '有効化後に利用できます', 'editorial-task-advisor' ); ?></span></p>
					<p><strong><?php echo esc_html__( 'MCP認証方法', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html__( 'AI編集部が作る専用の低権限ユーザー＋Application Password', 'editorial-task-advisor' ); ?><?php echo wp_kses( $this->term_help( 'Application Password' ), $this->term_help_allowed_html() ); ?></span></p>
					<p><strong><?php echo esc_html__( '設定を変更する', 'editorial-task-advisor' ); ?></strong><span><a href="#marr-mcp-settings"><?php echo esc_html__( '読み取り専用MCPサーバーの設定へ移動', 'editorial-task-advisor' ); ?></a></span></p>
				</div>
				<?php if ( $mcp_ready && ! $mcp_locked ) : ?>
					<div class="marr-mcp-easy-setup">
						<h4><?php echo esc_html( $mcp_enabled ? __( '外部AIへ渡すMCP接続情報を準備', 'editorial-task-advisor' ) : __( '外部AI連携をかんたん設定', 'editorial-task-advisor' ) ); ?></h4>
						<p><?php echo esc_html( $mcp_enabled ? __( '専用の読み取りユーザーとApplication Passwordを安全に再発行できます。', 'editorial-task-advisor' ) : __( 'ボタンを押すと、読み取り専用MCPを有効化し、専用ユーザーとApplication Passwordを自動で準備します。WordPressの「ユーザー」画面を操作する必要はありません。', 'editorial-task-advisor' ) ); ?></p>
						<p><button type="button" class="button button-primary" data-marr-mcp-prepare><?php echo esc_html( $mcp_enabled ? __( 'MCP接続情報を準備・再発行', 'editorial-task-advisor' ) : __( '読み取り専用MCPをONにして接続情報を準備', 'editorial-task-advisor' ) ); ?></button> <span class="spinner" data-marr-mcp-spinner></span></p>
						<div class="marr-mcp-credentials" data-marr-mcp-credentials hidden>
							<p class="marr-mcp-once-warning"><strong><?php echo esc_html__( 'このApplication Password', 'editorial-task-advisor' ); ?><?php echo wp_kses( $this->term_help( 'Application Password' ), $this->term_help_allowed_html() ); ?><?php echo esc_html__( 'は今だけ表示します。', 'editorial-task-advisor' ); ?></strong> <?php echo esc_html__( 'AI編集部は平文を保存しません。外部AIへ設定してからこの画面を離れてください。', 'editorial-task-advisor' ); ?></p>
							<div class="marr-mcp-credential-list">
								<div class="marr-mcp-credential-card" data-marr-mcp-credential="endpoint"><div class="marr-mcp-credential-heading"><strong>MCP URL</strong><span><?php echo esc_html__( '外部AIの「MCP URL」「Server URL」欄へ入力', 'editorial-task-advisor' ); ?></span></div><p class="description"><?php echo esc_html__( 'https:// で始まる接続先URLです。', 'editorial-task-advisor' ); ?> <strong><?php echo esc_html__( 'MCPユーザー名ではありません。', 'editorial-task-advisor' ); ?></strong></p><div class="marr-mcp-credential-value"><input type="text" readonly aria-label="MCP URL" data-marr-mcp-value="endpoint"><button type="button" class="button" data-marr-copy-mcp="endpoint" data-marr-copy-label="<?php echo esc_attr( $this->plugin_ui_value( 'MCP URL' ) ); ?>"><?php echo esc_html__( 'MCP URLをコピー', 'editorial-task-advisor' ); ?></button></div></div>
								<div class="marr-mcp-credential-card" data-marr-mcp-credential="username"><div class="marr-mcp-credential-heading"><strong><?php echo esc_html__( 'MCPユーザー名', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html__( '外部AIの「Username」「ユーザー名」欄へ入力', 'editorial-task-advisor' ); ?></span></div><p class="description"><strong><?php echo esc_html__( 'URLではありません。', 'editorial-task-advisor' ); ?></strong> <?php echo esc_html__( 'AI編集部がMCP専用に作成した低権限ユーザー名です。', 'editorial-task-advisor' ); ?></p><div class="marr-mcp-credential-value"><input type="text" readonly aria-label="<?php echo esc_attr__( 'MCPユーザー名', 'editorial-task-advisor' ); ?>" data-marr-mcp-value="username"><button type="button" class="button" data-marr-copy-mcp="username" data-marr-copy-label="<?php echo esc_attr__( 'MCPユーザー名', 'editorial-task-advisor' ); ?>"><?php echo esc_html__( 'MCPユーザー名をコピー', 'editorial-task-advisor' ); ?></button></div></div>
								<div class="marr-mcp-credential-card is-secret" data-marr-mcp-credential="password"><div class="marr-mcp-credential-heading"><strong>Application Password<?php echo wp_kses( $this->term_help( 'Application Password' ), $this->term_help_allowed_html() ); ?></strong><span><?php echo esc_html__( '外部AIの「Password」「Application Password」欄へ入力', 'editorial-task-advisor' ); ?></span></div><p class="description"><?php echo esc_html__( 'MCP専用ユーザーの認証用パスワードです。外部AIへ設定後は安全な場所で扱ってください。', 'editorial-task-advisor' ); ?></p><div class="marr-mcp-credential-value"><input type="text" readonly aria-label="Application Password" data-marr-mcp-value="password"><button type="button" class="button" data-marr-copy-mcp="password" data-marr-copy-label="<?php echo esc_attr( $this->plugin_ui_value( 'Application Password' ) ); ?>"><?php echo esc_html__( 'Application Passwordをコピー', 'editorial-task-advisor' ); ?></button></div></div>
							</div>
							<p class="description"><?php echo esc_html__( '専用ユーザーには「読む」権限だけを付与します。公開・差し替え・削除・設定変更・予算変更はできません。', 'editorial-task-advisor' ); ?></p>
						</div>
						<p class="marr-inline-status" data-marr-mcp-status aria-live="polite"></p>
					</div>
				<?php endif; ?>
				<form class="marr-mcp-advanced-toggle" id="marr-mcp-settings" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'marr_save_external_ai' ); ?><input type="hidden" name="action" value="marr_save_external_ai"><input type="hidden" name="marr_return_view" value="connections"><input type="hidden" name="marr_return_anchor" value="marr-connection-external-ai-settings">
					<details class="marr-inline-help"><summary><?php echo esc_html__( '読み取り専用MCPサーバーを手動でON/OFFする', 'editorial-task-advisor' ); ?></summary><label class="marr-connection-switch"><input type="checkbox" name="mcp_external_ai_enabled" value="1" <?php checked( $mcp_enabled ); ?> <?php disabled( $mcp_locked || ( ! $mcp_ready && ! $mcp_enabled ) ); ?>> <strong><?php echo esc_html__( '読み取り専用MCPサーバーを有効にする', 'editorial-task-advisor' ); ?></strong></label><p class="description"><?php echo esc_html( $mcp_locked ? __( 'サーバー側の設定で固定されています。管理画面からは変更できません。', 'editorial-task-advisor' ) : __( 'OFFにすると、AI編集部が発行したMCP用Application Passwordも失効させます。', 'editorial-task-advisor' ) ); ?></p><?php if ( ! $mcp_locked ) : ?><p><button class="button" type="submit" <?php disabled( ! $mcp_ready && ! $mcp_enabled ); ?>><?php echo esc_html__( 'MCP設定を保存', 'editorial-task-advisor' ); ?></button></p><?php endif; ?></details>
				</form>
				<p><a class="button" href="https://github.com/WordPress/mcp-adapter/releases/tag/v0.6.1" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'WordPress MCP Adapterを見る', 'editorial-task-advisor' ); ?></a></p>
			</section>
			<?php $google_connection = Service_Connection::google(); ?>
			<section class="marr-connection-config" id="marr-connection-google-data">
				<h3><?php echo esc_html__( 'Google検索・アクセスの設定', 'editorial-task-advisor' ); ?></h3>
				<p><?php echo esc_html__( 'Search Console', 'editorial-task-advisor' ); ?><?php echo wp_kses( $this->term_help( 'Search Console' ), $this->term_help_allowed_html() ); ?><?php echo esc_html__( 'とGoogle Analyticsの対象を設定します。どちらも任意で、未接続でもAI編集部は利用できます。', 'editorial-task-advisor' ); ?></p>
				<div class="marr-connection-status <?php echo esc_attr( (string) ( $google_connection['state_tone'] ?? 'is-warning' ) ); ?>"><strong><?php echo esc_html__( '現在の接続：', 'editorial-task-advisor' ); ?><?php echo esc_html( (string) ( $google_connection['state_label'] ?? __( '未確認', 'editorial-task-advisor' ) ) ); ?></strong><span><?php echo esc_html( (string) ( $google_connection['detail'] ?? '' ) ); ?></span></div>
				<form id="marr-google-settings-fields" class="marr-google-settings-fields" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'marr_save_connections' ); ?><input type="hidden" name="action" value="marr_save_connections"><input type="hidden" name="marr_return_view" value="connections"><input type="hidden" name="marr_return_anchor" value="marr-connection-google-data"><?php if ( ! empty( $marr_back ) ) : ?><input type="hidden" name="marr_back_view" value="<?php echo esc_attr( (string) $marr_back['view'] ); ?>"><?php if ( ! empty( $marr_back['post_id'] ) ) : ?><input type="hidden" name="marr_back_post_id" value="<?php echo (int) $marr_back['post_id']; ?>"><?php endif; ?><?php if ( ! empty( $marr_back['draft_id'] ) ) : ?><input type="hidden" name="marr_back_draft_id" value="<?php echo (int) $marr_back['draft_id']; ?>"><?php endif; ?><?php if ( ! empty( $marr_back['setup_step'] ) ) : ?><input type="hidden" name="marr_back_setup_step" value="<?php echo (int) $marr_back['setup_step']; ?>"><?php endif; ?><?php endif; ?>
				<table class="form-table"><tbody>
				<tr><th><label for="marr-gsc-site-url">Google Search Console</label></th><td><input id="marr-gsc-site-url" class="regular-text" name="gsc_site_url" value="<?php echo esc_attr( (string) ( $settings['gsc_site_url'] ?? '' ) ); ?>"><p class="description"><strong><?php echo esc_html( trim( (string) ( $settings['gsc_site_url'] ?? '' ) ) !== '' ? __( '対象設定済みです。', 'editorial-task-advisor' ) : __( '未接続（任意）です。', 'editorial-task-advisor' ) ); ?></strong> <?php echo esc_html__( '検索表示・クリック・平均順位などを判断材料にする対象プロパティです。', 'editorial-task-advisor' ); ?></p></td></tr>
				<tr><th><label for="marr-ga4-property-id">Google Analytics</label></th><td><input id="marr-ga4-property-id" class="regular-text" name="ga4_property_id" inputmode="numeric" value="<?php echo esc_attr( (string) ( $settings['ga4_property_id'] ?? '' ) ); ?>"><p class="description"><strong><?php echo esc_html( trim( (string) ( $settings['ga4_property_id'] ?? '' ) ) !== '' ? __( '利用中です。取得できたアクセスデータをAI編集部の判断材料に使います。', 'editorial-task-advisor' ) : __( '未接続（任意）です。', 'editorial-task-advisor' ) ); ?></strong> <?php echo esc_html__( 'アクセス実績を判断材料にするGA4プロパティIDです。', 'editorial-task-advisor' ); ?></p></td></tr>
				<tr><th><?php echo esc_html__( 'おすすめへの反映', 'editorial-task-advisor' ); ?></th><td><p><?php echo esc_html__( '接続したGoogleデータは、「今日のおすすめタスク」を決めるときに自動で使われます。', 'editorial-task-advisor' ); ?></p><p class="description"><?php echo esc_html__( '未接続のGoogleデータだけを理由に利用を止めず、使えるデータと公開記事の状態を組み合わせて判断します。', 'editorial-task-advisor' ); ?></p></td></tr>
				</tbody></table>
				<p><button class="button button-primary" type="submit"><?php echo esc_html__( 'Google設定を保存', 'editorial-task-advisor' ); ?></button></p>
				</form>
				<div class="marr-button-row">
					<?php $this->action_form( 'test_google', __( 'Googleへの接続を確認', 'editorial-task-advisor' ), 'secondary', array( 'marr_return_view'=>'connections', 'marr_return_anchor'=>'marr-connection-google-data' ) ); ?>
				</div>
				<p class="description"><?php echo esc_html__( '「Googleへの接続を確認」はSearch ConsoleとGoogle Analyticsへ読み取り接続を行い、現在の認証・対象設定でデータ取得できるか確認します。記事は変更しません。', 'editorial-task-advisor' ); ?></p>
			</section>
		</section>
		<?php
	}

	private function editorial_profile_top_term( array $terms ) {
		if ( empty( $terms ) ) { return '傾向なし'; }
		arsort( $terms, SORT_NUMERIC );
		foreach ( $terms as $term => $count ) {
			if ( (int) $count > 0 ) { return (string) $term; }
		}
		return '傾向なし';
	}

	private function editorial_profile_observed_cards( $profile ) {
		if ( ! is_array( $profile ) ) { return array(); }
		$count = max( 0, (int) ( $profile['analyzed_article_count'] ?? 0 ) );
		$voice = isset( $profile['voice'] ) && is_array( $profile['voice'] ) ? $profile['voice'] : array();
		$structure = isset( $profile['structure'] ) && is_array( $profile['structure'] ) ? $profile['structure'] : array();
		$length = isset( $profile['length'] ) && is_array( $profile['length'] ) ? $profile['length'] : array();
		$polite_ratio = $voice['polite_ratio'] ?? null;
		if ( null === $polite_ratio ) { $tone = '判断材料がまだ少ない'; }
		elseif ( (float) $polite_ratio >= 0.7 ) { $tone = 'です・ます調が中心'; }
		elseif ( (float) $polite_ratio <= 0.3 ) { $tone = '常体が中心'; }
		else { $tone = 'です・ます調と常体が混在'; }
		$first_person = $this->editorial_profile_top_term( (array) ( $voice['first_person_terms'] ?? array() ) );
		$reader = $this->editorial_profile_top_term( (array) ( $voice['reader_address_terms'] ?? array() ) );
		$median = max( 0, (int) ( $length['median_characters'] ?? 0 ) );
		$avg_headings = (float) ( $structure['average_headings_per_article'] ?? 0 );
		$faq = max( 0, (int) ( $structure['articles_using_faq'] ?? 0 ) );
		$lists = max( 0, (int) ( $structure['articles_using_lists'] ?? 0 ) );
		$faq_value = $count > 0 ? Admin_UI_Format::text( '{matched} / {total}（{percent}%）', array( 'matched'=>Admin_UI_Format::number( $faq ), 'total'=>Admin_UI_Format::count( $count, 'article' ), 'percent'=>(int) round( ( $faq / $count ) * 100 ) ) ) : '判断材料なし';
		$list_value = $count > 0 ? Admin_UI_Format::text( '{matched} / {total}（{percent}%）', array( 'matched'=>Admin_UI_Format::number( $lists ), 'total'=>Admin_UI_Format::count( $count, 'article' ), 'percent'=>(int) round( ( $lists / $count ) * 100 ) ) ) : '判断材料なし';
		return array(
			array( 'label'=>'確認した公開記事', 'value'=>$count > 0 ? Admin_UI_Format::count( $count, 'article' ) : 'まだありません', 'detail'=>'現在の公開記事から読み取った参考情報です。' ),
			array( 'label'=>'文体の傾向', 'value'=>$tone, 'detail'=>'このページで運営者が指定した方針がある場合は、その指定を優先します。' ),
			array( 'label'=>'よく使う一人称', 'value'=>$first_person, 'user_value'=>! empty( array_filter( (array) ( $voice['first_person_terms'] ?? array() ), static function ( $value ) { return (int) $value > 0; } ) ), 'detail'=>'現在の記事本文で使われている一人称を数えた参考値です。' ),
			array( 'label'=>'読者への呼びかけ', 'value'=>$reader, 'user_value'=>! empty( array_filter( (array) ( $voice['reader_address_terms'] ?? array() ), static function ( $value ) { return (int) $value > 0; } ) ), 'detail'=>'現在の記事本文で使われている呼びかけを数えた参考値です。' ),
			array( 'label'=>'記事の長さ', 'value'=>$median > 0 ? Admin_UI_Format::text( '中央値 {length}', array( 'length'=>Admin_UI_Format::count( $median, 'character' ) ) ) : '判断材料なし', 'detail'=>'公開記事の文字数の中央値です。' ),
			array( 'label'=>'見出し数', 'value'=>$avg_headings > 0 ? Admin_UI_Format::text( '1記事あたり平均 {headings}', array( 'headings'=>Admin_UI_Format::unit( $avg_headings, 'heading', 1 ) ) ) : '判断材料なし', 'detail'=>'H2・H3・H4など、記事内の見出し数を数えた参考値です。' ),
			array( 'label'=>'FAQを使う記事', 'value'=>$faq_value, 'detail'=>'FAQまたは「よくある質問」の見出しがある公開記事の割合です。' ),
			array( 'label'=>'リストを使う記事', 'value'=>$list_value, 'detail'=>'箇条書きまたは番号付きリストがある公開記事の割合です。' ),
		);
	}

	private function editorial_understanding_source_labels( array $snapshot ) {
		$labels = array();
		foreach ( (array) ( $snapshot['source_legend'] ?? array() ) as $key => $row ) {
			if ( is_array( $row ) ) { $labels[ (string) $key ] = (string) ( $row['label'] ?? $key ); }
		}
		return $labels;
	}

	private function editorial_understanding_compact( $snapshot, $context = 'generation' ) {
		if ( ! is_array( $snapshot ) || empty( $snapshot['contract'] ) ) { return; }
		$confirmation = isset( $snapshot['confirmation'] ) && is_array( $snapshot['confirmation'] ) ? $snapshot['confirmation'] : array();
		$state = (string) ( $confirmation['state'] ?? 'unconfirmed' );
		$label = (string) ( $confirmation['label'] ?? Editorial_Understanding::text( '要確認' ) );
		$tone = 'current' === $state ? 'good' : 'warn';
		$url = add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'rules' ), admin_url( 'admin.php' ) ) . '#marr-editorial-understanding';
		$items = array_slice( (array) ( $snapshot['generation_usage'] ?? array() ), 0, 4 );
		?>
		<div class="marr-understanding-compact marr-understanding-context-<?php echo esc_attr( sanitize_key( (string) $context ) ); ?>">
			<div class="marr-understanding-compact-head"><div><strong><?php echo esc_html( Editorial_Understanding::text( 'この原稿には編集プロファイルの現在情報を反映します' ) ); ?></strong><small><?php echo esc_html( Editorial_Understanding::text( '運営者入力を公開サイトの傾向より優先し、情報不足は推測で埋めません。' ) ); ?></small></div><span class="marr-pill <?php echo esc_attr( $tone ); ?>"><?php echo esc_html( Editorial_Understanding::text( 'サイト理解' ) ); ?>: <?php echo esc_html( $label ); ?></span></div>
			<div class="marr-understanding-usage"><?php foreach ( $items as $item ) : ?><span><small><?php echo esc_html( (string) ( $item['label'] ?? '' ) ); ?></small><strong><?php echo esc_html( (string) ( $item['state_label'] ?? '' ) ); ?></strong></span><?php endforeach; ?></div>
			<p class="marr-understanding-compact-link"><a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( Editorial_Understanding::text( '現在の理解と根拠を確認' ) ); ?> →</a></p>
		</div>
		<?php
	}

	private function editorial_understanding_panel( $snapshot ) {
		if ( ! is_array( $snapshot ) || empty( $snapshot['contract'] ) ) { return; }
		$confirmation = isset( $snapshot['confirmation'] ) && is_array( $snapshot['confirmation'] ) ? $snapshot['confirmation'] : array();
		$state = (string) ( $confirmation['state'] ?? 'unconfirmed' );
		$state_label = (string) ( $confirmation['label'] ?? Editorial_Understanding::text( '要確認' ) );
		$tone = 'current' === $state ? 'good' : 'warn';
		$source_labels = $this->editorial_understanding_source_labels( $snapshot );
		?>
		<section class="marr-profile-understanding" id="marr-editorial-understanding" aria-labelledby="marr-editorial-understanding-title">
			<div class="marr-section-heading"><div><span class="marr-section-kicker"><?php echo esc_html( Editorial_Understanding::text( 'AI編集部の現在認識' ) ); ?></span><h3 id="marr-editorial-understanding-title"><?php echo esc_html( Editorial_Understanding::text( 'AIは現在、このサイトをどう理解している？' ) ); ?></h3></div><span class="marr-pill <?php echo esc_attr( $tone ); ?>"><?php echo esc_html( $state_label ); ?></span></div>
			<p><strong><?php echo esc_html( Editorial_Understanding::text( '「理解しています」だけで終わらせず、何を知っていて、何が不足し、どこから得た情報かを確認できます。' ) ); ?></strong> <?php echo esc_html( Editorial_Understanding::text( 'この画面を作るためだけに外部AIへ送信しません。' ) ); ?></p>
			<div class="marr-understanding-status-grid">
			<?php foreach ( array_slice( (array) ( $snapshot['status_cards'] ?? array() ), 0, 12 ) as $card ) : $card_status = (string) ( $card['status'] ?? 'missing' ); ?>
				<div class="is-<?php echo esc_attr( sanitize_key( $card_status ) ); ?>"><span><?php echo esc_html( (string) ( $card['label'] ?? '' ) ); ?></span><strong><?php echo esc_html( (string) ( $card['status_label'] ?? '' ) ); ?></strong></div>
			<?php endforeach; ?>
			</div>

			<details class="marr-understanding-details" open><summary><strong><?php echo esc_html( Editorial_Understanding::text( '現在の理解を読む' ) ); ?></strong><span><?php echo esc_html( Editorial_Understanding::text( '事実・観測・安全ルールを分けて表示' ) ); ?></span></summary><div class="marr-understanding-sections">
			<?php foreach ( (array) ( $snapshot['sections'] ?? array() ) as $section ) : if ( ! is_array( $section ) ) { continue; } ?>
				<article class="marr-understanding-section is-<?php echo esc_attr( sanitize_key( (string) ( $section['status'] ?? 'missing' ) ) ); ?>">
					<header><strong><?php echo esc_html( (string) ( $section['title'] ?? '' ) ); ?></strong><span><?php $marr_section_status = (string) ( $section['status'] ?? '' ); echo esc_html( 'missing' === $marr_section_status ? Editorial_Understanding::text( '情報不足' ) : ( 'partial' === $marr_section_status ? Editorial_Understanding::text( '一部確認' ) : Editorial_Understanding::text( '確認済み' ) ) ); ?></span></header>
					<p<?php echo in_array( 'operator_provided', (array) ( $section['sources'] ?? array() ), true ) && 'missing' !== (string) ( $section['status'] ?? '' ) ? ' data-aedfw-locale-preserve="user-content"' : ''; ?>><?php if ( ! empty( $section['render_segments'] ) ) { foreach ( (array) $section['render_segments'] as $segment ) { echo wp_kses( $this->notice_message_html( array( 'typed_notice' => $segment ) ), Admin_UI_Format::allowed_html_policy() ) . ' '; } } else { echo nl2br( esc_html( (string) ( $section['text'] ?? '' ) ) ); } ?></p>
					<div class="marr-understanding-sources" aria-label="<?php echo esc_attr( Editorial_Understanding::text( '理解の根拠' ) ); ?>"><?php foreach ( (array) ( $section['sources'] ?? array() ) as $source_key ) : ?><span><?php echo esc_html( $source_labels[ (string) $source_key ] ?? (string) $source_key ); ?></span><?php endforeach; ?></div>
				</article>
			<?php endforeach; ?>
			</div></details>

			<details class="marr-understanding-audit"><summary><strong><?php echo esc_html( Editorial_Understanding::text( '根拠と不明点を見る' ) ); ?></strong><span><?php echo esc_html( Editorial_Understanding::text( '何を使い、何を推測していないか' ) ); ?></span></summary>
				<div class="marr-understanding-legend"><?php foreach ( (array) ( $snapshot['source_legend'] ?? array() ) as $key => $row ) : if ( ! is_array( $row ) ) { continue; } ?><div><strong><?php echo esc_html( (string) ( $row['label'] ?? $key ) ); ?></strong><span><?php echo esc_html( (string) ( $row['detail'] ?? '' ) ); ?></span></div><?php endforeach; ?></div>
				<?php if ( ! empty( $snapshot['missing_information'] ) ) : ?><div class="marr-understanding-missing"><strong><?php echo esc_html( Editorial_Understanding::text( '現在、運営者から明示されていない項目' ) ); ?></strong><p><?php echo esc_html( implode( '、', array_map( 'strval', (array) $snapshot['missing_information'] ) ) ); ?></p><small><?php echo esc_html( Editorial_Understanding::text( '不足項目をAIの推測で「運営者の事実」に昇格させません。' ) ); ?></small></div><?php else : ?><p class="marr-quiet-status"><strong><?php echo esc_html( Editorial_Understanding::text( '主要な運営者情報は登録済みです' ) ); ?></strong><span><?php echo esc_html( Editorial_Understanding::text( 'それでも生成時に根拠がない事実は推測で補完しません。' ) ); ?></span></p><?php endif; ?>
				<p class="description"><strong><?php echo esc_html( Editorial_Understanding::text( 'Google検索・AI検索の公式原則' ) ); ?>:</strong> <?php echo esc_html( Editorial_Understanding::text( '通常のSEOの基礎はGoogleの生成AI検索でも引き続き重要です。独自AIOスコアや掲載保証は使いません。' ) ); ?> <a href="<?php echo esc_url( (string) ( $snapshot['google_guidance']['url'] ?? '' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( Editorial_Understanding::text( 'Google Search Centralの公式ガイドを見る' ) ); ?> ↗</a></p>
			</details>

			<div class="marr-understanding-confirmation">
				<?php $marr_confirmation_message = 'current' === $state ? Editorial_Understanding::text( 'この理解は現在の入力・サイト状態と一致しています。' ) : Editorial_Understanding::text( '編集プロファイルまたはサイト状態が変わったため、現在の理解を確認してください。' ); ?><div><strong><?php echo esc_html( $marr_confirmation_message ); ?></strong><?php if ( ! empty( $confirmation['confirmed_at'] ) ) : ?><small><?php echo esc_html( Editorial_Understanding::text( '前回確認' ) ); ?>: <?php echo esc_html( (string) $confirmation['confirmed_at'] ); ?></small><?php endif; ?></div>
				<?php if ( 'current' !== $state ) : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'marr_refresh_editorial_understanding' ); ?><input type="hidden" name="action" value="marr_refresh_editorial_understanding"><button class="button button-primary" type="submit"><?php echo esc_html( Editorial_Understanding::text( '現在の理解を確認済みにする' ) ); ?></button></form><?php endif; ?>
			</div>
		</section>
		<?php
	}

	private function editorial_understanding_faq_items() {
		return array(
			array( 'question' => Editorial_Understanding::text( 'AIは私のサイトをどう理解していますか？' ), 'answer' => Editorial_Understanding::text( '「設定 → 編集プロファイル」の「AIは現在、このサイトをどう理解している？」で確認できます。サイトの目的、想定読者、運営者背景、編集ルール、情報源方針などを、運営者入力・サイト観測・安全ルールに分けて表示します。' ) ),
			array( 'question' => Editorial_Understanding::text( 'AIがそう判断した根拠も確認できますか？' ), 'answer' => Editorial_Understanding::text( 'できます。運営者が登録した情報、公開サイトから確認した傾向、AIによる整理、安全ルールなどを区別して表示します。AIの推測を、あなたが登録した事実として扱いません。' ) ),
			array( 'question' => Editorial_Understanding::text( 'AIの理解が間違っていたら、どう直しますか？' ), 'answer' => Editorial_Understanding::text( '「編集プロファイル」に登録した元の情報を修正してください。公開記事から読み取った傾向とあなたの方針が違う場合は、あなたが明示した方針を優先します。' ) ),
			array( 'question' => Editorial_Understanding::text( 'AIが分からないことはどう扱いますか？' ), 'answer' => Editorial_Understanding::text( '根拠がないことを勝手に補いません。「情報不足」「要確認」などとして残します。運営者の経歴や価値観を、公開記事だけから事実として決めつけることもしません。' ) ),
			array( 'question' => Editorial_Understanding::text( '編集プロファイルは本当に原稿へ反映されますか？' ), 'answer' => ( Commercial::is_free_code() ? Admin_UI_Format::text( 'FreeのAI送信には保存済みの編集プロファイルを自動で含めません。原稿に反映したい情報は入力し、送信前の画面で実際の送信内容を確認してください。' ) : Editorial_Understanding::text( 'はい。リライト・新規記事の原稿を作る際に、登録した編集方針を参照します。処理の途中で方針が勝手に入れ替わらないよう、開始時点の編集条件を固定します。ただし、安全条件、権限、予算、情報源確認より優先されることはありません。' ) ) ),
			array( 'question' => Editorial_Understanding::text( 'FreeでもOpenAIの接続が必要ですか？' ), 'answer' => ( Commercial::is_free_code() ? Admin_UI_Format::text( '分析・おすすめ・ローカル下書きには不要です。AIで新規本文やリライトを作る場合のみ、OpenAI、Gemini、Claudeのいずれかの自分のAPIキーを使用します。' ) : Editorial_Understanding::text( '必要ありません。FreeではWordPress内のサイト分析、編集プロファイル、今日のおすすめなどを利用できます。AIを使った有料の原稿・画像生成はProの機能です。' ) ) ),
			array( 'question' => Editorial_Understanding::text( 'Google連携は必須ですか？' ), 'answer' => Editorial_Understanding::text( '必須ではありません。未接続でもWordPress内の公開記事やサイト状態を確認できます。Search ConsoleとGoogle Analyticsを接続すると、検索・アクセスの実測データを追加の判断材料として利用できます。' ) ),
			array( 'question' => Editorial_Understanding::text( 'Google連携では何を読み取りますか？' ), 'answer' => Editorial_Understanding::text( 'Search Consoleの表示回数・クリック・CTR・平均掲載順位などと、Google Analyticsの取得済みアクセス指標を編集判断に使います。読み取り用途であり、AI編集部からGoogle側の検索順位やAnalyticsデータを書き換える機能はありません。' ) ),
			array( 'question' => Editorial_Understanding::text( 'SEOやGoogleのAI検索にも対応していますか？' ), 'answer' => Editorial_Understanding::text( 'はい。ただし、AI検索だけを狙った特別なスコアを作るのではなく、通常のSEO、読者に役立つ固有の内容、内部リンク、Search Consoleなど確認できる情報を編集判断に使います。AI OverviewsやAI Modeへの掲載は保証しません。' ) ),
			array( 'question' => Editorial_Understanding::text( 'Search Consoleの生成AIレポートも使いますか？' ), 'answer' => Editorial_Understanding::text( '現時点では、生成AI専用レポートを分離して自動取得する機能はありません。GoogleのGenerative AI performance reportは一部サイトへ段階的に提供されていますが、このプラグインは通常のSearch ConsoleデータをSEO判断に利用します。' ) ),
			array( 'question' => Editorial_Understanding::text( 'AIOSEOやRank MathなどのSEOプラグインの代わりになりますか？' ), 'answer' => Editorial_Understanding::text( 'いいえ。Editorial Task Advisorはサイト運営と記事作成を支援する製品で、SEOプラグインそのものを置き換えるものではありません。SEOプラグインを検出できることと、安全に書き込めることも別に扱います。' ) ),
			array( 'question' => Editorial_Understanding::text( '内部リンクは何をしてくれますか？' ), 'answer' => ( Commercial::is_free_code() ? Admin_UI_Format::text( 'Freeではサイト内のリンク情報を確認できます。AIの下書きに内部リンク候補を自動挿入したり、公開記事のリンクを書き換えたりはしません。' ) : Editorial_Understanding::text( '原稿を作る際に、公開済みの記事から内容に合う内部リンク候補を選び、原稿内で利用します。既存の公開記事へ勝手にリンクを追加することは、通常設定では行いません。' ) ) ),
			array( 'question' => Editorial_Understanding::text( 'Proのライセンスが切れると記事や設定は消えますか？' ), 'answer' => Editorial_Understanding::text( '消えません。新しいPro向け生成は停止しますが、既存の記事、原稿、設定、履歴などをライセンス切れだけで削除しません。' ) ),
			array( 'question' => Editorial_Understanding::text( '外部AIからサイト状況を読めますか？' ), 'answer' => Editorial_Understanding::text( '対応環境では、MCPを使ってEditorial Task Advisorの状態やおすすめを外部AIから読み取れる連携を利用できます。初期状態はOFFで、外部AIへ公開、削除、設定変更、有料原稿生成の開始権限は渡しません。' ) ),
			array( 'question' => Editorial_Understanding::text( '参考ファイルを添付しても大丈夫ですか？' ), 'answer' => Editorial_Understanding::text( '参考ファイルは、そのままAIへの命令として扱いません。内容は参考資料として読み取り、対応形式やサイズなどを確認してから使用します。ただし、APIキーやパスワードなどの機密情報を含むファイルは添付しないでください。自動検出ですべての秘密情報を完全に見つけられるとは限りません。' ) ),
			array( 'question' => Editorial_Understanding::text( 'サイトの記事を全部AIへ送りますか？' ), 'answer' => Editorial_Understanding::text( 'いいえ。編集プロファイルを作る際は、公開記事をWordPress内で分析し、文章量、構成、文体などの傾向をまとめます。サイト理解のために全公開記事の全文を外部AIへ一括送信する設計ではありません。' ) ),
			array( 'question' => Editorial_Understanding::text( '編集プロファイルは「今日のおすすめ」の順位にも影響しますか？' ), 'answer' => Editorial_Understanding::text( '現時点では影響させません。編集プロファイルは主に原稿作成へ反映し、「今日」の順位は現在の検索・アクセス・サイト内部の判断ルールで決めます。' ) ),
		);
	}

	/** One field contract for saved rules and an article's unsaved override. */
	private function article_presentation_fields( $scope = 'global' ) {
		if ( ! class_exists( Article_Presentation::class ) ) { return; }
		$rules = method_exists( Content_Rules::class, 'presentation_snapshot' ) ? Content_Rules::presentation_snapshot() : null;
		if ( ! is_array( $rules ) || is_wp_error( $rules ) ) { $rules = Article_Presentation::defaults(); }
		$run = 'global' !== $scope;
		$prefix = $run ? 'article_presentation_override' : 'article_presentation';
		static $sequence = 0; ++$sequence;
		$id = 'marr-presentation-' . $sequence;
		$balloons = (array) ( $rules['balloons'] ?? array() );
		$headings = (array) ( $rules['heading_levels'] ?? array() );
		$target = (int) ( $rules['paragraph_target_chars'] ?? 0 );
        $style_choices = is_array( $rules['style_inheritance'] ?? null ) ? $rules['style_inheritance'] : array();
        $style_faq = in_array( $style_choices['faq'] ?? 'inherit', array('inherit','core'), true ) ? ( $style_choices['faq'] ?? 'inherit' ) : 'inherit';
        $style_lists = in_array( $style_choices['list_boxes'] ?? 'inherit', array('inherit','plain'), true ) ? ( $style_choices['list_boxes'] ?? 'inherit' ) : 'inherit';
        $style_sample = max( 0, (int) ( $style_choices['sample_post_id'] ?? 0 ) );
        static $style_sample_choices = null;
        if ( null === $style_sample_choices ) {
            $style_sample_choices = array();
            foreach ( Editor_Adapter::visible_style_samples( 200 ) as $post ) {
                $style_sample_choices[(int) $post->ID] = (string) $post->post_title;
            }
        }
        if ( $style_sample > 0 && ! isset( $style_sample_choices[$style_sample] ) ) {
            $selected = Editor_Adapter::visible_style_samples( 1, $style_sample );
            if ( ! empty( $selected ) ) { $style_sample_choices[$style_sample] = (string) $selected[0]->post_title; }
        }
		$icon = max( 0, (int) ( $balloons['icon_media_id'] ?? 0 ) );
		$icon_url = $icon > 0 && function_exists( 'wp_get_attachment_image_url' ) ? wp_get_attachment_image_url( $icon, 'thumbnail' ) : '';
		$label = static function ( $text ) { return Admin_UI_Format::text( $text ); };
		?>
		<details class="marr-profile-detail-group marr-article-presentation" data-marr-presentation data-marr-presentation-prefix="<?php echo esc_attr( $prefix ); ?>" data-marr-presentation-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-marr-presentation-nonce="<?php echo esc_attr( wp_create_nonce( 'marr_article_presentation_preview' ) ); ?>" data-marr-presentation-wait="<?php echo esc_attr( $label( '見本を作っています…' ) ); ?>" data-marr-presentation-failed="<?php echo esc_attr( $label( '見本を表示できませんでした。入力は保存されていません。' ) ); ?>" data-marr-presentation-reset="<?php echo esc_attr( $label( '入力欄を初期値に戻しました。保存するまでは設定を変更しません。' ) ); ?>" data-marr-presentation-complete="<?php echo esc_attr( $label( '保存前の見本です。入力したルールはまだ保存していません。' ) ); ?>" data-marr-presentation-changed="<?php echo esc_attr( $label( '入力が変わったため、届いた見本は反映していません。もう一度確認してください。' ) ); ?>" data-marr-media-title="<?php echo esc_attr( $label( '吹き出しのアイコンを選ぶ' ) ); ?>" data-marr-media-button="<?php echo esc_attr( $label( 'この画像を使う' ) ); ?>" data-marr-media-selected="<?php echo esc_attr( $label( 'アイコン画像を選択済み' ) ); ?>" data-marr-media-empty="<?php echo esc_attr( $label( 'アイコンなし' ) ); ?>" data-marr-media-unavailable="<?php echo esc_attr( $label( 'メディアライブラリを開けませんでした。画面を再読み込みしてください。' ) ); ?>">
			<summary><strong><?php echo esc_html( $label( $run ? '今回の記事の書き方と見た目' : '記事の書き方と見た目' ) ); ?></strong><span><?php echo esc_html( $label( 'FAQ・囲い・改行・見出し・吹き出し・表・グラフ' ) ); ?></span></summary>
			<div class="marr-profile-detail-body">
			<?php if ( $run ) : ?>
				<p><label for="<?php echo esc_attr( $id . '-mode' ); ?>"><strong><?php echo esc_html( $label( '今回だけ変更する？' ) ); ?></strong></label> <select id="<?php echo esc_attr( $id . '-mode' ); ?>" name="presentation_mode" data-marr-presentation-mode><option value="inherit"><?php echo esc_html( $label( 'サイト全体の設定に任せる' ) ); ?></option><option value="custom"><?php echo esc_html( $label( '今回の記事だけ指定する' ) ); ?></option><option value="default"><?php echo esc_html( $label( '今回の記事だけ初期値を使う' ) ); ?></option></select></p>
				<p class="description"><?php echo esc_html( $label( 'この指定は今回の記事だけに使います。サイト全体の設定や、承認済みの記事は変更しません。' ) ); ?></p>
			<?php else : ?>
				<p class="description"><?php echo esc_html( $label( '次に承認する記事に使うルールです。現在の原稿や承認済みの処理には後から反映しません。' ) ); ?></p>
			<?php endif; ?>
			<fieldset data-marr-presentation-edit style="min-width:0;border:0;padding:0;margin:0">
				<legend class="screen-reader-text"><?php echo esc_html( $label( '記事の書き方と見た目の指定' ) ); ?></legend>
				<input type="hidden" name="<?php echo esc_attr( $prefix . '[schema]' ); ?>" value="aed-article-presentation-v1" data-marr-presentation-field="schema">
				<div class="marr-rules-grid">
                    <fieldset class="marr-rules-wide"><legend><strong><?php echo esc_html( $label( '既存記事のFAQと囲いを引き継ぐ' ) ); ?></strong></legend>
                        <p><label for="<?php echo esc_attr($id . '-faq-style'); ?>"><?php echo esc_html($label('FAQの形式')); ?></label> <select id="<?php echo esc_attr($id . '-faq-style'); ?>" name="<?php echo esc_attr($prefix . '[style_inheritance][faq]'); ?>" data-marr-presentation-field="style_inheritance.faq"><option value="inherit" <?php selected($style_faq,'inherit'); ?>><?php echo esc_html($label('既存記事の形式に合わせる（推奨）')); ?></option><option value="core" <?php selected($style_faq,'core'); ?>><?php echo esc_html($label('標準の見出しと回答')); ?></option></select></p>
                        <p><label for="<?php echo esc_attr($id . '-list-boxes'); ?>"><?php echo esc_html($label('箇条書きの囲い')); ?></label> <select id="<?php echo esc_attr($id . '-list-boxes'); ?>" name="<?php echo esc_attr($prefix . '[style_inheritance][list_boxes]'); ?>" data-marr-presentation-field="style_inheritance.list_boxes"><option value="inherit" <?php selected($style_lists,'inherit'); ?>><?php echo esc_html($label('既存記事の使い方に合わせる（推奨）')); ?></option><option value="plain" <?php selected($style_lists,'plain'); ?>><?php echo esc_html($label('囲いを付けない')); ?></option></select></p>
                        <p><label for="<?php echo esc_attr($id . '-style-sample'); ?>"><?php echo esc_html($label('形式の見本にする記事')); ?></label> <select id="<?php echo esc_attr($id . '-style-sample'); ?>" name="<?php echo esc_attr($prefix . '[style_inheritance][sample_post_id]'); ?>" data-marr-presentation-field="style_inheritance.sample_post_id" style="max-width:100%"><option value="0" <?php selected($style_sample,0); ?>><?php echo esc_html($label('サイト全体の見本設定または自動検出')); ?></option><?php foreach($style_sample_choices as $post_id=>$post_title): ?><option value="<?php echo (int)$post_id; ?>" <?php selected($style_sample,$post_id); ?> data-aedfw-locale-preserve="user-content"><?php echo esc_html($post_title); ?></option><?php endforeach; ?><?php if($style_sample>0&&!isset($style_sample_choices[$style_sample])): ?><option value="<?php echo (int)$style_sample; ?>" selected><?php echo esc_html($label('保存済みの見本記事を確認できません')); ?></option><?php endif; ?></select></p>
                        <p class="description"><?php echo esc_html($label('番号付き手順と箇条書きを分け、公開記事でよく使われる形式を参考にします。見本を選ぶと、その記事を優先します。')); ?></p>
                        <p class="description"><?php echo esc_html($label('質問・回答やリストの内容は新しい記事のものを使います。未対応の装飾は標準形式にし、見本の確認結果に表示します。')); ?></p>
                    </fieldset>
					<div><input type="hidden" name="<?php echo esc_attr( $prefix . '[sentence_breaks]' ); ?>" value="0"><label><input type="checkbox" name="<?php echo esc_attr( $prefix . '[sentence_breaks]' ); ?>" value="1" data-marr-presentation-field="sentence_breaks" <?php checked( ! empty( $rules['sentence_breaks'] ) ); ?>> <strong><?php echo esc_html( $label( '句点で改行する' ) ); ?></strong></label><p><label for="<?php echo esc_attr( $id . '-break-style' ); ?>"><?php echo esc_html( $label( '改行の方法' ) ); ?></label> <select id="<?php echo esc_attr( $id . '-break-style' ); ?>" name="<?php echo esc_attr( $prefix . '[sentence_break_style]' ); ?>" data-marr-presentation-field="sentence_break_style"><option value="br" <?php selected( $rules['sentence_break_style'] ?? 'br', 'br' ); ?>><?php echo esc_html( $label( '同じ段落のまま改行' ) ); ?></option><option value="paragraph" <?php selected( $rules['sentence_break_style'] ?? 'br', 'paragraph' ); ?>><?php echo esc_html( $label( '新しい段落に分ける' ) ); ?></option></select></p><small><?php echo esc_html( $label( 'OFFでは自動改行を加えません。同じ段落内の改行と、新しい段落への分割は別の指定です。' ) ); ?></small></div>
					<div><label for="<?php echo esc_attr( $id . '-paragraph-preset' ); ?>"><strong><?php echo esc_html( $label( '段落の長さの目安' ) ); ?></strong></label><p><select id="<?php echo esc_attr( $id . '-paragraph-preset' ); ?>" data-marr-presentation-paragraph-preset><option value="0" <?php selected( $target, 0 ); ?>><?php echo esc_html( $label( '指定しない' ) ); ?></option><option value="80" <?php selected( $target, 80 ); ?>><?php echo esc_html( $label( '短め（約80文字）' ) ); ?></option><option value="160" <?php selected( $target, 160 ); ?>><?php echo esc_html( $label( '標準（約160文字）' ) ); ?></option><option value="280" <?php selected( $target, 280 ); ?>><?php echo esc_html( $label( '長め（約280文字）' ) ); ?></option><option value="custom" <?php selected( ! in_array( $target, array( 0, 80, 160, 280 ), true ) ); ?>><?php echo esc_html( $label( '文字数を指定' ) ); ?></option></select></p><label for="<?php echo esc_attr( $id . '-paragraph-chars' ); ?>"><?php echo esc_html( $label( '目安の文字数' ) ); ?></label> <input id="<?php echo esc_attr( $id . '-paragraph-chars' ); ?>" name="<?php echo esc_attr( $prefix . '[paragraph_target_chars]' ); ?>" type="number" min="0" max="1000" step="1" value="<?php echo esc_attr( (string) $target ); ?>" data-marr-presentation-field="paragraph_target_chars" style="width:7em"><small><?php echo esc_html( $label( '0は指定なし、指定する場合は40〜1000文字です。目安であり、長さだけを理由に原稿を作り直しません。' ) ); ?></small></div>
					<fieldset><legend><strong><?php echo esc_html( $label( '使える見出し' ) ); ?></strong></legend><?php foreach ( array( 'h2'=>'大見出し（H2）', 'h3'=>'中見出し（H3）', 'h4'=>'小見出し（H4）' ) as $key=>$text ) : ?><input type="hidden" name="<?php echo esc_attr( $prefix . '[heading_levels][' . $key . ']' ); ?>" value="0"><label style="display:block"><input type="checkbox" name="<?php echo esc_attr( $prefix . '[heading_levels][' . $key . ']' ); ?>" value="1" data-marr-presentation-field="<?php echo esc_attr( 'heading_levels.' . $key ); ?>" <?php checked( ! empty( $headings[ $key ] ) ); ?>> <?php echo esc_html( $label( $text ) ); ?></label><?php endforeach; ?><small><?php echo esc_html( $label( '許可した階層へ整えます。すべてOFFにしても、見出しの文章自体は削除しません。' ) ); ?></small></fieldset>
					<div><input type="hidden" name="<?php echo esc_attr( $prefix . '[balloons][enabled]' ); ?>" value="0"><label><input type="checkbox" name="<?php echo esc_attr( $prefix . '[balloons][enabled]' ); ?>" value="1" data-marr-presentation-field="balloons.enabled" <?php checked( ! empty( $balloons['enabled'] ) ); ?>> <strong><?php echo esc_html( $label( '吹き出しを使えるようにする' ) ); ?></strong></label><p><label for="<?php echo esc_attr( $id . '-balloon-style' ); ?>"><?php echo esc_html( $label( '吹き出しの形式' ) ); ?></label> <select id="<?php echo esc_attr( $id . '-balloon-style' ); ?>" name="<?php echo esc_attr( $prefix . '[balloons][style]' ); ?>" data-marr-presentation-field="balloons.style"><?php foreach ( array( 'auto'=>'サイトに合わせる', 'quote'=>'引用枠として表示', 'swell'=>'テーマの吹き出し形式' ) as $key=>$text ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $balloons['style'] ?? 'auto', $key ); ?>><?php echo esc_html( $label( $text ) ); ?></option><?php endforeach; ?></select></p><small><?php echo esc_html( $label( 'テーマの形式を使えない場合は、編集できる引用枠などで表示します。' ) ); ?></small></div>
					<label><strong><?php echo esc_html( $label( '話し手の名前' ) ); ?></strong><input type="text" name="<?php echo esc_attr( $prefix . '[balloons][speaker_name]' ); ?>" maxlength="80" value="<?php echo esc_attr( (string) ( $balloons['speaker_name'] ?? '' ) ); ?>" data-marr-presentation-field="balloons.speaker_name" data-aedfw-locale-preserve="user-content"><small><?php echo esc_html( $label( '必要な場合だけ入力します。' ) ); ?></small></label>
					<label><strong><?php echo esc_html( $label( '話し手の位置' ) ); ?></strong><select name="<?php echo esc_attr( $prefix . '[balloons][side]' ); ?>" data-marr-presentation-field="balloons.side"><option value="left" <?php selected( $balloons['side'] ?? 'left', 'left' ); ?>><?php echo esc_html( $label( '左' ) ); ?></option><option value="right" <?php selected( $balloons['side'] ?? 'left', 'right' ); ?>><?php echo esc_html( $label( '右' ) ); ?></option></select></label>
					<div class="marr-rules-wide"><strong><?php echo esc_html( $label( '話し手のアイコン' ) ); ?></strong><input type="hidden" name="<?php echo esc_attr( $prefix . '[balloons][icon_media_id]' ); ?>" value="<?php echo esc_attr( (string) $icon ); ?>" data-marr-presentation-field="balloons.icon_media_id"><p><img data-marr-presentation-icon-preview <?php if ( $icon_url ) : ?>src="<?php echo esc_url( $icon_url ); ?>"<?php endif; ?> alt="<?php echo esc_attr( $label( '選択したアイコン' ) ); ?>" width="64" height="64" <?php echo $icon_url ? '' : 'hidden'; ?> style="max-width:64px;height:auto"> <span data-marr-presentation-icon-label><?php echo esc_html( $label( $icon > 0 ? 'アイコン画像を選択済み' : 'アイコンなし' ) ); ?></span></p><button type="button" class="button" data-marr-presentation-media><?php echo esc_html( $label( 'メディアライブラリから選ぶ' ) ); ?></button> <button type="button" class="button" data-marr-presentation-media-clear><?php echo esc_html( $label( 'アイコンを使わない' ) ); ?></button><p class="description"><?php echo esc_html( $label( 'このサイトに登録済みの画像から選びます。新しい画像の生成は行いません。' ) ); ?></p></div>
					<label class="marr-rules-wide"><strong><?php echo esc_html( $label( '吹き出しの細かい指定' ) ); ?></strong><textarea name="<?php echo esc_attr( $prefix . '[balloons][spec]' ); ?>" rows="3" maxlength="6000" data-marr-presentation-field="balloons.spec" data-aedfw-locale-preserve="user-content"><?php echo esc_textarea( (string) ( $balloons['spec'] ?? '' ) ); ?></textarea></label>
					<div><input type="hidden" name="<?php echo esc_attr( $prefix . '[tables_enabled]' ); ?>" value="0"><label><input type="checkbox" name="<?php echo esc_attr( $prefix . '[tables_enabled]' ); ?>" value="1" data-marr-presentation-field="tables_enabled" <?php checked( ! empty( $rules['tables_enabled'] ) ); ?>> <strong><?php echo esc_html( $label( '表を使えるようにする' ) ); ?></strong></label></div>
					<div><input type="hidden" name="<?php echo esc_attr( $prefix . '[charts_enabled]' ); ?>" value="0"><label><input type="checkbox" name="<?php echo esc_attr( $prefix . '[charts_enabled]' ); ?>" value="1" data-marr-presentation-field="charts_enabled" <?php checked( ! empty( $rules['charts_enabled'] ) ); ?>> <strong><?php echo esc_html( $label( 'グラフを使えるようにする' ) ); ?></strong></label><p class="description"><?php echo esc_html( $label( '内容に適した数値データがある場合に使います。' ) ); ?></p></div>
					<label class="marr-rules-wide"><strong><?php echo esc_html( $label( '書き方と見た目の補足' ) ); ?></strong><textarea name="<?php echo esc_attr( $prefix . '[instructions]' ); ?>" rows="4" maxlength="6000" data-marr-presentation-field="instructions" data-aedfw-locale-preserve="user-content"><?php echo esc_textarea( (string) ( $rules['instructions'] ?? '' ) ); ?></textarea><small><?php echo esc_html( $label( '選択肢だけでは伝わらない指定を6000文字まで書けます。' ) ); ?></small></label>
				</div>
			</fieldset>
			<p><button type="button" class="button" data-marr-presentation-preview><?php echo esc_html( $label( '保存せずに見本を確認' ) ); ?></button> <button type="button" class="button" data-marr-presentation-reset><?php echo esc_html( $label( '入力欄を初期値に戻す' ) ); ?></button></p>
			<p class="description" data-marr-presentation-status role="status" aria-live="polite"><?php echo esc_html( $label( '見本の確認ではAIの利用料金は発生しません。実際の記事は、承認時の指定を固定して作成します。' ) ); ?></p>
			<div data-marr-presentation-preview-output hidden aria-label="<?php echo esc_attr( $label( '記事の見た目の見本' ) ); ?>"></div>
			</div>
		</details>
		<?php
	}

	private function rules_view( array $settings, $observed_profile = null, $understanding = null ) {
		$marr_back = $this->back_context();
		$mode_labels = array( 'auto'=>'サイトと記事に合わせて自動', 'always'=>'原則として使う', 'never'=>'使わない' );
		$link_labels = array( 'auto'=>'サイトに合わせて自動（推奨）', 'inline'=>'テキストリンク中心', 'mixed'=>'テキストとカードを使い分ける', 'card'=>'カード中心' );
		$language_labels = class_exists( __NAMESPACE__ . '\\Language_Registry' ) ? Language_Registry::selector_options( (string) ( $settings['content_language_mode'] ?? 'auto' ) ) : array( 'auto'=>__( 'サイトの言語に合わせて自動（推奨）', 'editorial-task-advisor' ), 'ja'=>__( '日本語', 'editorial-task-advisor' ), 'en'=>__( 'English', 'editorial-task-advisor' ) );
		$profile_text = trim( (string) ( $settings['custom_editorial_rules'] ?? '' ) );
		$observed_cards = $this->editorial_profile_observed_cards( $observed_profile );
		$field_defs = class_exists( __NAMESPACE__ . '\\Editorial_Understanding' ) ? Editorial_Understanding::operator_field_definitions() : array();
		?>
		<section class="marr-panel marr-view-rules marr-rules-page marr-editorial-profile-page" id="marr-article-rules">
			<div class="marr-section-heading"><div><span class="marr-section-kicker"><?php echo esc_html( Editorial_Understanding::text( 'このサイトの編集方針' ) ); ?></span><h2><?php echo esc_html( Editorial_Understanding::text( '編集プロファイル' ) ); ?></h2></div><span class="marr-pill <?php echo '' !== $profile_text ? 'good' : 'neutral'; ?>"><?php echo esc_html( '' !== $profile_text ? Editorial_Understanding::text( '明示方針あり' ) : Editorial_Understanding::text( 'あとから設定できます' ) ); ?></span></div>
			<p><strong><?php echo esc_html( Editorial_Understanding::text( 'AI編集部に「このサイトは本来どうあるべきか」を伝える場所です。' ) ); ?></strong> <?php echo esc_html( Editorial_Understanding::text( '運営者の入力を正本にし、公開記事から読み取った現在の傾向は参考情報として分けて扱います。' ) ); ?></p>
			<p class="description"><?php echo esc_html( Editorial_Understanding::text( 'ここで明示した方針は、公開記事から自動で読み取った現在の傾向より優先します。ただし、公開権限、安全確認、情報源確認、予算などのシステム上の安全条件は上書きできません。' ) ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'marr_save_rules' ); ?><input type="hidden" name="action" value="marr_save_rules"><input type="hidden" name="marr_return_view" value="rules"><input type="hidden" name="marr_return_anchor" value="marr-article-rules"><?php if ( ! empty( $marr_back ) ) : ?><input type="hidden" name="marr_back_view" value="<?php echo esc_attr( (string) $marr_back['view'] ); ?>"><?php if ( ! empty( $marr_back['post_id'] ) ) : ?><input type="hidden" name="marr_back_post_id" value="<?php echo (int) $marr_back['post_id']; ?>"><?php endif; ?><?php if ( ! empty( $marr_back['draft_id'] ) ) : ?><input type="hidden" name="marr_back_draft_id" value="<?php echo (int) $marr_back['draft_id']; ?>"><?php endif; ?><?php if ( ! empty( $marr_back['setup_step'] ) ) : ?><input type="hidden" name="marr_back_setup_step" value="<?php echo (int) $marr_back['setup_step']; ?>"><?php endif; ?><?php endif; ?>
			<div class="marr-profile-primary">
				<label for="marr-custom-editorial-rules"><strong><?php echo esc_html( Editorial_Understanding::text( 'AI編集部に知っておいてほしい編集ルール' ) ); ?></strong></label>
				<textarea id="marr-custom-editorial-rules" aria-label="<?php echo esc_attr__( '編集方針', 'editorial-task-advisor' ); ?>" name="custom_editorial_rules" rows="8" maxlength="6000" placeholder="<?php echo esc_attr( Editorial_Understanding::text( '例：一人称、読者への呼びかけ、避けたい表現、記事構成、断定の強さなどを自由に書いてください。' ) ); ?>"><?php echo esc_textarea( (string) ( $settings['custom_editorial_rules'] ?? '' ) ); ?></textarea>
				<p class="description"><?php echo esc_html( Editorial_Understanding::text( '箇条書きでも文章でも構いません。継続して使う運営者の明示方針です。原文をそのまま保存し、AIが勝手に書き換えません。' ) ); ?></p>
			</div>

			<?php $this->article_presentation_fields(); ?>

			<details class="marr-profile-detail-group" open><summary><strong><?php echo esc_html( Editorial_Understanding::text( 'サイトの目的・読者・運営者背景' ) ); ?></strong><span><?php echo esc_html( Editorial_Understanding::text( 'AIが推測せず理解するための情報' ) ); ?></span></summary><div class="marr-rules-grid marr-profile-detail-body marr-editorial-context-grid">
			<?php foreach ( array( 'editorial_site_purpose','editorial_audience','editorial_operator_background','editorial_reader_outcome' ) as $key ) : $def = $field_defs[ $key ] ?? array(); ?>
				<label class="marr-rules-wide"><strong><?php echo esc_html( (string) ( $def['label'] ?? $key ) ); ?></strong><textarea name="<?php echo esc_attr( $key ); ?>" rows="4" placeholder="<?php echo esc_attr( (string) ( $def['prompt'] ?? '' ) ); ?>"><?php echo esc_textarea( (string) ( $settings[ $key ] ?? '' ) ); ?></textarea></label>
			<?php endforeach; ?>
			</div></details>

			<details class="marr-profile-detail-group"><summary><strong><?php echo esc_html( Editorial_Understanding::text( '価値観・経緯・収益化まで詳しく伝える' ) ); ?></strong><span><?php echo esc_html( Editorial_Understanding::text( '必要な項目だけ' ) ); ?></span></summary><div class="marr-rules-grid marr-profile-detail-body marr-editorial-context-grid">
			<?php foreach ( array( 'editorial_site_history','editorial_values_promises','editorial_never_do','editorial_seo_ai_search_stance','editorial_monetization_stance' ) as $key ) : $def = $field_defs[ $key ] ?? array(); ?>
				<label class="marr-rules-wide"><strong><?php echo esc_html( (string) ( $def['label'] ?? $key ) ); ?></strong><textarea name="<?php echo esc_attr( $key ); ?>" rows="4" placeholder="<?php echo esc_attr( (string) ( $def['prompt'] ?? '' ) ); ?>"><?php echo esc_textarea( (string) ( $settings[ $key ] ?? '' ) ); ?></textarea></label>
			<?php endforeach; ?>
			</div></details>

			<details class="marr-profile-detail-group" open><summary><strong>記事の完成形を詳しく設定</strong><span>言語・FAQ・内部リンク</span></summary><div class="marr-rules-grid marr-profile-detail-body">
				<div class="marr-language-fields"><label><strong><?php echo esc_html__( '記事を作る言語', 'editorial-task-advisor' ); ?></strong><select name="content_language_mode"><?php foreach ( $language_labels as $key=>$label ) : ?><option value="<?php echo esc_attr($key); ?>" <?php if ( ! in_array( (string) $key, array( 'auto', 'custom' ), true ) ) { echo 'translate="no" '; } ?><?php selected((string)($settings['content_language_mode']??'auto'),$key); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select><small><?php echo esc_html__( '管理画面の表示言語とは別です。「自動」では新規記事は入力したタイトルとサイト言語に合わせ、リライトは元記事の言語を維持します。', 'editorial-task-advisor' ); ?></small></label><label><input aria-label="<?php echo esc_attr__( 'その他を選んだ場合の言語コード（例: ar / hi / nl-NL / sw）', 'editorial-task-advisor' ); ?>" name="content_language_custom" class="regular-text" value="<?php echo esc_attr( (string) ( $settings['content_language_custom'] ?? '' ) ); ?>" placeholder="<?php echo esc_attr__( 'その他を選んだ場合の言語コード（例: ar / hi / nl-NL / sw）', 'editorial-task-advisor' ); ?>"><small><?php echo esc_html__( '「その他の言語を指定」を選んだ場合だけ使用します。AI編集部側で対応言語数を制限しません。', 'editorial-task-advisor' ); ?></small></label></div>
				<label><strong>記事内のFAQ</strong><select name="article_faq_mode"><?php foreach ( $mode_labels as $key=>$label ) : ?><option value="<?php echo esc_attr($key); ?>" <?php selected((string)($settings['article_faq_mode']??'auto'),$key); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select><small>「自動」は現在のサイト作法を参考にします。</small></label>
				<label><strong>内部リンクの見せ方</strong><select name="internal_link_presentation"><?php foreach ($link_labels as $key=>$label): ?><option value="<?php echo esc_attr($key); ?>" <?php selected((string)($settings['internal_link_presentation']??'auto'),$key); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select></label>
				<label><strong>FAQ専用ページへの導線</strong><select name="faq_page_id"><option value="0" <?php selected((int)($settings['faq_page_id']??0),0); ?>>自動検出（推奨）</option><option value="-1" <?php selected((int)($settings['faq_page_id']??0),-1); ?>>別FAQページへの案内を作らない</option><?php foreach ( (array) get_pages( array( 'post_status'=>'publish', 'sort_column'=>'post_title' ) ) as $page ) : ?><option data-aedfw-locale-preserve="user-content" value="<?php echo (int)$page->ID; ?>" <?php selected((int)($settings['faq_page_id']??0),(int)$page->ID); ?>><?php echo esc_html($page->post_title); ?></option><?php endforeach; ?></select><small>記事内FAQを使うかどうかとは別の設定です。自動検出で確認できない場合は、存在しないURLは作らず導線自体を省略します。</small></label>
			</div></details>

			<details class="marr-profile-detail-group"><summary><strong>情報源と参考リンク</strong><span>調査と読者向け表示を分けて設定</span></summary><div class="marr-rules-grid marr-profile-detail-body">
				<label><strong>記事末尾の参考リンク一覧</strong><select name="reference_links_mode"><?php foreach ( $mode_labels as $key=>$label ) : ?><option value="<?php echo esc_attr($key); ?>" <?php selected((string)($settings['reference_links_mode']??'auto'),$key); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select><small>本文中に自然に置く出典リンクとは別です。</small></label>
				<label class="marr-rules-wide"><strong>調査に使う情報源のルール</strong><textarea name="research_source_rules" rows="5" placeholder="例：公的機関、大学、査読論文を優先。法律記事では一次情報を優先し、個人ブログは根拠に使わない。"><?php echo esc_textarea((string)($settings['research_source_rules']??'')); ?></textarea><small>AI編集部が調査する際の採用基準です。</small></label>
				<label class="marr-rules-wide"><strong>記事末尾の参考リンク一覧のルール</strong><textarea name="reference_display_rules" rows="5" placeholder="例：読者の確認に特に役立つ一次情報を中心に5件程度まで。"><?php echo esc_textarea((string)($settings['reference_display_rules']??'')); ?></textarea><small>読者へまとめて見せるリンクの基準です。</small></label>
			</div></details>

			<details class="marr-profile-detail-group"><summary><strong>カバー画像と高度な形式</strong><span>必要なサイトだけ</span></summary><div class="marr-rules-grid marr-profile-detail-body">
				<label class="marr-rules-wide"><strong>カバー画像の作成ルール</strong><textarea name="custom_cover_rules" rows="4" placeholder="例：背景は黒〜チャコール。アクセントは黄色。文字は白の太字。16:9。"><?php echo esc_textarea((string)($settings['custom_cover_rules']??'')); ?></textarea><small>ブランドカラー、構図、写真・イラストの好みなどを文章で指定できます。</small></label>
				<label class="marr-rules-wide marr-technical-only"><strong>標準形式の参考記事</strong><input name="template_source_post_id" type="number" min="0" value="<?php echo esc_attr((int)($settings['template_source_post_id']??0)); ?>"><small>FAQ・参考リンク・吹き出し等のサイト内形式を参考にする記事IDです。0なら自動検出します。通常は変更不要です。</small></label>
			</div></details>
			<p class="marr-profile-save"><button class="button button-primary" type="submit"><?php echo esc_html( Editorial_Understanding::text( '編集プロファイルを保存' ) ); ?></button></p></form>

			<?php $this->editorial_understanding_panel( $understanding ); ?>

			<?php if ( ! empty( $observed_cards ) ) : ?>
			<section class="marr-profile-observed" aria-label="<?php echo esc_attr( Editorial_Understanding::text( '現在のサイト傾向' ) ); ?>">
				<div class="marr-section-heading"><div><span class="marr-section-kicker"><?php echo esc_html( Editorial_Understanding::text( '公開サイトから観測' ) ); ?></span><h3><?php echo esc_html( Editorial_Understanding::text( '現在のサイト傾向' ) ); ?></h3></div><span class="marr-pill neutral"><?php echo esc_html( Editorial_Understanding::text( '運営者方針ではありません' ) ); ?></span></div>
				<p class="description"><?php echo esc_html( Editorial_Understanding::text( '公開記事をローカルで確認して読み取った「現在どうなっているか」です。編集プロファイルと食い違う場合は、運営者が明示した方針を優先します。' ) ); ?></p>
				<div class="marr-profile-observed-grid"><?php foreach ( $observed_cards as $card ) : ?><div><span><?php echo esc_html( (string) $card['label'] ); ?></span><strong<?php echo ! empty( $card['user_value'] ) ? ' data-aedfw-locale-preserve="user-content"' : ''; ?>><?php echo esc_html( (string) $card['value'] ); ?></strong><small><?php echo esc_html( (string) $card['detail'] ); ?></small></div><?php endforeach; ?></div>
			</section>
			<?php endif; ?>
		</section>
		<?php
	}

	public function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// Read-only navigation; the controller validates the request shape before rendering.
		$raw_view = $_GET['marr_view'] ?? 'dashboard';
		$requested_view = is_string( $raw_view ) ? sanitize_key( wp_unslash( $raw_view ) ) : 'dashboard';
		$raw_topic = $_GET['marr_topic'] ?? '';
		$topic = is_string( $raw_topic ) ? sanitize_text_field( wp_unslash( $raw_topic ) ) : '';
		if ( 'update' === $requested_view && Entitlement_Resolver::can( 'site_audit.discover', 'ui' ) ) {
			$this->free_rewrite_evidence_page();
			return;
		}
		if ( 'new' === $requested_view && Entitlement_Resolver::can( 'site_audit.discover', 'ui' ) ) {
			$this->free_title_suggestions_page( $topic );
			return;
		}
		$marr_legacy_ui_buffer = class_exists( __NAMESPACE__ . '\\Admin_Legacy_Translator' ) && Admin_Legacy_Translator::should_translate();
		if ( $marr_legacy_ui_buffer ) { ob_start(); }
		$allowed_views = array( 'dashboard', 'update', 'prepare', 'new', 'working', 'review', 'compare', 'insights', 'published', 'guide', 'faq', 'plans', 'legal', 'swell', 'setup', 'settings', 'connections', 'rules', 'help', 'logs', 'advanced' );
		$view = in_array( $requested_view, $allowed_views, true ) ? $requested_view : 'dashboard';
		$view_capability = Capability_Registry::admin_view_capability( $view );
		if ( ! Entitlement_Resolver::can( $view_capability, 'ui' ) ) {
            if ( $marr_legacy_ui_buffer ) { ob_end_clean(); }
            wp_die( esc_html__( 'You are not allowed to access this page.', 'editorial-task-advisor' ), '', array( 'response' => 403 ) );
            return;
		}
		if ( 'swell' === $view ) {
			$view = 'advanced'; // Legacy deep link: theme compatibility now lives inside technical information.
		}
		$can_review_existing = Entitlement_Resolver::can( 'article.review.existing', 'ui' );
		$allowed_settings_sections = array( 'basic', 'automation' );
		$allowed_swell_sections = array( 'status', 'tracking', 'blocks', 'troubleshoot' );
		$requested_swell_section = isset( $_GET['marr_swell_section'] ) ? sanitize_key( wp_unslash( $_GET['marr_swell_section'] ) ) : 'status';
		$swell_section = in_array( $requested_swell_section, $allowed_swell_sections, true ) ? $requested_swell_section : 'status';
		$setup_step = isset( $_GET['marr_setup_step'] ) ? max( 1, min( 6, absint( $_GET['marr_setup_step'] ) ) ) : 1;
		$requested_settings_section = isset( $_GET['marr_settings_section'] ) ? sanitize_key( wp_unslash( $_GET['marr_settings_section'] ) ) : 'basic';
		$settings_section = in_array( $requested_settings_section, $allowed_settings_sections, true ) ? $requested_settings_section : 'basic';
		$settings  = Settings::all();
		$editorial_profile_preview = null;
		$editorial_understanding_preview = null;
		if ( in_array( $view, array( 'setup', 'rules', 'new', 'prepare' ), true ) ) {
			$editorial_profile_preview = Site_Editorial_Profile::build( 0, 4 );
			if ( is_wp_error( $editorial_profile_preview ) ) { $editorial_profile_preview = null; }
			if ( class_exists( __NAMESPACE__ . '\\Editorial_Understanding' ) ) {
				$editorial_understanding_preview = is_array( $editorial_profile_preview )
					? Editorial_Understanding::build_from_profile( $editorial_profile_preview )
					: Editorial_Understanding::build( 0, 4 );
				if ( is_wp_error( $editorial_understanding_preview ) ) { $editorial_understanding_preview = null; }
			}
		}
		$preflight = Preflight::run( true );
		$setup_preflight = 'setup' === $view ? Preflight::run_new_article( false ) : $preflight;
		$product_setup_progress = Setup::progress( Setup::groups( $preflight ) );
		$product_setup_complete = ! empty( $product_setup_progress['complete'] );
		$pending_status = Selector::pending_status();
		$active    = DB::active_run();
		$active_readable = is_array( $active ) && $this->can_read_run_targets( $active );
		global $wpdb;
		$latest_new_article = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE execution_type = 'new_article' ORDER BY id DESC LIMIT 1", DB::table( 'runs' ) ), ARRAY_A );
		$latest_new_article_read_ok = '' === (string) $wpdb->last_error && ( null === $latest_new_article || ( is_array( $latest_new_article ) && ! empty( $latest_new_article ) ) );
		$working_queue_state = $this->working_queue_state();
		$working_count = (int) ( $working_queue_state['count'] ?? 0 );
		$review_queue_state = $this->review_queue_state();
		$review_waiting_count = (int) $review_queue_state['count'];
		$last      = get_option( 'marr_last_notice', array() );
		$last_tick = get_option( 'marr_last_tick', array() );
		$scheduler_health = DB::scheduler_health( $active ? 1800 : DAY_IN_SECONDS );
		$auto_defer = get_option( 'marr_auto_defer', array() );
		$budget_state = Budget_Status::snapshot( $settings );
		$budget_read_ok = ! empty( $budget_state['read_ok'] );
		$month_cost = (float) $budget_state['month_cost_usd'];
		$total_cost = (float) $budget_state['total_cost_usd'];
		$month_cap = (float) $budget_state['month_cap_usd'];
		$trial_cap = (float) $budget_state['cumulative_cap_usd'];
		$trial_active = ! empty( $budget_state['cumulative_active'] ) ? 1 : 0;
		$fx_state    = Market_Data::usd_jpy();
		$jpy_rate    = (float) ( $fx_state['rate'] ?? 160.0 );
		$budget_ok   = ! empty( $budget_state['ok'] );
		$revenue_import_status = Revenue_Import::status();
		$db_storage = DB::storage_status();
		$revenue_ranges = Revenue_Import::date_ranges();
		$decision_freshness = Decision::freshness();
		$internal_links_compat = Internal_Links::compatibility();
		$swell_status = Editor_Adapter::status();
		$daily_brief = Daily_Brief::for_today();
		if ( empty( $daily_brief ) && ( ! Decision::auto_selection_enabled() || ! empty( $decision_freshness['fresh'] ) ) ) {
			$daily_preview = Daily_Brief::decide( null, false );
			if ( is_array( $daily_preview ) ) {
				$daily_brief = $daily_preview;
			}
		}
		$daily_brief = $this->readable_daily_brief( $daily_brief );
		$daily_run = ! empty( $daily_brief['run_id'] ) ? DB::get_run( (int) $daily_brief['run_id'] ) : null;
		$daily_action = is_array( $daily_brief ) ? (string) ( $daily_brief['action'] ?? '' ) : '';
		$font_status = Commercial::premium_code_present() ? Cover_Font::status() : array( 'ok'=>false, 'registered'=>false, 'fingerprint_match'=>false, 'readable'=>false );
		$font_driver = Commercial::premium_code_present() && ! empty( $font_status['ok'] ) ? Cover::font_check() : null;
		$font_ready  = Commercial::premium_code_present() && ! empty( $font_status['ok'] ) && ! is_wp_error( $font_driver );
		$gsc_detail_status = GSC_Detail::coverage();
		$decision_status = Decision::status();
		$local_analysis = 'local' === (string) ( $decision_status['analysis_mode'] ?? '' );
		$decision_quality = isset( $decision_status['quality'] ) && is_array( $decision_status['quality'] ) ? $decision_status['quality'] : array();
		$decision_quality_warnings = self::decision_quality_warnings( $decision_quality );
		$explainability = Explainability::source_snapshot( $settings, $decision_status, $decision_freshness, $gsc_detail_status, $revenue_import_status, $internal_links_compat );
		$commercial_state = Commercial::entitlement_state();
		$commercial_upgrade_url = Commercial::upgrade_url();
		$commercial_checkout_notice = Commercial::checkout_language_notice();
		$commercial_account_url = Commercial::account_url();
		$content_counts = isset( $explainability['content_counts'] ) && is_array( $explainability['content_counts'] ) ? $explainability['content_counts'] : array( 'posts' => 0, 'pages' => 0, 'total' => 0 );
		$site_report = Site_Editorial_Report::snapshot( array( 'decision_status'=>$decision_status, 'decision_freshness'=>$decision_freshness ) );
		$decision_detail = ! empty( $decision_freshness['created_at'] ) ? Admin_UI_Format::text( '最終分析: {date} ／ {articles}', array( 'date'=>$this->plugin_ui_datetime( (string) $decision_freshness['created_at'] ), 'articles'=>Admin_UI_Format::count( (int) $decision_freshness['post_count'], 'article' ) ) ) : $this->plugin_ui_value( 'Google検索・アクセス・サイト内部の状態をまとめて確認します。' );
		if ( ! empty( $decision_status['opportunity_count'] ) ) {
			$decision_detail .= ' ／ ' . Admin_UI_Format::text( '検索テーマ候補: {items}', array( 'items'=>Admin_UI_Format::count( $decision_status['opportunity_count'], 'candidate' ) ) );
			if ( ! empty( $decision_status['new_article_candidate_count'] ) ) {
				$decision_detail .= ' ／ ' . Admin_UI_Format::text( '新規記事候補: {items}', array( 'items'=>Admin_UI_Format::count( $decision_status['new_article_candidate_count'], 'candidate' ) ) );
			}
		}
		if ( ! empty( $decision_quality_warnings ) ) {
			$decision_detail .= ' ／ ' . $this->plugin_ui_value( 'データ品質警告あり' );
		}
		if ( ! empty( $settings['decision_engine_enabled'] ) ) {
			$decision_detail .= ' ／ ' . ( ! empty( $gsc_detail_status['complete'] ) ? $this->plugin_ui_value( 'Google検索データの準備完了' ) : Admin_UI_Format::text( 'Google検索データ準備中: {completed} / {expected}', array( 'completed'=>Admin_UI_Format::count( (int) ( $gsc_detail_status['completed_days'] ?? 0 ), 'day' ), 'expected'=>Admin_UI_Format::count( (int) ( $gsc_detail_status['expected_days'] ?? 0 ), 'day' ) ) ) );
		}

		$gsc_completed_days = max( 0, (int) ( $gsc_detail_status['completed_days'] ?? 0 ) );
		$gsc_expected_days  = max( 0, (int) ( $gsc_detail_status['expected_days'] ?? 0 ) );
		if ( trim( (string) ( $settings['gsc_site_url'] ?? '' ) ) === '' ) {
			$gsc_ready_label = '未設定';
		} elseif ( $gsc_expected_days > 0 && $gsc_completed_days >= $gsc_expected_days ) {
			$gsc_ready_label = Admin_UI_Format::text( '準備完了（必要な{days}を取得済み）', array( 'days'=>Admin_UI_Format::count( $gsc_expected_days, 'day' ) ) );
		} elseif ( $gsc_expected_days > 0 ) {
			$gsc_ready_label = Admin_UI_Format::text( '準備中（必要な{expected}のうち{completed}を取得）', array( 'expected'=>Admin_UI_Format::count( $gsc_expected_days, 'day' ), 'completed'=>Admin_UI_Format::count( $gsc_completed_days, 'day' ) ) );
		} else {
			$gsc_ready_label = '確認中';
		}

		$paid_stop = ! empty( $settings['emergency_paid_api_stop'] );
		$run_attention = DB::run_attention_state();
		$has_run_attention = ! empty( $run_attention['needs_attention'] );
		$free_required_failures = array( 'host', 'https', 'wordpress', 'php', 'mbstring', 'database_schema', 'run_state_integrity', 'relational_integrity', 'wp_cron_tick', 'wp_cron_fallback', 'corpus', 'google_openssl', 'google_credentials', 'gsc_site', 'gsc_scope', 'ga4_property', 'decision_freshness' );
		$blocking_failures = array_values(
			array_filter(
				(array) $preflight['failures'],
				static function ( $failure ) use ( $free_required_failures ) {
					$code = (string) ( $failure['code'] ?? '' );
					if ( 'paid_api_emergency_stop' === $code ) { return false; }
					return ! Commercial::is_free_code() || in_array( $code, $free_required_failures, true );
				}
			)
		);
		$recommendation_needs_refresh = ( Decision::auto_selection_enabled() && empty( $decision_freshness['fresh'] ) )
			|| in_array( 'decision_freshness', array_column( $blocking_failures, 'code' ), true );
		$generation_blocked_copy = $recommendation_needs_refresh
			? 'おすすめに使うデータの更新が必要です。今日のおすすめタスクを更新してから、内容を確認してください。公開記事は変更していません。'
			: 'おすすめ自体は有効です。生成だけを安全のため止めています。公開記事は変更していません。';
		$scheduler_state = (string) ( $scheduler_health['state'] ?? 'unknown' );
		$pending_read_ok = empty( $pending_status['unreadable'] );
		$pending_full = $pending_read_ok && (int) $pending_status['active'] >= (int) $settings['pending_cap'];
		$overall_entries = array();
		$budget_failure_codes = array( 'budgets', 'budget_ledger_integrity' );
		foreach ( $blocking_failures as $failure ) {
			$failure_code = sanitize_key( (string) ( $failure['code'] ?? '' ) );
			// Budget_Status supplies a more precise product-facing reason and direct anchor.
			if ( ! $budget_ok && in_array( $failure_code, $budget_failure_codes, true ) ) {
				continue;
			}
			$label = trim( (string) ( $failure['label'] ?? '' ) );
			$detail = trim( (string) ( $failure['detail'] ?? '' ) );
			$guide = $this->run_error_guidance( $failure_code, $detail );
			$guide['url'] = $this->with_back_context( (string) $guide['url'], 'dashboard' );
			$overall_entries[] = array(
				'code' => $failure_code,
				'label' => $label !== '' ? $label : '確認が必要です',
				'detail' => $detail !== '' ? $detail : (string) $guide['what'],
				'next' => (string) $guide['next'],
				'url' => (string) $guide['url'],
				'action' => (string) $guide['label'],
				'form_action' => 'decision_freshness' === $failure_code ? 'refresh_decisions' : '',
			);
		}
		$budget_currency_for_issue = strtoupper( (string) ( $settings['budget_display_currency'] ?? 'JPY' ) );
		$budget_currency_for_issue = in_array( $budget_currency_for_issue, array( 'JPY', 'USD' ), true ) ? $budget_currency_for_issue : 'JPY';
		foreach ( Commercial::is_free_code() ? array() : (array) ( $budget_state['issues'] ?? array() ) as $budget_issue ) {
			if ( ! is_array( $budget_issue ) ) { continue; }
			$overall_entries[] = array(
				'code' => (string) ( $budget_issue['code'] ?? 'budget_issue' ),
				'label' => (string) ( $budget_issue['label'] ?? 'AI費用の確認が必要です' ),
				'detail' => $this->budget_issue_display( $budget_issue, $jpy_rate, $budget_currency_for_issue ),
				'next' => (string) ( $budget_issue['next'] ?? 'AI費用画面で警告になっている項目を確認し、必要な設定を変更して保存してください。' ),
				'url' => $this->settings_url( 'cost', (string) ( $budget_issue['anchor'] ?? 'marr-cost-settings' ), 'dashboard' ),
				'action' => (string) ( $budget_issue['action'] ?? 'AI費用を確認' ),
			);
		}
		if ( in_array( $scheduler_state, array( 'stale', 'degraded', 'invalid' ), true ) ) {
			$overall_entries[] = array(
				'code' => 'scheduler_health',
				'label' => '毎日の自動チェックを確認してください',
				'detail' => Admin_Diagnostic_Localization::system_text( (string) ( $scheduler_health['detail'] ?? '自動チェックの状態を確認してください。' ) ),
				'next' => '技術情報の定期確認状態を開き、表示された復旧手順に従ってください。設定時刻直後の場合は、WordPressが次に処理できるまで少し待ってから再確認してください。',
				'url' => $this->with_back_context( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'advanced' ), admin_url( 'admin.php' ) ), 'dashboard' ) . '#marr-maintenance',
				'action' => '自動チェックを確認',
			);
		}
		$deduped_entries = array();
		$seen_issue_keys = array();
		foreach ( $overall_entries as $entry ) {
			$key = (string) ( $entry['code'] ?? '' ) . '|' . (string) ( $entry['detail'] ?? '' );
			if ( isset( $seen_issue_keys[ $key ] ) ) { continue; }
			$seen_issue_keys[ $key ] = true;
			$deduped_entries[] = $entry;
		}
		$overall_entries = $deduped_entries;
		$overall_issue_count = count( $overall_entries );
		$overview_form_action = '';
		$show_overview = true;
		if ( $overall_issue_count > 0 ) {
			$overall_tone = 'bad';
			$primary_issue = $overall_entries[0];
			$overall_label = $overall_issue_count > 1 ? Admin_UI_Format::text( '解決が必要な項目: {items}', array( 'items'=>Admin_UI_Format::count( $overall_issue_count ) ) ) : $this->plugin_ui_value( (string) $primary_issue['label'] );
			$overall_detail = $this->plugin_ui_value( (string) $primary_issue['detail'] );
			$overall_next = $this->plugin_ui_value( (string) ( $primary_issue['next'] ?? '' ) );
			$overview_url = (string) $primary_issue['url'];
			$overview_action = $this->plugin_ui_value( (string) $primary_issue['action'] );
			$overview_form_action = (string) ( $primary_issue['form_action'] ?? '' );
		} elseif ( $active ) {
			$overall_tone = 'warn';
			$overall_label = '処理中';
			$overall_detail = $active_readable ? $this->plugin_ui_value( sprintf( '処理ID %d を、記事や費用を守る確認ルールの範囲内で処理しています。', (int) $active['id'] ) ) : $this->plugin_ui_value( '閲覧権限のない記事' );
			$overall_next = '';
		} elseif ( ! $pending_read_ok ) {
			$overall_tone = 'bad';
			$overall_label = Selector::PENDING_READ_LABEL;
			$overall_detail = Selector::PENDING_READ_ERROR_MESSAGE;
			$overall_next = '';
			$overview_url = add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'advanced' ), admin_url( 'admin.php' ) ) . '#marr-maintenance';
			$overview_action = '技術情報';
		} elseif ( $pending_full ) {
			$overall_tone = 'warn';
			$overall_label = '確認待ち';
			$overall_detail = '確認待ち上限に達しています。新しい生成より先に下書きを確認してください。';
			$overall_next = '「確認待ち」を開き、不要な原稿を破棄するか、内容確認後に公開・差し替えを完了してください。';
		} else {
			$show_overview = false;
			$overall_tone = 'good';
			$overall_label = '';
			$overall_detail = '';
			$overall_next = '';
		}
		$display_mode = $this->display_mode();
		$display_class = 1 === $display_mode ? 'standard' : 'technical';
		// These values are rendered inside dashboard-only markup that is still parsed on other MARR views.
		// Initialize them before view-specific branches so hidden markup cannot emit undefined-variable warnings.
		$home_currency = strtoupper( (string) ( $settings['budget_display_currency'] ?? 'JPY' ) );
		$home_currency = in_array( $home_currency, array( 'JPY', 'USD' ), true ) ? $home_currency : 'JPY';
		$home_cost = 'JPY' === $home_currency ? '約¥' . number_format( $month_cost * $jpy_rate ) : '$' . number_format( $month_cost, 2 );
		$home_cap = 'JPY' === $home_currency ? '約¥' . number_format( $month_cap * $jpy_rate ) : '$' . number_format( $month_cap, 2 );
		?>
		<div data-aedfw-ui-locale="<?php echo esc_attr( Admin_UI_Localization::effective_locale() ); ?>" lang="<?php echo esc_attr( Admin_UI_Localization::japanese_selected() ? 'ja' : 'en' ); ?>" class="wrap marr-wrap marr-current-view-<?php echo esc_attr( $view ); ?> marr-display-<?php echo esc_attr( $display_class ); ?>">
			<div class="marr-page-header">
			<h1 class="marr-page-title"><img class="marr-eta-brand-icon" src="<?php echo esc_url( MARR_URL . 'assets/brand/eta-icon.svg' ); ?>" width="28" height="28" alt="" aria-hidden="true"><span class="marr-editor-label"><?php echo esc_html__( 'ほぼ自動AI編集部', 'editorial-task-advisor' ); ?></span></h1>
			<?php $this->render_ui_language_selector( $view ); ?>
			</div>
			<?php if ( empty( $revenue_import_status['read_ok'] ) ) : ?>
				<div class="notice notice-error inline" role="alert" data-marr-revenue-read-error>
					<p><strong><?php echo esc_html__( '収益のインポート履歴を確認できません。', 'editorial-task-advisor' ); ?></strong></p>
					<p><?php echo esc_html__( 'データベースから履歴を読み取れませんでした。技術情報の診断結果を確認し、復旧後にこの画面を再読み込みしてください。', 'editorial-task-advisor' ); ?></p>
					<p><a href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE, 'marr_view' => 'advanced' ), admin_url( 'admin.php' ) ) . '#marr-maintenance' ); ?>"><?php echo esc_html__( '技術情報', 'editorial-task-advisor' ); ?></a></p>
				</div>
			<?php endif; ?>
			<div class="marr-product-promise" aria-label="<?php echo esc_attr__( 'ほぼ自動AI編集部の役割', 'editorial-task-advisor' ); ?>">
				<span><?php echo esc_html__( '原稿作成・公開・差し替えは、あなたが決めます。', 'editorial-task-advisor' ); ?></span>
			</div>

			<div class="marr-admin-search" data-marr-admin-search>
				<label class="screen-reader-text" for="marr-admin-search-input"><?php echo esc_html__( 'AI編集部内を検索', 'editorial-task-advisor' ); ?></label>
				<div class="marr-admin-search-input-row"><span class="dashicons dashicons-search" aria-hidden="true"></span><input id="marr-admin-search-input" type="search" aria-keyshortcuts="Alt+/" autocomplete="off" placeholder="<?php echo esc_attr__( '機能・設定を検索（例：MCP、予算、Google）', 'editorial-task-advisor' ); ?>" data-marr-admin-search-input><kbd>Alt + /</kbd></div>
				<div class="marr-admin-search-results" data-marr-admin-search-results hidden></div>
			</div>

			<nav class="nav-tab-wrapper marr-main-tabs" aria-label="<?php echo esc_attr__( 'AI編集部の画面切り替え', 'editorial-task-advisor' ); ?>">
				<?php
				$groups = array(
					'dashboard' => array( __( '自動運営', 'editorial-task-advisor' ), array( 'dashboard', 'update', 'prepare', 'new', 'working', 'review', 'compare', 'insights', 'published' ) ),
					'help'      => array( __( '使い方', 'editorial-task-advisor' ), array( 'help', 'guide', 'faq', 'legal' ) ),
					'settings'  => array( __( '設定', 'editorial-task-advisor' ), array( 'setup', 'settings', 'connections', 'rules' ) ),
					'logs'      => array( __( '履歴・保守', 'editorial-task-advisor' ), array( 'logs', 'advanced' ) ),
				);
				foreach ( $groups as $view_key => $tab ) :
					$view_url = add_query_arg( array( 'page' => self::PAGE, 'marr_view' => $view_key ), admin_url( 'admin.php' ) );
					$is_active_group = in_array( $view, $tab[1], true );
				?>
				<a class="nav-tab <?php echo $is_active_group ? 'nav-tab-active' : ''; ?>"<?php if ( $is_active_group ) { echo ' aria-current="true"'; } ?> href="<?php echo esc_url( $view_url ); ?>"><strong><?php echo esc_html( $tab[0] ); ?></strong></a>
				<?php endforeach; ?>
			</nav>

			<?php
			$marr_nav_url = static function ( $target_view, $anchor = '', $args = array() ) {
				$url = add_query_arg( array_merge( array( 'page' => self::PAGE, 'marr_view' => $target_view ), $args ), admin_url( 'admin.php' ) );
				return '' !== (string) $anchor ? $url . '#' . rawurlencode( (string) $anchor ) : $url;
			};
			$setup_shortcuts = array(
				array( 'label' => __( '1. このサイトについて', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'setup', 'marr-setup-wizard', array( 'marr_setup_step' => 1 ) ) ),
				array( 'label' => Commercial::is_free_code() ? __( '2. 基本環境', 'editorial-task-advisor' ) : __( '2. AIをつなぐ', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'setup', 'marr-setup-wizard', array( 'marr_setup_step' => 2 ) ) ),
				array( 'label' => Commercial::is_free_code() ? __( '3. サイト分析の準備', 'editorial-task-advisor' ) : __( '3. 確認用下書きの準備', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'setup', 'marr-setup-wizard', array( 'marr_setup_step' => 3 ) ) ),
				array( 'label' => __( '4. 判断材料を増やす', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'setup', 'marr-setup-wizard', array( 'marr_setup_step' => 4 ) ) ),
			);
			if ( ! Commercial::is_free_code() ) { $setup_shortcuts[] = array( 'label' => __( '5. AI費用を決める', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'setup', 'marr-setup-wizard', array( 'marr_setup_step' => 5 ) ) ); }
			$setup_shortcuts[] = array( 'label' => Commercial::is_free_code() ? __( '5. 準備完了', 'editorial-task-advisor' ) : __( '6. 準備完了', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'setup', 'marr-setup-wizard', array( 'marr_setup_step' => Commercial::is_free_code() ? 5 : 6 ) ) );
			$settings_shortcuts = array(
				array( 'label' => __( '基本設定', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'settings', 'marr-settings', array( 'marr_settings_section' => 'basic' ) ) ),
			);
			$settings_shortcuts[] = array( 'label' => __( '毎日の自動チェック', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'settings', 'marr-auto-operation-setting', array( 'marr_settings_section' => 'automation' ) ) );
			$subnav_shortcuts = array(
				'dashboard' => array(
					array( 'label' => __( '今日のおすすめ', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'dashboard', 'marr-today' ) ),
					array( 'label' => __( 'あなたの仕事', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'dashboard', 'marr-human-inbox' ) ),
					array( 'label' => __( '運転・設定の状況', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'dashboard', 'marr-dashboard-status' ) ),
					array( 'label' => __( '記事テーマ候補', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'dashboard', 'marr-dashboard-topics' ) ),
				),
				'insights' => array(
					array( 'label' => __( 'サイト全体の状況', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'insights', 'marr-site-status' ) ),
					array( 'label' => __( '確認項目の分類', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'insights', 'marr-site-status-groups' ) ),
					array( 'label' => __( 'サイトのシグナル', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'insights', 'marr-site-status-signals' ) ),
					array( 'label' => __( '品質の確認', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'insights', 'marr-site-status-quality' ) ),
					array( 'label' => __( '今日の優先候補', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'insights', 'marr-site-status-today' ) ),
					array( 'label' => __( '既存記事の改善候補', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'insights', 'marr-decisions' ) ),
					array( 'label' => __( '新しい記事テーマ候補', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'insights', 'marr-opportunities' ) ),
				),
				'published' => array( array( 'label' => __( '公開後の記事状態', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'published', 'marr-published-article' ) ) ),
				'update' => array( array( 'label' => __( 'リライト候補一覧', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'update', 'marr-manual-update' ) ) ),
				'new' => array(
					array( 'label' => __( '新規記事の作成', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'new', 'marr-new-article' ) ),
					array( 'label' => __( '参考資料を添付', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'new', 'marr-new-reference-files' ) ),
					array( 'label' => __( '参考資料への指示', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'new', 'marr-new-reference-instruction' ) ),
					array( 'label' => __( '編集評価', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'new', 'marr-new-article-evaluation' ) ),
				),
				'working' => array( array( 'label' => __( '作業中一覧', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'working', 'marr-working-queue' ) ) ),
				'review' => array( array( 'label' => __( 'レビュー待ち一覧', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'review', 'marr-review-queue' ) ) ),
				'help' => array( array( 'label' => __( 'まず知っておくこと', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'help', 'marr-purpose' ) ) ),
				'guide' => array(
					array( 'label' => __( '1日の流れ', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'guide', 'marr-daily-schedule' ) ),
					array( 'label' => __( '判断の仕組み', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'guide', 'marr-explainability' ) ),
				),
				'faq' => array( array( 'label' => __( 'よくある質問一覧', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'faq', 'marr-help-faq' ) ) ),
				'legal' => array( array( 'label' => __( '規約・プライバシー', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'legal', 'marr-legal' ) ) ),
				'setup' => $setup_shortcuts,
				'rules' => array(
					array( 'label' => __( '編集プロファイル', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'rules', 'marr-article-rules' ) ),
					array( 'label' => __( 'AIの現在認識', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'rules', 'marr-editorial-understanding' ) ),
				),
				'connections' => array(
					array( 'label' => __( '記事生成AI', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'connections', 'marr-connections' ) ),
					array( 'label' => __( '外部AI連携', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'connections', 'marr-connection-external-ai-settings' ) ),
					array( 'label' => __( 'MCP設定', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'connections', 'marr-mcp-settings' ) ),
					array( 'label' => 'MCP Adapter', 'url' => $marr_nav_url( 'connections', 'marr-mcp-adapter' ) ),
					array( 'label' => __( 'MCP技術情報', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'connections', 'marr-mcp-technical' ) ),
					array( 'label' => __( 'Google検索・アクセス', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'connections', 'marr-connection-google-data' ) ),
				),
				'settings' => $settings_shortcuts,
				'logs' => array( array( 'label' => __( '最近の処理履歴', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'logs', 'marr-history' ) ) ),
				'advanced' => array(
					array( 'label' => __( '技術情報の概要', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'advanced', 'marr-technical-overview' ) ),
					array( 'label' => __( '稼働状態', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'advanced', 'marr-operation-status' ) ),
					array( 'label' => __( '安全状態', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'advanced', 'marr-safety-status' ) ),
					array( 'label' => __( '不具合を報告', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'advanced', 'marr-support-diagnostics' ) ),
					array( 'label' => __( 'カバー画像設定', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'advanced', 'marr-cover-font-status' ) ),
					array( 'label' => __( '保守・復旧', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'advanced', 'marr-maintenance' ) ),
					array( 'label' => __( 'テーマ互換性', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'advanced', 'marr-theme-compatibility' ) ),
					array( 'label' => __( '定期実行の状態', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'advanced', 'marr-cron-status' ) ),
					array( 'label' => __( 'インポート', 'editorial-task-advisor' ), 'url' => $marr_nav_url( 'advanced', 'marr-importers' ) ),
				),
			);
			?>
			<?php if ( in_array( $view, array( 'dashboard', 'update', 'prepare', 'new', 'working', 'review', 'compare', 'insights', 'published' ), true ) ) : ?>
			<nav class="marr-subnav marr-operation-subnav" aria-label="<?php echo esc_attr__( '自動運営', 'editorial-task-advisor' ); ?>">
				<span class="marr-subnav-item" data-marr-subnav-item><a class="<?php echo 'dashboard' === $view ? 'is-active' : ''; ?>"<?php if ( 'dashboard' === $view ) { echo ' aria-current="page"'; } ?> href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'dashboard' ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( '今日', 'editorial-task-advisor' ); ?></a><?php $this->subnav_dropdown( __( '今日', 'editorial-task-advisor' ), $subnav_shortcuts['dashboard'] ); ?></span>
				<span class="marr-subnav-item" data-marr-subnav-item><a class="<?php echo 'insights' === $view ? 'is-active' : ''; ?>"<?php if ( 'insights' === $view ) { echo ' aria-current="page"'; } ?> href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'insights' ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( 'サイト状況', 'editorial-task-advisor' ); ?></a><?php $this->subnav_dropdown( __( 'サイト状況', 'editorial-task-advisor' ), $subnav_shortcuts['insights'] ); ?></span>
				<span class="marr-subnav-item" data-marr-subnav-item><a class="<?php echo 'published' === $view ? 'is-active' : ''; ?>"<?php if ( 'published' === $view ) { echo ' aria-current="page"'; } ?> href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'published' ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( '公開後', 'editorial-task-advisor' ); ?></a><?php $this->subnav_dropdown( __( '公開後', 'editorial-task-advisor' ), $subnav_shortcuts['published'] ); ?></span>
				<?php if ( Commercial::is_free_code() && Entitlement_Resolver::can( 'site_audit.discover', 'ui' ) ) : ?>
					<span class="marr-subnav-item"><a href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE, 'marr_view' => 'new' ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( 'タイトル案を見る', 'editorial-task-advisor' ); ?></a></span>
					<span class="marr-subnav-item"><a href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE, 'marr_view' => 'update' ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( '改善候補と理由を見る', 'editorial-task-advisor' ); ?></a></span>
				<?php endif; ?>
				<?php if ( $can_review_existing ) : ?>
				<span class="marr-subnav-item" data-marr-subnav-item><a class="<?php echo 'working' === $view ? 'is-active' : ''; ?> <?php echo $working_count > 0 ? 'has-waiting' : ''; ?>"<?php if ( 'working' === $view ) { echo ' aria-current="page"'; } ?> href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'working' ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( '作業中', 'editorial-task-advisor' ); ?><?php if ( $working_count > 0 ) : ?><span class="marr-nav-count" aria-label="<?php echo esc_attr( Admin_UI_Format::count( (int) $working_count ) ); ?>"><?php echo (int) $working_count; ?></span><?php endif; ?></a><?php $this->subnav_dropdown( __( '作業中', 'editorial-task-advisor' ), $subnav_shortcuts['working'] ); ?></span>
				<span class="marr-subnav-item" data-marr-subnav-item><a class="<?php echo 'review' === $view ? 'is-active' : ''; ?> <?php echo $review_waiting_count > 0 ? 'has-waiting' : ''; ?>"<?php if ( 'review' === $view ) { echo ' aria-current="page"'; } ?> href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'review' ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( 'レビュー待ち', 'editorial-task-advisor' ); ?><?php if ( $review_waiting_count > 0 ) : ?><span class="marr-nav-count" aria-label="<?php echo esc_attr( Admin_UI_Format::count( (int) $review_waiting_count ) ); ?>"><?php echo (int) $review_waiting_count; ?></span><?php endif; ?></a><?php $this->subnav_dropdown( __( 'レビュー待ち', 'editorial-task-advisor' ), $subnav_shortcuts['review'] ); ?></span>
				<?php endif; ?>
			</nav>
			<?php elseif ( in_array( $view, array( 'help', 'guide', 'faq', 'legal' ), true ) ) : ?>
			<nav class="marr-subnav" aria-label="<?php echo esc_attr__( '使い方', 'editorial-task-advisor' ); ?>">
				<span class="marr-subnav-item" data-marr-subnav-item><a class="<?php echo 'help' === $view ? 'is-active' : ''; ?>"<?php if ( 'help' === $view ) { echo ' aria-current="page"'; } ?> href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'help' ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( 'はじめに', 'editorial-task-advisor' ); ?></a><?php $this->subnav_dropdown( __( 'はじめに', 'editorial-task-advisor' ), $subnav_shortcuts['help'] ); ?></span>
				<span class="marr-subnav-item" data-marr-subnav-item><a class="<?php echo 'guide' === $view ? 'is-active' : ''; ?>"<?php if ( 'guide' === $view ) { echo ' aria-current="page"'; } ?> href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'guide' ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( '仕組み', 'editorial-task-advisor' ); ?></a><?php $this->subnav_dropdown( __( '仕組み', 'editorial-task-advisor' ), $subnav_shortcuts['guide'] ); ?></span>
				<span class="marr-subnav-item" data-marr-subnav-item><a class="<?php echo 'faq' === $view ? 'is-active' : ''; ?>"<?php if ( 'faq' === $view ) { echo ' aria-current="page"'; } ?> href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'faq' ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( 'よくある質問', 'editorial-task-advisor' ); ?></a><?php $this->subnav_dropdown( __( 'よくある質問', 'editorial-task-advisor' ), $subnav_shortcuts['faq'] ); ?></span>
				<span class="marr-subnav-item" data-marr-subnav-item><a class="<?php echo 'legal' === $view ? 'is-active' : ''; ?>"<?php if ( 'legal' === $view ) { echo ' aria-current="page"'; } ?> href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'legal' ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( '規約・プライバシー', 'editorial-task-advisor' ); ?></a><?php $this->subnav_dropdown( __( '規約・プライバシー', 'editorial-task-advisor' ), $subnav_shortcuts['legal'] ); ?></span>
			</nav>
			<?php elseif ( in_array( $view, array( 'setup', 'settings', 'connections', 'rules' ), true ) ) : ?>
			<nav class="marr-subnav" aria-label="<?php echo esc_attr__( '設定', 'editorial-task-advisor' ); ?>">
				<span class="marr-subnav-item" data-marr-subnav-item><a class="<?php echo 'setup' === $view ? 'is-active' : ''; ?>"<?php if ( 'setup' === $view ) { echo ' aria-current="page"'; } ?> href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'setup' ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( 'セットアップ', 'editorial-task-advisor' ); ?></a><?php $this->subnav_dropdown( __( 'セットアップ', 'editorial-task-advisor' ), $subnav_shortcuts['setup'] ); ?></span>
				<span class="marr-subnav-item" data-marr-subnav-item><a class="<?php echo 'rules' === $view ? 'is-active' : ''; ?>"<?php if ( 'rules' === $view ) { echo ' aria-current="page"'; } ?> href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'rules' ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( '編集プロファイル', 'editorial-task-advisor' ); ?></a><?php $this->subnav_dropdown( __( '編集プロファイル', 'editorial-task-advisor' ), $subnav_shortcuts['rules'] ); ?></span>
				<span class="marr-subnav-item" data-marr-subnav-item><a class="<?php echo 'connections' === $view ? 'is-active' : ''; ?>"<?php if ( 'connections' === $view ) { echo ' aria-current="page"'; } ?> href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'connections' ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( '連携サービス', 'editorial-task-advisor' ); ?></a><?php $this->subnav_dropdown( __( '連携サービス', 'editorial-task-advisor' ), $subnav_shortcuts['connections'] ); ?></span>
				<span class="marr-subnav-item" data-marr-subnav-item><a class="<?php echo 'settings' === $view ? 'is-active' : ''; ?>"<?php if ( 'settings' === $view ) { echo ' aria-current="page"'; } ?> href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'settings' ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( '動作設定', 'editorial-task-advisor' ); ?></a><?php $this->subnav_dropdown( __( '動作設定', 'editorial-task-advisor' ), $subnav_shortcuts['settings'] ); ?></span>
			</nav>
			<?php elseif ( in_array( $view, array( 'logs', 'advanced' ), true ) ) : ?>
			<nav class="marr-subnav" aria-label="<?php echo esc_attr__( '履歴と保守', 'editorial-task-advisor' ); ?>">
				<span class="marr-subnav-item" data-marr-subnav-item><a class="<?php echo 'logs' === $view ? 'is-active' : ''; ?>"<?php if ( 'logs' === $view ) { echo ' aria-current="page"'; } ?> href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'logs' ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( '履歴', 'editorial-task-advisor' ); ?></a><?php $this->subnav_dropdown( __( '履歴', 'editorial-task-advisor' ), $subnav_shortcuts['logs'] ); ?></span>
				<span class="marr-subnav-item" data-marr-subnav-item><a class="<?php echo 'advanced' === $view ? 'is-active' : ''; ?>"<?php if ( 'advanced' === $view ) { echo ' aria-current="page"'; } ?> href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'advanced' ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( '技術情報', 'editorial-task-advisor' ); ?></a><?php $this->subnav_dropdown( __( '技術情報', 'editorial-task-advisor' ), $subnav_shortcuts['advanced'] ); ?></span>
			</nav>
			<?php endif; ?>


			<?php if ( 'settings' !== $view ) : $marr_context_back = $this->back_context(); if ( ! empty( $marr_context_back ) ) : ?><p class="marr-context-back marr-context-back-global"><a href="<?php echo esc_url( (string) $marr_context_back['url'] ); ?>"><?php echo esc_html( /* translators: %s: label of the previous screen. */ sprintf( __( '← %sに戻る', 'editorial-task-advisor' ), (string) $marr_context_back['label'] ) ); ?></a></p><?php endif; endif; ?>

			<?php if ( $show_overview && in_array( $view, array( 'dashboard', 'update', 'prepare', 'new', 'review', 'compare' ), true ) ) :
				if ( 'bad' !== $overall_tone ) {
					$overview_url = '';
					$overview_action = '';
					if ( $pending_full ) { $overview_url = add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'review' ), admin_url( 'admin.php' ) ); $overview_action = 'レビュー待ちを見る'; }
					elseif ( $active ) { $overview_url = add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'logs' ), admin_url( 'admin.php' ) ); $overview_action = '進行状況を見る'; }
				}
			?>
			<div class="marr-action-banner marr-action-banner-<?php echo esc_attr( $overall_tone ); ?>" role="status">
				<div><strong><?php echo esc_html( $overall_label ); ?></strong><span><?php echo esc_html( $overall_detail ); ?></span><?php if ( 'bad' === $overall_tone && '' !== $overall_next ) : ?><small class="marr-next-step"><b>次にすること：</b> <?php echo esc_html( $overall_next ); ?></small><?php endif; ?><?php if ( 'bad' === $overall_tone && $overall_issue_count > 1 ) : ?><details class="marr-overview-more"><summary><?php echo esc_html( Admin_UI_Format::text( 'ほかの要対応: {items}', array( 'items'=>Admin_UI_Format::count( $overall_issue_count - 1 ) ) ) ); ?></summary><ul><?php foreach ( array_slice( $overall_entries, 1 ) as $other_issue ) : ?><li><strong><?php echo esc_html( (string) $other_issue['label'] ); ?></strong>：<?php echo esc_html( (string) $other_issue['detail'] ); ?><?php if ( ! empty( $other_issue['next'] ) ) : ?><small>次：<?php echo esc_html( (string) $other_issue['next'] ); ?></small><?php endif; ?><?php if ( ! empty( $other_issue['form_action'] ) ) : ?><?php $this->action_form( (string) $other_issue['form_action'], (string) ( $other_issue['action'] ?: 'この項目を更新' ), 'secondary', array( 'marr_return_view' => 'dashboard' ) ); ?><?php elseif ( ! empty( $other_issue['url'] ) ) : ?><a class="button button-small marr-overview-more-action" href="<?php echo esc_url( (string) $other_issue['url'] ); ?>"><?php echo esc_html( (string) ( $other_issue['action'] ?: 'この問題を解決' ) ); ?> →</a><?php endif; ?></li><?php endforeach; ?></ul></details><?php endif; ?></div>
				<?php if ( '' !== $overview_form_action ) : ?><?php $this->action_form( $overview_form_action, $overview_action, 'primary', array( 'marr_return_view' => 'dashboard' ) ); ?><?php elseif ( '' !== $overview_url ) : ?><a class="button <?php echo 'bad' === $overall_tone ? 'button-primary' : ''; ?>" href="<?php echo esc_url( $overview_url ); ?>"><?php echo esc_html( $overview_action ); ?></a><?php endif; ?>
			</div>
			<?php endif; ?>

			<?php if ( 'dashboard' === $view ) : ?>
			<?php if ( $review_waiting_count > 0 && $can_review_existing ) : ?>
			<section class="marr-panel marr-dashboard-only marr-human-inbox" id="marr-human-inbox">
				<div><span class="marr-section-kicker">あなたの仕事</span><h2>レビュー待ち <?php echo esc_html( Admin_UI_Format::count( (int) $review_waiting_count, 'item' ) ); ?></h2><p>AI編集部が準備を終えています。内容を確認して、採用・公開・差し替えなど必要な判断だけ行ってください。</p></div>
				<a class="button button-primary" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'review' ), admin_url( 'admin.php' ) ) ); ?>">レビュー待ちを見る</a>
			</section>
			<?php endif; ?>

			<?php endif; ?>


			<?php
			$help_setup_url = add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'setup', 'marr_setup_step'=>1 ), admin_url( 'admin.php' ) );
			$help_today_url = add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'dashboard' ), admin_url( 'admin.php' ) );
			$help_status_url = add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'insights' ), admin_url( 'admin.php' ) );
			$help_review_url = add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'review' ), admin_url( 'admin.php' ) );
			$help_logs_url = add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'logs' ), admin_url( 'admin.php' ) );
			?>
			<section class="marr-panel marr-purpose marr-view-help" id="marr-purpose">
				<div class="marr-section-heading"><div><span class="marr-section-kicker">最初にここだけ</span><h2>AI編集部を使う前に知っておく5つ</h2></div><span class="marr-pill neutral">公開は人間が決める</span></div>
				<div class="marr-first-guide">
					<div><span>1</span><strong>何をする？</strong><p>サイト全体、検索データ、アクセスデータを確認して、今日やることを提案します。原稿作成は勝手に始めず、理由と判断材料を先に示します。</p></div>
					<div><span>2</span><strong>何が必要？</strong><p><?php echo wp_kses_post( Admin_UI_Format::html( Commercial::is_free_code() ? 'FreeではWordPressだけで始められます。Google Search Console / Analyticsは任意で、つなぐと判断材料が増えます。<a href="{setup}">セットアップ</a>が不足項目を順番に案内します。' : 'WordPress、AI接続、任意のGoogle Search Console / Analytics、今月のAI予算を確認します。<a href="{setup}">セットアップ</a>が不足項目を順番に案内します。', array( 'setup'=>array( 'type'=>'url', 'value'=>$help_setup_url ) ) ) ); ?></p></div>
					<div><span>3</span><strong>毎日は何をする？</strong><p>基本は「自動運営 → 今日」を見るだけです。AI編集部が何をおすすめしたか、なぜそう判断したかを確認できます。</p></div>
					<div><span>4</span><strong>自動でどこまで進む？</strong><p><?php echo esc_html( Admin_UI_Format::text( Commercial::is_free_code() ? 'サイト確認とおすすめ更新は自動化できます。AIによる新規本文とリライトは、APIキーを設定し、1件ずつ送信を承認した時だけ実行します。結果は未公開下書きに保存し、公開記事は変更しません。' : 'サイト確認と今日のおすすめ更新まで自動で進められます。リライト・新規記事の原稿作成、公開・予約公開・公開記事の差し替えは自動で開始しません。予算や安全条件を満たさない有料処理は開始しません。' ) ); ?></p></div>
					<div><span>5</span><strong>結果はどこで見る？</strong><p><?php echo wp_kses_post( Admin_UI_Format::html( Commercial::is_free_code() ? '「<a href="{today}">今日</a>」でおすすめと判断材料を確認します。診断結果は「<a href="{logs}">履歴・保守</a>」から解決先まで確認できます。' : '完成したリライト原稿と新規記事は「<a href="{review}">レビュー待ち</a>」に集まります。失敗・停止理由は「<a href="{logs}">履歴・保守</a>」から解決先まで確認できます。', array( 'today'=>array( 'type'=>'url', 'value'=>$help_today_url ), 'review'=>array( 'type'=>'url', 'value'=>$help_review_url ), 'logs'=>array( 'type'=>'url', 'value'=>$help_logs_url ) ) ) ); ?></p></div>
				</div>
				<div class="marr-next-action"><div><strong>初めて使う場合</strong><span>設定項目を探し回る必要はありません。セットアップを上から順番に進めます。</span></div><a class="button button-primary" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'setup', 'marr_setup_step'=>1 ), admin_url( 'admin.php' ) ) ); ?>">セットアップを始める</a></div>
				<details class="marr-inline-help"><summary>1日の流れをもう少し詳しく見る</summary><ol class="marr-simple-flow"><li>AI編集部がサイトと接続データを確認</li><li>今日の優先タスクを提案</li><li>理由と判断材料を確認</li><?php if ( Commercial::premium_code_present() ) : ?><li>原稿を作る場合はあなたが開始</li><li>あなたが「レビュー待ち」で内容を見る</li><li>公開・差し替えはあなたが実行</li><?php else : ?><li>必要ならWordPressで記事を確認・編集</li><li>Freeから公開記事を自動変更しない</li><?php endif; ?></ol><p><a href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'guide' ), admin_url( 'admin.php' ) ) ); ?>">判断の仕組みを詳しく見る</a></p></details>
			</section>

			<section class="marr-panel marr-view-faq marr-help-faq" id="marr-help-faq">
				<div class="marr-section-heading"><div><span class="marr-section-kicker">迷った時に見る</span><h2>よくある質問</h2></div></div>
				<div class="marr-faq-grid">
					<details open><summary>最初に何を準備すればいいですか？</summary><p><?php echo wp_kses_post( Admin_UI_Format::html( Commercial::is_free_code() ? 'FreeはWordPress管理者権限だけで開始できます。Google Search Console / Analyticsは任意です。「設定 → <a href="{setup}">セットアップ</a>」を上から進めれば不足項目を確認できます。' : 'WordPress管理者権限、記事生成に使うAIの接続、任意のGoogle Search Console / Analytics、AI予算を確認します。「設定 → <a href="{setup}">セットアップ</a>」を上から進めれば不足項目を確認できます。', array( 'setup'=>array( 'type'=>'url', 'value'=>$help_setup_url ) ) ) ); ?></p></details>
					<details><summary>普段はどの画面を見ればいいですか？</summary><p><?php echo wp_kses_post( Admin_UI_Format::html( Commercial::is_free_code() ? '基本は「自動運営 → <a href="{today}">今日</a>」です。サイト全体の傾向や改善候補を見たい時は「<a href="{status}">サイト状況</a>」を開きます。AIで作った下書きはWordPressの投稿一覧で確認します。' : '基本は「自動運営 → <a href="{today}">今日</a>」です。サイト全体の傾向や改善候補を見たい時は「<a href="{status}">サイト状況</a>」を開きます。完成した原稿がある時だけ「<a href="{review}">レビュー待ち</a>」を見ます。', array( 'today'=>array( 'type'=>'url', 'value'=>$help_today_url ), 'status'=>array( 'type'=>'url', 'value'=>$help_status_url ), 'review'=>array( 'type'=>'url', 'value'=>$help_review_url ) ) ) ); ?></p></details>
					<details><summary>エラーや停止が出たら、どこを見ればいいですか？</summary><p><?php echo wp_kses_post( Admin_UI_Format::html( '画面上部の案内には解決先へのボタンが表示されます。過去の停止理由や処理状況は「<a href="{logs}">履歴・保守</a>」で確認できます。', array( 'logs'=>array( 'type'=>'url', 'value'=>$help_logs_url ) ) ) ); ?></p></details>
					<details><summary><?php echo esc_html__( '不具合を開発者へ直接送れますか？', 'editorial-task-advisor' ); ?></summary><p><?php echo esc_html__( 'このFree版では「履歴・保守 → 技術情報」の「不具合の報告」から、診断情報と、任意の症状メモや自分で選んだ画像を送れます。送信ボタンを押すまで送信されません。診断情報に記事本文やAPIキーは含まれませんが、メモや画像に秘密情報がないか送信前に確認してください。', 'editorial-task-advisor' ); ?></p></details>
					<details><summary>特定のレンタルサーバー専用ですか？</summary><p>いいえ。一般的なWordPress環境で動くように作られています。毎日の自動チェックはWordPressの定期実行を使うため、サーバー側で定期実行が停止・制限されている場合は確認が必要です。</p></details>
					<details open><summary>AIが勝手に記事を作ったり公開したりしますか？</summary><p>しません。毎日の自動チェックは提案までです。リライト・新規記事の原稿作成はあなたが開始し、公開・差し替えも人間が行います。</p></details>
					<details><summary>毎日必ず記事をリライトしますか？</summary><p>しません。AI編集部は毎日サイトを確認しておすすめを出しますが、リライト原稿の作成は自動で始めません。必要だと思った時だけ、あなたが開始します。</p></details>
<details><summary>おすすめ以外の記事もリライトできますか？</summary><p><?php if ( Commercial::is_free_code() ) : ?><?php echo esc_html( Admin_UI_Format::text( '投稿一覧から記事を選び、無料でリライト計画を作れます。自分のAPIキーで送信を承認すると、AIのリライト結果を元記事とは別の未公開下書きに保存します。' ) ); ?><?php else : ?>投稿一覧から編集できる記事を選び、下書き作業画面でリライト計画を作成できます。<?php endif; ?></p></details>
					<details><summary>AI利用料が予算を超えることはありますか？</summary><p><?php if ( Commercial::is_free_code() ) : ?><?php echo esc_html( Admin_UI_Format::text( '送信を承認するとAI提供元の利用料が発生する場合があります。Freeは独自のAI支出上限を適用しません。提供元の料金と利用状況を確認してください。' ) ); ?><?php else : ?>AI編集部は有料送信の直前に安全側の最大見積を確認し、今月のAI予算を超える可能性がある場合は送信前に停止します。また、1件の処理が異常な金額にならないよう内部の安全停止線も自動管理します。外部AI事業者側の実際の料金・請求は各サービスの利用条件に従います。<?php endif; ?></p></details>
					<details><summary>Search ConsoleやAnalyticsがなくても使えますか？</summary><p>使えます。ただし、サイト全体の優先順位付けや新規記事の編集評価で使える判断材料は減ります。新規記事では、データがないことを「需要なし」とは扱わず「未知数・判断材料不足」と表示します。接続できる場合はGoogle検索・アクセスデータを追加の判断材料として使います。</p></details>
<details><summary>新しい記事も作れますか？</summary><p><?php if ( Commercial::is_free_code() ) : ?><?php echo esc_html( Admin_UI_Format::text( 'キーなしでタイトル案や構成を作れます。自分のAPIキーを登録して送信を承認すれば、AIで本文を書いて未公開下書きにできます。' ) ); ?><?php else : ?>記事テーマからタイトル案を確認し、下書き作業画面で構成を作成できます。<?php endif; ?></p></details>
					<details><summary>指定した時刻ぴったりに自動チェックされますか？</summary><p>指定時刻ぴったりではなく、指定時刻以降にWordPressが次に処理できるタイミングで確認します。通常は追加設定不要ですが、WordPressの定期実行が停止・制限されている環境では確認が必要です。</p></details>
					<details><summary>プラグインを停止すると公開記事は消えますか？</summary><p>公開記事は消えません。AI編集部の毎日の自動チェックや管理画面機能が停止します。削除・アンインストール時の保持方針は規約・プライバシーと技術資料で確認できます。</p></details>
					<?php foreach ( $this->editorial_understanding_faq_items() as $marr_eu_faq ) : ?><details><summary><?php echo esc_html( (string) $marr_eu_faq['question'] ); ?></summary><p><?php echo esc_html( (string) $marr_eu_faq['answer'] ); ?></p></details><?php endforeach; ?>
				</div>
			</section>



<?php if ( 'plans' === $view ) : ?>
			<section class="marr-panel marr-view-plans" id="marr-plans">
				<div class="marr-section-heading"><div><span class="marr-section-kicker">Free / Pro</span><h2><?php echo esc_html__( 'アップグレード', 'editorial-task-advisor' ); ?></h2></div><span class="marr-pill <?php echo esc_attr( (string) ( $commercial_state['tone'] ?? 'neutral' ) ); ?>"><?php echo esc_html( (string) ( $commercial_state['label'] ?? 'Free' ) ); ?></span></div>
				<p><strong><?php echo esc_html__( 'Freeでは、サイト分析と「今日のおすすめ」をそのまま使えます。', 'editorial-task-advisor' ); ?></strong> <?php echo esc_html( Admin_UI_Format::text( 'Freeの新規本文・リライトは自分のAPIキーで利用できます。Proにはカバー画像や段階的な編集作業が含まれます。公開はどちらも人が決めます。' ) ); ?></p>

				<div class="marr-plan-table-wrap" tabindex="0" role="region" aria-label="<?php echo esc_attr__( 'アップグレード', 'editorial-task-advisor' ); ?>"><table class="widefat striped marr-plan-comparison"><thead><tr><th><?php echo esc_html__( '機能', 'editorial-task-advisor' ); ?></th><th>Free</th><th>Pro</th></tr></thead><tbody>
				<?php foreach ( (array) ( $explainability['plan_preview']['comparison'] ?? array() ) as $row ) : ?>
					<tr><th scope="row"><?php echo esc_html( $this->plugin_ui_value( (string) ( $row['label'] ?? '' ) ) ); ?></th><td><?php echo ! empty( $row['free'] ) ? '✓' : '—'; ?></td><td><?php echo ! empty( $row['pro'] ) ? '✓' : '—'; ?></td></tr>
				<?php endforeach; ?>
				</tbody></table></div>
				<div class="marr-plan-grid marr-plan-day-comparison">
					<div class="marr-plan-card"><strong>Free</strong><p><?php echo esc_html( Admin_UI_Format::text( 'サイト分析と今日のおすすめを利用できます。自分のAPIキーを設定すれば、新規本文とリライトを1本ずつ作れます。' ) ); ?></p></div>
					<div class="marr-plan-card"><strong>Pro</strong><p><?php echo esc_html( Admin_UI_Format::text( 'Freeの機能に加え、構成と費用の確認、カバー画像、編集レビューなどを利用できます。' ) ); ?></p></div>
				</div>
				<div class="marr-plan-purchase-preview"><h3><?php echo esc_html__( '購入・ライセンス', 'editorial-task-advisor' ); ?></h3>
				<?php if ( $commercial_upgrade_url !== '' && 'free' === (string) ( $commercial_state['code'] ?? '' ) ) : ?>
				<p><?php echo esc_html__( '価格と購入条件はFreemiusの販売設定を正本として表示します。', 'editorial-task-advisor' ); ?></p>
				<?php if ( $commercial_checkout_notice !== '' ) : ?><p class="description"><?php echo esc_html( $commercial_checkout_notice ); ?></p><?php endif; ?>
				<p><a class="button button-primary" href="<?php echo esc_url( $commercial_upgrade_url ); ?>"><?php echo esc_html__( 'Freemiusの購入画面へ進む', 'editorial-task-advisor' ); ?></a></p>
				<?php elseif ( $commercial_account_url !== '' && in_array( (string) ( $commercial_state['code'] ?? '' ), array( 'pro', 'license_required' ), true ) ) : ?>
				<p><?php echo esc_html__( 'ライセンス、契約、請求情報はFreemiusのアカウント画面で管理します。', 'editorial-task-advisor' ); ?></p><p><a class="button button-primary" href="<?php echo esc_url( $commercial_account_url ); ?>"><?php echo esc_html__( 'ライセンス・契約を管理', 'editorial-task-advisor' ); ?></a></p>
				<?php else : ?>
				<p><strong><?php echo esc_html__( '現在の購入画面を確認できません。', 'editorial-task-advisor' ); ?></strong> <?php echo esc_html__( '古い価格を代わりに表示せず、Freemiusへの購入導線を一時停止しています。', 'editorial-task-advisor' ); ?></p><p class="description"><?php echo esc_html__( '販売時の価格・請求周期・税・通貨はFreemius Developer Dashboardを正本とし、プラグインへ二重にハードコードしません。', 'editorial-task-advisor' ); ?></p>
				<?php endif; ?>
				</div>
				<p class="description"><?php echo esc_html__( 'FreeからProへ移っても、原稿作成開始と公開・差し替えの最終判断を人間に残す安全境界は変わりません。', 'editorial-task-advisor' ); ?></p>
			</section>
<?php endif; ?>

			<section class="marr-panel marr-view-legal" id="marr-legal">
				<div class="marr-section-heading"><div><span class="marr-section-kicker"><?php echo esc_html__( '透明性', 'editorial-task-advisor' ); ?></span><h2><?php echo esc_html__( '規約・プライバシー', 'editorial-task-advisor' ); ?></h2></div></div>
				<p><?php echo esc_html__( 'AI編集部が外部サービスと通信する場面と、扱うデータの範囲をここで確認できます。利用していない連携や、人間が開始していない有料生成のために記事本文を外部へ送ることはありません。', 'editorial-task-advisor' ); ?></p>
				<details open><summary><?php echo esc_html__( '外部へ送る可能性があるもの', 'editorial-task-advisor' ); ?></summary><p><?php echo esc_html__( '下書き作業画面でAI支援を選び送信に同意すると、選んだ提供先に入力したテーマまたは対象記事のテキストを送信します。APIキーの中身やWordPress管理者パスワードを記事生成データとして送る設計ではありません。', 'editorial-task-advisor' ); ?></p></details>
				<details><summary><?php echo esc_html__( 'Googleから取得するもの', 'editorial-task-advisor' ); ?></summary><p><?php echo esc_html__( '接続した場合、Search Consoleの検索パフォーマンスとGoogle Analyticsのアクセス指標を読み取り専用で取得し、サイト運営の判断材料として使用します。AI編集部からGoogle側の検索順位やAnalyticsデータを書き換える機能はありません。', 'editorial-task-advisor' ); ?></p><p><a href="https://policies.google.com/terms" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Google 利用規約', 'editorial-task-advisor' ); ?></a> ／ <a href="https://policies.google.com/privacy" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Google プライバシーポリシー', 'editorial-task-advisor' ); ?></a></p></details>
				<details><summary><?php echo esc_html__( 'OpenAIへ送るものと公式情報', 'editorial-task-advisor' ); ?></summary><p><?php echo esc_html__( 'OpenAIを選んでAI支援を明示的に実行した場合、下書き作成のために入力内容を送ります。Freeのサイト分析・おすすめ表示だけを理由にOpenAIへ記事本文を送信しません。', 'editorial-task-advisor' ); ?></p><p><a href="https://openai.com/policies/services-agreement/" target="_blank" rel="noopener noreferrer">OpenAI Services Agreement</a> ／ <a href="https://openai.com/policies/privacy-policy/" target="_blank" rel="noopener noreferrer">OpenAI Privacy Policy</a> ／ <a href="https://developers.openai.com/api/docs/pricing" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'API料金', 'editorial-task-advisor' ); ?></a></p></details>
				<details><summary><?php echo esc_html( Admin_UI_Format::text( 'Gemini・Claudeへ送るものと公式情報' ) ); ?></summary><p><?php echo esc_html( Admin_UI_Format::text( '選んだ提供元に、送信前画面で示した内容だけを、あなたが同意した時に送ります。料金は提供元に確認してください。' ) ); ?></p><p><a href="https://ai.google.dev/gemini-api/terms" rel="noopener noreferrer">Gemini API Terms</a> / <a href="https://policies.google.com/privacy" rel="noopener noreferrer">Google Privacy</a> / <a href="https://www.anthropic.com/legal/commercial-terms" rel="noopener noreferrer">Anthropic Commercial Terms</a> / <a href="https://www.anthropic.com/legal/privacy" rel="noopener noreferrer">Anthropic Privacy</a></p></details>
				<details><summary><?php echo esc_html__( '欧州中央銀行（ECB）の参考為替レート', 'editorial-task-advisor' ); ?></summary><p><?php echo ( Commercial::is_free_code() ? esc_html( Admin_UI_Format::text( 'ECBの参考レート取得は初期状態でオフです。明示的にオンにした場合だけ取得し、日本円の参考表示に使います。' ) ) : esc_html__( '基本設定で管理者が明示的にONにした場合だけ、ECB Data Portalの公開APIからUSD/JPYの参考為替レートを取得します。初期状態はOFFです。取得値は日本円表示の参考換算に使い、AI費用の安全判定そのものはUSDで行います。', 'editorial-task-advisor' ) ); ?></p><p><a href="https://data.ecb.europa.eu/help/api/overview" target="_blank" rel="noopener noreferrer">ECB Data Portal API</a> ／ <a href="https://www.ecb.europa.eu/services/data-protection/privacy-statements/html/index.en.html" target="_blank" rel="noopener noreferrer">ECB Data Protection</a></p></details>
				<details><summary><?php echo esc_html__( 'Freemiusとの通信・ライセンス管理', 'editorial-task-advisor' ); ?></summary><p><?php echo esc_html__( '販売版では、Free版の任意の利用情報共有、Proのライセンス認証、アカウント管理、購入・更新配布にFreemius WordPress SDKを利用します。Free版の同意画面では、サイトURL・WordPress環境・製品利用に関する情報などFreemiusが画面上で示す項目の共有をスキップできます。スキップしてもFree機能は利用できます。Proでは有効な利用権の確認とアップデート配布のためFreemiusとの通信が必要です。', 'editorial-task-advisor' ); ?></p><p><a href="https://freemius.com/privacy/" target="_blank" rel="noopener noreferrer">Freemius Privacy Policy</a> ／ <a href="https://freemius.com/terms/" target="_blank" rel="noopener noreferrer">Freemius Terms</a></p></details>
				<details><summary><?php echo esc_html__( 'プラグインを削除した時のデータ', 'editorial-task-advisor' ); ?></summary><p><?php echo esc_html__( '現在版は、誤って運営履歴や復旧情報を失わないよう、プラグインを削除しただけではAI編集部の設定・履歴・専用テーブルを自動削除しません。公開記事も削除しません。', 'editorial-task-advisor' ); ?></p></details>
				<details><summary><?php echo esc_html__( 'このプラグインの開発者への診断送信', 'editorial-task-advisor' ); ?></summary><p><?php echo esc_html__( '管理者が不具合を報告すると、diagnostics.aieditorialdesk.com にプラグインの版、接続状態、安全設定と、管理者が追加したメモや画像を送ります。自動で作成する診断情報には記事本文や認証情報を含めません。受付番号が返り、診断本文は暗号化して保存し、初期設定では90日を過ぎると削除処理の対象になります。', 'editorial-task-advisor' ); ?></p><p><?php echo esc_html__( '有効な送信元登録がない場合、報告時にランダムなインストールID、プラグインと通信方式のバージョン、送信への同意を診断サービスに登録します。サービスがIDまたは署名を拒否した場合に限り、その操作内で再登録し、同じ報告を1回だけ再送します。', 'editorial-task-advisor' ); ?></p><p><?php echo esc_html__( '管理者が受付状況を確認すると、保存済みの受付番号と登録情報を使って署名付きの照会を送ります。診断情報、症状メモ、添付画像は再送しません。', 'editorial-task-advisor' ); ?></p><p><?php echo esc_html__( '製品改善のための利用状況の集計と外部共有は、どちらも初期設定ではオフです。それぞれ別に管理者の同意が必要です。', 'editorial-task-advisor' ); ?></p></details>
			</section>

			<section class="marr-view-advanced marr-status-section" id="marr-operation-status">
				<div class="marr-section-heading"><div><span class="marr-section-kicker">まず見る</span><h2>今日の運転状態</h2></div><span class="marr-pill neutral">作業の進み具合</span></div>
				<div class="marr-status-grid marr-status-grid-core">
					<?php $active_is_new = $active_readable && (string) ( $active['execution_type'] ?? 'remake' ) === 'new_article'; $active_detail = $active_readable ? ( $active_is_new ? '指定タイトル: ' . (string) $active['input_title'] : '記事ID ' . (int) $active['source_post_id'] ) : ( $active ? '閲覧権限のない記事' : '進行中のAI処理はありません。' ); $this->status_card( '現在の処理', $active_readable ? self::friendly_stage_label( (string) $active['stage'] ) : ( $active ? '処理中' : '待機中' ), $active ? 'neutral' : 'good', $active_detail, $active_is_new ); ?>
					<?php $this->status_card( '毎日の自動チェック', $settings['enabled'] ? 'ON' : 'OFF', $settings['enabled'] ? 'good' : 'neutral', $settings['enabled'] ? '設定した時刻以降に、サイトを確認して今日のおすすめタスクを更新します。' : '必要な時に手動でおすすめを更新する状態です。' ); ?>
					<?php if ( Commercial::premium_code_present() ) : ?><?php $this->status_card( '確認待ち', $pending_read_ok ? (int) $pending_status['active'] . '/' . (int) $settings['pending_cap'] : '件数不明', ! $pending_read_ok || $pending_full ? 'bad' : 'good', $pending_read_ok ? ( ! empty( $pending_status['stale'] ) ? '古い記録 ' . (int) $pending_status['stale'] . '件は上限から除外。' : '上限に達すると新しい生成を停止します。' ) : Selector::PENDING_READ_ERROR_MESSAGE ); ?><?php endif; ?>
				</div>
			</section>

			<section class="marr-view-advanced marr-status-section marr-detail-only" id="marr-safety-status">
				<div class="marr-section-heading"><div><span class="marr-section-kicker">必要な時に見る</span><h2>安全・利用状況</h2></div><span class="marr-pill neutral">料金と定期実行</span></div>
				<div class="marr-status-grid marr-status-grid-core">
					<?php $scheduler_value = 'healthy' === $scheduler_state ? '正常' : ( 'stale' === $scheduler_state ? '停止疑い' : ( 'degraded' === $scheduler_state ? 'エラー連続' : ( 'invalid' === $scheduler_state ? '要確認' : '未確認' ) ) ); $scheduler_tone = 'healthy' === $scheduler_state ? 'good' : ( in_array( $scheduler_state, array( 'stale', 'degraded', 'invalid' ), true ) ? 'bad' : 'neutral' ); $this->status_card( '定期実行', $scheduler_value, $scheduler_tone, (string) ( $scheduler_health['detail'] ?? '' ) ); ?>
				</div>
			</section>

			<?php
			$decision_mode = Settings::managed_decision_state( $settings ) ? 'AI編集部が自動管理' : 'Google未接続・手動運転';
			?>
			<?php $content_count_line = Admin_UI_Format::text( '確認済み公開記事: {posts} / 固定ページ: {pages} / 合計: {total}', array( 'posts'=>Admin_UI_Format::count( (int) ( $content_counts['posts'] ?? 0 ), 'post' ), 'pages'=>Admin_UI_Format::count( (int) ( $content_counts['pages'] ?? 0 ), 'page' ), 'total'=>Admin_UI_Format::count( (int) ( $content_counts['total'] ?? 0 ), 'record' ) ) ); ?>
			<div class="marr-meta-strip marr-view-advanced marr-detail-only" aria-label="補助ステータス">
				<span><strong>サイト内容</strong> <?php echo esc_html( class_exists( __NAMESPACE__ . '\\Admin_Diagnostic_Localization' ) ? Admin_Diagnostic_Localization::system_text( $content_count_line, 'Site content checked' ) : $content_count_line ); ?></span>
				<span><strong>Google検索データ</strong> <?php echo esc_html( class_exists( __NAMESPACE__ . '\\Admin_Diagnostic_Localization' ) ? Admin_Diagnostic_Localization::system_text( $gsc_ready_label, 'See Google Search data status' ) : $gsc_ready_label ); ?></span>
				<span><strong>サイト改善</strong> <?php echo esc_html( class_exists( __NAMESPACE__ . '\\Admin_Diagnostic_Localization' ) ? Admin_Diagnostic_Localization::system_text( $decision_mode, 'Managed by Editorial Task Advisor' ) : $decision_mode ); ?></span>
			</div>

			<?php $this->site_status_view( $site_report, $working_count, $review_waiting_count ); ?>

			<?php $marr_today_summary_first = ! $active && ( empty( $daily_brief ) || 'none' === $daily_action ); ?>
			<?php $free_first_analysis = Commercial::is_free_code() && ! $active && empty( $decision_freshness['fresh'] )
				&& '' === trim( (string) ( $settings['gsc_site_url'] ?? '' ) )
				&& '' === trim( (string) ( $settings['ga4_property_id'] ?? '' ) ); ?>
			<section class="marr-panel marr-today marr-dashboard-only marr-daily-editor" id="marr-today">
				<div class="marr-section-heading marr-today-heading">
					<div><span class="marr-section-kicker"><?php echo esc_html__( '今日の運営', 'editorial-task-advisor' ); ?></span><h2><?php echo esc_html__( '今日のおすすめタスク', 'editorial-task-advisor' ); ?></h2></div>
					<?php if ( $marr_today_summary_first && ! $free_first_analysis ) : ?>
					<div class="marr-today-refresh"><?php $this->action_form( 'refresh_decisions', __( 'おすすめを更新', 'editorial-task-advisor' ), 'secondary', array( 'marr_return_view' => 'dashboard' ) ); ?><p class="description"><?php echo esc_html__( '分析とおすすめを更新します。', 'editorial-task-advisor' ); ?></p></div>
					<?php endif; ?>
				</div>
				<?php if ( $free_first_analysis ) :
					$free_first_counts = wp_count_posts( 'post' );
					$free_first_has_posts = ! empty( $free_first_counts->publish );
					?>
					<div class="marr-daily-decision" data-marr-free-first-analysis>
						<strong><?php echo esc_html__( '公開記事だけで分析を始められます', 'editorial-task-advisor' ); ?></strong>
						<p><?php echo esc_html( $free_first_has_posts
							? __( 'Google連携やAIキーは不要です。公開記事を読み取って、次に取り組む編集作業を提案します。記事は変更しません。', 'editorial-task-advisor' )
							: __( '分析に使える公開記事がありません。WordPressで記事を公開したら、この画面に戻って分析できます。Google連携やAIキーは不要です。', 'editorial-task-advisor' ) ); ?></p>
						<?php if ( $free_first_has_posts ) : ?>
							<?php $this->action_form( 'refresh_decisions', __( '公開記事を分析する', 'editorial-task-advisor' ), 'primary', array( 'marr_return_view' => 'dashboard', 'marr_return_anchor' => 'marr-today' ) ); ?>
						<?php elseif ( current_user_can( 'edit_posts' ) ) : ?>
							<a class="button button-primary" href="<?php echo esc_url( admin_url( 'post-new.php' ) ); ?>"><?php echo esc_html__( 'WordPressで記事を作成', 'editorial-task-advisor' ); ?></a>
						<?php endif; ?>
					</div>
				<?php endif; ?>
				<?php if ( ! $marr_today_summary_first ) : ?><?php $this->today_scope_summary( $settings, $budget_read_ok, $home_cost, $home_cap, $local_analysis ); ?><?php endif; ?>
				<?php
				$daily_scope = isset( $daily_brief['scope'] ) && is_array( $daily_brief['scope'] ) ? $daily_brief['scope'] : array();
				$scope_post_count = max( 0, (int) ( $daily_scope['post_count'] ?? $decision_status['post_count'] ?? $content_counts['posts'] ?? 0 ) );
				$scope_fresh = ! empty( $decision_freshness['fresh'] );
				$existing_daily_selected = in_array( $daily_action, array( 'rewrite', 'existing_review' ), true );
				?>
				<?php if ( $active ) : ?>
					<?php if ( $active_readable ) : ?>
					<div class="marr-daily-decision marr-daily-decision-running"><strong>現在、今日のタスクを進めています</strong><p><?php echo esc_html( self::friendly_stage_label( (string) $active['stage'] ) ); ?>。 <small>処理ID: <?php echo (int) $active['id']; ?></small>完了するとリライト原稿として戻します。</p><?php if ( (float) ( $active['estimated_cost_usd'] ?? 0 ) > 0 ) : ?><p class="marr-current-cost"><strong>現在の上限判定用見積：</strong>約¥<?php echo esc_html( number_format( (float) $active['estimated_cost_usd'] * $jpy_rate ) ); ?>（$<?php echo esc_html( number_format( (float) $active['estimated_cost_usd'], 4 ) ); ?>）</p><?php endif; ?></div>
					<?php else : ?><div class="marr-daily-decision marr-daily-decision-running"><strong><?php echo esc_html__( '閲覧権限のない記事', 'editorial-task-advisor' ); ?></strong></div><?php endif; ?>
				<?php elseif ( empty( $daily_brief ) ) : ?>
					<div class="marr-daily-decision marr-daily-decision-wait"><strong>今日のおすすめタスクはまだ作られていません</strong><p>公開記事とサイト内の情報から優先作業を提案します。Googleを接続している場合は、検索・アクセス実績も判断に使います。</p><a class="button" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'guide' ), admin_url( 'admin.php' ) ) ); ?>">判断の仕組みを見る</a></div>
				<?php elseif ( 'rewrite' === (string) ( $daily_brief['action'] ?? '' ) ) : ?>
					<div class="marr-daily-decision marr-daily-decision-rewrite marr-daily-split">
						<strong><?php echo $daily_run && in_array( (string) $daily_run['status'], array( 'completed' ), true ) ? esc_html__( 'おすすめした記事のリライト原稿ができています', 'editorial-task-advisor' ) : esc_html__( '今日はこの記事のリライトを最優先でおすすめします', 'editorial-task-advisor' ); ?></strong>
						<details class="marr-inline-help marr-rewrite-definition"><summary><?php echo esc_html__( 'リライトとは？', 'editorial-task-advisor' ); ?></summary><p><?php echo esc_html__( '文章の一部を直すだけではありません。検索・アクセスデータ、最新情報、サイト内の記事を確認し、必要に応じて構成・本文・SEO情報・内部リンクなども見直します。', 'editorial-task-advisor' ); ?></p></details>
						<h3><?php echo wp_kses( $this->user_content_html( (string) ( $daily_brief['post_title'] ?? '' ) ), self::USER_CONTENT_ALLOWED_HTML ); ?></h3><small class="marr-post-id">記事ID: <?php echo (int) ( $daily_brief['post_id'] ?? 0 ); ?></small>
						<?php $daily_decision_row = $this->decision_row_for_post( (int) ( $daily_brief['post_id'] ?? 0 ) ); if ( ! empty( $daily_decision_row ) ) { $this->recommendation_evidence_details( $daily_decision_row, '詳しい判断材料を見る' ); } ?>
						<div class="marr-daily-actions">
						<?php if ( $daily_run && (int) ( $daily_run['draft_post_id'] ?? 0 ) > 0 ) : $daily_draft_id=(int)$daily_run['draft_post_id']; ?>
							<a class="button button-primary" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'compare', 'marr_draft_id'=>$daily_draft_id ), admin_url( 'admin.php' ) ) ); ?>">リライト原稿を確認</a>
							<a class="button" href="<?php echo esc_url( get_edit_post_link( $daily_draft_id ) ); ?>">リライト原稿を編集</a>
						<?php elseif ( $daily_run ) : ?>
							<a class="button" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'logs' ), admin_url( 'admin.php' ) ) ); ?>">進行状況を見る</a>
<?php else : ?>
							<a class="button button-primary" href="<?php echo esc_url( get_edit_post_link( (int) ( $daily_brief['post_id'] ?? 0 ) ) ); ?>">WordPressで記事を確認</a>
<a class="button" href="<?php echo esc_url( add_query_arg( array( 'page' => 'eta-free-draft', 'source' => (int) $daily_brief['post_id'] ), admin_url( 'edit.php' ) ) ); ?>"><?php echo esc_html__( 'Draft workspace', 'editorial-task-advisor' ); ?></a>
						<?php endif; ?>
						</div>
					</div>
				<?php elseif ( 'existing_review' === (string) ( $daily_brief['action'] ?? '' ) ) : ?>
					<div class="marr-daily-decision marr-daily-decision-review marr-daily-split">
						<?php $daily_review_action = (string) ( $daily_brief['decision_action'] ?? '' );
						$daily_review_heading = 'consolidate' === $daily_review_action
							? '今日はこの記事を含む記事統合の検討を最優先でおすすめします'
							: ( in_array( $daily_review_action, array( 'review_freshness', 'review_high_value' ), true ) ? '今日はこの記事の確認を最優先でおすすめします' : '今日はこの記事の改善を最優先でおすすめします' ); ?>
						<strong><?php echo esc_html( $daily_review_heading ); ?></strong>
						<?php if ( in_array( $daily_review_action, array( 'rewrite', 'improve_ux', 'improve_revenue' ), true ) ) : ?><details class="marr-inline-help marr-rewrite-definition"><summary><?php echo esc_html__( 'リライトとは？', 'editorial-task-advisor' ); ?></summary><p><?php echo esc_html__( '文章の一部を直すだけではありません。検索・アクセスデータ、最新情報、サイト内の記事を確認し、必要に応じて構成・本文・SEO情報・内部リンクなども見直します。', 'editorial-task-advisor' ); ?></p></details><?php endif; ?>
						<h3><?php echo wp_kses( $this->user_content_html( (string) ( $daily_brief['post_title'] ?? '' ) ), self::USER_CONTENT_ALLOWED_HTML ); ?></h3><small class="marr-post-id">記事ID: <?php echo (int) ( $daily_brief['post_id'] ?? 0 ); ?></small>
						<?php $daily_decision_row = $this->decision_row_for_post( (int) ( $daily_brief['post_id'] ?? 0 ) ); if ( ! empty( $daily_decision_row ) ) { $this->recommendation_evidence_details( $daily_decision_row, '詳しい判断材料を見る' ); } ?>
						<div class="marr-daily-actions"><a class="button button-primary" href="<?php echo esc_url( get_edit_post_link( (int) ( $daily_brief['post_id'] ?? 0 ) ) ); ?>">WordPressで記事を確認</a></div>
					</div>
				<?php elseif ( 'new_article_proposal' === (string) ( $daily_brief['action'] ?? '' ) ) : ?>
					<div class="marr-daily-decision marr-daily-decision-new">
						<strong>今日はこの新しい記事テーマを最優先で提案します</strong>
						<h3><?php echo wp_kses( $this->user_content_html( (string) ( $daily_brief['query_text'] ?? '' ) ), self::USER_CONTENT_ALLOWED_HTML ); ?></h3>
						<p><?php echo esc_html( (string) ( $daily_brief['summary'] ?? '' ) ); ?></p>
<div class="marr-daily-actions"><a class="button button-primary" href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE, 'marr_view' => 'new', 'marr_topic' => $daily_brief['query_text'] ?? '' ), admin_url( 'admin.php' ) ) ); ?>">タイトル案を見る</a></div>
					</div>
				<?php elseif ( 'data_unavailable' === $daily_action ) : $no_published_posts = 'marr_no_corpus' === (string) ( $daily_brief['error_code'] ?? '' ); ?>
					<div class="marr-daily-decision marr-daily-decision-wait" role="status">
						<strong><?php echo esc_html( $no_published_posts ? __( '公開記事がまだありません', 'editorial-task-advisor' ) : __( 'おすすめの判断に必要な確認があります', 'editorial-task-advisor' ) ); ?></strong>
						<p><?php echo esc_html( $no_published_posts ? __( '公開記事を追加し、記事データを更新すると、サイト内の情報からおすすめを確認できます。', 'editorial-task-advisor' ) : __( '現在の状態を確認できないため、今日のおすすめタスクを確定していません。', 'editorial-task-advisor' ) ); ?></p>
						<?php if ( $no_published_posts && current_user_can( 'edit_posts' ) ) : ?><p><a class="button button-primary" href="<?php echo esc_url( admin_url( 'post-new.php' ) ); ?>"><?php echo esc_html__( 'WordPressで記事を作成', 'editorial-task-advisor' ); ?></a></p><?php endif; ?>
						<div class="marr-button-row"><?php $this->action_form( 'refresh_decisions', __( '今日のおすすめタスクを更新', 'editorial-task-advisor' ), 'primary', array( 'marr_return_view' => 'dashboard' ) ); ?><a class="button" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'advanced' ), admin_url( 'admin.php' ) ) . '#marr-maintenance' ); ?>"><?php echo esc_html__( '技術情報を確認', 'editorial-task-advisor' ); ?></a></div>
					</div>
				<?php elseif ( 'none' === (string) ( $daily_brief['action'] ?? '' ) ) : ?>
					<div class="marr-daily-decision marr-daily-decision-none"><strong>今日は何もしないことをおすすめします</strong><p><?php echo esc_html( (string) ( $daily_brief['summary'] ?? '' ) ); ?></p><small><?php echo esc_html( $local_analysis ? __( '確認できたサイト内の情報では、今すぐ優先する作業がありません。Google検索の需要は未評価です。', 'editorial-task-advisor' ) : __( '既存記事側にも新規テーマ側にも十分な優先候補がない時だけ選びます。', 'editorial-task-advisor' ) ); ?></small><?php if ( empty( $settings['enabled'] ) ) : ?><p class="marr-decision-note"><?php echo wp_kses_post( Admin_UI_Format::html( '<strong>毎日の自動チェックがOFFだからではありません。</strong> チェック方法とは別に、サイト全体のデータから判断しています。' ) ); ?></p><?php endif; ?></div>
				<?php else : ?>
					<div class="marr-daily-decision marr-daily-decision-wait"><strong><?php echo esc_html__( '設定とデータの状態を確認してください', 'editorial-task-advisor' ); ?></strong><p><?php echo esc_html( (string) ( $daily_brief['summary'] ?? '' ) ); ?></p><a class="button button-primary" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'setup' ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( 'セットアップを確認', 'editorial-task-advisor' ); ?></a></div>
				<?php endif; ?>


				<?php if ( $marr_today_summary_first ) : ?><?php $this->today_scope_summary( $settings, $budget_read_ok, $home_cost, $home_cap, $local_analysis ); ?><?php endif; ?>

				<?php if ( ! $active && ! empty( $blocking_failures ) ) : ?>
					<div class="marr-daily-decision marr-daily-decision-blocked"><strong><?php echo esc_html( Commercial::is_free_code() ? __( 'おすすめの更新に必要な確認があります', 'editorial-task-advisor' ) : __( 'このタスクを生成する前に直す項目があります', 'editorial-task-advisor' ) ); ?></strong><p><?php echo esc_html( $this->plugin_ui_value( $generation_blocked_copy ) ); ?></p><div class="marr-fix-list"><?php foreach ( array_slice( $blocking_failures, 0, 4 ) as $failure ) : $failure_code = (string) ( $failure['code'] ?? '' ); $fix = $this->preflight_fix_target( $failure_code ); $failure_label = class_exists( __NAMESPACE__ . '\\Admin_Diagnostic_Localization' ) ? Admin_Diagnostic_Localization::check_label( $failure_code, (string) ( $failure['label'] ?? '要確認' ) ) : (string) ( $failure['label'] ?? '要確認' ); $failure_detail = class_exists( __NAMESPACE__ . '\\Admin_Diagnostic_Localization' ) ? Admin_Diagnostic_Localization::check_detail( $failure_code, false, (string) ( $failure['detail'] ?? '' ) ) : (string) ( $failure['detail'] ?? '' ); ?><div><span><b><?php echo esc_html( $failure_label ); ?></b><small><?php echo esc_html( $failure_detail ); ?></small></span><a class="button button-small" href="<?php echo esc_url( $fix['url'] ); ?>"><?php echo esc_html( $this->plugin_ui_value( (string) $fix['label'] ) ); ?> →</a></div><?php endforeach; ?></div></div>
				<?php elseif ( ! $active && $pending_full ) : ?>
					<div class="marr-daily-decision marr-daily-decision-review"><strong>先にレビュー待ちの原稿を見てください</strong><p>レビュー待ち上限に達しているため、次の生成は止めています。</p><a class="button button-primary" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'review' ), admin_url( 'admin.php' ) ) ); ?>">レビュー待ちを見る</a></div>
				<?php endif; ?>

				<details class="marr-daily-rationale">
					<summary>AI編集部は何を比べた？</summary>
					<div class="marr-daily-rationale-body">
						<div class="marr-decision-scope">
							<div><strong>Search Console</strong><span><?php echo trim( (string) ( $settings['gsc_site_url'] ?? '' ) ) === '' ? '未設定' : ( $scope_fresh ? '最新データを自動取得して使用' : '更新待ち' ); ?></span></div>
							<div><strong>Google Analytics</strong><span><?php echo trim( (string) ( $settings['ga4_property_id'] ?? '' ) ) === '' ? '未設定' : ( $scope_fresh ? '最新データを自動取得して使用' : '更新待ち' ); ?></span></div>
							<div><strong>公開記事</strong><span><?php echo esc_html( Admin_UI_Format::text( '比較した公開記事: {articles}', array( 'articles'=>Admin_UI_Format::count( $scope_post_count, 'article' ) ) ) ); ?></span></div>
						</div>
						<p class="marr-decision-scope-note"><?php echo wp_kses_post( Admin_UI_Format::html( '検索実績、アクセス状況、記事の内容・古さ・他記事との重なりを<strong>サイト全体の中で照らし合わせて</strong>優先度を決めています。Search ConsoleとAnalyticsは定期実行時に必要な最新データを自動取得します。' ) ); ?></p>
						<div class="marr-decision-choices" aria-label="AI編集部が比較する3つの選択肢">
							<div class="<?php echo $existing_daily_selected ? 'is-selected' : ''; ?>"><span>1</span><strong>既存記事をリライト</strong><small><?php echo $existing_daily_selected ? 'おすすめタスク' : '比較候補'; ?></small></div>
							<div class="<?php echo 'new_article_proposal' === $daily_action ? 'is-selected' : ''; ?>"><span>2</span><strong>新規記事を作る</strong><small><?php echo 'new_article_proposal' === $daily_action ? 'おすすめタスク' : '比較候補'; ?></small></div>
							<div class="<?php echo 'none' === $daily_action ? 'is-selected' : ''; ?>"><span>3</span><strong>今日は何もしない</strong><small><?php echo 'none' === $daily_action ? 'おすすめタスク' : '比較候補'; ?></small></div>
						</div>
						<p class="marr-decision-independence"><?php echo wp_kses_post( Admin_UI_Format::html( '<strong>おすすめ判断と毎日の自動チェックは別です。</strong> OFFでも必要な時に手動でおすすめを更新できます。ONにすると毎日自動でおすすめを更新します。<strong>どちらの場合も原稿作成は自動で始めません。</strong>' ) ); ?></p>
					</div>
				</details>
				<details class="marr-inline-help marr-today-help"><summary>「ほぼ自動」の範囲を見る</summary><p>検索・アクセス・公開記事全体の確認、今日の優先作業の判断、理由と判断材料の提示までをほぼ自動AI編集部が行います。リライト・新規記事の原稿作成開始と、公開・差し替えは必ずあなたが判断します。</p><p><a href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'guide' ), admin_url( 'admin.php' ) ) ); ?>">判断の仕組みを詳しく見る</a></p></details>
				<p class="description">原稿を作るか、完成原稿を採用するか、公開・差し替えるかは人間が決めます。</p>
			</section>




			<?php if ( $this->should_show_last_notice( $last ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $last['type'] === 'error' ? 'error' : 'success' ); ?> inline marr-detail-only"><p><?php echo esc_html( $last['message'] ); ?>（<?php echo esc_html( $last['created_at'] ); ?> UTC）</p></div>
			<?php endif; ?>

			<section class="marr-panel marr-view-guide marr-daily-schedule" id="marr-daily-schedule">
				<div class="marr-section-heading"><div><span class="marr-section-kicker">毎日の運営イメージ</span><h2>AI編集部を使うと、1日のサイト運営はどうなる？</h2></div><span class="marr-pill neutral"><?php echo ! empty( $settings['enabled'] ) ? '自動チェックON' : '手動チェック'; ?></span></div>
				<p><?php echo wp_kses_post( Admin_UI_Format::html( '役割を分けると単純です。<strong>AI編集部は調べて判断し、今日のおすすめタスクを出す。あなたは原稿を作るか決め、最後に公開する。</strong> この流れを「自動運営 → 今日」に集約しています。' ) ); ?></p>
				<div class="marr-day-flow">
					<div><strong>1. AI編集部</strong><span>最新データと全記事を確認</span><small>Search Console・Google Analyticsの必要な最新データを自動取得し、公開記事全体とサイト内部の状態を確認します。</small><em>公開記事は変更しません</em></div>
					<div><strong>2. AI編集部</strong><span>今日のタスクを1つ提案</span><small>「既存記事をリライトする」「新規記事を作る」「今日は何もしない」を、Search Console・Analytics・全記事の関係から比較して、その日の最優先タスクを1つ提案します。</small><em>この判断自体はOpenAI文章生成を使いません</em></div>
					<div><strong>3. あなた</strong><span>おすすめを確認して、作るか決める</span><small>リライトなら記事と理由を確認し、必要だと思えば「リライト内容を確認」を開きます。新規記事も同様に、作ると決めた時だけ開始します。</small><em>提案だけではAI生成料金は発生しません</em></div>
					<?php if ( Commercial::is_free_code() ) : ?>
					<div><strong>4. AI編集部</strong><span><?php echo esc_html( Admin_UI_Format::text( 'ローカルでは構成案とリライト計画を作れます。AI送信に同意すると、別の未公開下書きに文章が保存されます。この送信ではWeb調査、画像生成、SEO項目の保存、公開記事の更新は行いません。' ) ); ?></span></div>
					<?php else : ?>
					<div><strong>4. AI編集部</strong><span>開始後の原稿作成をまとめて進める</span><small>あなたが開始した後は、Web調査、本文、SEO情報、内部リンク、カバー画像などを安全条件の範囲で進め、確認用原稿を用意します。</small><em>ここから有料AI処理が発生する場合があります</em></div>
					<?php endif; ?>
					<div><strong>5. あなた</strong><span>完成した原稿を確認して公開</span><small>既存記事も新規記事も、最後は内容を確認して人間が公開・差し替えします。「今日は作業しない」なら通常は何もしなくて構いません。</small><em>公開判断は人間</em></div>
				</div>
				<p class="description">つまり、毎日の自動チェックをONにした日常作業は「今日を見る → 作る価値がある時だけ開始する」が基本です。AI編集部は提案の段階では原稿を作りません。</p>
			</section>

			<?php $this->explainability_panel( $explainability ); ?>


			<?php if ( 'compare' === $view ) { $this->compare_work_copy_panel(); } ?>


			<?php $technical_attention_required = ! empty( $blocking_failures ) || $has_run_attention || 'healthy' !== $scheduler_state || ( ! Commercial::is_free_code() && ! $font_ready ) || empty( $swell_status['ok'] ); ?>
			<section class="marr-panel marr-view-advanced marr-technical-intro" id="marr-technical-overview">
				<div class="marr-section-heading"><div><span class="marr-section-kicker">必要な時だけ</span><h2>技術情報と問題解決</h2></div><span class="marr-pill <?php echo ! $technical_attention_required ? 'good' : 'bad'; ?>"><?php echo ! $technical_attention_required ? '現在問題なし' : '確認が必要'; ?></span></div>
				<?php if ( Commercial::is_free_code() ) : ?>
				<p><?php echo esc_html( Admin_UI_Format::text( '定期実行の状態' ) ); ?> / <?php echo esc_html( Admin_UI_Format::text( '不具合の報告' ) ); ?></p>
				<?php else : ?>
				<p>普段はこの画面を見る必要はありません。問題がある時だけ、該当項目を開いて解決方法を確認してください。テーマ、定期確認、カバー画像、接続テストなどの詳しい情報をここにまとめています。</p>
				<?php endif; ?>
				<?php if ( $has_run_attention ) : $marr_attention_ids = (array) ( $run_attention['run_ids'] ?? array() ); $marr_attention_id = ! empty( $marr_attention_ids ) ? (int) $marr_attention_ids[0] : 0; $marr_attention_url = add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'logs' ), admin_url( 'admin.php' ) ) . ( $marr_attention_id > 0 ? '#marr-run-' . $marr_attention_id : '' ); ?><div class="notice notice-warning inline marr-run-attention"><p><strong><?php echo esc_html( class_exists( __NAMESPACE__ . '\\Admin_Diagnostic_Localization' ) ? Admin_Diagnostic_Localization::system_text( (string) ( $run_attention['detail'] ?? '停止中の処理があります。' ) ) : (string) ( $run_attention['detail'] ?? '停止中の処理があります。' ) ); ?></strong> <a href="<?php echo esc_url( $marr_attention_url ); ?>">履歴で解決する →</a> <span class="marr-support-direct-separator">／</span> <a href="#marr-support-diagnostics"><?php echo esc_html__( 'この問題を開発者に報告', 'editorial-task-advisor' ); ?> →</a></p></div><?php endif; ?>
				<?php if ( ! $has_run_attention && ! empty( $blocking_failures ) ) : ?><p class="marr-support-direct-link"><a class="button" href="#marr-support-diagnostics"><?php echo esc_html__( 'この問題を開発者に報告', 'editorial-task-advisor' ); ?></a></p><?php endif; ?>
			</section>

			<?php if ( 'advanced' === $view ) :
				\MARR\Rebuild\Feedback\UsageFeedback::render_controls();
				$diagnostic_text = Diagnostics::text();
				$support_state = Support_Diagnostics::summary();
				$support_attention_required = $technical_attention_required;
			?>
			<details class="marr-panel marr-fold marr-view-advanced marr-support-diagnostics<?php echo $support_attention_required ? ' is-attention' : ''; ?>" id="marr-support-diagnostics" <?php echo $support_attention_required ? 'open' : ''; ?>>
				<summary><strong><?php echo esc_html__( '不具合の報告', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html( $support_attention_required ? __( 'この問題を報告できます', 'editorial-task-advisor' ) : __( '必要な時だけ', 'editorial-task-advisor' ) ); ?></span></summary>
				<div class="marr-fold-body">
					<div class="marr-support-intro">
						<h2><?php echo esc_html__( '不具合を開発者に報告', 'editorial-task-advisor' ); ?></h2>
						<p><?php echo esc_html__( '送信前に診断情報を確認し、必要なら症状メモや画像を追加できます。', 'editorial-task-advisor' ); ?></p><p><?php echo esc_html__( '有効な送信元登録がない場合、報告時にランダムなインストールID、プラグインと通信方式のバージョン、送信への同意を診断サービスに登録します。サービスがIDまたは署名を拒否した場合に限り、その操作内で再登録し、同じ報告を1回だけ再送します。', 'editorial-task-advisor' ); ?></p>
					</div>
					<div class="marr-support-grid">
						<section class="marr-support-evidence" aria-labelledby="marr-support-evidence-title">
							<h3 id="marr-support-evidence-title"><?php echo esc_html__( '送る情報', 'editorial-task-advisor' ); ?></h3>
							<ul>
								<li><?php echo esc_html__( 'プラグイン、WordPress、PHPのバージョン', 'editorial-task-advisor' ); ?></li>
								<li><?php echo esc_html__( 'AI・Google・記事エディターなどの接続状態', 'editorial-task-advisor' ); ?></li>
								<li><?php echo esc_html__( '安全境界、エラー状態、未解決処理の有無', 'editorial-task-advisor' ); ?></li>
								<li><?php echo esc_html__( '任意で入力した短い症状メモ', 'editorial-task-advisor' ); ?></li>
								<li><?php echo esc_html__( '自分で選んだスクリーンショット', 'editorial-task-advisor' ); ?>（<span data-marr-support-screenshot-count>0枚</span>）</li>
							</ul>
							<h3><?php echo esc_html__( '送らない情報', 'editorial-task-advisor' ); ?></h3>
							<ul>
								<li><?php echo esc_html__( 'OpenAI APIキー、Googleトークン、秘密鍵', 'editorial-task-advisor' ); ?></li>
								<li><?php echo esc_html__( '記事本文、メールアドレス、WordPress管理者パスワード', 'editorial-task-advisor' ); ?></li>
							</ul>
							<div class="marr-support-copy">
								<p class="description"><?php echo esc_html__( 'メールやチャットなどで手動共有する場合は、同じ診断情報をコピーできます。', 'editorial-task-advisor' ); ?></p>
								<p><button type="button" class="button" data-marr-copy-diagnostics><?php echo esc_html__( '診断情報をコピー', 'editorial-task-advisor' ); ?></button> <span class="description" data-marr-copy-diagnostics-status aria-live="polite"></span></p>
							</div>
						</section>
						<section class="marr-support-action" aria-labelledby="marr-support-action-title">
							<h3 id="marr-support-action-title"><?php echo $support_attention_required ? esc_html__( 'この問題を開発者に報告', 'editorial-task-advisor' ) : esc_html__( '不具合を開発者に報告', 'editorial-task-advisor' ); ?></h3>
							<details class="marr-inline-help marr-support-payload marr-support-payload-primary"><summary><?php echo esc_html__( '実際に送る診断情報を見る', 'editorial-task-advisor' ); ?></summary><textarea aria-label="<?php echo esc_attr__( '実際に送る診断情報を見る', 'editorial-task-advisor' ); ?>" class="large-text code marr-diagnostics-text" rows="16" readonly data-marr-diagnostics><?php echo esc_textarea( $diagnostic_text ); ?></textarea></details>
							<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="marr-support-send-form">
								<input type="hidden" name="action" value="marr_send_support_diagnostics">
								<input type="hidden" name="marr_return_view" value="advanced">
								<input type="hidden" name="marr_return_anchor" value="marr-support-diagnostics">
								<?php wp_nonce_field( 'marr_send_support_diagnostics' ); ?>
								<label><strong><?php echo esc_html__( '症状を補足する（任意）', 'editorial-task-advisor' ); ?></strong><br><textarea name="marr_support_note" class="large-text" rows="4" placeholder="<?php echo esc_attr__( '例：このボタンを押すとエラーになりました。再現する操作が分かれば1〜2行で入力してください。', 'editorial-task-advisor' ); ?>"></textarea></label>
								<div class="marr-support-screenshot-field">
									<div><strong><?php echo esc_html__( 'スクリーンショットを添付する（任意）', 'editorial-task-advisor' ); ?></strong><span class="description"><?php echo esc_html__( 'PNG / JPEG / WebP、最大3枚、1枚2MBまで', 'editorial-task-advisor' ); ?></span></div>
									<div class="marr-support-dropzone" tabindex="0" data-marr-support-dropzone><input aria-label="<?php echo esc_attr__( 'サポートへ送る画像', 'editorial-task-advisor' ); ?>" type="file" name="marr_support_screenshots[]" accept=".png,.jpg,.jpeg,.webp,image/png,image/jpeg,image/webp" multiple aria-describedby="marr-support-screenshot-feedback" data-marr-support-screenshots data-aedfw-locale-native="browser-native"><p><strong><?php echo esc_html__( '画像を選択・ドロップ・貼り付け', 'editorial-task-advisor' ); ?></strong><br><span class="description"><?php echo esc_html__( 'ここに追加した画像だけを、送信ボタンを押した時に送ります。画面を自動撮影しません。', 'editorial-task-advisor' ); ?></span></p></div>
									<p id="marr-support-screenshot-feedback" class="description" role="status" aria-live="polite" data-marr-support-screenshot-status></p>
									<div class="marr-support-screenshot-preview" data-marr-support-screenshot-preview aria-live="polite"></div>
									<p class="marr-support-secret-warning"><strong><?php echo esc_html__( '送信前に画像を確認してください。', 'editorial-task-advisor' ); ?></strong> <?php echo esc_html__( 'APIキー、Application Password、メールアドレスなどの個人情報・秘密情報が写っている画像は削除してください。AI編集部は画像内の秘密情報を自動判定しません。', 'editorial-task-advisor' ); ?></p>
								</div>
								<p class="description"><?php echo esc_html__( '報告ボタンを押すと、今回の診断情報、入力したメモ、選んだ画像の送信に同意したことになります。製品改善のための利用状況の集計や外部共有は有効になりません。', 'editorial-task-advisor' ); ?></p>
								<p><button class="button button-primary"><?php echo $support_attention_required ? esc_html__( 'この問題を開発者に報告する', 'editorial-task-advisor' ) : esc_html__( '不具合を開発者に報告する', 'editorial-task-advisor' ); ?></button></p>
							</form>
							<?php if ( ! empty( $support_state['last_receipt_id'] ) ) : ?>
								<div class="marr-quiet-status"><strong><?php echo esc_html__( '直近の受付', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html( (string) $support_state['last_receipt_id'] ); ?> ／ <?php echo esc_html( $this->support_status_label( (string) $support_state['last_status'] ) ); ?></span></div>
								<?php if ( ! empty( $support_state['last_checked_at'] ) ) : ?><p class="description marr-support-checked"><?php echo esc_html__( '受付状況を診断サーバーへ確認済み', 'editorial-task-advisor' ); ?><?php echo class_exists( __NAMESPACE__ . '\\Admin_Diagnostic_Localization' ) && 'M j, Y g:i a' === Admin_Diagnostic_Localization::english_date_format() ? ': ' : '：'; ?><?php echo esc_html( get_date_from_gmt( (string) $support_state['last_checked_at'], class_exists( __NAMESPACE__ . '\\Admin_Diagnostic_Localization' ) ? Admin_Diagnostic_Localization::english_date_format() : 'Y年n月j日 G:i' ) ); ?></p><?php endif; ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="marr-inline">
									<input type="hidden" name="action" value="marr_check_support_diagnostics">
									<input type="hidden" name="marr_return_view" value="advanced">
									<input type="hidden" name="marr_return_anchor" value="marr-support-diagnostics">
									<?php wp_nonce_field( 'marr_check_support_diagnostics' ); ?>
									<p class="description"><?php echo esc_html__( '管理者が受付状況を確認すると、保存済みの受付番号と登録情報を使って署名付きの照会を送ります。診断情報、症状メモ、添付画像は再送しません。', 'editorial-task-advisor' ); ?></p>
									<button class="button"><?php echo esc_html__( '不具合報告の受付状況を確認', 'editorial-task-advisor' ); ?></button>
								</form>
							<?php endif; ?>
						</section>
					</div>
				</div>
			</details>
			<?php endif; ?>


			<?php if ( 'advanced' === $view ) { $this->importer_panel(); } ?>

			<div class="marr-columns marr-maintenance-group marr-view-advanced" id="marr-maintenance">
				<details class="marr-panel marr-fold">
					<summary><strong>接続・データを再確認</strong><span>問題がある時だけ</span></summary>
					<div class="marr-fold-body">
						<h2>接続・データの再確認</h2>
					<div class="marr-maintenance-actions">
						<div class="marr-maintenance-action"><div><strong>サイトの記事データを更新</strong><span>公開中の記事を読み直し、AI編集部が分析に使うサイト内データを更新します。公開記事や確認用原稿は変更しません。</span><small>サイト内の保存データを更新します ／ 有料AI生成なし</small></div><?php $this->action_form( 'sync_corpus', '記事データを更新', 'secondary', array( 'marr_return_view'=>'advanced', 'marr_return_anchor'=>'marr-maintenance' ) ); ?></div>
						<div class="marr-maintenance-action"><div><strong>今日のおすすめタスクを更新</strong><span>保存済みの検索・アクセス・サイト内部データを比較し、今日優先する作業を選び直します。</span><small>公開記事・確認用原稿は変更しません ／ 有料AI生成なし</small></div><?php $this->action_form( 'refresh_decisions', 'おすすめタスクを更新', 'secondary', array( 'marr_return_view'=>'advanced', 'marr_return_anchor'=>'marr-maintenance' ) ); ?></div>
						<div class="marr-maintenance-action"><div><strong>次に見直す記事を確認</strong><span>次のリライト候補を1件選ぶだけです。原稿作成の開始、費用予約、AI通信、記事変更は行いません。</span><small>完全な確認操作です ／ 何も変更しません</small></div><?php $this->action_form( 'dry_select', '次の候補を見る', 'secondary', array( 'marr_return_view'=>'advanced', 'marr_return_anchor'=>'marr-maintenance' ) ); ?></div>
						<?php if ( Commercial::premium_code_present() ) : ?>
						<div class="marr-maintenance-action"><div><strong>AI接続を確認</strong><span>設定したAIへ接続できるかだけを確認します。原稿や画像は生成しません。</span><small>外部通信あり ／ 有料の原稿・画像生成なし</small></div><?php $this->action_form( 'test_api', 'OpenAIへの接続を確認', 'secondary', array( 'marr_return_view'=>'advanced', 'marr_return_anchor'=>'marr-maintenance' ) ); ?></div>
						<?php endif; ?>
						<div class="marr-maintenance-action"><div><strong>Googleデータ接続を確認</strong><span>Search ConsoleとGoogle Analyticsからデータを取得できる状態か確認します。</span><small>Googleへ接続します ／ 記事変更なし</small></div><?php $this->action_form( 'test_google', 'Googleへの接続を確認', 'secondary', array( 'marr_return_view'=>'advanced', 'marr_return_anchor'=>'marr-maintenance' ) ); ?></div>
						<div class="marr-maintenance-action"><div><strong>通知メールをテスト</strong><span>現在設定されている通知先へテストメールを1通送ります。</span><small>メールを1通送信します ／ 記事変更なし</small></div><?php $this->action_form( 'test_notification', 'テストメールを送る', 'secondary', array( 'marr_return_view'=>'advanced', 'marr_return_anchor'=>'marr-maintenance' ) ); ?></div>
					</div>
					<details class="marr-table-details marr-technical-only"><summary>技術的な再確認</summary><p>通常はAI編集部が必要なタイミングで自動確認します。問題切り分けの時だけ手動で実行してください。</p><div class="marr-button-row"><?php $this->action_form( 'capture_templates', 'テーマ互換性を再確認', 'secondary', array( 'marr_return_view'=>'advanced', 'marr_return_anchor'=>'marr-maintenance' ) ); ?><?php $this->action_form( 'preflight', '原稿作成前の安全確認を再実行', 'secondary', array( 'marr_return_view'=>'advanced', 'marr_return_anchor'=>'marr-maintenance' ) ); ?></div><p class="description">どちらも公開記事を変更せず、有料原稿生成も開始しません。テーマ互換性の確認は保存形式のローカル情報を更新する場合があります。</p></details>
					</div>
				</details>
			</div>

			<?php if ( Commercial::premium_code_present() ) : ?>
			<details class="marr-panel marr-fold marr-diagnostics marr-view-advanced" <?php echo ( ! empty( $blocking_failures ) || $has_run_attention ) ? 'open' : ''; ?>>
				<summary><strong>原稿作成前の安全確認</strong><span><?php echo ( empty( $blocking_failures ) && ! $has_run_attention ) ? '通常は確認不要' : esc_html( Admin_UI_Format::text( '確認が必要 {items}', array( 'items'=>Admin_UI_Format::count( count( $blocking_failures ) + ( $has_run_attention ? 1 : 0 ) ) ) ) ); ?></span></summary>
				<div class="marr-fold-body">
					<h2 id="marr-preflight-results-title">原稿作成前の安全確認結果</h2>
				<p class="description">原稿やカバー画像を作り始める前に、OpenAIへの接続、Googleデータ、作業ユーザー、カバー画像を作れる環境、予算、下書きの保存先などを確認します。問題がある場合は、記事を変更したり追加料金が発生したりする前に処理を止めます。</p>
				<div class="marr-table-scroll" tabindex="0" role="region" aria-labelledby="marr-preflight-results-title"><table class="widefat striped marr-checks"><thead><tr><th>項目</th><th>結果</th><th>詳細</th><th>次にすること</th></tr></thead><tbody>
				<?php foreach ( $preflight['checks'] as $check ) :
					$check_code = (string) ( $check['code'] ?? '' );
					$is_run_attention = 'run_state_integrity' === $check_code && $has_run_attention;
					$display_ok = ! empty( $check['ok'] ) && ! $is_run_attention;
					$fix = empty( $check['ok'] ) ? $this->preflight_fix_target( $check_code ) : null;
					$display_detail = $is_run_attention ? (string) ( $run_attention['detail'] ?? $check['detail'] ) : (string) $check['detail'];
					if ( $is_run_attention ) {
						$attention_ids = (array) ( $run_attention['run_ids'] ?? array() );
						$attention_id = ! empty( $attention_ids ) ? (int) $attention_ids[0] : 0;
						$fix = array(
							'url' => add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'logs' ), admin_url( 'admin.php' ) ) . ( $attention_id > 0 ? '#marr-run-' . $attention_id : '' ),
							'label' => '停止した処理を確認する',
						);
					}
					$localized_label = class_exists( __NAMESPACE__ . '\\Admin_Diagnostic_Localization' ) ? Admin_Diagnostic_Localization::check_label( $check_code, (string) $check['label'] ) : (string) $check['label'];
					$localized_detail = class_exists( __NAMESPACE__ . '\\Admin_Diagnostic_Localization' ) ? Admin_Diagnostic_Localization::check_detail( $check_code, $display_ok, $this->user_message( $display_detail ) ) : $this->user_message( $display_detail );
				?>
					<tr><td><?php echo esc_html( $localized_label ); ?></td><td><span class="marr-pill <?php echo $display_ok ? 'good' : 'bad'; ?>"><?php echo $display_ok ? 'OK' : esc_html( $this->plugin_ui_value( '要確認' ) ); ?></span></td><td><?php echo esc_html( $localized_detail ); ?></td><td><?php if ( $fix ) : ?><a class="button button-small" href="<?php echo esc_url( $fix['url'] ); ?>"><?php echo esc_html( $this->plugin_ui_value( (string) $fix['label'] ) ); ?> →</a><?php else : ?><span class="marr-cost-free"><?php echo esc_html( $this->plugin_ui_value( '操作不要' ) ); ?></span><?php endif; ?></td></tr>
				<?php endforeach; ?>
				</tbody></table></div>
				</div>
			</details>



			<?php endif; ?>
			<?php if ( 'setup' === $view ) { $this->setup_panel( $setup_preflight, $settings, $setup_step, $editorial_profile_preview ); } ?>

			<?php if ( 'connections' === $view ) { $this->connections_view( $settings ); } ?>

			<?php if ( 'rules' === $view ) { $this->rules_view( $settings, $editorial_profile_preview, $editorial_understanding_preview ); } ?>

			<?php if ( Commercial::premium_code_present() ) : ?>
			<details class="marr-panel marr-fold marr-view-advanced marr-swell-panel" id="marr-theme-compatibility" <?php echo empty( $swell_status['ok'] ) ? 'open' : ''; ?>>
				<summary><strong>記事作成環境</strong><span><?php echo ! empty( $swell_status['ok'] ) ? '正常' : '要確認'; ?></span></summary>
				<div class="marr-fold-body">
				<?php
				$swell_ok = ! empty( $swell_status['ok'] );
				?>
				<div class="marr-section-heading"><div><span class="marr-section-kicker">通常は操作不要</span><h2>記事作成環境</h2></div><span class="marr-pill <?php echo $swell_ok ? 'good' : 'bad'; ?>"><?php echo $swell_ok ? '正常' : '確認してください'; ?></span></div>
				<?php if ( $swell_ok ) : ?>
					<div class="marr-swell-summary is-good"><strong>現在のテーマ環境で記事生成できます</strong><p>特別な操作は必要ありません。現在のテーマに合う保存形式をAI編集部が選び、記事を安全に保存できるか内部で確認します。テーマ側に変更があった場合も、互換性に問題がない限り運営者の操作は不要です。</p></div>
					<details class="marr-table-details marr-technical-only"><summary>技術情報を表示</summary><div class="marr-swell-status-grid marr-swell-status-grid-primary"><div><span>有効テーマ</span><strong><?php echo esc_html( (string) ( $swell_status['theme_name'] ?? '未確認' ) ); ?></strong></div><div><span>テーマ版</span><strong><?php echo esc_html( (string) ( $swell_status['current_version'] ?: '未確認' ) ); ?></strong></div><div><span>記事出力Adapter</span><strong><?php echo esc_html( (string) ( $swell_status['provider'] ?? '未確認' ) ); ?> / <?php echo esc_html( (string) ( $swell_status['captured_version'] ?: '標準' ) ); ?></strong></div></div><?php if ( 'swell' === (string) ( $swell_status['provider'] ?? '' ) ) : ?><div class="marr-button-row"><?php $this->action_form( 'capture_templates', 'SWELL形式を再確認', 'secondary', array( 'marr_return_view' => 'advanced' ) ); ?></div><?php endif; ?></details>
				<?php else : ?>
					<div class="marr-swell-summary is-bad"><strong>現在のテーマとの互換性を確認できません</strong><p><?php echo esc_html( (string) ( $swell_status['last_message'] ?: '現在のテーマで記事生成に必要な形式を確認できませんでした。' ) ); ?></p></div>
					<div class="marr-fix-list"><div><span><b>記事生成を安全のため停止します</b><small>利用できない保存形式を推測して生成を続けません。</small></span><?php if ( 'swell' === (string) ( $swell_status['provider'] ?? '' ) ) { $this->action_form( 'capture_templates', 'SWELL形式を再確認', 'primary', array( 'marr_return_view' => 'advanced' ) ); } ?></div></div>
					<p><a class="button" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'advanced' ), admin_url( 'admin.php' ) ) ); ?>">詳しい診断を見る</a></p>
				<?php endif; ?>
				</div>
			</details>

			<?php endif; ?>
			<section class="marr-panel marr-settings-panel marr-view-settings" id="marr-settings">
				<?php $marr_back = $this->back_context(); if ( ! empty( $marr_back ) ) : ?><p class="marr-context-back"><a href="<?php echo esc_url( (string) $marr_back['url'] ); ?>"><?php echo esc_html( /* translators: %s: label of the previous screen. */ sprintf( __( '← %sに戻る', 'editorial-task-advisor' ), (string) $marr_back['label'] ) ); ?></a></p><?php endif; ?>
				<div class="marr-section-heading"><div><span class="marr-section-kicker"><?php echo esc_html__( '毎日の動き方を設定', 'editorial-task-advisor' ); ?></span><h2><?php echo esc_html__( '動作設定', 'editorial-task-advisor' ); ?></h2></div><span class="marr-count-badge"><?php echo Commercial::is_free_code() ? esc_html__( '2項目に整理', 'editorial-task-advisor' ) : esc_html__( '4項目に整理', 'editorial-task-advisor' ); ?></span></div>
				<p class="description"><?php echo Commercial::is_free_code() ? esc_html__( '毎日のおすすめ更新と基本設定を管理します。Google接続は任意です。', 'editorial-task-advisor' ) : esc_html__( 'ここでは、AI編集部の毎日の動き方、記事生成AI、費用上限、通知などを設定します。', 'editorial-task-advisor' ); ?> <?php echo esc_html__( '外部サービスの接続は「', 'editorial-task-advisor' ); ?><a href="<?php echo esc_url( $this->settings_url( 'google' ) ); ?>"><?php echo esc_html__( '連携サービス', 'editorial-task-advisor' ); ?></a><?php echo esc_html__( '」から変更できます。', 'editorial-task-advisor' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="marr_save_settings"><input type="hidden" name="marr_return_view" value="settings"><input id="marr-return-settings-section" type="hidden" name="marr_return_settings_section" value="<?php echo esc_attr( $settings_section ); ?>"><input id="marr-return-anchor" type="hidden" name="marr_return_anchor" value=""><?php if ( ! empty( $marr_back ) ) : ?><input type="hidden" name="marr_back_view" value="<?php echo esc_attr( (string) $marr_back['view'] ); ?>"><?php if ( ! empty( $marr_back['post_id'] ) ) : ?><input type="hidden" name="marr_back_post_id" value="<?php echo (int) $marr_back['post_id']; ?>"><?php endif; ?><?php if ( ! empty( $marr_back['draft_id'] ) ) : ?><input type="hidden" name="marr_back_draft_id" value="<?php echo (int) $marr_back['draft_id']; ?>"><?php endif; ?><?php if ( ! empty( $marr_back['setup_step'] ) ) : ?><input type="hidden" name="marr_back_setup_step" value="<?php echo (int) $marr_back['setup_step']; ?>"><?php endif; ?><?php endif; ?><?php wp_nonce_field( 'marr_save_settings' ); ?>
					<nav class="marr-settings-tabs" aria-label="<?php echo esc_attr__( '設定項目の切り替え', 'editorial-task-advisor' ); ?>" data-marr-settings-tabs>
					<?php $marr_settings_tabs = array( 'basic'=>__( '運営の基本', 'editorial-task-advisor' ), 'automation'=>__( '毎日の自動チェック', 'editorial-task-advisor' ) ); foreach ( $marr_settings_tabs as $section_key => $section_label ) : ?>
						<button type="button" class="<?php echo $settings_section === $section_key ? 'is-active' : ''; ?>" data-marr-settings-target="<?php echo esc_attr( $section_key ); ?>" aria-selected="<?php echo $settings_section === $section_key ? 'true' : 'false'; ?>"><?php echo esc_html( $section_label ); ?></button>
					<?php endforeach; ?>
					</nav>

					<div class="marr-settings-section <?php echo $settings_section === 'basic' ? 'is-active' : ''; ?>" data-marr-settings-section="basic">
					<section class="marr-settings-group"><div class="marr-settings-group-head"><strong><?php echo esc_html__( '運営の基本', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html__( '通知・確認待ち・再確認間隔', 'editorial-task-advisor' ); ?></span></div><table class="form-table"><tbody>
					<tr><th scope="row"><label for="marr-settings-notification-email"><?php echo esc_html__( '通知メール', 'editorial-task-advisor' ); ?></label></th><td><input id="marr-settings-notification-email" aria-describedby="marr-settings-notification-email-description" name="notification_email" type="email" class="regular-text" value="<?php echo esc_attr( $settings['notification_email'] ); ?>"><p id="marr-settings-notification-email-description" class="description"><?php echo Commercial::is_free_code() ? esc_html__( '診断や要確認事項の通知先です。', 'editorial-task-advisor' ) : esc_html__( '完成・停止・要確認などの通知先です。', 'editorial-task-advisor' ); ?></p></td></tr>
					<tr id="marr-market-data-setting"><th><?php echo esc_html__( '参考為替レートの自動取得', 'editorial-task-advisor' ); ?></th><td><label><input type="hidden" name="market_data_external_enabled" value="0"><input type="checkbox" name="market_data_external_enabled" value="1" <?php checked(!empty($settings['market_data_external_enabled']), true); ?>> <?php echo esc_html__( '欧州中央銀行（ECB）の公開APIからUSD/JPY参考レートを取得する', 'editorial-task-advisor' ); ?></label><p class="description"><?php echo esc_html__( '任意・初期OFFです。ONの場合だけ、このWordPressサイトからECB Data PortalへHTTP通信します。取得値は日本円表示の参考換算に使います。', 'editorial-task-advisor' ); ?></p><p><?php echo esc_html( (string) $jpy_rate ); ?> JPY / USD</p></td></tr>
					<tr class="marr-detail-only"><th scope="row"><label for="marr-settings-minimum-months"><?php echo esc_html__( '同じ記事を再び見直すまで', 'editorial-task-advisor' ); ?></label></th><td><input id="marr-settings-minimum-months" aria-describedby="marr-settings-minimum-months-unit" name="minimum_months" type="number" min="1" max="24" value="<?php echo esc_attr( $settings['minimum_months'] ); ?>"> <span id="marr-settings-minimum-months-unit"><?php echo esc_html__( 'か月', 'editorial-task-advisor' ); ?></span></td></tr>
					</tbody></table></section></div>


					<div class="marr-settings-section <?php echo $settings_section === 'automation' ? 'is-active' : ''; ?>" data-marr-settings-section="automation" id="marr-automation-settings">
					<section class="marr-settings-group"><div class="marr-settings-group-head"><strong><?php echo esc_html__( '毎日の自動チェック', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html__( 'おすすめを自動更新する時刻', 'editorial-task-advisor' ); ?></span></div><table class="form-table"><tbody>
					<tr id="marr-auto-operation-setting"><th><?php echo esc_html__( '毎日の自動チェックを有効にする', 'editorial-task-advisor' ); ?></th><td><label><input type="checkbox" name="enabled" value="1" <?php checked($settings['enabled'],1); ?>> <?php echo esc_html__( '設定時刻以降にサイトの最新状態を確認し、今日のおすすめタスクを自動で更新する', 'editorial-task-advisor' ); ?></label><div class="marr-auto-scope"><strong><?php echo esc_html__( 'ONにすると、ここまで自動で行います', 'editorial-task-advisor' ); ?></strong><ol><li><?php echo esc_html__( '設定時刻以降に、', 'editorial-task-advisor' ); ?><strong><?php echo esc_html__( 'Search Console・Google Analytics・公開記事全体・サイト内部の状態', 'editorial-task-advisor' ); ?></strong><?php echo esc_html__( 'を確認します。', 'editorial-task-advisor' ); ?></li><li><?php echo esc_html__( '「既存記事をリライトする」「新規記事を作る」「今日は何もしない」から、今日のおすすめタスクを1つ決めます。', 'editorial-task-advisor' ); ?></li><li><?php echo esc_html__( 'おすすめした理由と、判断に使った検索・アクセス・サイト内部のデータを表示します。', 'editorial-task-advisor' ); ?></li><li><strong><?php echo esc_html__( '原稿作成は自動で始めません。', 'editorial-task-advisor' ); ?></strong> <?php echo esc_html__( '内容と理由を確認して、あなたが開始します。', 'editorial-task-advisor' ); ?></li></ol><p class="description"><?php echo esc_html__( 'リライトでは文章の一部を直すだけでなく、最新情報やサイト内データを確認し、必要に応じて構成・本文・SEO情報・内部リンクなども見直します。', 'editorial-task-advisor' ); ?></p></div></td></tr>
					<tr><th scope="row"><label for="marr-settings-run-time"><?php echo esc_html__( '開始時刻', 'editorial-task-advisor' ); ?></label></th><td><input id="marr-settings-run-time" aria-describedby="marr-settings-run-time-description" name="run_time_local" type="time" step="300" value="<?php echo esc_attr( Settings::automatic_start_time() ); ?>"> <span><?php echo esc_html__( 'サイト時刻：', 'editorial-task-advisor' ); ?><?php echo esc_html( Settings::site_timezone_label() ); ?></span><p id="marr-settings-run-time-description" class="description"><?php echo esc_html__( '希望する時刻を選べます。WordPress標準の定期実行を使うため、実際の開始は指定時刻以降にWordPressが次に処理できるタイミングです。別のタイムゾーンをAI編集部へ重ねて設定する必要はありません。', 'editorial-task-advisor' ); ?></p></td></tr>
					<tr><th><?php echo esc_html__( '毎日の自動チェック ON / OFF', 'editorial-task-advisor' ); ?></th><td><div class="marr-auto-compare"><div><strong>OFF</strong><p><?php echo esc_html__( '必要なときに自分で最新データを確認し、今日のおすすめタスクを更新します。', 'editorial-task-advisor' ); ?></p></div><div><strong>ON</strong><p><?php echo esc_html__( '毎日自動で最新状態を確認し、今日のおすすめタスクを更新します。', 'editorial-task-advisor' ); ?></p></div></div><p class="description"><strong><?php echo esc_html__( 'どちらの場合も、原稿作成はあなたが開始します。', 'editorial-task-advisor' ); ?></strong></p></td></tr>
					<tr><th><?php echo esc_html__( '自動チェックのしくみ', 'editorial-task-advisor' ); ?></th><td><strong><?php echo esc_html__( '通常は追加設定不要です', 'editorial-task-advisor' ); ?></strong><p class="description"><?php echo esc_html__( 'WordPressの標準機能を使って、設定した時刻以降に自動でサイトを確認します。定期実行が停止・制限されている環境では、「履歴・保守」に確認方法を表示します。', 'editorial-task-advisor' ); ?></p><details class="marr-technical-only"><summary><?php echo esc_html__( '技術情報を見る', 'editorial-task-advisor' ); ?></summary><p><?php echo esc_html__( 'WordPress標準のWP-Cronを使用しています。指定時刻ぴったりの実行を保証する仕組みではなく、指定時刻を過ぎた後、WordPressが次に処理できるタイミングで実行されます。サーバー側でWP-Cronを停止・制限している場合は、定期実行の設定確認が必要です。', 'editorial-task-advisor' ); ?></p></details></td></tr>
					<tr class="marr-technical-only"><th><?php echo esc_html__( 'おすすめ判断に使う期間', 'editorial-task-advisor' ); ?></th><td><p class="description"><?php echo esc_html__( '最近の検索・アクセス状況をどの範囲で比較するかを決めます。通常は標準値のままで構いません。', 'editorial-task-advisor' ); ?></p><div class="marr-field-stack"><label><strong><?php echo esc_html__( '分析する期間', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html__( '最近どのくらいの期間を見て、現在と前の期間を比較するか。', 'editorial-task-advisor' ); ?></span><input name="decision_lookback_days" type="number" min="7" max="90" value="<?php echo esc_attr($settings['decision_lookback_days']); ?>"> <small><?php echo esc_html__( '日（標準: 28）', 'editorial-task-advisor' ); ?></small></label><label><strong><?php echo esc_html__( 'Googleデータの待機期間', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html__( '反映に時間がかかる直近データを判断から外すための余裕です。', 'editorial-task-advisor' ); ?></span><input name="decision_data_lag_days" type="number" min="2" max="7" value="<?php echo esc_attr($settings['decision_data_lag_days']); ?>"> <small><?php echo esc_html__( '日（標準: 3）', 'editorial-task-advisor' ); ?></small></label><label><strong><?php echo esc_html__( 'おすすめを見直す間隔', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html__( '保存済みの判断を何日まで再利用するか。期限を過ぎると再計算します。', 'editorial-task-advisor' ); ?></span><input name="decision_max_age_days" type="number" min="1" max="30" value="<?php echo esc_attr($settings['decision_max_age_days']); ?>"> <small><?php echo esc_html__( '日（標準: 8）', 'editorial-task-advisor' ); ?></small></label></div></td></tr>
					<tr class="marr-technical-only"><th><?php echo esc_html__( '新しい記事テーマの探し方', 'editorial-task-advisor' ); ?></th><td><p class="description"><?php echo esc_html__( 'Search Consoleの検索データから、既存記事では十分に扱えていないテーマ候補を探す基準です。通常は標準値のままで構いません。', 'editorial-task-advisor' ); ?></p><div class="marr-field-stack"><label><strong><?php echo esc_html__( '候補として扱う最低表示回数', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html__( '検索結果にほとんど表示されていない検索語を候補から除く基準です。', 'editorial-task-advisor' ); ?></span><input name="opportunity_min_impressions" type="number" min="10" max="10000" value="<?php echo esc_attr($settings['opportunity_min_impressions']); ?>"> <small><?php echo esc_html__( '回（標準: 50）', 'editorial-task-advisor' ); ?></small></label><label><strong><?php echo esc_html__( '確認する検索語の上限', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html__( '1回の分析で候補として比較する検索語数の上限です。', 'editorial-task-advisor' ); ?></span><input name="opportunity_query_cap" type="number" min="50" max="2000" value="<?php echo esc_attr($settings['opportunity_query_cap']); ?>"> <small><?php echo esc_html__( '検索語（標準: 500）', 'editorial-task-advisor' ); ?></small></label><label><strong><?php echo esc_html__( '1回に取得する詳細データ', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html__( 'Google側への負荷を分散するため、1回の定期処理で詳しく取得する日数を制限します。', 'editorial-task-advisor' ); ?></span><input name="gsc_detail_days_per_tick" type="number" min="1" max="14" value="<?php echo esc_attr($settings['gsc_detail_days_per_tick']); ?>"> <small><?php echo esc_html__( '日分（標準: 4）', 'editorial-task-advisor' ); ?></small></label></div></td></tr>
					</tbody></table></section></div>

					<div class="marr-settings-save"><span><?php echo esc_html__( 'この「動作設定」画面の値をまとめて保存します。連携サービスと編集プロファイルは、それぞれの画面で保存します。', 'editorial-task-advisor' ); ?></span><div class="marr-button-row"><?php if ( ! empty( $marr_back ) ) : ?><button type="submit" name="marr_save_and_back" value="1" class="button button-primary"><?php echo esc_html__( '保存して戻る', 'editorial-task-advisor' ); ?></button><button type="submit" class="button"><?php echo esc_html__( '動作設定を保存', 'editorial-task-advisor' ); ?></button><a class="button button-link" href="<?php echo esc_url( (string) $marr_back['url'] ); ?>"><?php echo esc_html__( '変更せず戻る', 'editorial-task-advisor' ); ?></a><?php else : ?><?php submit_button(__( '動作設定を保存', 'editorial-task-advisor' ),'primary','submit',false); ?><?php endif; ?></div></div>
				</form>
			</section>


			<?php if ( 'working' === $view ) { $this->working_queue(); } ?>

			<?php if ( 'review' === $view ) { $this->review_queue(); } ?>

			<?php if ( 'published' === $view ) { $this->published_view(); } ?>

			<details class="marr-panel marr-fold marr-cron-panel marr-view-advanced" id="marr-cron-status">
				<summary><strong>定期実行の状態</strong><span><?php echo 'healthy' === $scheduler_state ? '正常' : '要確認'; ?></span></summary>
				<div class="marr-fold-body">
					<h2>WordPress標準の定期実行</h2>
					<p>通常は設定不要です。AI編集部が定期的にサイトを確認し、設定した時刻以降に今日のおすすめタスクを更新します。</p>
					<p class="description">指定時刻ぴったりではなく、指定時刻以降にWordPressが次に処理できるタイミングで確認します。</p><details class="marr-technical-only"><summary>技術情報を見る</summary><p>内部ではWordPress標準のWP-Cron<?php echo wp_kses( $this->term_help( 'WP-Cron' ), $this->term_help_allowed_html() ); ?>を使っています。通常は追加設定不要ですが、サーバー側でWP-Cronを停止・制限している場合は定期実行の設定確認が必要です。</p><ul><li>前回開始（UTC）: <?php echo esc_html( (string) ( $scheduler_health['last_started_at'] ?? '' ) ?: '未記録' ); ?></li><li>前回完了（UTC）: <?php echo esc_html( (string) ( $scheduler_health['last_completed_at'] ?? '' ) ?: '未記録' ); ?></li><li>前回成功（UTC）: <?php echo esc_html( (string) ( $scheduler_health['last_success_at'] ?? '' ) ?: '未記録' ); ?></li><li>前回失敗（UTC）: <?php echo esc_html( (string) ( $scheduler_health['last_failure_at'] ?? '' ) ?: '未記録' ); ?></li><li>次回予定（UTC）: <?php echo esc_html( (string) ( $scheduler_health['next_scheduled_at'] ?? '' ) ?: '未記録' ); ?></li><li>stale回収回数<?php echo wp_kses( $this->term_help( 'stale回収' ), $this->term_help_allowed_html() ); ?>: <?php echo esc_html( (string) (int) ( $scheduler_health['stale_recovery_count'] ?? 0 ) ); ?></li><?php if ( ! empty( $scheduler_health['last_failure_reason'] ) ) : ?><li>直近失敗理由: <?php echo esc_html( (string) $scheduler_health['last_failure_reason'] ); ?></li><?php endif; ?></ul></details>
					<?php if ( is_array( $last_tick ) && ! empty( $last_tick['created_at'] ) ) : ?>
						<p><strong>最終確認:</strong> <?php echo esc_html( class_exists( __NAMESPACE__ . '\\Admin_Diagnostic_Localization' ) ? Admin_Diagnostic_Localization::format_gmt_datetime( (string) $last_tick['created_at'] ) : get_date_from_gmt( (string) $last_tick['created_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ); ?> ／ <?php echo esc_html( $this->plugin_status_label( (string) ( $last_tick['status'] ?? 'unknown' ) ) ); ?></p>
					<?php else : ?><p class="description">最終確認記録はまだありません。</p><?php endif; ?>
				</div>
			</details>

			<?php $this->decision_table(); ?>


			<?php $this->opportunity_table(); ?>

			<?php $this->history(); ?>


			<div class="marr-version-footer" aria-label="ほぼ自動AI編集部プラグインのバージョン">ほぼ自動AI編集部 v<?php echo esc_html( MARR_VERSION ); ?></div>

			<details class="marr-panel marr-fold marr-safety marr-view-advanced">
				<summary><strong>AI編集部が自動では行わないこと</strong><span>勝手に変更しないためのルール</span></summary>
				<div class="marr-fold-body">
					<h2>AI編集部が自動では行わないこと</h2>
				<ul><li>毎日の自動チェックからリライト・新規記事の原稿作成を開始すること</li><li>公開・予約公開・再公開ボタンの自動操作</li><li>公開記事への直接書き込み、タイトル・スラッグ・URL変更</li><li>記事・画像・ユーザーの自動削除</li><li>APIキーや記事全文を通常ログへ記録</li></ul>
				</div>
			</details>
		</div>
		<?php
	
		if ( $marr_legacy_ui_buffer ) {
			$marr_legacy_ui_html = ob_get_clean();
			echo wp_kses( Admin_Legacy_Translator::translate_html( (string) $marr_legacy_ui_html ), $this->allowed_admin_html() );
		}
}

	private function published_view() {
		$post_id = isset( $_GET['marr_post_id'] ) ? absint( $_GET['marr_post_id'] ) : 0;
		if ( $post_id < 1 ) {
			$posts = get_posts( array( 'post_type'=>'post', 'post_status'=>'publish', 'numberposts'=>1, 'orderby'=>'modified', 'order'=>'DESC', 'fields'=>'ids' ) );
			$post_id = ! empty( $posts[0] ) ? absint( $posts[0] ) : 0;
		}
		if ( $post_id > 0 && ! $this->readable_published_post( $post_id ) ) {
			$this->article_read_denied_panel( 'published' );
			return;
		}
		?>
		<section class="marr-panel marr-view-published" id="marr-published-article">
			<span class="marr-section-kicker">公開後</span><h2>記事を公開した後の状態と次の準備</h2>
			<p>公開済み記事の状態を確認し、収益化・SNS・YouTubeの材料を同じ記事単位で管理します。ここでは今日の優先順位を決めません。</p>
			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>"><input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>"><input type="hidden" name="marr_view" value="published"><label><strong>公開記事を選ぶ</strong> <?php $this->published_post_select( $post_id, 'marr_post_id' ); ?></label> <?php submit_button( $this->plugin_ui_value( '公開記事を表示' ), 'secondary', 'submit', false ); ?></form>
		</section>
		<?php if ( $post_id < 1 ) : ?><section class="marr-panel"><p>公開済み記事がありません。</p></section><?php return; endif;
		$health = Published_Article_Health::latest( $post_id );
		$health_checks = is_array( $health ) ? (array) ( $health['checks'] ?? array() ) : array();
		?>
		<section class="marr-panel"><h2>Published Article Health</h2><p class="description">状態と候補だけを表示します。Today / Decisionとは別のおすすめ順位を作りません。</p>
		<?php $this->action_form( 'refresh_article_health', '状態を更新', 'secondary', array( 'marr_return_view'=>'published', 'marr_return_post_id'=>$post_id, 'post_id'=>$post_id ) ); ?>
		<?php if ( is_wp_error( $health ) ) : ?><p><?php echo esc_html( $this->plugin_ui_value( $health->get_error_message() ) ); ?></p><?php elseif ( empty( $health_checks ) ) : ?><p><?php echo esc_html( Admin_UI_Format::text( 'まだ保存済みの状態確認がありません。「状態を更新」でローカル監査と、接続済みならGoogleのURL検査を確認します。' ) ); ?></p><?php else : ?>
		<table class="widefat striped"><thead><tr><th>項目</th><th>状態</th><th>確認内容</th><th>候補</th></tr></thead><tbody><?php foreach ( $health_checks as $check ) : ?><tr><td><?php echo esc_html( $this->plugin_ui_value( (string) ( $check['label'] ?? '' ) ) ); ?></td><td><?php echo esc_html( $this->plugin_status_label( (string) ( $check['status'] ?? 'unknown' ) ) ); ?></td><td><?php echo esc_html( $this->plugin_ui_value( (string) ( $check['detail'] ?? '' ) ) ); ?></td><td><?php echo esc_html( $this->plugin_ui_value( (string) ( $check['candidate_action'] ?? '' ) ) ); ?></td></tr><?php endforeach; ?></tbody></table>
		<?php endif; ?></section>

		<?php $active_offers = Affiliate_Record_Store::active( $post_id ); ?>
<section class="marr-panel"><h2>Affiliate</h2><p>保存済みの記録を確認・ロールバックできます。</p>
		<?php if ( ! empty( $active_offers ) ) : ?><h3>AI編集部が所有する有効記録</h3><?php foreach ( $active_offers as $row ) : ?><div class="marr-output-summary"><strong data-aedfw-locale-preserve="user-content"><?php echo esc_html((string)($row['offer']['advertiser']??'')); ?></strong><span><?php echo esc_html( $this->affiliate_provider_label( (string) ( $row['provider_id'] ?? '' ) ) ); ?> / <?php echo wp_kses( $this->user_content_html( (string) ( $row['offer']['url'] ?? '' ) ), self::USER_CONTENT_ALLOWED_HTML ); ?></span><?php $this->action_form('affiliate_rollback','この所有記録を戻す','secondary',array('marr_return_view'=>'published','marr_return_post_id'=>$post_id,'post_id'=>$post_id,'record_id'=>(string)($row['record_id']??''))); ?></div><?php endforeach; endif; ?>
		</section>


		<?php $youtube=YouTube_Article_Evidence::snapshot($post_id); ?>
		<section class="marr-panel"><h2>YouTube evidence</h2><p>記事本文のYouTube URLと、人間が追加した候補・再利用メモをArticle Contextの材料として扱います。別のArticle Profileは作りません。</p><p><?php echo esc_html( Admin_UI_Format::text( '本文検出: {embedded} / 候補: {candidates}', array( 'embedded'=>Admin_UI_Format::count( count( (array) ( $youtube['embedded'] ?? array() ) ) ), 'candidates'=>Admin_UI_Format::count( count( (array) ( $youtube['candidates'] ?? array() ) ) ) ) ) ); ?></p>
</section>
		<?php
	}

	private function readable_published_post( $post_id ) {
		if ( (int) $post_id < 1 ) {
			return null;
		}
		$post = get_post( (int) $post_id );
		return $post instanceof \WP_Post && 'post' === $post->post_type && 'publish' === $post->post_status && current_user_can( 'read_post', (int) $post_id ) ? $post : null;
	}

	/** Saved site-wide recommendations still need current human object rights. */
	private function readable_daily_brief( array $brief ) {
		$post_id = absint( $brief['post_id'] ?? 0 );
		if ( $post_id > 0 && ! $this->readable_published_post( $post_id ) ) { return array(); }
		$run_id = absint( $brief['run_id'] ?? 0 );
		if ( $run_id > 0 ) {
			$run = DB::get_run( $run_id );
			if ( ! is_array( $run ) || (int) ( $run['id'] ?? 0 ) !== $run_id || ! $this->can_read_run_targets( $run ) ) { return array(); }
		}
		return $brief;
	}

	/** Optional recovery route through the existing source-bound native writer. */
	private function render_fixed_evidence_source_form( array $run ) {
		$run_id = (int) $run['id'];
		$maximum = New_Article_Research::FIXED_EVIDENCE_MAX_SOURCES;
		$source_kib = (int) ( New_Article_Research::FIXED_EVIDENCE_SOURCE_BYTES / 1024 );
		$json_kib = (int) ( New_Article_Research::FIXED_EVIDENCE_REVIEW_JSON_BYTES / 1024 );
		?>
		<details class="marr-inline-help marr-fixed-evidence-entry">
			<summary><?php echo esc_html( Admin_UI_Format::text( '確認した資料から原稿を作成する' ) ); ?></summary>
			<p><?php echo esc_html( Admin_UI_Format::text( '必要な根拠資料がすでにそろっている場合に使います。追加のWeb検索をせず、入力した資料を使って原稿を作成します。まず資料と費用上限を確認する画面へ進みます。' ) ); ?></p>
			<p class="description"><?php echo esc_html( Admin_UI_Format::text( '資料は3〜{count}件、本文の合計は{size}KiBまでです。取得した本文を変えずに入力してください。24時間以内に取得した資料を使います。', array( 'count'=>$maximum, 'size'=>$source_kib ) ) ); ?></p>
			<details class="marr-fixed-evidence-batch-entry" open>
				<summary><?php echo esc_html( Admin_UI_Format::text( '資料をまとめて貼り付ける' ) ); ?></summary>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="marr-fixed-evidence-form marr-fixed-evidence-batch-form">
					<input type="hidden" name="action" value="marr_approve_new_article">
					<input type="hidden" name="run_id" value="<?php echo esc_attr( (string) $run_id ); ?>">
					<input type="hidden" name="fixed_evidence_step" value="review_sources">
					<input type="hidden" name="fixed_evidence_input_mode" value="batch">
					<?php $this->render_fixed_evidence_form_nonce( $run_id, 'batch' ); ?>
					<p><label for="marr-fixed-batch-<?php echo esc_attr( (string) $run_id ); ?>"><?php echo esc_html( Admin_UI_Format::text( 'JSON形式の資料一覧' ) ); ?></label><br><textarea class="large-text" id="marr-fixed-batch-<?php echo esc_attr( (string) $run_id ); ?>" name="fixed_evidence_sources_json" rows="10" spellcheck="false" required></textarea></p>
					<p class="description"><?php echo esc_html( Admin_UI_Format::text( 'URL・資料名・取得日時（UTC）・本文を、次の形式の配列で貼り付けます。JSON全体は{size}KiBまでです。', array( 'size'=>$json_kib ) ) ); ?></p>
					<pre style="white-space:pre-wrap;overflow-wrap:anywhere"><code>[{"url":"https://example.com/source","title":"Source title","retrieved_at":"YYYY-MM-DDTHH:MM:SSZ","text":"Source text"}]</code></pre>
					<p class="description"><?php echo esc_html( Admin_UI_Format::text( '入力内容はまだ保存されません。次の画面で資料の件数・本文と費用上限を確認してから、原稿作成を開始します。' ) ); ?></p>
					<?php $this->render_fixed_evidence_form_footer( $run_id, 'batch' ); ?>
				</form>
			</details>
			<details class="marr-fixed-evidence-individual-entry">
				<summary><?php echo esc_html( Admin_UI_Format::text( '資料を1件ずつ入力（最大8件）' ) ); ?></summary>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="marr-fixed-evidence-form marr-fixed-evidence-individual-form">
					<input type="hidden" name="action" value="marr_approve_new_article">
					<input type="hidden" name="run_id" value="<?php echo esc_attr( (string) $run_id ); ?>">
					<input type="hidden" name="fixed_evidence_step" value="review_sources">
					<input type="hidden" name="fixed_evidence_input_mode" value="individual">
					<?php $this->render_fixed_evidence_form_nonce( $run_id, 'individual' ); ?>
					<?php for ( $i = 1; $i <= 8; $i++ ) : $prefix = 'fixed_evidence_source_' . $i . '_'; $id = 'marr-fixed-' . $run_id . '-' . $i . '-'; ?>
						<details <?php echo $i <= 3 ? 'open' : ''; ?>>
							<summary><?php echo esc_html( Admin_UI_Format::text( $i <= 3 ? '資料 {number}（必須）' : '資料 {number}（追加する場合）', array( 'number'=>$i ) ) ); ?></summary>
							<p><label for="<?php echo esc_attr( $id . 'url' ); ?>"><?php echo esc_html( Admin_UI_Format::text( '資料のURL' ) ); ?></label><br><input class="large-text" type="url" id="<?php echo esc_attr( $id . 'url' ); ?>" name="<?php echo esc_attr( $prefix . 'url' ); ?>" maxlength="2048" placeholder="https://" <?php echo $i <= 3 ? 'required' : ''; ?>></p>
							<p><label for="<?php echo esc_attr( $id . 'title' ); ?>"><?php echo esc_html( Admin_UI_Format::text( '資料の名前' ) ); ?></label><br><input class="large-text" type="text" id="<?php echo esc_attr( $id . 'title' ); ?>" name="<?php echo esc_attr( $prefix . 'title' ); ?>" maxlength="1000" <?php echo $i <= 3 ? 'required' : ''; ?>></p>
							<p><label for="<?php echo esc_attr( $id . 'retrieved' ); ?>"><?php echo esc_html( Admin_UI_Format::text( '取得日時（UTC）' ) ); ?></label><br><input class="regular-text" type="text" id="<?php echo esc_attr( $id . 'retrieved' ); ?>" name="<?php echo esc_attr( $prefix . 'retrieved_at' ); ?>" placeholder="<?php echo esc_attr( gmdate( 'Y-m-d\TH:i:s\Z' ) ); ?>" maxlength="20" <?php echo $i <= 3 ? 'required' : ''; ?>></p>
							<p><label for="<?php echo esc_attr( $id . 'text' ); ?>"><?php echo esc_html( Admin_UI_Format::text( '取得した資料の本文' ) ); ?></label><br><textarea class="large-text" id="<?php echo esc_attr( $id . 'text' ); ?>" name="<?php echo esc_attr( $prefix . 'text' ); ?>" rows="6" <?php echo $i <= 3 ? 'required' : ''; ?>></textarea></p>
						</details>
					<?php endfor; ?>
					<?php $this->render_fixed_evidence_form_footer( $run_id, 'individual' ); ?>
				</form>
			</details>
		</details>
		<?php
	}

	/** Keep Core's nonce name/action/value; only the two form-specific DOM IDs differ. */
	private function render_fixed_evidence_form_nonce( $run_id, $mode ): void {
		$fields = wp_nonce_field( 'marr_approve_new_article', '_wpnonce', true, false );
		$id = esc_attr( 'marr-fixed-' . (int) $run_id . '-' . $mode );
		echo wp_kses( str_replace( array( 'id="_wpnonce"', 'id="_wp_http_referer"' ), array( 'id="' . $id . '-nonce"', 'id="' . $id . '-referer"' ), $fields ), array( 'input'=>array( 'type'=>true, 'id'=>true, 'name'=>true, 'value'=>true ) ) );
	}

	/** Separate forms keep browser required fields and input modes unambiguous. */
	private function render_fixed_evidence_form_footer( $run_id, $mode ) {
		$id = 'marr-fixed-' . (int) $run_id . '-' . $mode;
		?>
		<p><label for="<?php echo esc_attr( $id . '-budget' ); ?>"><?php echo esc_html( Admin_UI_Format::text( '今回の費用上限（USD）' ) ); ?></label><br><input type="number" id="<?php echo esc_attr( $id . '-budget' ); ?>" name="fixed_evidence_max_cost_usd" min="0.000001" step="0.000001" placeholder="<?php echo esc_attr( Admin_UI_Format::text( '例：1.00' ) ); ?>" required></p>
		<p><label><input type="checkbox" name="fixed_evidence_review_confirmed" value="1" required> <?php echo esc_html( Admin_UI_Format::text( '公開記事全体との重なり、内容・語り口と、今回の資料が根拠として適切であることを確認しました。' ) ); ?></label></p>
		<p><label for="<?php echo esc_attr( $id . '-link' ); ?>"><?php echo esc_html( Admin_UI_Format::text( '内部リンクの見せ方' ) ); ?></label> <select id="<?php echo esc_attr( $id . '-link' ); ?>" name="internal_link_presentation"><option value="inherit"><?php echo esc_html( Admin_UI_Format::text( 'サイト全体設定に任せる' ) ); ?></option><option value="auto"><?php echo esc_html( Admin_UI_Format::text( '今回だけサイトに合わせて自動' ) ); ?></option><option value="inline"><?php echo esc_html( Admin_UI_Format::text( '今回だけテキスト中心' ) ); ?></option><option value="mixed"><?php echo esc_html( Admin_UI_Format::text( '今回だけテキスト＋関連記事カード' ) ); ?></option><option value="card"><?php echo esc_html( Admin_UI_Format::text( '今回だけ関連記事カード中心' ) ); ?></option></select></p>
		<button class="button"><?php echo esc_html( Admin_UI_Format::text( '資料と費用上限を確認' ) ); ?></button>
		<?php
	}

	/** Only escaped presentation; the existing final approval validates the signed input again. */
	private function fixed_evidence_confirmation_html( array $run, array $input, $link_presentation, $quote = null ) {
		$json = wp_json_encode( $input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$budget = rtrim( rtrim( number_format( $input['max_cost_microusd'] / 1000000, 6, '.', '' ), '0' ), '.' );
		$quote_error = is_wp_error( $quote );
		$quoted = $quote_error && 'marr_fixed_evidence_plan_budget' === $quote->get_error_code() ? $quote->get_error_data() : $quote;
		$quote_ready = is_array( $quoted );
		foreach ( array( 'wire_bytes','input_token_admission_bound','max_output_tokens','forecast_cost_microusd','max_cost_microusd','cover_reserve_microusd' ) as $key ) {
			$quote_ready = $quote_ready && isset( $quoted[ $key ] ) && is_int( $quoted[ $key ] ) && $quoted[ $key ] >= 0;
		}
		$quote_ready = $quote_ready && $quoted['max_cost_microusd'] === $input['max_cost_microusd']
			&& $quoted['forecast_cost_microusd'] > 0 && $quoted['wire_bytes'] > 0
			&& isset( $quoted['pricing_tier'], $quoted['policy_version'] )
			&& is_string( $quoted['pricing_tier'] ) && '' !== $quoted['pricing_tier']
			&& is_string( $quoted['policy_version'] ) && '' !== $quoted['policy_version'];
		$can_approve = $quote_ready && ! $quote_error && $quoted['forecast_cost_microusd'] <= $quoted['max_cost_microusd'];
		$total = 0;
		foreach ( $input['sources'] as $source ) { $total += strlen( $source['text'] ); }
		$out = '<h1>' . esc_html( Admin_UI_Format::text( '資料と費用上限の確認' ) ) . '</h1><p><strong data-aedfw-locale-preserve="user-content">' . esc_html( $run['input_title'] ) . '</strong></p>'
			. '<p>' . esc_html( Admin_UI_Format::text( '下の資料で原稿を作成します。追加のWeb検索は行いません。この画面では、まだ原稿作成を開始していません。' ) ) . '</p>'
			. '<p>' . esc_html( Admin_UI_Format::text( '今回の上限：USD {budget}。サイト全体の月上限なども適用されます。評価した公開記事：{count}件。', array( 'budget'=>$budget, 'count'=>(int) $input['public_count'] ) ) ) . '</p>'
			. '<p><strong>' . esc_html( Admin_UI_Format::text( '資料：{count}件 / 本文合計：{bytes}バイト', array( 'count'=>count( $input['sources'] ), 'bytes'=>$total ) ) ) . '</strong></p>';
		if ( $quote_ready ) {
			$estimate = rtrim( rtrim( number_format( $quoted['forecast_cost_microusd'] / 1000000, 6, '.', '' ), '0' ), '.' );
			$out .= '<p><strong>' . esc_html( Admin_UI_Format::text( '原稿作成の費用見積：USD {estimate}（カバー画像・確認分を含む）', array( 'estimate'=>$estimate ) ) ) . '</strong></p>'
				. '<p>' . esc_html( Admin_UI_Format::text( 'これは請求額ではありません。実際の使用量によって変わります。原稿作成時に、現在の資料・料金・費用上限をもう一度確認します。' ) ) . '</p>'
				. '<details><summary>' . esc_html( Admin_UI_Format::text( '費用見積の内訳' ) ) . '</summary><p>'
				. esc_html( Admin_UI_Format::text( '送信量：{bytes}バイト / 入力の上限見積：{tokens} tokens / 最大出力：{output} tokens / 料金区分：{tier}', array( 'bytes'=>$quoted['wire_bytes'], 'tokens'=>$quoted['input_token_admission_bound'], 'output'=>$quoted['max_output_tokens'], 'tier'=>$quoted['pricing_tier'] ) ) ) . '</p></details>';
		}
		if ( ! $can_approve ) {
			$out .= '<p><strong>' . esc_html( Admin_UI_Format::text( $quote_ready && $quoted['forecast_cost_microusd'] > $quoted['max_cost_microusd']
				? '今回の費用上限を超える見積のため、原稿作成は開始できません。資料または上限を見直してから、もう一度確認してください。'
				: '費用見積を確認できないため、原稿作成は開始できません。評価画面に戻り、表示された問題を確認してください。' ) ) . '</strong></p>';
			if ( $quote_error ) { $out .= '<p>' . esc_html( $this->plugin_ui_value( $quote->get_error_message() ) ) . '</p>'; }
		}
		foreach ( $input['sources'] as $i => $source ) {
			$number = $i + 1;
			$out .= '<details open><summary><span>' . esc_html( Admin_UI_Format::text( '資料 {number}', array( 'number'=>$number ) ) ) . '</span>: <strong data-aedfw-locale-preserve="user-content">' . esc_html( $source['title'] ) . '</strong></summary><p><a data-aedfw-locale-preserve="user-content" href="' . esc_url( $source['url'] ) . '" rel="noopener noreferrer" style="overflow-wrap:anywhere">' . esc_html( $source['url'] ) . '</a><br>' . esc_html( Admin_UI_Format::text( '取得日時（UTC）：' ) ) . '<span data-aedfw-locale-preserve="technical-token">' . esc_html( $source['retrieved_at'] ) . '</span></p><textarea readonly rows="6" style="width:100%;box-sizing:border-box" aria-label="' . esc_attr( Admin_UI_Format::text( '資料 {number}の本文', array( 'number'=>$number ) ) ) . '">' . esc_textarea( $source['text'] ) . '</textarea></details>';
		}
		if ( $can_approve ) {
			$nonce = wp_create_nonce( New_Article_Runner::fixed_evidence_nonce_action( (int) $run['id'], $input ) );
			$out .= '<p>' . esc_html( Admin_UI_Format::text( '公開記事との重なりと資料の内容を確認したうえで、この資料と上限で原稿作成を開始してください。公開は人間が確認するまで行いません。' ) ) . '</p>'
				. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="marr_approve_new_article"><input type="hidden" name="run_id" value="' . (int) $run['id'] . '"><input type="hidden" name="fixed_evidence_step" value="confirm_sources"><input type="hidden" name="internal_link_presentation" value="' . esc_attr( $link_presentation ) . '"><input type="hidden" name="fixed_evidence_input_json" value="' . esc_attr( $json ) . '"><input type="hidden" name="fixed_evidence_nonce" value="' . esc_attr( $nonce ) . '">'
				. wp_nonce_field( 'marr_approve_new_article', '_wpnonce', false, false ) . '<p><button type="submit">' . esc_html( Admin_UI_Format::text( 'この資料で原稿作成を開始' ) ) . '</button></p></form>';
		}
		$out .= '<p><a href="' . esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'new' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( Admin_UI_Format::text( '評価画面へ戻る（入力内容は保存されません）' ) ) . '</a></p>';
		return class_exists( __NAMESPACE__ . '\\Admin_Legacy_Translator' ) ? Admin_Legacy_Translator::translate_html( $out ) : $out;
	}

	/** Related article titles and reasons are also subject to current object rights. */
	private function can_read_new_article_evaluation( array $run ) {
		if ( ! in_array( (string) ( $run['stage'] ?? '' ), array( 'AWAITING_NEW_ARTICLE_DECISION', 'NOT_RECOMMENDED_AS_NEW_ARTICLE' ), true ) ) { return true; }
		$result = json_decode( (string) ( $run['result_json'] ?? '' ), true );
		if ( ! is_array( $result ) || ! isset( $result['decision'] ) || ! is_array( $result['decision'] ) ) { return false; }
		$related = $result['decision']['top_existing'] ?? array();
		if ( ! is_array( $related ) ) { return false; }
		if ( empty( $related ) ) { return true; }
		$raw_post_id = $related['post_id'] ?? null;
		if ( ( ! is_int( $raw_post_id ) && ! is_string( $raw_post_id ) ) || ! preg_match( '/^[1-9][0-9]*$/D', (string) $raw_post_id ) ) { return false; }
		$post_id = (int) $raw_post_id;
		return $post_id > 0 && (string) $post_id === (string) $raw_post_id && (bool) $this->readable_published_post( $post_id );
	}

	private function readable_decision_rows( array $rows ) {
		return array_values( array_filter( $rows, function ( $row ) {
			return is_array( $row ) && $this->readable_published_post( (int) ( $row['post_id'] ?? 0 ) );
		} ) );
	}

	private function can_read_run_targets( array $run ) {
		foreach ( array( 'draft_post_id', 'source_post_id' ) as $key ) {
			$post_id = absint( $run[ $key ] ?? 0 );
			if ( $post_id > 0 && ( ! ( get_post( $post_id ) instanceof \WP_Post ) || ! current_user_can( 'read_post', $post_id ) ) ) {
				return false;
			}
		}
		return true;
	}

	/** Apply object rights before projecting a run, including hidden panels. */
	private function readable_runs( array $runs ) {
		return array_values( array_filter( $runs, function ( $run ) {
			return is_array( $run ) && $this->can_read_run_targets( $run );
		} ) );
	}

	private function article_read_denied_panel( $context = 'compare' ) {
		$classes = 'published' === $context ? 'marr-view-published' : 'marr-view-compare marr-compare-panel';
		$panel_id = 'published' === $context ? 'marr-published-article' : 'marr-work-copy-compare';
		?>
		<section class="marr-panel <?php echo esc_attr( $classes ); ?>" id="<?php echo esc_attr( $panel_id ); ?>">
			<div class="marr-empty-state"><strong><?php echo esc_html__( '権限がありません。', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html__( 'この原稿または元記事を閲覧できません。サイト管理者に、このアカウントの対象記事の閲覧権限を確認してください。', 'editorial-task-advisor' ); ?></span></div>
		</section>
		<?php
	}

	/** Display review limits beside the owned draft, never as a publication gate. */
	private function human_review_draft_notice( $draft_id ) {
		$raw = get_post_meta( $draft_id, '_marr_human_review_report', true );
		if ( ! is_string( $raw ) || strlen( $raw ) > 32768 ) { return; }
		$report = json_decode( $raw, true );
		if ( ! is_array( $report ) || ( $report['schema'] ?? null ) !== 'aed-human-draft-review-v1' || ( $report['semantic_review_required'] ?? null ) !== true ) { return; }
		$warnings = is_array( $report['warnings'] ?? null ) ? array_slice( $report['warnings'], 0, 30 ) : array();
		?>
		<div class="notice notice-warning inline" role="note">
			<p><strong>人が確認するための下書きを保存しました。</strong> 出典と本文の意味・事実・表現は、公開前に確認してください。自動処理の完了は内容の正確性や公開可否の認定ではありません。カバー画像は任意で追加できます。</p>
			<?php if ( ! empty( $warnings ) ) : ?>
				<details><summary>原稿の確認事項（<?php echo (int) count( $warnings ); ?>件）</summary><ul>
					<?php foreach ( $warnings as $warning ) : ?>
						<?php if ( ! is_array( $warning ) || ! is_string( $warning['message'] ?? null ) ) { continue; } ?>
						<?php $warning_message = 'cover_not_generated' === ( $warning['code'] ?? null ) ? '本文作成時には画像を生成していません。後からの画像追加は別の処理です。現在の画像は原稿確認画面で確認できます。' : $warning['message']; ?>
						<li><?php echo esc_html( mb_substr( $warning_message, 0, 500, 'UTF-8' ) ); ?></li>
					<?php endforeach; ?>
				</ul></details>
			<?php endif; ?>
		</div>
		<?php
	}

	private function compare_work_copy_panel() {
		$draft_id = isset( $_GET['marr_draft_id'] ) ? absint( $_GET['marr_draft_id'] ) : 0;
		$draft = $draft_id > 0 ? get_post( $draft_id ) : null;
		if ( $draft instanceof \WP_Post && ! current_user_can( 'read_post', $draft_id ) ) {
			$this->article_read_denied_panel();
			return;
		}
		$run_id = $draft ? (int) get_post_meta( $draft_id, '_marr_run_id', true ) : 0;
		$run = $run_id > 0 ? DB::get_run( $run_id ) : null;
		$is_new = is_array( $run ) && New_Article_Runner::is_run( $run );
		$source_id = ! $is_new && $draft ? (int) get_post_meta( $draft_id, '_marr_source_post_id', true ) : 0;
		$source = $source_id > 0 ? get_post( $source_id ) : null;
		if ( $source instanceof \WP_Post && ! current_user_can( 'read_post', $source_id ) ) {
			$this->article_read_denied_panel();
			return;
		}
		$valid_new = $is_new
			&& $draft instanceof \WP_Post
			&& 'draft' === (string) $draft->post_status
			&& 'ready_for_human_publish' === (string) ( $run['status'] ?? '' )
			&& 'READY_FOR_HUMAN_PUBLISH' === (string) ( $run['stage'] ?? '' )
			&& New_Article_Draft::is_owned_draft_for_run( $draft_id, $run_id );
		$valid_rewrite = ! $is_new
			&& $draft instanceof \WP_Post
			&& $source instanceof \WP_Post
			&& 'draft' === (string) $draft->post_status
			&& 'publish' === (string) $source->post_status
			&& is_array( $run )
			&& 'completed' === (string) ( $run['status'] ?? '' )
			&& 'complete' === (string) ( $run['stage'] ?? '' )
			&& Yoast::is_owned_copy_for_run( $draft_id, $source_id, $run_id );
		$valid = $valid_new || $valid_rewrite;
		$heading = $valid_new ? '新規記事の完成原稿を確認' : 'リライト原稿と現在の記事を比較';
		$preview_label = $valid_new ? '完成原稿をプレビュー' : 'リライト原稿をプレビュー';
		$edit_label = $valid_new ? '完成原稿を編集' : 'リライト原稿を編集';
		?>
		<section class="marr-panel marr-view-compare marr-compare-panel" id="marr-work-copy-compare">
			<div class="marr-section-heading"><div><span class="marr-section-kicker">公開前の最終確認</span><h2><?php echo esc_html( $heading ); ?></h2></div><span class="marr-pill <?php echo $valid ? 'good' : 'bad'; ?>"><?php echo $valid ? '公開内容は未変更' : '確認が必要'; ?></span></div>
			<?php if ( ! $valid ) : ?>
				<div class="marr-empty-state"><strong>確認できる完成原稿を確認できません</strong><span>「レビュー待ち」から完成済みの確認用原稿を開いてください。</span></div>
			<?php elseif ( $valid_new ) : ?>
				<?php $draft_desc = SEO::read_description( $draft_id ); $draft_thumb=(int)get_post_thumbnail_id($draft_id); ?>
				<?php $this->human_review_draft_notice( $draft_id ); ?>
				<div class="marr-replace-summary">
					<div><span>タイトル</span><strong><?php echo wp_kses( $this->user_content_html( (string) $draft->post_title ), self::USER_CONTENT_ALLOWED_HTML ); ?></strong><small>公開前なので変更できます</small></div>
					<div><span>本文</span><strong><?php echo (int) mb_strlen( wp_strip_all_tags((string)$draft->post_content), 'UTF-8' ); ?>字</strong><small>公開中の記事にはまだ反映されていません</small></div>
					<div><span>検索向け説明文</span><strong><?php echo ! is_wp_error($draft_desc) && trim((string)$draft_desc) !== '' ? '準備済み' : '未設定'; ?></strong><small>対応中のSEOプラグインへ保存</small></div>
					<div><span>カバー画像</span><strong><?php echo $draft_thumb > 0 ? '準備済み' : '未設定'; ?></strong><small>公開前にWordPressで変更できます</small></div>
				</div>
				<div class="marr-compare-columns marr-new-article-review-preview">
					<div><h3>完成原稿</h3><div class="marr-compare-content" data-aedfw-locale-preserve="user-content"><?php echo wp_kses_post( wpautop( esc_html( wp_trim_words( wp_strip_all_tags( (string) $draft->post_content ), 320, '…' ) ) ) ); ?></div><p><a class="button" href="<?php echo esc_url( get_preview_post_link( $draft ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $preview_label ); ?></a> <a class="button" href="<?php echo esc_url( get_edit_post_link( $draft_id, 'raw' ) ); ?>"><?php echo esc_html( $edit_label ); ?></a></p></div>
				</div>
				<div class="marr-replace-action"><div><strong>公開する場合</strong><span>WordPressの編集画面で内容を確認し、人間が公開してください。AI編集部は公開ボタンを押しません。</span></div><a class="button button-primary" href="<?php echo esc_url( get_edit_post_link( $draft_id, 'raw' ) ); ?>">WordPressで確認・公開</a></div>
			<?php else : ?>
				<?php $source_desc = SEO::read_description( $source_id ); $draft_desc = SEO::read_description( $draft_id ); $source_thumb=(int)get_post_thumbnail_id($source_id); $draft_thumb=(int)get_post_thumbnail_id($draft_id); ?>
				<div class="marr-replace-summary">
					<div><span>タイトル</span><strong><?php echo wp_kses( $this->user_content_html( (string) $source->post_title ), self::USER_CONTENT_ALLOWED_HTML ); ?></strong><small>差し替え時も変更しません</small></div>
					<div><span>URL</span><strong><?php echo esc_html( (string) get_permalink( $source_id ) ); ?></strong><small>変更しません</small></div>
					<div><span>本文</span><strong><?php echo hash_equals( hash('sha256',(string)$source->post_content), hash('sha256',(string)$draft->post_content) ) ? '変更なし' : '更新あり'; ?></strong><small>現在 <?php echo (int) mb_strlen( wp_strip_all_tags((string)$source->post_content), 'UTF-8' ); ?>字 → リライト原稿 <?php echo (int) mb_strlen( wp_strip_all_tags((string)$draft->post_content), 'UTF-8' ); ?>字</small></div>
					<div><span>検索向け説明文</span><strong><?php echo ( ! is_wp_error($source_desc) && ! is_wp_error($draft_desc) && (string)$source_desc === (string)$draft_desc ) ? '変更なし' : '更新あり'; ?></strong><small>対応中のSEOプラグインへ反映</small></div>
					<div><span>カバー画像</span><strong><?php echo $source_thumb === $draft_thumb ? '変更なし' : '更新あり'; ?></strong><small>リライト原稿のアイキャッチを反映</small></div>
				</div>
				<div class="marr-compare-columns">
					<div><h3>現在公開中</h3><div class="marr-compare-content" data-aedfw-locale-preserve="user-content"><?php echo wp_kses_post( wpautop( esc_html( wp_trim_words( wp_strip_all_tags( (string) $source->post_content ), 220, '…' ) ) ) ); ?></div><p><a class="button" href="<?php echo esc_url( get_edit_post_link( $source_id, 'raw' ) ); ?>">現在の記事を編集</a></p></div>
					<div><h3>リライト原稿</h3><div class="marr-compare-content" data-aedfw-locale-preserve="user-content"><?php echo wp_kses_post( wpautop( esc_html( wp_trim_words( wp_strip_all_tags( (string) $draft->post_content ), 220, '…' ) ) ) ); ?></div><p><a class="button" href="<?php echo esc_url( get_preview_post_link( $draft ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $preview_label ); ?></a> <a class="button" href="<?php echo esc_url( get_edit_post_link( $draft_id, 'raw' ) ); ?>"><?php echo esc_html( $edit_label ); ?></a></p></div>
				</div>
				<details class="marr-full-diff">
					<summary>本文の変更箇所を詳しく見る</summary>
					<div class="marr-full-diff-body" data-aedfw-locale-preserve="user-content">
					<?php
					$source_text = trim( wp_strip_all_tags( (string) $source->post_content ) );
					$draft_text  = trim( wp_strip_all_tags( (string) $draft->post_content ) );
					if ( function_exists( 'wp_text_diff' ) ) {
						echo wp_kses_post( wp_text_diff( $source_text, $draft_text, array( 'title_left' => $this->plugin_ui_value( '現在公開中' ), 'title_right' => $this->plugin_ui_value( 'リライト原稿' ), 'show_split_view' => true ) ) );
					} else {
						echo '<p class="description">差分表示を利用できないため、上のプレビューと編集画面で全文を確認してください。</p>';
					}
					?>
					</div>
				</details>
			<?php endif; ?>

			<?php if ( $valid ) : ?>
<a class="button" href="<?php echo esc_url( get_edit_post_link( $draft_id, 'raw' ) ); ?>">WordPressで下書きを編集</a>
			<?php endif; ?>
		</section>
		<?php
	}

	private function render_confirm_submit( $label, $classes = 'button', $confirmation_required = true, $allowed = true ) {
		$description_id = $allowed && $confirmation_required ? wp_unique_id( 'marr-confirm-' ) : '';
		?>
		<button type="submit" class="<?php echo esc_attr( $classes ); ?>"<?php disabled( ! $allowed || $confirmation_required ); ?><?php if ( $allowed && $confirmation_required ) : ?> data-marr-confirm-pending="1" aria-describedby="<?php echo esc_attr( $description_id ); ?>"<?php endif; ?>><?php echo esc_html( Admin_UI_Format::text( $label ) ); ?></button>
		<?php if ( $allowed && $confirmation_required ) : ?><span id="<?php echo esc_attr( $description_id ); ?>" class="description marr-confirm-guidance" data-marr-confirm-guidance="1"><?php echo esc_html__( '確認機能を読み込めないため、この操作を停止しています。画面を再読み込みしてください。改善しない場合は管理者にJavaScriptの読込み制限を確認してください。', 'editorial-task-advisor' ); ?></span><?php endif; ?>
		<?php
	}

	/** Explicit server confirmation works without native JavaScript dialogs. */
	private function stopped_run_confirmation_html( array $run ) {
		$run_id = (int) $run['id'];
		$title = trim( (string) ( $run['input_title'] ?? '' ) );
		$title_is_user_content = '' !== $title;
		if ( '' === $title ) { $title = '記事ID ' . max( 0, (int) ( $run['source_post_id'] ?? 0 ) ); }
		$estimate = $run['estimated_cost_usd'] ?? null;
		$cost = is_numeric( $estimate ) && is_finite( (float) $estimate ) && (float) $estimate >= 0
			? 'USD ' . number_format( (float) $estimate, 4 ) : '取得できません';
		$return_url = add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'logs' ), admin_url( 'admin.php' ) ) . '#marr-run-' . $run_id;
		$html = '<h1>停止中の処理を終了しますか？</h1><p>追加のAI生成を行わず、未完了の処理を終了します。</p>'
			. '<dl><dt>対象の処理</dt><dd>' . esc_html( (string) $run_id ) . '</dd><dt>記事</dt><dd' . ( $title_is_user_content ? ' data-aedfw-locale-preserve="user-content"' : '' ) . '>' . esc_html( $title ) . '</dd>'
			. '<dt>現在の状態</dt><dd>' . esc_html( 'paused' === $run['status'] ? '一時停止' : '要確認' ) . '</dd>'
			. '<dt>保持する費用の上限判定用見積</dt><dd>' . esc_html( $cost ) . '</dd></dl>'
			. '<p>公開中の記事と既存の確認用原稿は変更しません。停止理由・処理ID・使用量・費用の記録を保持します。この見積は実際の請求額や返金額を示すものではありません。</p>'
			. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<input type="hidden" name="action" value="marr_discard_stopped_run"><input type="hidden" name="run_id" value="' . esc_attr( (string) $run_id ) . '">'
			. '<input type="hidden" name="stopped_run_confirm" value="1"><input type="hidden" name="stopped_run_state_version" value="' . esc_attr( (string) $run['state_version'] ) . '">'
			. wp_nonce_field( 'marr_discard_stopped_run', '_wpnonce', true, false )
			. wp_nonce_field( self::stopped_run_confirmation_nonce_action( $run ), 'stopped_run_confirm_nonce', false, false )
			. '<p><button type="submit">記録を残して終了</button></p></form>'
			. '<p><a href="' . esc_url( $return_url ) . '">終了せずに履歴へ戻る</a></p>';
		return Admin_Legacy_Translator::translate_html( $html );
	}

	private function setup_panel( array $preflight, array $settings, $step, $observed_profile = null ) {
		$groups = Setup::groups( $preflight );
		$progress = Setup::progress( $groups );
		$is_free = Commercial::is_free_code();
		$steps = $is_free
			? array(
				1 => array( __( 'このサイトについて', 'editorial-task-advisor' ), '' ),
				2 => array( __( '基本環境', 'editorial-task-advisor' ), 'environment' ),
				3 => array( __( 'サイト分析の準備', 'editorial-task-advisor' ), 'content' ),
				4 => array( __( '判断材料を増やす', 'editorial-task-advisor' ), 'google' ),
				5 => array( __( '準備完了', 'editorial-task-advisor' ), '' ),
			)
			: array(
				1 => array( __( 'このサイトについて', 'editorial-task-advisor' ), '' ),
				2 => array( __( 'AIをつなぐ', 'editorial-task-advisor' ), 'environment' ),
				3 => array( __( '確認用下書きの準備', 'editorial-task-advisor' ), 'content' ),
				4 => array( __( '判断材料を増やす', 'editorial-task-advisor' ), 'google' ),
				5 => array( __( 'AI費用を決める', 'editorial-task-advisor' ), 'cost' ),
				6 => array( __( '準備完了', 'editorial-task-advisor' ), '' ),
			);
		$last_step = count( $steps );
		$first_incomplete_step = 2;
		foreach ( $steps as $candidate_step => $candidate_row ) {
			$candidate_key = (string) ( $candidate_row[1] ?? '' );
			if ( '' !== $candidate_key && isset( $groups[ $candidate_key ] ) && empty( $groups[ $candidate_key ]['optional'] ) && empty( $groups[ $candidate_key ]['ready'] ) ) {
				$first_incomplete_step = (int) $candidate_step;
				break;
			}
		}
		$step = max( 1, min( $last_step, (int) $step ) );
		$setup_url = add_query_arg( array( 'page' => self::PAGE, 'marr_view' => 'setup' ), admin_url( 'admin.php' ) );
		$profile_text = trim( (string) ( $settings['custom_editorial_rules'] ?? '' ) );
		$observed_cards = $this->editorial_profile_observed_cards( $observed_profile );
		$oauth_status = Google_OAuth::status();
		$google_configured = ! empty( $oauth_status['configured'] ) || '' !== trim( (string) ( $settings['gsc_site_url'] ?? '' ) ) || '' !== trim( (string) ( $settings['ga4_property_id'] ?? '' ) );
		?>
		<section class="marr-panel marr-setup-wizard" id="marr-setup-wizard">
			<div class="marr-section-heading">
				<div><span class="marr-section-kicker"><?php echo esc_html__( '初回設定と再確認', 'editorial-task-advisor' ); ?></span><h2><?php echo esc_html__( 'セットアップ', 'editorial-task-advisor' ); ?></h2></div>
				<span class="marr-pill <?php echo ! empty( $progress['complete'] ) ? 'good' : 'neutral'; ?>"><?php echo (int) $progress['ready']; ?>/<?php echo (int) $progress['total']; ?> <?php echo esc_html__( '必須項目完了', 'editorial-task-advisor' ); ?></span>
			</div>
			<p><?php echo wp_kses_post( Admin_UI_Format::html( '初めて使う時も、あとから設定を見直す時もここから進めます。<strong>必須・推奨・任意を分けて表示し、任意の未接続をエラー扱いしません。</strong>' ) ); ?></p>
			<div class="marr-setup-progress" role="progressbar" aria-valuemin="0" aria-valuemax="<?php echo esc_attr( (string) max( 1, (int) $progress['total'] ) ); ?>" aria-valuenow="<?php echo esc_attr( (string) min( max( 0, (int) $progress['ready'] ), max( 1, (int) $progress['total'] ) ) ); ?>" aria-label="<?php echo esc_attr__( '必須セットアップの進行状況', 'editorial-task-advisor' ); ?>"><span style="width:<?php echo esc_attr( (string) ( (int) $progress['total'] > 0 ? round( (int) $progress['ready'] / (int) $progress['total'] * 100 ) : 0 ) ); ?>%"></span></div>
			<nav class="marr-setup-steps" aria-label="<?php echo esc_attr__( 'セットアップ手順', 'editorial-task-advisor' ); ?>">
			<?php foreach ( $steps as $number => $row ) : $key = $row[1]; $ready = '' !== $key && isset( $groups[$key] ) && ! empty( $groups[$key]['ready'] ); $optional = '' !== $key && isset( $groups[$key] ) && ! empty( $groups[$key]['optional'] ); ?>
				<a class="<?php echo $step === $number ? 'is-active' : ''; ?> <?php echo $ready ? 'is-done' : ''; ?>"<?php if ( $step === $number ) { echo ' aria-current="step"'; } ?> href="<?php echo esc_url( add_query_arg( 'marr_setup_step', $number, $setup_url ) ); ?>"><span><?php echo (int) $number; ?></span><strong><?php echo esc_html( $row[0] ); ?></strong><?php if ( $ready ) : ?><small><?php echo esc_html__( '完了', 'editorial-task-advisor' ); ?></small><?php elseif ( $optional ) : ?><small><?php echo esc_html__( '任意', 'editorial-task-advisor' ); ?></small><?php endif; ?></a>
			<?php endforeach; ?>
			</nav>

			<div class="marr-setup-step-panel">
			<?php if ( 1 === $step ) : ?>
				<div class="marr-section-heading"><div><span class="marr-section-kicker"><?php echo esc_html__( 'STEP 1 ／ 推奨', 'editorial-task-advisor' ); ?></span><h3><?php echo esc_html__( 'まず、このサイトについて教えてください', 'editorial-task-advisor' ); ?></h3></div><span class="marr-pill <?php echo '' !== $profile_text ? 'good' : 'neutral'; ?>"><?php echo '' !== $profile_text ? esc_html__( '編集プロファイル設定済み', 'editorial-task-advisor' ) : esc_html__( 'あとから設定できます', 'editorial-task-advisor' ); ?></span></div>
				<p><?php echo wp_kses_post( Admin_UI_Format::html( 'AI編集部は公開記事から「現在の傾向」を読み取れますが、<strong>運営者が何を目指しているかは推測だけでは確定できません。</strong>サイトの目的、読者、運営者の経験、文体、避けたい表現などを自由に書いてください。' ) ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="marr-setup-profile-form"><?php wp_nonce_field( 'marr_save_rules' ); ?><input type="hidden" name="action" value="marr_save_rules"><input type="hidden" name="marr_back_view" value="setup"><input type="hidden" name="marr_back_setup_step" value="2"><textarea aria-label="<?php echo esc_attr__( '編集方針', 'editorial-task-advisor' ); ?>" name="custom_editorial_rules" rows="8" placeholder="<?php echo esc_attr__( '例：このサイトの目的、主な読者、運営者の経験、一人称、読者への呼びかけ、優先する情報源、避けたい表現、人間が必ず確認することなど', 'editorial-task-advisor' ); ?>"><?php echo esc_textarea( (string) ( $settings['custom_editorial_rules'] ?? '' ) ); ?></textarea><div class="marr-button-row"><button class="button button-primary" type="submit"><?php echo esc_html__( '保存して次へ', 'editorial-task-advisor' ); ?></button><a class="button" href="<?php echo esc_url( add_query_arg( 'marr_setup_step', 2, $setup_url ) ); ?>"><?php echo esc_html__( 'あとで設定する', 'editorial-task-advisor' ); ?></a><a class="button" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'rules', 'marr_back_view'=>'setup', 'marr_back_setup_step'=>1 ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( '詳しく設定', 'editorial-task-advisor' ); ?></a></div></form>
				<p class="description"><?php echo esc_html__( 'ここに書いた原文を保存します。AI接続前でも利用でき、AIが一方的に運営方針を書き換えることはありません。', 'editorial-task-advisor' ); ?></p>
				<?php if ( ! empty( $observed_cards ) ) : ?><details class="marr-profile-observed-setup"><summary><?php echo esc_html__( '公開記事から読み取った現在の傾向を見る', 'editorial-task-advisor' ); ?></summary><p class="description"><?php echo esc_html__( 'これは方針ではなく参考情報です。明示した編集プロファイルと食い違う場合は、運営者の指定を優先します。', 'editorial-task-advisor' ); ?></p><div class="marr-profile-observed-grid"><?php foreach ( $observed_cards as $card ) : ?><div><span><?php echo esc_html( (string) $card['label'] ); ?></span><strong<?php echo ! empty( $card['user_value'] ) ? ' data-aedfw-locale-preserve="user-content"' : ''; ?>><?php echo esc_html( (string) $card['value'] ); ?></strong></div><?php endforeach; ?></div></details><?php endif; ?>
				<section class="marr-setup-responsibilities"><h4><?php echo esc_html__( 'AI編集部との役割分担', 'editorial-task-advisor' ); ?></h4><p class="description"><?php echo esc_html__( '以下は公開記事から読み取った傾向ではなく、この製品の操作ルールです。', 'editorial-task-advisor' ); ?></p><div class="marr-setup-expectations"><div><strong><?php echo esc_html__( 'AI編集部がすること', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html__( 'サイトを確認し、優先作業と理由を提案します。', 'editorial-task-advisor' ); ?></span></div><div><strong><?php echo esc_html__( 'あなたがすること', 'editorial-task-advisor' ); ?></strong><span><?php echo $is_free ? esc_html__( 'おすすめと判断材料を確認します。必要ならWordPressで編集します。', 'editorial-task-advisor' ) : esc_html__( '必要な原稿作成を開始し、完成原稿を確認して公開・差し替えを判断します。', 'editorial-task-advisor' ); ?></span></div><div><strong><?php echo esc_html__( 'AIが自動でしないこと', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html__( '原稿生成の開始、公開、予約公開、公開記事の差し替え、削除は自動実行しません。', 'editorial-task-advisor' ); ?></span></div></div></section>
			<?php elseif ( $step === $last_step ) : ?>
				<div class="marr-section-heading"><div><span class="marr-section-kicker">STEP <?php echo (int) $last_step; ?></span><h3><?php echo ! empty( $progress['complete'] ) ? esc_html__( '準備できました', 'editorial-task-advisor' ) : esc_html__( 'あと少しで準備完了です', 'editorial-task-advisor' ); ?></h3></div><span class="marr-pill <?php echo ! empty( $progress['complete'] ) ? 'good' : 'bad'; ?>"><?php echo ! empty( $progress['complete'] ) ? esc_html__( '必須項目完了', 'editorial-task-advisor' ) : esc_html__( '未完了あり', 'editorial-task-advisor' ); ?></span></div>
				<div class="marr-setup-final-grid"><div><strong><?php echo esc_html__( '編集プロファイル', 'editorial-task-advisor' ); ?></strong><small><?php echo '' !== $profile_text ? esc_html__( '設定済み', 'editorial-task-advisor' ) : esc_html__( '未設定（推奨・あとから設定可）', 'editorial-task-advisor' ); ?></small></div><?php foreach ( $groups as $group ) : ?><div><strong><?php echo esc_html( (string) $group['label'] ); ?></strong><small><?php echo ! empty( $group['ready'] ) ? esc_html__( '準備済み', 'editorial-task-advisor' ) : ( ! empty( $group['optional'] ) ? esc_html__( '未接続でも利用可', 'editorial-task-advisor' ) : esc_html__( '設定が必要', 'editorial-task-advisor' ) ); ?></small></div><?php endforeach; ?></div>
				<p><strong><?php echo esc_html__( 'AIは下書きまで。公開はあなたが決めます。', 'editorial-task-advisor' ); ?></strong> <?php echo esc_html__( 'セットアップはいつでも戻って確認できます。', 'editorial-task-advisor' ); ?></p><details class="marr-profile-detail-group"><summary><strong><?php echo esc_html__( '毎日の自動チェック時刻について', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html__( '必要な場合だけ確認', 'editorial-task-advisor' ); ?></span></summary><div class="marr-profile-detail-body"><p><?php echo esc_html__( '毎日の自動チェック時刻はサイトのタイムゾーンで設定できます。指定時刻以降にWordPressが次に処理できるタイミングで、サイト状態と今日のおすすめを更新します。', 'editorial-task-advisor' ); ?></p><p><a href="<?php echo esc_url( $this->settings_url( 'automation', 'marr-auto-operation-setting' ) ); ?>"><?php echo esc_html__( '動作設定で確認', 'editorial-task-advisor' ); ?></a></p></div></details>
				<?php if ( empty( $progress['complete'] ) ) : ?><div class="notice notice-warning inline"><p><?php echo esc_html__( '必須項目に未完了があります。前の手順で「設定が必要」と表示された項目を確認してください。', 'editorial-task-advisor' ); ?></p></div><div class="marr-button-row"><a class="button button-primary" href="<?php echo esc_url( add_query_arg( 'marr_setup_step', $first_incomplete_step, $setup_url ) ); ?>"><?php echo esc_html__( '未完了の項目を確認', 'editorial-task-advisor' ); ?></a></div><?php else : ?><div class="marr-button-row"><a class="button button-primary" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'dashboard' ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( '今日のおすすめを見る', 'editorial-task-advisor' ); ?></a><a class="button" href="<?php echo esc_url( $this->settings_url( 'automation', 'marr-auto-operation-setting' ) ); ?>"><?php echo esc_html__( '毎日の自動チェックを設定', 'editorial-task-advisor' ); ?></a></div><?php endif; ?>
			<?php else : $key = (string) ( $steps[$step][1] ?? '' ); $group = isset( $groups[$key] ) ? $groups[$key] : null; ?>
				<?php if ( ! is_array( $group ) ) : ?><div class="notice notice-error inline"><p><?php echo esc_html__( 'このセットアップ項目は現在の製品エディションでは利用しません。', 'editorial-task-advisor' ); ?></p></div><?php else : $is_optional = ! empty( $group['optional'] ); $group_tone = ! empty( $group['ready'] ) ? 'good' : ( $is_optional && ! $google_configured ? 'neutral' : ( $is_optional ? 'warn' : 'bad' ) ); $group_status = ! empty( $group['ready'] ) ? __( '準備済み', 'editorial-task-advisor' ) : ( $is_optional && ! $google_configured ? __( '任意・未接続', 'editorial-task-advisor' ) : ( $is_optional ? __( '要確認', 'editorial-task-advisor' ) : __( '設定が必要', 'editorial-task-advisor' ) ) ); ?>
				<div class="marr-section-heading"><div><span class="marr-section-kicker">STEP <?php echo (int) $step; ?> ／ <?php echo esc_html( (string) $group['level'] ); ?></span><h3><?php echo esc_html( (string) $group['label'] ); ?></h3></div><span class="marr-pill <?php echo esc_attr( $group_tone ); ?>"><?php echo esc_html( $group_status ); ?></span></div>
				<?php
				$completed_checks = array_values( array_filter( (array) $group['items'], static function ( $item ) { return ! empty( $item['ok'] ); } ) );
				$pending_checks = array_values( array_filter( (array) $group['items'], static function ( $item ) { return empty( $item['ok'] ); } ) );
				foreach ( array( 'pending' => $pending_checks, 'completed' => $completed_checks ) as $check_state => $check_items ) :
					if ( empty( $check_items ) ) { continue; }
				?>
				<?php if ( 'completed' === $check_state ) : ?><details class="marr-setup-completed"><summary><?php echo esc_html__( '確認済みの項目を表示', 'editorial-task-advisor' ); ?> <span><?php echo esc_html( Admin_UI_Format::count( count( $completed_checks ), 'item' ) ); ?></span></summary><?php endif; ?>
				<div class="marr-setup-checks"><?php foreach ( $check_items as $item ) : $item_ok = ! empty( $item['ok'] ); $item_tone = $item_ok ? 'good' : ( $is_optional && ! $google_configured ? 'neutral' : ( $is_optional ? 'warn' : 'bad' ) ); $item_label = $item_ok ? __( '完了', 'editorial-task-advisor' ) : ( $is_optional && ! $google_configured ? __( '任意', 'editorial-task-advisor' ) : __( '要確認', 'editorial-task-advisor' ) ); ?><div><span class="marr-pill <?php echo esc_attr( $item_tone ); ?>"><?php echo esc_html( $item_label ); ?></span><strong><?php echo esc_html( (string) ( $item['label'] ?? '' ) ); ?></strong><small><?php echo esc_html( (string) ( $item['detail'] ?? '' ) ); ?></small></div><?php endforeach; ?></div>
				<?php if ( 'completed' === $check_state ) : ?></details><?php endif; ?>
				<?php endforeach; ?>
				<?php if ( 'environment' === $key ) : ?>
					<?php if ( $is_free ) : ?><p><?php echo esc_html__( 'Freeでは記事生成AIの接続は不要です。WordPress環境と保存データを確認できれば、サイト分析を開始できます。', 'editorial-task-advisor' ); ?></p><?php else : $ai_connection = Service_Connection::ai(); ?><p><?php echo esc_html__( '記事の調査・文章・画像生成に使うAIへ接続します。', 'editorial-task-advisor' ); ?></p><p><?php echo esc_html__( '未接続の場合は、OpenAI APIを利用できるアカウントと、サーバー設定を変更できる管理者の作業が必要です。', 'editorial-task-advisor' ); ?></p><p class="description"><?php echo esc_html__( 'API利用料はプラグイン料金とは別です。サーバー設定を変更できない場合は、下の手順を管理者に依頼してください。', 'editorial-task-advisor' ); ?></p><div class="marr-connection-status <?php echo esc_attr( (string) $ai_connection['state_tone'] ); ?>"><strong>AI：OpenAI ／ <?php echo esc_html( (string) $ai_connection['state_label'] ); ?></strong><span><?php echo esc_html( (string) $ai_connection['source_label'] ); ?></span></div><div class="marr-setup-howto"><strong><?php echo esc_html__( 'OpenAI APIキーを用意する手順', 'editorial-task-advisor' ); ?></strong><ol><li><?php echo esc_html__( 'OpenAI API Platformで、このサイト用に使うProjectを開きます。', 'editorial-task-advisor' ); ?></li><li><?php echo esc_html__( 'Projectの「API Keys」で「Create new secret key」を選び、専用キーを作成します。', 'editorial-task-advisor' ); ?></li><li><?php echo esc_html__( '作成直後に表示されるキーを安全な場所へ控えます。完全なシークレットキーは後から再表示できないため、失った場合は新しいキーを作成します。', 'editorial-task-advisor' ); ?></li><li><?php echo esc_html__( '下の技術情報にある1行を', 'editorial-task-advisor' ); ?><code>wp-config.php</code><?php echo esc_html__( 'へ追加し、専用キー部分を取得した値へ置き換えます。', 'editorial-task-advisor' ); ?></li><li><?php echo esc_html__( '保存後、この画面へ戻って「OpenAIへの接続を確認」を押します。', 'editorial-task-advisor' ); ?></li></ol><p><a href="https://platform.openai.com/api-keys" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'OpenAIのAPIキー管理画面を開く ↗', 'editorial-task-advisor' ); ?></a> ／ <a href="https://help.openai.com/en/articles/4936850-where-do-i-find-my-openai-api-key" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'OpenAI公式のAPIキー案内を見る ↗', 'editorial-task-advisor' ); ?></a></p></div><details class="marr-technical-setup"><summary><?php echo esc_html__( 'サーバーへ登録する値を見る', 'editorial-task-advisor' ); ?></summary><p><code><?php echo esc_html__( 'define( \'MARR_OPENAI_API_KEY\', \'専用プロジェクトキー\' );', 'editorial-task-advisor' ); ?></code></p><small><?php echo esc_html__( '旧バージョンとの互換性のため、この設定名を使用しています。APIキーをWordPress DBへ保存しません。APIキーを公開ページ、記事本文、サポート依頼文へ貼り付けないでください。', 'editorial-task-advisor' ); ?></small></details><div class="marr-button-row"><?php $this->action_form( 'test_api', __( 'OpenAIへの接続を確認', 'editorial-task-advisor' ), 'primary', array( 'marr_return_view' => 'setup', 'marr_return_setup_step' => 2 ) ); ?></div><?php endif; ?>
				<?php elseif ( 'google' === $key ) : ?><p><?php echo esc_html__( 'Search Console / Analyticsは任意です。接続しなくても利用でき、接続すると実際の検索・アクセス実績を判断材料へ追加できます。', 'editorial-task-advisor' ); ?></p><div class="marr-button-row"><?php if ( ! empty( $oauth_status['connected'] ) ) : ?><a class="button button-primary" href="<?php echo esc_url( $this->settings_url( 'google', 'marr-google-settings' ) ); ?>"><?php echo esc_html__( 'Search Console / Analyticsを設定', 'editorial-task-advisor' ); ?></a><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="marr_google_oauth_disconnect"><?php wp_nonce_field( 'marr_google_oauth_disconnect' ); ?><button type="submit" class="button"><?php echo esc_html__( 'Google接続を解除', 'editorial-task-advisor' ); ?></button></form><?php elseif ( ! empty( $oauth_status['configured'] ) ) : ?><a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=marr_google_oauth_start' ), 'marr_google_oauth_start' ) ); ?>"><?php echo esc_html__( 'Googleと接続', 'editorial-task-advisor' ); ?></a><a class="button" href="<?php echo esc_url( $this->settings_url( 'google', 'marr-google-settings' ) ); ?>"><?php echo esc_html__( '対象データを設定', 'editorial-task-advisor' ); ?></a><?php else : ?><a class="button button-primary" href="<?php echo esc_url( $this->settings_url( 'google', 'marr-google-settings' ) ); ?>"><?php echo esc_html__( 'Googleデータを設定', 'editorial-task-advisor' ); ?></a><?php endif; ?><?php $this->action_form( 'test_google', __( 'Googleへの接続を確認', 'editorial-task-advisor' ), 'secondary', array( 'marr_return_view' => 'setup', 'marr_return_setup_step' => 4 ) ); ?></div><?php if ( empty( $oauth_status['configured'] ) ) : ?><p class="description"><?php echo esc_html__( '未接続は異常ではありません。あとから接続できます。', 'editorial-task-advisor' ); ?></p><details class="marr-technical-setup"><summary><?php echo esc_html__( 'Googleアカウントで接続するための準備', 'editorial-task-advisor' ); ?></summary><p><?php echo esc_html__( 'OAuth用のクライアントID・シークレットは配布ZIPへ埋め込みません。サーバー側で設定すると「Googleと接続」を利用できます。現在のサービスアカウント方式も引き続き利用できます。', 'editorial-task-advisor' ); ?></p></details><?php endif; ?>
				<?php elseif ( 'cost' === $key ) : ?><p><?php echo esc_html__( '今月のAI予算を決めます。1件ごとの異常な費用はAI編集部が内部で停止します。参考為替レートの自動取得は任意です。', 'editorial-task-advisor' ); ?></p><div class="marr-button-row"><a class="button button-primary" href="<?php echo esc_url( $this->settings_url( 'cost', 'marr-monthly-budget' ) ); ?>"><?php echo esc_html__( 'AI費用を設定', 'editorial-task-advisor' ); ?></a></div>
				<?php elseif ( 'content' === $key ) : ?><?php if ( $is_free ) : ?><p><?php echo esc_html__( '公開記事の情報を同期すると、サイト全体を比較して今日のおすすめを出せます。', 'editorial-task-advisor' ); ?></p><div class="marr-button-row"><?php $this->action_form( 'sync_corpus', __( '記事データを更新', 'editorial-task-advisor' ), 'primary', array( 'marr_return_view' => 'setup', 'marr_return_setup_step' => $step ) ); ?></div><?php else : ?><p><?php echo esc_html__( 'AIが公開記事へ直接書き込まないよう、確認用下書きを保存する作業ユーザーと権限を安全な状態にします。', 'editorial-task-advisor' ); ?></p><div class="marr-button-row"><?php $this->action_form( 'prepare_workspace', __( '確認用下書きを準備', 'editorial-task-advisor' ), 'primary', array( 'marr_return_view' => 'setup', 'marr_return_setup_step' => $step ) ); ?><?php $this->action_form( 'sync_corpus', __( '記事データを更新', 'editorial-task-advisor' ), 'secondary', array( 'marr_return_view' => 'setup', 'marr_return_setup_step' => $step ) ); ?><a class="button" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'rules', 'marr_back_view'=>'setup', 'marr_back_setup_step'=>$step ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( '編集プロファイルを確認', 'editorial-task-advisor' ); ?></a></div><?php endif; ?>
				<?php endif; ?>
				<div class="marr-step-navigation"><a class="button" href="<?php echo esc_url( add_query_arg( 'marr_setup_step', max( 1, $step - 1 ), $setup_url ) ); ?>"><?php echo esc_html__( '前の手順へ', 'editorial-task-advisor' ); ?></a><a class="button button-primary" href="<?php echo esc_url( add_query_arg( 'marr_setup_step', min( $last_step, $step + 1 ), $setup_url ) ); ?>"><?php echo esc_html__( '次の手順へ', 'editorial-task-advisor' ); ?></a></div>
				<?php endif; ?>
			<?php endif; ?>
			</div>
		</section>
		<?php
	}

	private function should_show_last_notice( $last ) {
		if ( ! is_array( $last ) || empty( $last['message'] ) || empty( $last['created_at'] ) ) {
			return false;
		}
		$type = (string) ( $last['type'] ?? '' );
		$run_id = (int) ( $last['run_id'] ?? 0 );
		if ( 'error' !== $type && $run_id < 1 ) {
			return false;
		}
		$timestamp = strtotime( (string) $last['created_at'] . ' UTC' );
		return false !== $timestamp && time() - $timestamp <= DAY_IN_SECONDS;
	}

	private function dashboard_topic_panel() {
		$rows = array_values(
			array_filter(
				Opportunity::recent( 12 ),
				static function ( $row ) {
					return in_array( (string) ( $row['action'] ?? '' ), array( 'new_article_review', 'new_article_sensitive_review', 'watch' ), true );
				}
			)
		);
		?>
		<section class="marr-panel marr-dashboard-topics marr-dashboard-only marr-dashboard-widget" id="marr-dashboard-topics" data-marr-dashboard-widget="topics">
			<div class="marr-section-heading"><div><span class="marr-section-kicker">次に書けそうな企画</span><h2>このサイトに合う、新しい記事テーマ候補</h2></div><span class="marr-count-badge"><?php echo esc_html( Admin_UI_Format::count( count( $rows ), 'item' ) ); ?></span></div>
			<p class="description">Search Consoleで実際に使われた検索語と、公開中の記事全体を照らし合わせた候補です。今日の最優先が既存記事の改善でも、今後の企画候補として確認できます。</p>
			<?php if ( ! empty( $rows ) ) : ?>
			<div class="marr-dashboard-topic-list">
				<?php foreach ( array_slice( $rows, 0, 3 ) as $row ) : ?>
					<div><div><strong><?php echo wp_kses( $this->user_content_html( (string) ( $row['query_text'] ?? '' ) ), self::USER_CONTENT_ALLOWED_HTML ); ?></strong><small><?php echo esc_html( Opportunity::action_label( (string) ( $row['action'] ?? '' ) ) ); ?> ／ <?php echo esc_html( Admin_UI_Format::text( 'Google表示 {impressions}', array( 'impressions'=>Admin_UI_Format::count( (float) ( $row['impressions'] ?? 0 ), 'impression' ) ) ) ); ?></small></div><a class="button button-small" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'new', 'marr_topic'=>(string) ( $row['query_text'] ?? '' ) ), admin_url( 'admin.php' ) ) ); ?>">タイトル案を見る</a></div>
				<?php endforeach; ?>
			</div>
			<div class="marr-button-row"><a class="button" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'new' ), admin_url( 'admin.php' ) ) . '#marr-new-article' ); ?>">候補をすべて見る</a><a class="button" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'new' ), admin_url( 'admin.php' ) ) ); ?>">自分でタイトルを指定</a></div>
			<?php else : ?>
			<div class="marr-empty-state"><strong>現在は新規記事として強くおすすめするテーマはありません</strong><span>既存記事で答えられる検索意図は新規候補から外しています。これは記事を増やさない方がよいという今日の判断とは別で、企画候補の一覧だけが現在空という意味です。</span></div>
			<?php endif; ?>
		</section>
		<?php
	}

	private function explainability_panel( array $snapshot ) {
		$latest = isset( $snapshot['latest_analysis'] ) && is_array( $snapshot['latest_analysis'] ) ? $snapshot['latest_analysis'] : array();
		?>
		<section class="marr-panel marr-explainability marr-view-guide" id="marr-explainability">
			<div class="marr-section-heading">
				<div><span class="marr-section-kicker">仕組みと根拠</span><h2>何を根拠に、何をしている？</h2></div>
				<span class="marr-pill <?php echo ! empty( $snapshot['analysis_ready'] ) ? 'good' : 'neutral'; ?>"><?php echo esc_html( $this->plugin_ui_value( (string) ( $latest['status'] ?? '要更新' ) ) ); ?></span>
			</div>
			<p><?php echo wp_kses_post( Admin_UI_Format::html( '改善する記事を選ぶ時は、<strong>公開中の記事全体、Google検索データ（Google Search Console）、Googleアクセス解析（Google Analytics）、サイト内部の状態</strong>などを確認します。おすすめの順位は、保存済みデータと決められたルールから計算します。AIが理由なく記事を選ぶ仕組みではありません。' ) ); ?></p>
			<div class="marr-explain-pipeline" aria-label="判断から下書きまでの流れ">
				<?php foreach ( (array) ( array_slice( (array) ( $snapshot['pipeline'] ?? array() ), 0, Commercial::is_free_code() ? 3 : 6 ) ) as $step ) : ?>
					<div class="marr-explain-step"><span><?php echo (int) ( $step['step'] ?? 0 ); ?></span><div><strong><?php echo esc_html( $this->plugin_ui_value( (string) ( $step['title'] ?? '' ) ) ); ?></strong><small><?php echo esc_html( $this->plugin_ui_value( (string) ( $step['detail'] ?? '' ) ) ); ?></small></div></div>
				<?php endforeach; ?>
			</div>
			<h3>現在、判断材料にできるデータ</h3>
			<div class="marr-source-grid">
				<?php foreach ( (array) ( $snapshot['items'] ?? array() ) as $item ) : ?>
					<div class="marr-source-card <?php echo esc_attr( (string) ( $item['tone'] ?? 'neutral' ) ); ?>">
						<div class="marr-source-title"><strong><?php echo esc_html( $this->plugin_ui_value( (string) ( $item['label'] ?? '' ) ) ); ?></strong><span><?php echo esc_html( $this->plugin_ui_value( (string) ( $item['status'] ?? '' ) ) ); ?></span></div>
						<p><?php echo esc_html( $this->plugin_ui_value( (string) ( $item['purpose'] ?? '' ) ) ); ?></p>
						<small><?php echo esc_html( $this->plugin_ui_value( (string) ( $item['detail'] ?? '' ) ) ); ?></small>
						<?php $source_label = (string) ( $item['label'] ?? '' ); $source_status = (string) ( $item['status'] ?? '' ); ?>
						<?php if ( 'Googleアクセス解析（Google Analytics）' === $source_label && '未接続' === $source_status ) : ?><p class="marr-source-action"><a class="button button-small" href="<?php echo esc_url( $this->settings_url( 'google', 'marr-ga4-setting' ) ); ?>">Google Analyticsを設定</a></p><?php endif; ?>
						<?php if ( 'Google検索データ（Google Search Console）' === $source_label && '未接続' === $source_status ) : ?><p class="marr-source-action"><a class="button button-small" href="<?php echo esc_url( $this->settings_url( 'google', 'marr-gsc-setting' ) ); ?>">Search Consoleを設定</a></p><?php endif; ?>
					</div>
				<?php endforeach; ?>
			</div>
			<?php $search_ai = isset( $snapshot['search_ai_evidence'] ) && is_array( $snapshot['search_ai_evidence'] ) ? $snapshot['search_ai_evidence'] : array(); ?>
			<?php if ( ! empty( $search_ai ) ) : ?>
			<div class="marr-search-ai-evidence">
				<div class="marr-section-heading"><div><span class="marr-section-kicker"><?php echo esc_html( Editorial_Understanding::text( '検索・AI検索の判断材料' ) ); ?></span><h3><?php echo esc_html( Editorial_Understanding::text( 'SEOとGoogleのAI検索では、何を使っている？' ) ); ?></h3></div><span class="marr-pill neutral"><?php echo esc_html( Editorial_Understanding::text( '根拠を分離表示' ) ); ?></span></div>
				<p><?php echo esc_html( $this->plugin_ui_value( (string) ( $search_ai['principle'] ?? '' ) ) ); ?></p>
				<div class="marr-search-ai-used"><?php foreach ( (array) ( $search_ai['used'] ?? array() ) as $row ) : ?><div><strong><?php echo esc_html( $this->plugin_ui_value( (string) ( $row['source'] ?? '' ) ) ); ?></strong><span><?php echo esc_html( $this->plugin_ui_value( (string) ( $row['kind'] ?? '' ) ) ); ?></span><small><?php echo esc_html( $this->plugin_ui_value( (string) ( $row['detail'] ?? '' ) ) ); ?></small></div><?php endforeach; ?></div>
				<details class="marr-search-ai-not-used"><summary><strong><?php echo esc_html( Editorial_Understanding::text( '使用していないものも確認する' ) ); ?></strong></summary><ul><?php foreach ( (array) ( $search_ai['not_used'] ?? array() ) as $item ) : ?><li><?php echo esc_html( $this->plugin_ui_value( (string) $item ) ); ?></li><?php endforeach; ?></ul><p><?php echo esc_html( $this->plugin_ui_value( (string) ( $search_ai['dedicated_genai_report_note'] ?? '' ) ) ); ?></p></details>
				<p class="description"><a href="<?php echo esc_url( (string) ( $search_ai['official_guidance_url'] ?? '' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( Editorial_Understanding::text( 'Google Search Centralの公式ガイドを見る' ) ); ?> ↗</a></p>
			</div>
			<?php endif; ?>
			<?php if ( Commercial::is_free_code() ) : ?><h3><?php echo esc_html( Admin_UI_Format::text( 'Freeで作る下書き' ) ); ?></h3><p><?php echo esc_html( Admin_UI_Format::text( 'ローカルでは構成案とリライト計画を作れます。AI送信に同意すると、別の未公開下書きに文章が保存されます。この送信ではWeb調査、画像生成、SEO項目の保存、公開記事の更新は行いません。' ) ); ?></p><?php else : ?>
<h3>記事を選んだ後、何を根拠に原稿を作る？</h3>
			<div class="marr-generation-grid">
				<?php foreach ( (array) ( $snapshot['generation_items'] ?? array() ) as $item ) : ?>
					<div class="marr-generation-item"><strong><?php echo esc_html( $this->plugin_ui_value( (string) ( $item['label'] ?? '' ) ) ); ?></strong><span><?php echo esc_html( $this->plugin_ui_value( (string) ( $item['detail'] ?? '' ) ) ); ?></span></div>
				<?php endforeach; ?>
			</div>
			<div class="marr-explain-note"><strong>情報源の確認</strong><span>AIが実際に検索・閲覧したページと、記事の根拠として使う情報源が一致しているか確認します。必要な根拠を確認できない場合は、記事を変更せずに処理を停止します。</span></div><details class="marr-inline-help"><summary>技術情報を見る</summary><p>この「情報源の確認」を内部ではprovenance検証と呼びます。Web検索のsources、open、find等の記録と保存済み出典URLを照合します。</p></details>
			<h3>実際に何を作る・変更する？</h3>
			<div class="marr-output-grid">
			<?php foreach ( (array) ( $snapshot['output_map'] ?? array() ) as $mode => $map ) : ?>
				<div class="marr-output-card"><strong><?php echo esc_html( $this->plugin_ui_value( (string) ( $map['title'] ?? '' ) ) ); ?></strong>
				<?php if ( ! empty( $map['changes'] ) ) : ?><p><b>作成・変更:</b> <?php echo esc_html( implode( ', ', $this->plugin_ui_values( array_map( 'strval', (array) $map['changes'] ) ) ) ); ?></p><?php endif; ?>
				<?php if ( ! empty( $map['creates'] ) ) : ?><p><b>作成:</b> <?php echo esc_html( implode( ', ', $this->plugin_ui_values( array_map( 'strval', (array) $map['creates'] ) ) ) ); ?></p><?php endif; ?>
				<?php if ( ! empty( $map['sets'] ) ) : ?><p><b>設定:</b> <?php echo esc_html( implode( ', ', $this->plugin_ui_values( array_map( 'strval', (array) $map['sets'] ) ) ) ); ?></p><?php endif; ?>
				<?php if ( ! empty( $map['keeps'] ) ) : ?><p><b>維持:</b> <?php echo esc_html( implode( ', ', $this->plugin_ui_values( array_map( 'strval', (array) $map['keeps'] ) ) ) ); ?></p><?php endif; ?>
				<?php if ( ! empty( $map['never'] ) ) : ?><p><b>自動ではしない:</b> <?php echo esc_html( implode( ', ', $this->plugin_ui_values( array_map( 'strval', (array) $map['never'] ) ) ) ); ?></p><?php endif; ?>
				<?php if ( ! empty( $map['note'] ) ) : ?><small><?php echo esc_html( $this->plugin_ui_value( (string) $map['note'] ) ); ?></small><?php endif; ?>
				</div>
			<?php endforeach; ?>
			</div>


			<?php endif; ?>
			<div class="marr-explain-note"><strong>記事が勝手に変わる？</strong><span>変わりません。分析・おすすめ更新では公開記事を変更せず、原稿作成も自動では始めません。あなたが原稿作成を開始した後も、最終の公開・差し替えは人間が行います。</span></div>
			<?php if ( ! empty( $latest['created_at'] ) ) : $latest_line = Admin_UI_Format::text( '最新の改善分析: {date} ／ {articles}。詳しい数値は各記事の「詳しい判断材料を見る」から確認できます。', array( 'date'=>$this->plugin_ui_datetime( (string) $latest['created_at'] ), 'articles'=>Admin_UI_Format::count( (int) ( $latest['post_count'] ?? 0 ), 'article' ) ) ); ?><p class="description"><?php echo esc_html( $this->plugin_ui_value( $latest_line ) ); ?></p><?php endif; ?>
		</section>
		<?php
	}

	private function portability_audit() {
		$audit = Portability_Audit::snapshot();
		$labels = array(
			'site-specific' => '自サイト専用',
			'integration' => '外部連携',
			'partially-portable' => '一部汎用化済み',
			'portable-ready' => '汎用コア候補',
		);
		?>
		<details class="marr-panel marr-fold marr-portability marr-view-advanced">
			<summary><strong>商品化準備監査</strong><span>読取専用 / 現行サイトの結合点</span></summary>
			<div class="marr-fold-body">
				<h2>商品化準備監査</h2>
				<p class="description">この監査は、現行プラグインの自サイト専用部分・外部製品連携・汎用コア候補を可視化するだけです。設定保存、HTTP通信、OpenAI/Google API呼出し、記事変更、DB書込みは行いません。販売版そのものを有効化する機能ではありません。</p>
				<table class="widefat striped">
					<thead><tr><th>領域</th><th>分類</th><th>現在</th><th>販売版での目標</th></tr></thead>
					<tbody>
					<?php foreach ( (array) $audit['items'] as $item ) : ?>
						<tr>
							<td><strong><?php echo esc_html( (string) $item['area'] ); ?></strong></td>
							<td><?php echo esc_html( isset( $labels[ $item['classification'] ] ) ? $labels[ $item['classification'] ] : (string) $item['classification'] ); ?></td>
							<td><?php echo esc_html( (string) $item['current'] ); ?></td>
							<td><?php echo esc_html( (string) $item['target'] ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p class="description">監査形式: <?php echo esc_html( (string) $audit['contract'] ); ?> ／ 生成: <?php echo esc_html( (string) $audit['generated_at_utc'] ); ?> UTC。この監査は読取専用で、記事生成や公開の実行経路を変更しません。</p>
			</div>
		</details>
		<?php
	}


	private function user_content_html( $value ) {
		return '<span data-aedfw-locale-preserve="user-content">' . esc_html( (string) $value ) . '</span>';
	}

	/** Translate the stable presentation template before inserting dynamic values. */

	private function plugin_ui_format( $template, ...$values ) {
		return Admin_UI_Format::text( (string) $template, $values );
	}

	private function plugin_status_label( $state ) {
		$labels = array( 'ok'=>'正常', 'ready'=>'準備済み', 'unknown'=>'未確認', 'unavailable'=>'利用できません', 'missing'=>'未設定', 'warning'=>'要確認', 'failed'=>'失敗', 'error'=>'エラー', 'pending'=>'待機中', 'candidate'=>'候補', 'reuse'=>'再利用', 'not_checked'=>'未確認', 'needs_review'=>'要確認', 'not_available'=>'利用できません', 'unsupported'=>'未対応', 'skipped'=>'未実施', 'pass'=>'正常', 'fail'=>'要確認', 'info'=>'参考情報', 'healthy'=>'正常', 'attention'=>'要確認', 'observed'=>'確認済み', 'advanced'=>'次の段階へ進行', 'draft'=>'下書き', 'recommendation_current'=>'おすすめは最新です', 'recommendation_ready'=>'おすすめを更新しました', 'waiting_retry'=>'再試行待ち' );
		$key = sanitize_key( (string) $state );
		return $this->plugin_ui_value( $labels[ $key ] ?? '未確認' );
	}

	private function reasoning_effort_label( $effort ) {
		$labels = array( 'low'=>'軽め', 'medium'=>'標準', 'high'=>'丁寧', 'xhigh'=>'かなり丁寧', 'max'=>'最大', 'none'=>'追加の思考なし', 'minimal'=>'最小', 'default'=>'標準' );
		return $this->plugin_ui_value( $labels[ (string) $effort ] ?? '未確認' );
	}

	private function affiliate_provider_label( $provider ) {
		$labels = array( 'manual-affiliate'=>'手動登録', 'rakuten-advertising'=>'Rakuten Advertising', 'awin'=>'Awin' );
		return $this->plugin_ui_value( $labels[ (string) $provider ] ?? '未確認' );
	}

	private function ui_count_argument( $number, $unit = 'item' ) {
		return array( 'type'=>'count', 'value'=>$number, 'unit'=>$unit );
	}

	/** Store source templates and typed arguments, never a locale-specific sentence. */

	private function typed_notice( $template, array $values = array(), array $user_indices = array(), array $technical_indices = array() ) {
		foreach ( $values as $index => $value ) {
			if ( ! in_array( $index, $user_indices, true ) && ! in_array( $index, $technical_indices, true ) && is_string( $value ) ) { $values[ $index ] = Admin_UI_Localization::canonical_source( $value ); }
		}
		return array( 'template' => Admin_UI_Localization::canonical_source( (string) $template ), 'values' => $values, 'user_indices' => $user_indices, 'technical_indices' => $technical_indices );
	}

	private function notice_message_html( array $message ) {
		$typed = isset( $message['typed_notice'] ) && is_array( $message['typed_notice'] ) ? $message['typed_notice'] : null;
		// Computed presentation segments share whole-template formatting. Their
		// quantity descriptors remain data until the current-locale render.
		if ( isset( $typed['template'], $typed['arguments'] ) && is_array( $typed['arguments'] ) ) {
			$html = Admin_UI_Format::html( (string) $typed['template'], $typed['arguments'] );
			foreach ( (array) ( $typed['parts'] ?? array() ) as $part ) { $html .= ' ' . $this->notice_message_html( array( 'typed_notice' => $part ) ); }
			return $html;
		}

		if ( ! $typed && preg_match( '/^(\d+)項目が要確認です。「原稿作成前の安全確認結果」を確認してください。$/u', (string) ( $message['text'] ?? '' ), $old_preflight ) ) {
			$typed = $this->typed_notice( '確認が必要: %s。「原稿作成前の安全確認結果」を確認してください。', array( $this->ui_count_argument( (int) $old_preflight[1] ) ) );
		}
		if ( ! $typed || ! isset( $typed['template'], $typed['values'], $typed['user_indices'] ) ) { return esc_html( $this->plugin_ui_value( (string) ( $message['text'] ?? '' ) ) ); }
		$typed = $this->notice_with_unit_arguments( $typed );
		$values = array();
		foreach ( (array) $typed['values'] as $index => $value ) {
			if ( is_array( $value ) && isset( $value['type'], $value['value'] ) && in_array( $value['type'], array( 'count', 'unit', 'number' ), true ) ) {
				$values[] = esc_html( 'number' === $value['type'] ? Admin_UI_Format::number( $value['value'], $value['decimals'] ?? null ) : Admin_UI_Format::unit( $value['value'], $value['unit'] ?? 'item', $value['decimals'] ?? null ) );
				continue;
			}
			$values[] = in_array( $index, (array) $typed['user_indices'], true ) ? $this->user_content_html( $value ) : ( in_array( $index, (array) ( $typed['technical_indices'] ?? array() ), true ) ? '<code data-aedfw-locale-preserve="technical-token">' . esc_html( (string) $value ) . '</code>' : ( is_numeric( $value ) ? $value : esc_html( $this->plugin_ui_value( (string) $value ) ) ) );
		}
		$html = vsprintf( esc_html( $this->plugin_ui_value( (string) $typed['template'] ) ), $values );
		foreach ( (array) ( $typed['parts'] ?? array() ) as $part ) { $html .= ' ' . $this->notice_message_html( array( 'typed_notice' => $part ) ); }
		return $html;
	}

	/** Present a still-cached predecessor notice without rewriting its saved data. */

	private function notice_with_unit_arguments( array $typed ) {
		$rules = array(
			'サイトの記事データを%d/%d件更新しました。' => array( 'サイトの記事データ更新: %s / %s。', array( 0=>'record', 1=>'record' ) ),
			'同じ収益CSVはすでに取り込み済みです。二重計上はしていません（%d行・確定¥%s）。' => array( '同じ収益CSVはすでに取り込み済みです。二重計上はしていません（%s・確定¥%s）。', array( 0=>'row' ) ),
			'%sの収益CSVを%d行取り込みました。確定%d行・確定¥%sです。改善おすすめを更新すると重要記事の保護判断へ反映されます。' => array( '%sの収益CSVを取り込みました。取込: %s、確定: %s・確定¥%sです。改善おすすめを更新すると重要記事の保護判断へ反映されます。', array( 1=>'row', 2=>'row' ) ),
			'Google検索・アクセス・サイト内部のデータを確認し、%d/%d記事の改善おすすめと検索テーマ候補%d件（新規記事候補%d件）を更新しました。' => array( '改善おすすめ更新: %s / %s。検索テーマ候補: %s（新規記事候補: %s）。Google検索・アクセス・サイト内部のデータを確認しました。', array( 0=>'article', 1=>'article', 2=>'candidate', 3=>'candidate' ) ),
			'Google検索の詳細データは%d/%d日まで準備済みです。' => array( 'Google検索の詳細データ準備済み: %s / %s。', array( 0=>'day', 1=>'day' ) ),
			'内部リンク候補の確認を完了しました。候補%d件、自動追加の安全条件を満たす候補%d件、今回は候補にしなかった対象%d件です。この操作ではInternal Links Managerへの書き込みは行っていません。' => array( '内部リンク候補の確認を完了しました。候補: %s、自動追加の安全条件を満たす候補: %s、今回は候補にしなかった対象: %s。この操作ではInternal Links Managerへの書き込みは行っていません。', array( 0=>'candidate', 1=>'candidate', 2=>'item' ) ),
		);
		$rule = $rules[ (string) $typed['template'] ] ?? null;
		if ( null === $rule ) { return $typed; }
		foreach ( $rule[1] as $index => $unit ) {
			if ( ! isset( $typed['values'][ $index ] ) || ! is_numeric( $typed['values'][ $index ] ) ) { return $typed; }
		}
		$typed['template'] = $rule[0];
		foreach ( $rule[1] as $index => $unit ) { $typed['values'][ $index ] = $this->ui_count_argument( $typed['values'][ $index ], $unit ); }
		return $typed;
	}

	private function plugin_ui_datetime( $gmt ) {
		return class_exists( __NAMESPACE__ . '\\Admin_Diagnostic_Localization' ) ? Admin_Diagnostic_Localization::format_gmt_datetime( (string) $gmt ) : get_date_from_gmt( (string) $gmt, 'Y-m-d H:i' );
	}

	private function plugin_ui_value( $value ) {
		$value = (string) $value;
		return class_exists( __NAMESPACE__ . '\\Admin_Legacy_Translator' ) ? Admin_Legacy_Translator::translate_plugin_value( $value ) : $value;
	}

	private function plugin_ui_values( array $values ) {
		$out = array();
		foreach ( $values as $value ) { $out[] = $this->plugin_ui_value( $value ); }
		return $out;
	}

	private function decision_row_for_post( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || ! $this->readable_published_post( $post_id ) ) {
			return array();
		}
		foreach ( (array) Decision::all_current() as $row ) {
			if ( (int) ( $row['post_id'] ?? 0 ) === $post_id ) {
				return is_array( $row ) ? $row : array();
			}
		}
		return array();
	}

	private function recommendation_evidence_details( array $row, $summary = '詳しい判断材料を見る', $open = false, $show_meta = true ) {
		if ( empty( $row ) || empty( $row['post_id'] ) ) {
			return;
		}
		$explain = Explainability::decision_explanation( $row );
		$reasons = $this->plugin_ui_values( array_values( array_filter( array_map( 'strval', (array) ( $explain['reasons'] ?? array() ) ), static function( $value ) { return '' !== trim( $value ); } ) ) );
		$sources = array_values( array_filter( (array) ( $explain['sources'] ?? array() ), static function( $source ) { return is_array( $source ) && '' !== trim( (string) ( $source['label'] ?? '' ) ); } ) );
		$quality_notes = $this->plugin_ui_values( array_values( array_filter( array_map( 'strval', (array) ( $explain['quality_notes'] ?? array() ) ), static function( $value ) { return '' !== trim( $value ); } ) ) );
		$priority = max( 0, min( 100, (float) ( $row['priority_score'] ?? 0 ) ) );
		$confidence = max( 0, min( 1, (float) ( $row['confidence'] ?? 0 ) ) );
		?>
		<div class="marr-decision-explain">
			<div class="marr-decision-summary-card">
				<span class="marr-decision-kicker">今回の判断</span>
				<strong class="marr-decision-action"><?php echo esc_html( $this->plugin_ui_value( (string) ( $explain['action_title'] ?? 'おすすめ理由' ) ) ); ?></strong>
				<p><?php echo ! empty( $explain['primary_reason_presentation'] ) ? wp_kses( $this->notice_message_html( array( 'typed_notice'=>$explain['primary_reason_presentation'] ) ), Admin_UI_Format::allowed_html_policy() ) : esc_html( $this->plugin_ui_value( (string) ( $explain['primary_reason'] ?? $explain['action_detail'] ?? '' ) ) ); ?></p>
				<?php if ( $show_meta ) : ?><div class="marr-decision-meta" aria-label="判断の補助情報">
					<span><small>サイト内での優先度</small><strong><?php echo esc_html( number_format( $priority, 0 ) ); ?>/100</strong><em>他の記事との比較</em></span>
					<span><small>根拠のそろい具合</small><strong><?php echo esc_html( $this->plugin_ui_value( (string) ( $explain['confidence_label'] ?? '確認中' ) ) ); ?></strong><em><?php echo esc_html( number_format( $confidence * 100, 0 ) ); ?>%</em></span>
				</div><?php endif; ?>
			</div>
			<details class="marr-why marr-inline-evidence" <?php echo $open ? 'open' : ''; ?>>
				<summary><?php echo esc_html( (string) $summary ); ?></summary>
				<div class="marr-why-body">
					<?php if ( ! empty( $reasons ) ) : ?><div class="marr-supporting-reasons"><h4>そのほかの判断材料</h4><ul class="marr-reason-list"><?php foreach ( $reasons as $reason ) : ?><li><?php echo esc_html( $reason ); ?></li><?php endforeach; ?></ul></div><?php endif; ?>
					<?php if ( ! empty( $sources ) ) : ?><h4>実際に見たデータ</h4><p class="description marr-evidence-intro">前期間と比べられる数字だけ、小さな比較図を添えています。図がなくても数値だけで同じ内容を確認できます。</p><div class="marr-evidence-grid marr-evidence-grid-structured">
					<?php foreach ( $sources as $source ) : $this->evidence_source_card( $source ); endforeach; ?>
					</div><?php endif; ?>
					<?php if ( ! empty( $quality_notes ) ) : ?><div class="marr-quality-note"><strong>データ上の注意</strong><ul><?php foreach ( $quality_notes as $note ) : ?><li><?php echo esc_html( $this->plugin_ui_value( $note ) ); ?></li><?php endforeach; ?></ul></div><?php endif; ?>
				</div>
			</details>
			<details class="marr-decision-policy marr-inline-help">
				<summary>この判断ルールを見る</summary>
				<div class="marr-decision-policy-body"><p><strong>AI編集部の基本方針</strong><br><?php echo esc_html( $this->plugin_ui_value( (string) ( $explain['policy_detail'] ?? $explain['action_detail'] ?? '' ) ) ); ?></p><p><strong>この表示だけで何か変わる？</strong><br><?php echo esc_html( $this->plugin_ui_value( (string) ( $explain['change_effect'] ?? '' ) ) ); ?></p></div>
			</details>
		</div>
		<?php
	}

	private function evidence_source_card( array $source ) {
		$available = ! array_key_exists( 'available', $source ) || ! empty( $source['available'] );
		$metrics = isset( $source['metrics'] ) && is_array( $source['metrics'] ) ? $source['metrics'] : array();
		$notes = isset( $source['notes'] ) && is_array( $source['notes'] ) ? array_values( array_filter( array_map( 'strval', $source['notes'] ) ) ) : array();
		$has_risk_score = false;
		foreach ( $metrics as $metric ) {
			if ( is_array( $metric ) && 'risk_score' === (string) ( $metric['format'] ?? '' ) ) { $has_risk_score = true; break; }
		}
		?>
		<article class="marr-evidence-card marr-evidence-card-structured<?php echo $available ? '' : ' is-unavailable'; ?>">
			<header><strong><?php echo esc_html( $this->plugin_ui_value( (string) ( $source['label'] ?? '判断材料' ) ) ); ?></strong><span><?php echo $available ? '取得済み' : '判断材料なし'; ?></span></header>
			<?php if ( $available && ! empty( $metrics ) ) : ?>
				<div class="marr-metric-grid">
				<?php foreach ( $metrics as $metric ) : if ( is_array( $metric ) ) { $this->evidence_metric( $metric ); } endforeach; ?>
				</div>
				<?php if ( $has_risk_score ) : ?><p class="marr-evidence-footnote">「要確認度」は記事の品質点ではありません。内部チェックで検出した注意項目の重みで、高いほど確認事項が多いことを示します。</p><?php endif; ?>
			<?php else : ?>
				<p class="marr-evidence-empty">このデータ源は今回の判断に利用できませんでした。0としては扱っていません。</p>
			<?php endif; ?>
			<?php if ( ! empty( $notes ) ) : ?><details class="marr-evidence-findings"><summary><?php echo esc_html( Admin_UI_Format::text( '検出内容を見る（{items}）', array( 'items'=>Admin_UI_Format::count( count( $notes ) ) ) ) ); ?></summary><ul><?php foreach ( array_slice( $notes, 0, 5 ) as $note ) : ?><li><?php echo esc_html( $this->plugin_ui_value( $note ) ); ?></li><?php endforeach; ?></ul></details><?php endif; ?>
		</article>
		<?php
	}

	private function evidence_metric( array $metric ) {
		$current = (float) ( $metric['current_value'] ?? 0 );
		$previous = array_key_exists( 'previous_value', $metric ) && null !== $metric['previous_value'] ? (float) $metric['previous_value'] : null;
		$comparable = ! empty( $metric['comparable'] ) && null !== $previous;
		$max_value = $comparable ? max( abs( $current ), abs( (float) $previous ) ) : 0.0;
		$current_width = $max_value > 0 && abs( $current ) > 0 ? max( 2, min( 100, abs( $current ) / $max_value * 100 ) ) : 0;
		$previous_width = $max_value > 0 && null !== $previous && abs( (float) $previous ) > 0 ? max( 2, min( 100, abs( (float) $previous ) / $max_value * 100 ) ) : 0;
		$format = (string) ( $metric['format'] ?? 'count' );
		if ( 'position' === $format && ( $current <= 0 || null === $previous || $previous <= 0 ) ) { $comparable = false; }
		$current_label = Admin_UI_Format::metric_value( $current, $format );
		$previous_label = null !== $previous ? Admin_UI_Format::metric_value( $previous, $format ) : '—';
		$change = Admin_UI_Format::metric_change( $current, $previous, $format, ! empty( $metric['lower_is_better'] ) || 'position' === $format, $metric['unit'] ?? null );
		$change_tone = (string) $change['tone'];
		?>
		<div class="marr-metric<?php echo 'risk_score' === $format ? ' is-risk-score' : ''; ?>">
			<div class="marr-metric-head"><span><?php echo esc_html( $this->plugin_ui_value( (string) ( $metric['label'] ?? '' ) ) ); ?></span><strong><?php echo esc_html( $current_label ); ?></strong></div>
			<?php if ( $comparable ) : ?>
				<div class="marr-metric-compare-copy"><small><?php echo esc_html( Admin_UI_Format::text( '前期間: {value}', array( 'value'=>$previous_label ) ) ); ?></small><?php if ( '' !== (string) $change['label'] ) : ?><span class="marr-metric-change is-<?php echo esc_attr( $change_tone ); ?>"><?php echo esc_html( Admin_UI_Format::text( '前期間との差: {change}', array( 'change'=>$change['label'] ) ) ); ?></span><?php endif; ?></div>
				<?php if ( $max_value > 0 && 'position' !== $format ) : ?><div class="marr-mini-compare" aria-hidden="true"><div><i style="width:<?php echo esc_attr( number_format( $current_width, 2, '.', '' ) ); ?>%"></i></div><div><i style="width:<?php echo esc_attr( number_format( $previous_width, 2, '.', '' ) ); ?>%"></i></div></div><?php endif; ?>
			<?php elseif ( 'risk_score' === $format ) : ?>
				<div class="marr-risk-meter" aria-hidden="true"><i style="width:<?php echo esc_attr( number_format( max( 0, min( 100, $current ) ), 2, '.', '' ) ); ?>%"></i></div>
			<?php endif; ?>
		</div>
		<?php
	}

	private function site_status_view( array $report, $working_count = 0, $review_waiting_count = 0 ) {
		$content = isset( $report['content'] ) && is_array( $report['content'] ) ? $report['content'] : array();
		$groups = isset( $report['groups'] ) && is_array( $report['groups'] ) ? $report['groups'] : array();
		$search = isset( $report['search'] ) && is_array( $report['search'] ) ? $report['search'] : array();
		$analytics = isset( $report['analytics'] ) && is_array( $report['analytics'] ) ? $report['analytics'] : array();
		$quality = isset( $report['data_quality'] ) && is_array( $report['data_quality'] ) ? $report['data_quality'] : array();
		$period = isset( $report['period'] ) && is_array( $report['period'] ) ? $report['period'] : array();
		$today = isset( $report['today'] ) && is_array( $report['today'] ) ? $this->readable_daily_brief( $report['today'] ) : array();
		$opportunities = isset( $report['opportunities'] ) && is_array( $report['opportunities'] ) ? $report['opportunities'] : array();
		$working_count = max( 0, (int) $working_count );
		$review_waiting_count = max( 0, (int) $review_waiting_count );
		$current_search = isset( $search['current'] ) && is_array( $search['current'] ) ? $search['current'] : array();
		$previous_search = isset( $search['previous'] ) && is_array( $search['previous'] ) ? $search['previous'] : array();
		$current_analytics = isset( $analytics['current'] ) && is_array( $analytics['current'] ) ? $analytics['current'] : array();
		$previous_analytics = isset( $analytics['previous'] ) && is_array( $analytics['previous'] ) ? $analytics['previous'] : array();
		$report_available = ! empty( $report['available'] );
		$report_fresh = ! empty( $report['fresh'] );
		$period_label = '';
		if ( ! empty( $period['current_start'] ) && ! empty( $period['current_end'] ) ) {
			$period_label = (string) $period['current_start'] . '〜' . (string) $period['current_end'];
		}
		$updated_label = ! empty( $report['created_at'] ) ? $this->plugin_ui_datetime( (string) $report['created_at'] ) : __( 'まだありません', 'editorial-task-advisor' );
		$local = isset( $content['local_observations'] ) && is_array( $content['local_observations'] ) ? $content['local_observations'] : array();
		$corpus_complete = ! empty( $content['corpus_complete'] );
		if ( $report_available ) {
			$group_cards = array(
				array( 'key'=>'attention', 'label'=>__( '確認・改善候補', 'editorial-task-advisor' ), 'count'=>(int) ( $content['existing_attention'] ?? 0 ), 'detail'=>__( '既存記事のうち、何らかの確認・改善理由がある記事', 'editorial-task-advisor' ) ),
				array( 'key'=>'review_freshness', 'label'=>__( '最新情報の確認', 'editorial-task-advisor' ), 'count'=>(int) ( $groups['review_freshness'] ?? 0 ), 'detail'=>__( '法律・健康・料金など時間とともに変わる情報', 'editorial-task-advisor' ) ),
				array( 'key'=>'improve_internal_links', 'label'=>__( '内部リンク改善', 'editorial-task-advisor' ), 'count'=>(int) ( $groups['improve_internal_links'] ?? 0 ), 'detail'=>__( 'サイト内のつながりが弱い記事', 'editorial-task-advisor' ) ),
				array( 'key'=>'consolidate', 'label'=>__( '統合候補', 'editorial-task-advisor' ), 'count'=>(int) ( $groups['consolidate'] ?? 0 ), 'detail'=>__( '似た記事・検索競合を先に確認したい記事', 'editorial-task-advisor' ) ),
				array( 'key'=>'hold', 'label'=>__( '大きな対応なし', 'editorial-task-advisor' ), 'count'=>(int) ( $groups['hold'] ?? 0 ), 'detail'=>__( '現在の判断では急いで作業しない記事', 'editorial-task-advisor' ) ),
				array( 'key'=>'new', 'label'=>__( '新規テーマ候補', 'editorial-task-advisor' ), 'count'=>(int) ( $opportunities['new_article_count'] ?? 0 ), 'count_label'=>empty( $search['configured'] ) ? __( '未評価', 'editorial-task-advisor' ) : null, 'detail'=>empty( $search['configured'] ) ? __( 'Google検索は未接続のため、新しい記事テーマの需要は未評価です。', 'editorial-task-advisor' ) : __( '既存記事とは別に確認できる検索テーマ', 'editorial-task-advisor' ) ),
			);
		} else {
			$group_cards = array(
				array( 'key'=>'local', 'label'=>$corpus_complete ? __( '公開記事', 'editorial-task-advisor' ) : __( '読み取り済み記事', 'editorial-task-advisor' ), 'count'=>(int) ( $content['published_posts'] ?? 0 ), 'detail'=>$corpus_complete ? __( 'WordPressから読み取った公開記事', 'editorial-task-advisor' ) : __( '読み取り完了前のため、現在保存済みの範囲だけを表示', 'editorial-task-advisor' ) ),
				array( 'key'=>'local', 'label'=>__( '180日以上更新なし', 'editorial-task-advisor' ), 'count'=>(int) ( $local['older_than_180_days'] ?? 0 ), 'detail'=>__( '古いだけで問題とは断定せず、更新日の観測として表示', 'editorial-task-advisor' ) ),
				array( 'key'=>'local', 'label'=>__( '被リンク元0', 'editorial-task-advisor' ), 'count'=>(int) ( $local['zero_inbound'] ?? 0 ), 'detail'=>__( '他の公開ページから内部リンクされていない記事', 'editorial-task-advisor' ) ),
				array( 'key'=>'local', 'label'=>__( '被リンク元1', 'editorial-task-advisor' ), 'count'=>(int) ( $local['one_inbound'] ?? 0 ), 'detail'=>__( '他の公開ページからのリンク元が1件の記事', 'editorial-task-advisor' ) ),
				array( 'key'=>'local', 'label'=>__( '他記事へのリンク0', 'editorial-task-advisor' ), 'count'=>(int) ( $local['zero_outbound'] ?? 0 ), 'detail'=>__( '他の公開ページへ内部リンクしていない記事', 'editorial-task-advisor' ) ),
			);
		}
		?>
		<section class="marr-panel marr-view-insights marr-site-status-hero" id="marr-site-status">
			<div class="marr-section-heading"><div><span class="marr-section-kicker"><?php echo esc_html__( 'サイト全体を見る', 'editorial-task-advisor' ); ?></span><h2><?php echo esc_html__( 'サイト状況', 'editorial-task-advisor' ); ?></h2></div><span class="marr-pill <?php echo $report_available && $report_fresh ? 'good' : 'neutral'; ?>"><?php echo esc_html( $report_available ? ( $report_fresh ? __( '最新の保存済み分析', 'editorial-task-advisor' ) : __( '更新が必要', 'editorial-task-advisor' ) ) : __( '準備中', 'editorial-task-advisor' ) ); ?></span></div>
			<?php if ( $report_available && $report_fresh ) :
				$attention_url = add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'insights', 'marr_group'=>'attention' ), admin_url( 'admin.php' ) ) . '#marr-decisions';
				$freshness_url = add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'insights', 'marr_group'=>'review_freshness' ), admin_url( 'admin.php' ) ) . '#marr-decisions';
				$topics_url = add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'new' ), admin_url( 'admin.php' ) ) . '#marr-new-article';
				$working_url = add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'working' ), admin_url( 'admin.php' ) ) . '#marr-working-queue';
				$review_url = add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'review' ), admin_url( 'admin.php' ) ) . '#marr-review-queue';
			?>
			<p class="marr-site-status-summary"><strong>
			<?php if ( (int) ( $content['existing_attention'] ?? 0 ) > 0 ) : echo wp_kses( Admin_UI_Format::html( '既存記事側に確認・改善候補が<a href="{url}">{items}</a>あります。', array( 'url'=>array( 'type'=>'url', 'value'=>$attention_url ), 'items'=>array( 'type'=>'count', 'value'=>(int) $content['existing_attention'], 'unit'=>'item' ) ) ), array( 'a' => array( 'href' => true ) ) ); else : echo esc_html__( '既存記事側に急いで対応したい候補は多くありません。', 'editorial-task-advisor' ); endif; ?>
			<?php if ( (int) ( $groups['review_freshness'] ?? 0 ) > 0 ) : echo ' ' . wp_kses( Admin_UI_Format::html( '時間とともに変わる情報の鮮度確認が<a href="{url}">{items}</a>あります。', array( 'url'=>array( 'type'=>'url', 'value'=>$freshness_url ), 'items'=>array( 'type'=>'count', 'value'=>(int) $groups['review_freshness'], 'unit'=>'item' ) ) ), array( 'a' => array( 'href' => true ) ) ); endif; ?>
			<?php if ( (int) ( $opportunities['new_article_count'] ?? 0 ) > 0 ) : echo ' ' . wp_kses( Admin_UI_Format::html( '新しい記事として確認できる検索テーマ候補も<a href="{url}">{items}</a>あります。', array( 'url'=>array( 'type'=>'url', 'value'=>$topics_url ), 'items'=>array( 'type'=>'count', 'value'=>(int) $opportunities['new_article_count'], 'unit'=>'item' ) ) ), array( 'a' => array( 'href' => true ) ) ); endif; ?>
			<?php if ( $working_count > 0 ) : echo ' ' . wp_kses( Admin_UI_Format::html( '現在、作業中の記事が<a href="{url}">{items}</a>あります。', array( 'url'=>array( 'type'=>'url', 'value'=>$working_url ), 'items'=>array( 'type'=>'count', 'value'=>$working_count, 'unit'=>'item' ) ) ), array( 'a' => array( 'href' => true ) ) ); endif; ?>
			<?php if ( $review_waiting_count > 0 ) : echo ' ' . wp_kses( Admin_UI_Format::html( 'レビュー待ちが<a href="{url}">{items}</a>あります。', array( 'url'=>array( 'type'=>'url', 'value'=>$review_url ), 'items'=>array( 'type'=>'count', 'value'=>$review_waiting_count, 'unit'=>'item' ) ) ), array( 'a' => array( 'href' => true ) ) ); endif; ?>
			<?php if ( $working_count > 0 || $review_waiting_count > 0 ) : echo ' ' . esc_html__( '作業中・レビュー待ちの対象は、重複作業を避けるため新しい作業候補として扱いません。', 'editorial-task-advisor' ); endif; ?>
			</strong></p>
			<?php else : ?><p class="marr-site-status-summary"><strong><?php echo esc_html( (string) ( $report['summary'] ?? __( 'サイト全体の状態を確認します。', 'editorial-task-advisor' ) ) ); ?></strong></p><?php endif; ?>
			<div class="marr-site-status-meta"><span><b><?php echo esc_html__( '分析期間', 'editorial-task-advisor' ); ?></b> <?php echo esc_html( $period_label !== '' ? $period_label : Admin_UI_Format::count( (int) ( $period['lookback_days'] ?? 28 ), 'day' ) ); ?></span><span><b><?php echo esc_html__( '最終分析', 'editorial-task-advisor' ); ?></b> <?php echo esc_html( $updated_label ); ?></span><span><b><?php echo esc_html( $corpus_complete ? __( '公開記事', 'editorial-task-advisor' ) : __( '読み取り済み記事', 'editorial-task-advisor' ) ); ?></b> <?php echo esc_html( Admin_UI_Format::count( (int) ( $content['published_posts'] ?? 0 ) ) ); ?></span></div>
			<?php if ( $report_available && ! $report_fresh ) : ?><div class="notice notice-warning inline"><p><strong><?php echo esc_html__( 'この分析は現在の最新状態として扱えません。', 'editorial-task-advisor' ); ?></strong> <?php echo esc_html__( '公開記事・設定・保存済み判断のいずれかが変わっています。更新後の結果を確認してください。', 'editorial-task-advisor' ); ?></p></div><?php endif; ?>
			<div class="marr-button-row"><?php $this->action_form( 'refresh_decisions', __( '最新データで分析を更新', 'editorial-task-advisor' ), 'secondary', array( 'marr_return_view' => 'insights' ) ); ?> <a class="button" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'guide' ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( '判断の仕組みを見る', 'editorial-task-advisor' ); ?></a></div>
			<p class="description"><?php echo esc_html__( 'この画面は保存済みのWordPress記事情報・Search Console・Analytics・内部監査・今日の判断をまとめて表示します。画面を開くだけでGoogleへ再取得したり、有料AI生成や記事変更を始めたりしません。', 'editorial-task-advisor' ); ?></p>
		</section>

		<section class="marr-panel marr-view-insights marr-site-status-groups" id="marr-site-status-groups">
			<div class="marr-section-heading"><div><span class="marr-section-kicker"><?php echo esc_html__( '記事の状態', 'editorial-task-advisor' ); ?></span><h2><?php echo esc_html__( 'サイトの記事は今どういう状態？', 'editorial-task-advisor' ); ?></h2></div><span class="marr-count-badge"><?php echo esc_html( $report_available ? Admin_UI_Format::text( '分析 {articles}', array( 'articles'=>Admin_UI_Format::count( (int) ( $content['analyzed_posts'] ?? 0 ), 'article' ) ) ) : __( 'WordPress内部データ', 'editorial-task-advisor' ) ); ?></span></div>
			<div class="marr-site-status-card-grid">
			<?php foreach ( $group_cards as $card ) :
				if ( 'local' === $card['key'] ) : ?>
					<div class="marr-site-status-card is-static"><span><?php echo esc_html( $card['label'] ); ?></span><strong><?php echo esc_html( Admin_UI_Format::count( (int) $card['count'] ) ); ?></strong><small><?php echo esc_html( $card['detail'] ); ?></small></div>
				<?php else :
					$url = 'new' === $card['key']
						? add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'insights' ), admin_url( 'admin.php' ) ) . '#marr-opportunities'
						: add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'insights', 'marr_group'=>$card['key'] ), admin_url( 'admin.php' ) ) . '#marr-decisions'; ?>
					<a class="marr-site-status-card" href="<?php echo esc_url( $url ); ?>"><span><?php echo esc_html( $card['label'] ); ?></span><strong><?php echo esc_html( $card['count_label'] ?? Admin_UI_Format::count( (int) $card['count'] ) ); ?></strong><small><?php echo esc_html( $card['detail'] ); ?></small></a>
				<?php endif; ?>
			<?php endforeach; ?>
			</div>
			<?php if ( $working_count > 0 || $review_waiting_count > 0 ) : ?><p class="description"><?php echo esc_html__( '進行中の仕事は状態ごとに分けています。', 'editorial-task-advisor' ); ?> <?php if ( $working_count > 0 ) : ?><a href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'working' ), admin_url( 'admin.php' ) ) . '#marr-working-queue' ); ?>"><?php echo esc_html( Admin_UI_Format::text( '作業中 {items}', array( 'items'=>Admin_UI_Format::count( $working_count, 'process' ) ) ) ); ?></a><?php endif; ?><?php if ( $working_count > 0 && $review_waiting_count > 0 ) : ?> ／ <?php endif; ?><?php if ( $review_waiting_count > 0 ) : ?><a href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'review' ), admin_url( 'admin.php' ) ) . '#marr-review-queue' ); ?>"><?php echo esc_html( Admin_UI_Format::text( 'レビュー待ち {items}', array( 'items'=>Admin_UI_Format::count( $review_waiting_count, 'process' ) ) ) ); ?></a><?php endif; ?><?php echo esc_html__( '。停止・失敗など原因確認が必要な処理は履歴・保守に分けています。', 'editorial-task-advisor' ); ?></p><?php endif; ?>
		</section>

		<section class="marr-panel marr-view-insights marr-site-status-signals" id="marr-site-status-signals">
			<div class="marr-section-heading"><div><span class="marr-section-kicker"><?php echo esc_html__( '前期間と比較', 'editorial-task-advisor' ); ?></span><h2><?php echo esc_html__( '検索・アクセスはどう変わった？', 'editorial-task-advisor' ); ?></h2></div><span class="marr-pill neutral"><?php echo esc_html__( '同じ期間どうしを比較', 'editorial-task-advisor' ); ?></span></div>
			<div class="marr-site-status-signal-grid">
				<article class="marr-evidence-card marr-evidence-card-structured<?php echo empty( $search['configured'] ) ? ' is-unavailable' : ''; ?>">
					<header><strong><?php echo esc_html__( 'Google検索', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html( empty( $search['configured'] ) ? __( '未接続（任意）', 'editorial-task-advisor' ) : __( '分析対象記事の合計', 'editorial-task-advisor' ) ); ?></span></header>
					<?php if ( ! empty( $search['configured'] ) && $report_available ) : ?><div class="marr-metric-grid">
					<?php
					$this->evidence_metric( array( 'label'=>__( '表示', 'editorial-task-advisor' ), 'unit'=>'impression', 'current_value'=>(float)($current_search['impressions']??0), 'previous_value'=>(float)($previous_search['impressions']??0), 'current_label'=>number_format((float)($current_search['impressions']??0),0), 'previous_label'=>number_format((float)($previous_search['impressions']??0),0), 'change_label'=>$this->site_status_change_label((float)($current_search['impressions']??0),(float)($previous_search['impressions']??0),'number'), 'change_tone'=>'neutral', 'comparable'=>true ) );
					$this->evidence_metric( array( 'label'=>__( 'クリック', 'editorial-task-advisor' ), 'unit'=>'click', 'current_value'=>(float)($current_search['clicks']??0), 'previous_value'=>(float)($previous_search['clicks']??0), 'current_label'=>number_format((float)($current_search['clicks']??0),0), 'previous_label'=>number_format((float)($previous_search['clicks']??0),0), 'change_label'=>$this->site_status_change_label((float)($current_search['clicks']??0),(float)($previous_search['clicks']??0),'number'), 'change_tone'=>'neutral', 'comparable'=>true ) );
					$this->evidence_metric( array( 'label'=>'CTR', 'format'=>'percent', 'current_value'=>(float)($current_search['ctr']??0)*100, 'previous_value'=>(float)($previous_search['ctr']??0)*100, 'current_label'=>number_format((float)($current_search['ctr']??0)*100,1).'%', 'previous_label'=>number_format((float)($previous_search['ctr']??0)*100,1).'%', 'change_label'=>$this->site_status_change_label((float)($current_search['ctr']??0),(float)($previous_search['ctr']??0),'rate'), 'change_tone'=>'neutral', 'comparable'=>true ) );
					$this->evidence_metric( array( 'label'=>__( '平均掲載順位', 'editorial-task-advisor' ), 'current_value'=>(float)($current_search['position']??0), 'previous_value'=>(float)($previous_search['position']??0), 'current_label'=>(float)($current_search['position']??0)>0?number_format((float)$current_search['position'],1):'—', 'previous_label'=>(float)($previous_search['position']??0)>0?number_format((float)$previous_search['position'],1):'—', 'change_label'=>$this->site_status_change_label((float)($current_search['position']??0),(float)($previous_search['position']??0),'position'), 'change_tone'=>'neutral', 'comparable'=>(float)($current_search['position']??0)>0 && (float)($previous_search['position']??0)>0, 'format'=>'position' ) );
					?>
					</div><p class="marr-evidence-footnote"><?php echo esc_html__( 'Search Consoleのページ別保存データを分析対象記事について集計しています。Search Console本体のプロパティ全体値と完全一致するとは限りません。', 'editorial-task-advisor' ); ?></p><?php else : ?><p class="marr-evidence-empty"><?php echo esc_html( ! empty( $search['configured'] ) ? __( '接続設定はありますが、比較できる保存済み検索分析がまだありません。分析を更新すると表示します。', 'editorial-task-advisor' ) : __( '未接続でもWordPress内部の記事状態は分析できます。接続すると検索表示・クリックも判断材料に加わります。', 'editorial-task-advisor' ) ); ?></p><?php endif; ?>
				</article>
				<article class="marr-evidence-card marr-evidence-card-structured<?php echo empty( $analytics['configured'] ) ? ' is-unavailable' : ''; ?>">
					<header><strong><?php echo esc_html__( 'Googleアクセス解析', 'editorial-task-advisor' ); ?></strong><span><?php echo esc_html( empty( $analytics['configured'] ) ? __( '未接続（任意）', 'editorial-task-advisor' ) : __( '分析対象記事の閲覧状況', 'editorial-task-advisor' ) ); ?></span></header>
					<?php if ( ! empty( $analytics['configured'] ) && $report_available ) : ?><div class="marr-metric-grid">
					<?php
					$this->evidence_metric( array( 'label'=>__( '閲覧数', 'editorial-task-advisor' ), 'current_value'=>(float)($current_analytics['views']??0), 'previous_value'=>(float)($previous_analytics['views']??0), 'current_label'=>number_format((float)($current_analytics['views']??0),0), 'previous_label'=>number_format((float)($previous_analytics['views']??0),0), 'change_label'=>$this->site_status_change_label((float)($current_analytics['views']??0),(float)($previous_analytics['views']??0),'number'), 'change_tone'=>'neutral', 'comparable'=>true ) );
					$this->evidence_metric( array( 'label'=>__( 'アクセスあり記事', 'editorial-task-advisor' ), 'format'=>'articles', 'unit'=>'article', 'current_value'=>(float)($current_analytics['active_articles']??0), 'previous_value'=>(float)($previous_analytics['active_articles']??0), 'current_label'=>Admin_UI_Format::count( (int)($current_analytics['active_articles']??0) ), 'previous_label'=>Admin_UI_Format::count( (int)($previous_analytics['active_articles']??0) ), 'change_label'=>$this->site_status_change_label((float)($current_analytics['active_articles']??0),(float)($previous_analytics['active_articles']??0),'number'), 'change_tone'=>'neutral', 'comparable'=>true ) );
					?>
					</div><p class="marr-evidence-footnote"><?php echo esc_html( (string) ( $analytics['note'] ?? '' ) ); ?></p><?php else : ?><p class="marr-evidence-empty"><?php echo esc_html( ! empty( $analytics['configured'] ) ? __( '接続設定はありますが、比較できる保存済みアクセス分析がまだありません。分析を更新すると表示します。', 'editorial-task-advisor' ) : __( '未接続でも利用できます。接続すると公開後の閲覧状況が判断材料に加わります。', 'editorial-task-advisor' ) ); ?></p><?php endif; ?>
				</article>
			</div>
		</section>

		<section class="marr-panel marr-view-insights marr-site-status-quality" id="marr-site-status-quality">
			<div class="marr-section-heading"><div><span class="marr-section-kicker"><?php echo esc_html__( '判断材料', 'editorial-task-advisor' ); ?></span><h2><?php echo esc_html__( 'どのデータを使えている？', 'editorial-task-advisor' ); ?></h2></div><span class="marr-pill neutral"><?php echo esc_html__( '0と未取得を区別', 'editorial-task-advisor' ); ?></span></div>
			<div class="marr-site-status-quality-grid">
			<?php foreach ( array( 'wordpress'=>__( 'WordPress記事', 'editorial-task-advisor' ), 'search'=>__( 'Google検索', 'editorial-task-advisor' ), 'analytics'=>__( 'アクセス解析', 'editorial-task-advisor' ), 'decision'=>__( 'サイト全体の判断', 'editorial-task-advisor' ) ) as $key=>$label ) : $item = isset( $quality[$key] ) && is_array($quality[$key]) ? $quality[$key] : array(); $state=(string)($item['state']??'not_ready'); $tone='ready'===$state?'good':(in_array($state,array('partial','stale','not_ready'),true)?'neutral':'neutral'); ?>
				<div><span><?php echo esc_html($label); ?></span><strong class="marr-pill <?php echo esc_attr($tone); ?>"><?php echo esc_html( (string)($item['label']??__( '未確認', 'editorial-task-advisor' )) ); ?></strong></div>
			<?php endforeach; ?>
			</div>
			<?php if ( ! empty( $quality['warnings'] ) ) : ?><details class="marr-inline-help"><summary><?php echo esc_html( Admin_UI_Format::text( 'データの注意点を見る（{items}）', array( 'items'=>Admin_UI_Format::count( count((array)$quality['warnings']) ) ) ) ); ?></summary><ul><?php foreach ( array_slice((array)$quality['warnings'],0,8) as $warning ) : ?><li><?php echo esc_html( $this->plugin_ui_value( (string) $warning ) ); ?></li><?php endforeach; ?></ul></details><?php else : ?><p class="description"><?php echo esc_html__( '現在保存されている判断材料に、表示が必要な大きな品質警告はありません。', 'editorial-task-advisor' ); ?></p><?php endif; ?>
		</section>

		<section class="marr-panel marr-view-insights marr-site-status-today" id="marr-site-status-today">
			<div class="marr-section-heading"><div><span class="marr-section-kicker"><?php echo esc_html__( 'サイト全体の中で', 'editorial-task-advisor' ); ?></span><h2><?php echo esc_html__( '今日の最優先', 'editorial-task-advisor' ); ?></h2></div><span class="marr-pill neutral"><?php echo esc_html__( '「今日」と同じ判断', 'editorial-task-advisor' ); ?></span></div>
			<?php if ( ! empty( $today['available'] ) ) : ?><p><strong><?php echo esc_html( $this->plugin_ui_value( (string) ( $today['label'] ?: __( '今日のおすすめ', 'editorial-task-advisor' ) ) ) ); ?></strong></p><p><?php echo ! empty( $today['post_title'] ) || ! empty( $today['query_text'] ) ? wp_kses( $this->user_content_html( (string) ( $today['post_title'] ?: $today['query_text'] ) ), array( 'span' => array( 'data-aedfw-locale-preserve' => true ) ) ) : esc_html( $this->plugin_ui_value( (string) $today['summary'] ) ); ?></p><?php if ( ! empty( $today['summary'] ) && (string)$today['summary'] !== (string)($today['post_title'] ?: $today['query_text']) ) : ?><p class="description"><?php echo esc_html( $this->plugin_ui_value( (string) $today['summary'] ) ); ?></p><?php endif; ?><?php else : ?><p><?php echo esc_html__( '今日のおすすめはまだ作られていません。', 'editorial-task-advisor' ); ?></p><?php endif; ?>
			<a class="button button-primary" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'dashboard' ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( '今日のおすすめを見る', 'editorial-task-advisor' ); ?></a>
		</section>
		<?php
	}

	private function site_status_change_label( $current, $previous, $format = 'number' ) {
		$change = Admin_UI_Format::metric_change( $current, $previous, $format, 'position' === $format );
		return (string) $change['label'];
	}

	private function decision_table() {
		$group = isset( $_GET['marr_group'] ) ? sanitize_key( wp_unslash( $_GET['marr_group'] ) ) : '';
		$allowed_groups = array( 'attention', 'rewrite', 'review_high_value', 'review_freshness', 'consolidate', 'improve_ux', 'improve_revenue', 'improve_internal_links', 'hold' );
		if ( ! in_array( $group, $allowed_groups, true ) ) { $group = ''; }
		$rows = '' === $group ? Decision::recent( 30 ) : Decision::all_current();
		$rows = $this->readable_decision_rows( $rows );
		if ( '' !== $group ) {
			$rows = array_values( array_filter( $rows, static function( $row ) use ( $group ) {
				$action = sanitize_key( (string) ( $row['action'] ?? 'hold' ) );
				return 'attention' === $group ? 'hold' !== $action : $group === $action;
			} ) );
		}
		$group_labels = array( 'attention'=>'確認・改善候補', 'rewrite'=>'全面リライト', 'review_high_value'=>'高価値記事・人間確認', 'review_freshness'=>'最新情報の確認', 'consolidate'=>'統合候補', 'improve_ux'=>'UX改善', 'improve_revenue'=>'収益導線改善', 'improve_internal_links'=>'内部リンク改善', 'hold'=>'大きな対応なし' );
		$list_title = '' !== $group ? (string) ( $group_labels[ $group ] ?? '記事候補' ) : '次に更新・改善するとよさそうな記事';
		?>
		<section class="marr-panel marr-priority-panel marr-view-insights" id="marr-decisions">
			<div class="marr-section-heading"><div><span class="marr-section-kicker">サイト改善</span><h2><?php echo esc_html( $list_title ); ?></h2></div><span class="marr-count-badge"><?php echo esc_html( Admin_UI_Format::count( count( $rows ), 'item' ) ); ?></span></div>
		<?php if ( '' !== $group ) : ?><p><a href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'insights' ), admin_url( 'admin.php' ) ) . '#marr-decisions' ); ?>">← すべての改善候補に戻る</a></p><?php endif; ?>
		<?php if ( ! empty( $rows ) ) : $this->cost_guidance( 'remake' ); endif; ?>
		<?php
		$status = Decision::status();
		$quality = isset( $status['quality'] ) && is_array( $status['quality'] ) ? $status['quality'] : array();
		$quality_warnings = self::decision_quality_warnings( $quality );
		?>
		<?php if ( ! empty( $quality_warnings ) ) : ?><div class="notice notice-warning inline"><p><strong>一部のデータに注意点があります。</strong> <?php echo esc_html( implode( ' / ', $quality_warnings ) ); ?> この不足は信頼度へ反映し、自動記事選びでは慎重に扱います。</p></div><?php endif; ?>
		<p class="description"><?php echo '' !== $group ? '選択した条件に該当する記事を全件表示します。' : 'まず優先度の高い5件を表示します。'; ?> ここには、記事全体を書き直す候補だけでなく、古い情報の更新、内部リンクの改善、人による確認なども含まれます。優先度は他の記事と比べるための目安で、記事そのものの品質点ではありません。</p>
		<?php if ( empty( $rows ) ) : ?>
			<p>まだ改善おすすめがありません。AI編集部が次の定期確認で自動更新します。今すぐ確認したい場合は「今日のおすすめタスクを更新」を使えます。</p>
		<?php elseif ( '' !== $group ) : ?>
			<div class="marr-table-scroll marr-decision-overview-table" tabindex="0" role="region" aria-label="<?php echo esc_attr__( '記事別のおすすめ', 'editorial-task-advisor' ); ?>"><table class="widefat striped"><thead><tr><th>記事</th><th>おすすめ</th><th>優先度</th><th>確認</th></tr></thead><tbody>
			<?php foreach ( $rows as $row ) : $explain = Explainability::decision_explanation( $row ); ?><tr><td><a href="<?php echo esc_url( get_edit_post_link( (int) $row['post_id'] ) ); ?>"><strong><?php echo wp_kses( $this->user_content_html( get_the_title( (int) $row['post_id'] ) ), array( 'span' => array( 'data-aedfw-locale-preserve' => true ) ) ); ?></strong></a> <small class="marr-post-id">記事ID: <?php echo (int) $row['post_id']; ?></small></td><td><?php echo esc_html( (string) $explain['action_title'] ); ?></td><td><?php echo esc_html( number_format( (float) $row['priority_score'], 0 ) ); ?>/100</td><td><a class="button button-small" href="<?php echo esc_url( get_edit_post_link( (int) $row['post_id'] ) ); ?>">WordPressで記事を確認</a></td></tr><?php endforeach; ?>
			</tbody></table></div>
		<?php else : ?>
			<div class="marr-recommendation-list">
			<?php foreach ( array_slice( $rows, 0, 5 ) as $rank => $row ) : $explain = Explainability::decision_explanation( $row ); ?>
				<article class="marr-recommendation">
					<div class="marr-recommendation-head">
						<span class="marr-rank"><?php echo (int) $rank + 1; ?></span>
						<div><a href="<?php echo esc_url( get_edit_post_link( (int) $row['post_id'] ) ); ?>"><strong><?php echo wp_kses( $this->user_content_html( get_the_title( (int) $row['post_id'] ) ), array( 'span' => array( 'data-aedfw-locale-preserve' => true ) ) ); ?></strong><small class="marr-post-id">記事ID: <?php echo (int) $row['post_id']; ?></small></a><span class="marr-action-title"><?php echo esc_html( (string) $explain['action_title'] ); ?></span></div>
						<div class="marr-recommendation-score"><strong><?php echo esc_html( number_format( (float) $row['priority_score'], 0 ) ); ?>/100</strong><small>優先度</small></div>
					</div>
					<?php $this->recommendation_evidence_details( $row, '詳しい判断材料を見る', false, false ); ?>
					<div class="marr-recommendation-actions">
						<a class="button button-primary" href="<?php echo esc_url( get_edit_post_link( (int) $row['post_id'] ) ); ?>">WordPressで記事を確認</a>
<a class="button" href="<?php echo esc_url( add_query_arg( array( 'page' => 'eta-free-draft', 'source' => (int) $row['post_id'] ), admin_url( 'edit.php' ) ) ); ?>"><?php echo esc_html__( 'Draft workspace', 'editorial-task-advisor' ); ?></a>
					</div>
				</article>
			<?php endforeach; ?>
			</div>
		<?php endif; ?>
		<details class="marr-table-details"><summary>技術情報：元の評価スコアと保存理由を表示</summary>
		<p class="description">内部ではGoogle検索データ（Google Search Console）、Googleアクセス解析（Google Analytics）、サイト内部に加え、保存済みの補助データがある場合はそれも独立して評価します。各数値は構成比ではなく、足して100にする仕組みではありません。ここはトラブル調査用です。</p>
		<div class="marr-table-scroll" tabindex="0" role="region" aria-label="<?php echo esc_attr__( 'おすすめの評価データ', 'editorial-task-advisor' ); ?>"><table class="widefat striped"><thead><tr><th>記事</th><th>推奨</th><th>優先度</th><th>信頼度</th><th>検索</th><th>アクセス</th><th>サイト内部</th><th>主な理由</th></tr></thead><tbody>
		<?php if ( empty( $rows ) ) : ?><tr><td colspan="8">まだ改善おすすめがありません。AI編集部が次の定期確認で自動更新します。今すぐ確認したい場合は「今日のおすすめタスクを更新」を使えます。</td></tr><?php endif; ?>
		<?php foreach ( $rows as $row ) : $reasons = json_decode( (string) $row['reasons_json'], true ); $reasons = is_array( $reasons ) ? array_slice( $reasons, 0, 3 ) : array(); $metrics = json_decode( (string) ( $row['metrics_json'] ?? '' ), true ); $gsc_metric = is_array( $metrics['gsc'] ?? null ) ? $metrics['gsc'] : array(); $ga4_metric = is_array( $metrics['ga4'] ?? null ) ? $metrics['ga4'] : array(); $gsc_measured = ! array_key_exists( 'available', $gsc_metric ) || true === $gsc_metric['available']; $ga4_measured = ! array_key_exists( 'available', $ga4_metric ) || true === $ga4_metric['available']; ?>
		<tr><td><a href="<?php echo esc_url( get_edit_post_link( (int) $row['post_id'] ) ); ?>"><?php echo wp_kses( $this->user_content_html( get_the_title( (int) $row['post_id'] ) ), array( 'span' => array( 'data-aedfw-locale-preserve' => true ) ) ); ?></a> <small class="marr-post-id">記事ID: <?php echo (int) $row['post_id']; ?></small></td><td><strong><?php echo esc_html( $this->plugin_ui_value( Decision::action_label( $row['action'] ) ) ); ?></strong></td><td><?php echo esc_html( number_format( (float) $row['priority_score'], 1 ) ); ?></td><td><?php echo esc_html( number_format( (float) ( $row['confidence'] ?? 0 ), 2 ) ); ?></td><td><?php echo esc_html( $gsc_measured ? number_format( (float) $row['search_score'], 1 ) : __( '未評価', 'editorial-task-advisor' ) ); ?></td><td><?php echo esc_html( $ga4_measured ? number_format( (float) $row['ux_score'], 1 ) : __( '未評価', 'editorial-task-advisor' ) ); ?></td><td><?php echo esc_html( number_format( (float) $row['internal_score'], 1 ) ); ?></td><td><?php echo esc_html( implode( ' / ', $this->plugin_ui_values( $reasons ) ) ); ?></td></tr>
		<?php endforeach; ?></tbody></table></div></details></section>
		<?php
	}

	private function opportunity_table() {
		$rows = Opportunity::recent( 30 );
		$status = Decision::status();
		$warning = isset( $status['opportunity_warning'] ) ? trim( (string) $status['opportunity_warning'] ) : '';
		$topics_unmeasured = 'local' === (string) ( $status['analysis_mode'] ?? '' );
		$new_url = add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'new' ), admin_url( 'admin.php' ) ) . '#marr-new-article';
		?>
		<section class="marr-panel marr-priority-panel marr-opportunities marr-view-insights" id="marr-opportunities"><div class="marr-section-heading"><div><span class="marr-section-kicker">検索テーマ</span><h2>記事テーマ候補</h2></div><span class="marr-count-badge"><?php echo esc_html( $topics_unmeasured ? __( '未評価', 'editorial-task-advisor' ) : Admin_UI_Format::count( count( $rows ), 'item' ) ); ?></span></div>
		<?php if ( $warning !== '' ) : ?><div class="notice notice-warning inline"><p><?php echo esc_html( $warning ); ?></p></div><?php endif; ?>
		<?php if ( ! $topics_unmeasured && isset( $status['gsc_detail_complete'] ) && empty( $status['gsc_detail_complete'] ) ) : ?><div class="notice notice-info inline"><p><?php echo esc_html( Admin_UI_Format::text( 'Google検索の詳細データを準備中です。取得状況: {completed} / {expected}。揃うまでは新規記事を確定候補にせず、既存記事の改善、似た記事の整理、継続確認だけを表示します。', array( 'completed'=>Admin_UI_Format::count( (int) ( $status['gsc_detail_completed_days'] ?? 0 ), 'day' ), 'expected'=>Admin_UI_Format::count( (int) ( $status['gsc_detail_expected_days'] ?? 0 ), 'day' ) ) ) ); ?></p></div><?php endif; ?>
		<?php if ( $topics_unmeasured ) : ?><p><?php echo esc_html__( 'Google検索は未接続のため、新しい記事テーマの需要は未評価です。', 'editorial-task-advisor' ); ?></p><?php else : ?>
		<p><?php echo wp_kses_post( Admin_UI_Format::html( 'Google検索データと現在のサイト内容を照らし、<strong>新規記事にするか、既存記事へ追記・リライトするかまで判定した一覧</strong>は「新しい記事」にまとめています。ここでは同じ候補を重ねて表示しません。' ) ); ?></p>
		<div class="marr-button-row"><a class="button button-primary" href="<?php echo esc_url( $new_url ); ?>"><?php echo esc_html( Admin_UI_Format::text( '記事テーマ候補を見る（{items}）', array( 'items'=>Admin_UI_Format::count( count( $rows ) ) ) ) ); ?></a></div>
		<?php endif; ?>
		<p class="description">候補を見るだけでは記事を作成・変更しません。既存記事で十分に答えられる場合は、新しい記事を増やさず既存記事の改善を優先します。</p></section>
		<?php
	}

	private static function decision_quality_warnings( array $quality ) {
		$warnings = array();
		$labels = array(
			'gsc_page_row_limit_saturated' => 'Google検索の記事別データが取得上限に達しています。',
			'gsc_query_truncated' => 'Google検索の検索語詳細が安全上限に達しています。',
			'gsc_query_previous_truncated' => '前期間のGoogle検索詳細が安全上限に達しています。',
			'ga4_subject_to_thresholding' => 'アクセス解析でプライバシー保護のしきい値処理が適用されています。',
			'ga4_sampled' => 'アクセス解析データにサンプリングがあります。',
			'ga4_data_loss_from_other_row' => 'アクセス解析で一部データがまとめて集計されています。',
			'ga4_rows_truncated' => 'アクセス解析の返却データが一部不足しています。',
			'ga4_schema_restricted' => 'アクセス解析の一部指標に取得制限があります。',
		);
		foreach ( $labels as $key => $label ) {
			if ( ! empty( $quality[ $key ] ) ) { $warnings[] = $label; }
		}
		if ( array_key_exists( 'gsc_query_daily_complete', $quality ) && empty( $quality['gsc_query_daily_complete'] ) ) {
			$warnings[] = Admin_UI_Format::text( 'Google検索データ準備中: {completed} / {expected}', array( 'completed'=>Admin_UI_Format::count( (int) ( $quality['gsc_query_daily_completed_days'] ?? 0 ), 'day' ), 'expected'=>Admin_UI_Format::count( (int) ( $quality['gsc_query_daily_expected_days'] ?? 0 ), 'day' ) ) );
		}
		if ( ! empty( $quality['gsc_query_daily_saturated_days'] ) ) {
			$warnings[] = 'Google検索の詳細データで取得上限に達した日があります。';
		}
		if ( ! empty( $quality['gsc_query_warning'] ) ) { $warnings[] = Admin_UI_Format::text( 'Google検索データ: {warning}', array( 'warning'=>Admin_Legacy_Translator::translate_plugin_value( (string) $quality['gsc_query_warning'] ) ) ); }
		if ( ! empty( $quality['gsc_query_previous_warning'] ) ) { $warnings[] = Admin_UI_Format::text( '前期間のGoogle検索データ: {warning}', array( 'warning'=>Admin_Legacy_Translator::translate_plugin_value( (string) $quality['gsc_query_previous_warning'] ) ) ); }
		if ( ! empty( $quality['ga4_empty_reason'] ) ) { $warnings[] = Admin_UI_Format::text( 'アクセス解析が空: {reason}', array( 'reason'=>Admin_Legacy_Translator::translate_plugin_value( (string) $quality['ga4_empty_reason'] ) ) ); }
		return array_values( array_unique( $warnings ) );
	}

	private function working_queue_state() {
		if ( ! DB::version_ready() ) {
			return array( 'runs'=>array(), 'count'=>0, 'read_ok'=>false );
		}
		global $wpdb;
		$runs = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM %i WHERE status IN ('queued','running','waiting','retry') AND completed_at IS NULL ORDER BY id ASC LIMIT 20", DB::table( 'runs' ) ),
			ARRAY_A
		);
		if ( ! is_array( $runs ) || ! empty( $wpdb->last_error ) ) {
			return array( 'runs'=>array(), 'count'=>0, 'read_ok'=>false );
		}
		$runs = $this->readable_runs( $runs );
		return array( 'runs'=>$runs, 'count'=>count( $runs ), 'read_ok'=>true );
	}

	private function working_queue() {
		$state = $this->working_queue_state();
		$runs = (array) ( $state['runs'] ?? array() );
		$attention = DB::run_attention_state();
		$attention_ids = (array) ( $attention['run_ids'] ?? array() );
		$attention_id = ! empty( $attention_ids ) ? (int) $attention_ids[0] : 0;
		$attention_url = add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'logs' ), admin_url( 'admin.php' ) ) . ( $attention_id > 0 ? '#marr-run-' . $attention_id : '' );
		?>
		<section class="marr-panel marr-view-working marr-working-queue" id="marr-working-queue">
			<div class="marr-section-heading"><div><span class="marr-section-kicker">AI編集部が進めている仕事</span><h2>作業中</h2></div><span class="marr-count-badge"><?php echo esc_html( Admin_UI_Format::count( count( $runs ), 'item' ) ); ?></span></div>
			<p><?php echo wp_kses_post( Admin_UI_Format::html( '現在まだ処理が完了していない仕事だけを表示します。<strong>完成して人間の判断を待つ原稿は「レビュー待ち」へ移り、停止・失敗した処理は「履歴・保守」で確認します。</strong>' ) ); ?></p>
			<?php if ( ! empty( $attention['needs_attention'] ) ) : ?><div class="notice notice-warning inline"><p><strong><?php echo esc_html( class_exists( __NAMESPACE__ . '\\Admin_Diagnostic_Localization' ) ? Admin_Diagnostic_Localization::system_text( (string) ( $attention['detail'] ?? '停止中の処理があります。' ) ) : (string) ( $attention['detail'] ?? '停止中の処理があります。' ) ); ?></strong> <a href="<?php echo esc_url( $attention_url ); ?>">停止した処理を確認する →</a></p></div><?php endif; ?>
			<?php if ( empty( $state['read_ok'] ) ) : ?>
				<div class="notice notice-error inline"><p>作業中の保存状態を安全に読み取れません。履歴・保守の診断を確認してください。</p></div>
			<?php elseif ( empty( $runs ) ) : ?>
				<div class="marr-empty-state"><strong>現在、作業中の記事はありません</strong><span>原稿作成を開始すると、完了してレビュー待ちへ移るまでここに表示します。</span></div>
			<?php else : ?>
				<div class="marr-review-list">
				<?php foreach ( $runs as $run ) :
					$is_new = 'new_article' === (string) ( $run['execution_type'] ?? '' );
					$source_id = (int) ( $run['source_post_id'] ?? 0 );
					$can_read_target = $this->can_read_run_targets( $run );
					$title = $can_read_target ? ( $is_new ? trim( (string) ( $run['input_title'] ?? '' ) ) : ( $source_id > 0 ? (string) get_the_title( $source_id ) : '' ) ) : __( '閲覧権限のない記事', 'editorial-task-advisor' );
					$title_is_content = $can_read_target && '' !== $title;
					if ( '' === $title ) { $title = $this->plugin_ui_value( $is_new ? '新規記事' : '既存記事のリライト' ); }
					$run_url = add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'logs' ), admin_url( 'admin.php' ) ) . '#marr-run-' . (int) ( $run['id'] ?? 0 );
				?>
					<div class="marr-review-item"><div><strong><?php echo $title_is_content ? wp_kses( $this->user_content_html( $title ), self::USER_CONTENT_ALLOWED_HTML ) : esc_html( $title ); ?></strong><small><?php echo $is_new ? '新規記事' : 'リライト'; ?> ／ <?php echo esc_html( self::friendly_stage_label( (string) ( $run['stage'] ?? '' ) ) ); ?> ／ 処理ID: <?php echo (int) ( $run['id'] ?? 0 ); ?></small></div><div class="marr-button-row"><?php if ( $can_read_target && ! $is_new && $source_id > 0 && get_edit_post_link( $source_id ) ) : ?><a class="button" href="<?php echo esc_url( get_edit_post_link( $source_id ) ); ?>">対象記事を見る</a><?php endif; ?><a class="button" href="<?php echo esc_url( $run_url ); ?>">処理の詳細を見る</a></div></div>
				<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	private function review_queue_state() {
		$state = Editorial_Read_Service::review_queue_state();
		if ( is_wp_error( $state ) ) {
			return array( 'ready'=>array(), 'decisions'=>array(), 'technical_attention'=>array(), 'count'=>0, 'problem_count'=>0 );
		}
		foreach ( array( 'ready', 'decisions', 'technical_attention' ) as $key ) {
			$state[ $key ] = $this->readable_runs( (array) ( $state[ $key ] ?? array() ) );
		}
		$state['count'] = count( $state['ready'] ) + count( $state['decisions'] );
		$state['problem_count'] = count( $state['technical_attention'] );
		return $state;
	}

	private function review_queue() {
		$state = $this->review_queue_state();
		$ready = (array) $state['ready'];
		$decisions = (array) $state['decisions'];
		$problem_count = (int) $state['problem_count'];
		?>
		<section class="marr-panel marr-view-review marr-review-queue" id="marr-review-queue">
			<div class="marr-section-heading"><div><span class="marr-section-kicker">人間が決める仕事</span><h2>レビュー待ち</h2></div><span class="marr-count-badge"><?php echo esc_html( Admin_UI_Format::count( (int) $state['count'], 'item' ) ); ?></span></div>
			<p>AI編集部が準備を終え、<strong>あなたの判断だけを待っている仕事</strong>をまとめています。エラーや接続不良はここへ混ぜず、「<a href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'logs' ), admin_url( 'admin.php' ) ) ); ?>">履歴・保守</a>」で案内します。</p>
			<?php if ( empty( $ready ) && empty( $decisions ) ) : ?>
				<div class="marr-empty-state"><strong>現在、レビュー待ちはありません</strong><span>編集評価や確認用原稿が人間の判断を待つ状態になると、ここにまとまります。</span></div>
			<?php else : ?>
				<?php if ( ! empty( $decisions ) ) : ?>
				<div class="marr-review-group"><div class="marr-review-group-head"><strong>編集判断</strong><span>原稿を作る前に決めること</span></div><div class="marr-review-list">
				<?php foreach ( $decisions as $run ) : $can_read_target = $this->can_read_run_targets( $run ); $decision_result = json_decode( (string) ( $run['result_json'] ?? '' ), true ); $recommendation = is_array($decision_result) ? (string)($decision_result['editorial_recommendation'] ?? '') : ''; ?>
					<div class="marr-review-item"><div><strong><?php echo ! $can_read_target ? esc_html__( '閲覧権限のない記事', 'editorial-task-advisor' ) : ( ! empty( $run['input_title'] ) ? wp_kses( $this->user_content_html( (string) $run['input_title'] ), self::USER_CONTENT_ALLOWED_HTML ) : esc_html( $this->plugin_ui_value( '新規記事候補' ) ) ); ?></strong><small><?php echo esc_html( $this->plugin_ui_format( '新規記事の編集評価 ／ 処理ID: %d', (int) $run['id'] ) ); ?><?php if ( $recommendation !== '' ) : $review_labels = array( 'create_new'=>'新規記事として作成', 'integrate_existing'=>'既存記事へ統合', 'unknown'=>'判断材料が少ない', 'skip'=>'今回は見送る' ); echo esc_html( $this->plugin_ui_format( ' ／ AI編集部のおすすめ: %s', $this->plugin_ui_value( $review_labels[ $recommendation ] ?? '判断材料が少ない' ) ) ); endif; ?></small></div><div class="marr-button-row"><?php if ( $can_read_target ) : ?><a class="button button-primary" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'new' ), admin_url( 'admin.php' ) ) ); ?>">評価を見て決める</a><?php endif; ?></div></div>
				<?php endforeach; ?>
				</div></div>
				<?php endif; ?>
				<?php if ( ! empty( $ready ) ) : ?>
				<div class="marr-review-group"><div class="marr-review-group-head"><strong>完成原稿</strong><span>内容を確認して採用するか決めること</span></div><div class="marr-review-list">
				<?php foreach ( $ready as $run ) : $can_read_target = $this->can_read_run_targets( $run ); $is_new = 'new_article' === (string) ( $run['execution_type'] ?? '' ); $draft_id = (int) $run['draft_post_id']; ?>
					<div class="marr-review-item"><div><strong data-aedfw-locale-preserve="user-content"><?php echo ! $can_read_target ? esc_html__( '閲覧権限のない記事', 'editorial-task-advisor' ) : ( $is_new ? wp_kses( $this->user_content_html( (string) $run['input_title'] ), self::USER_CONTENT_ALLOWED_HTML ) : esc_html( get_the_title( (int) $run['source_post_id'] ) ) ); ?></strong><small><?php echo $is_new ? '新規記事の下書き' : 'リライト原稿'; ?> ／ 処理ID: <?php echo (int) $run['id']; ?></small></div><div class="marr-button-row"><?php if ( ! $can_read_target ) : ?><?php elseif ( $is_new ) : ?><a class="button button-primary" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'compare', 'marr_draft_id'=>$draft_id ), admin_url( 'admin.php' ) ) ); ?>">下書きを確認</a><?php else : ?><a class="button button-primary" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'compare', 'marr_draft_id'=>$draft_id ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( '原稿を確認する', 'editorial-task-advisor' ); ?></a><?php endif; ?></div></div>
				<?php endforeach; ?>
				</div></div>
				<?php endif; ?>
			<?php endif; ?>
			<?php if ( $problem_count > 0 ) : ?><div class="marr-review-problem-link"><strong><?php echo esc_html( Admin_UI_Format::text( '途中で停止した処理: {processes}', array( 'processes'=>Admin_UI_Format::count( $problem_count, 'process' ) ) ) ); ?></strong><span>これは人間の編集判断ではなく、原因の確認が必要な処理です。</span><a class="button" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'logs' ), admin_url( 'admin.php' ) ) ); ?>">履歴・保守で確認</a></div><?php endif; ?>
		</section>
		<?php
	}

	/** Local binding only: opening the history never retrieves a provider response. */

	private function history() {
		global $wpdb;
		$runs_table   = DB::table( 'runs' );
		$ledger_table = DB::table( 'ledger' );
		$artifacts_table = DB::table( 'run_artifacts' );
		$runs = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.*, l.versions_json AS ledger_versions_json, l.usage_json AS ledger_usage_json, a.payload_json AS execution_contract_json FROM %i r LEFT JOIN %i l ON l.run_id = r.id LEFT JOIN %i a ON a.run_id = r.id AND a.artifact_type = 'execution_contract' ORDER BY r.id DESC LIMIT 20",
				$runs_table, $ledger_table, $artifacts_table
			),
			ARRAY_A
		);
		$history_read_ok = is_array( $runs ) && '' === $wpdb->last_error;
		$runs = $history_read_ok ? $this->readable_runs( $runs ) : array();
		?>
		<?php
		$log_completed = 0;
		$log_attention = 0;
		$log_drafts = 0;
		foreach ( $runs as $log_run ) {
			if ( 'completed' === (string) ( $log_run['status'] ?? '' ) ) { ++$log_completed; }
			if ( in_array( (string) ( $log_run['status'] ?? '' ), array( 'paused', 'failed' ), true ) ) { ++$log_attention; }
			if ( (int) ( $log_run['draft_post_id'] ?? 0 ) > 0 ) { ++$log_drafts; }
		}
		?>
		<section class="marr-panel marr-history-panel marr-view-logs" id="marr-history"><div class="marr-section-heading"><div><span class="marr-section-kicker">運用ログ</span><h2>最近AI編集部が行った処理（最新20件）</h2></div><span class="marr-count-badge"><?php echo esc_html( $history_read_ok ? Admin_UI_Format::text( '取得済み {items}', array( 'items'=>Admin_UI_Format::count( count( $runs ) ) ) ) : $this->plugin_ui_value( '履歴を取得できません' ) ); ?></span></div>
		<?php if ( $history_read_ok ) : ?><div class="marr-log-summary">
			<div class="marr-log-stat"><strong><?php echo esc_html( Admin_UI_Format::count( count( $runs ), 'item' ) ); ?></strong><span>最新20件の範囲</span></div>
			<div class="marr-log-stat"><strong><?php echo esc_html( Admin_UI_Format::count( (int) $log_completed, 'item' ) ); ?></strong><span>完了</span></div>
			<div class="marr-log-stat"><strong><?php echo esc_html( Admin_UI_Format::count( (int) $log_attention, 'item' ) ); ?></strong><span>要確認</span></div>
			<div class="marr-log-stat"><strong><?php echo esc_html( Admin_UI_Format::count( (int) $log_drafts, 'item' ) ); ?></strong><span>下書きあり</span></div>
		</div><?php else : ?>
		<div class="notice notice-warning inline marr-history-read-warning" role="status">
			<p><strong><?php echo esc_html( $this->plugin_ui_value( '処理履歴を取得できません。' ) ); ?></strong></p>
			<p><?php echo esc_html( $this->plugin_ui_value( 'データベースから処理履歴を読み取れませんでした。この画面を再読み込みしてください。解消しない場合は「技術情報」で診断結果を確認してください。' ) ); ?></p>
			<p><a class="button" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'advanced' ), admin_url( 'admin.php' ) ) . '#marr-maintenance' ); ?>"><?php echo esc_html( $this->plugin_ui_value( '技術情報' ) ); ?></a></p>
		</div>
		<?php endif; ?>
		<p class="description">上の件数で状態を確認し、必要な時だけ下の履歴を開いてください。同じ内容を別の一覧には重ねて表示しません。エラーがある処理には、その場で原因・影響・次にすることを表示します。</p>
		<details class="marr-table-details"><summary>処理履歴を見る</summary>
		<div class="marr-table-scroll" tabindex="0" role="region" aria-label="<?php echo esc_attr__( '実行履歴', 'editorial-task-advisor' ); ?>"><table class="widefat striped"><thead><tr><th>ID</th><th>日付（サイト時刻）</th><th>元記事</th><th class="marr-technical-column">巡回</th><th>状態</th><th>段階</th><th class="marr-technical-column">モデル</th><th class="marr-technical-column">API利用量</th><th>上限判定用見積</th><th>作業コピー</th><th>操作</th></tr></thead><tbody>
		<?php if ( empty( $runs ) ) : ?><tr><td colspan="11"><?php echo $history_read_ok ? 'まだ処理履歴はありません。' : esc_html( $this->plugin_ui_value( '処理履歴を読み取れませんでした。再読み込みして確認してください。' ) ); ?></td></tr><?php endif; ?>
		<?php foreach ( $runs as $run ) : ?>
			<?php
			$versions = json_decode( (string) $run['ledger_versions_json'], true );
				$usage    = json_decode( (string) ( $run['ledger_usage_json'] ?: $run['usage_json'] ), true );
				$execution_contract = json_decode( (string) $run['execution_contract_json'], true );
				$versions = is_array( $versions ) ? $versions : array();
				$usage    = is_array( $usage ) ? $usage : array();
				$execution_contract = is_array( $execution_contract ) ? $execution_contract : array();
				$model    = isset( $versions['text_model'] ) ? (string) $versions['text_model'] : (string) ( $execution_contract['settings']['text_model'] ?? '—' );
				$plugin   = isset( $versions['plugin'] ) ? (string) $versions['plugin'] : (string) ( $execution_contract['plugin_version'] ?? '' );
				$effort   = isset( $versions['reasoning_effort'] ) ? (string) $versions['reasoning_effort'] : (string) ( $execution_contract['settings']['reasoning_effort'] ?? '' );
				$is_new_article = 'new_article' === (string) ( $run['execution_type'] ?? '' );
				$provenance_recovery = 'poll_text' === (string) $run['stage']
					&& in_array( (string) $run['last_error_code'], array( 'marr_search_sources_missing', 'marr_source_not_searched' ), true )
					&& class_exists( __NAMESPACE__ . '\\Runner' ) && Runner::text_resume_without_regeneration( $run );
				$new_article_can_restart = $is_new_article
					&& in_array( (string) $run['status'], array( 'paused', 'failed' ), true )
					&& (int) $run['draft_post_id'] < 1
					&& ! in_array( (string) $run['stage'], array( 'AWAITING_NEW_ARTICLE_DECISION', 'generate_cover', 'verify_cover', 'write_draft', 'new_article_wordpress_readback', 'new_article_final_audit', 'new_article_finalize_contract', 'READY_FOR_HUMAN_PUBLISH' ), true );
			$input    = isset( $usage['input_tokens'] ) ? (int) $usage['input_tokens'] : 0;
			$output   = isset( $usage['output_tokens'] ) ? (int) $usage['output_tokens'] : 0;
			$searches = isset( $usage['web_search_calls'] ) ? (int) $usage['web_search_calls'] : 0;
			$source_provenance = isset( $usage['source_provenance'] ) && is_array( $usage['source_provenance'] ) ? $usage['source_provenance'] : array();
			$source_actions = isset( $source_provenance['action_counts'] ) && is_array( $source_provenance['action_counts'] ) ? $source_provenance['action_counts'] : array();
			?>
			<tr id="marr-run-<?php echo (int) $run['id']; ?>">
				<td><?php echo (int) $run['id']; ?></td><td><?php echo esc_html( $run['date_key'] ); ?></td>
					<td><?php if ( ! $this->can_read_run_targets( $run ) ) : ?><?php echo esc_html__( '閲覧権限のない記事', 'editorial-task-advisor' ); ?><?php elseif ( 'new_article' === (string) $run['execution_type'] ) : ?><strong>新規</strong><br><small><?php echo wp_kses( $this->user_content_html( (string) $run['input_title'] ), self::USER_CONTENT_ALLOWED_HTML ); ?></small><?php elseif ( $run['source_post_id'] ) : ?><a href="<?php echo esc_url( get_edit_post_link( $run['source_post_id'] ) ); ?>"><?php echo (int) $run['source_post_id']; ?></a><?php endif; ?></td>
					<td><?php echo 'new_article' === (string) $run['execution_type'] ? '—' : (int) $run['cycle']; ?></td><td><?php echo esc_html( self::friendly_status_label( (string) $run['status'] ) ); ?><br><small><code data-aedfw-locale-preserve="technical-token"><?php echo esc_html( (string) $run['status'] ); ?></code></small></td><td><?php echo esc_html( self::friendly_stage_label( (string) $run['stage'] ) ); ?><br><small><code data-aedfw-locale-preserve="technical-token"><?php echo esc_html( (string) $run['stage'] ); ?></code></small></td>
				<td><strong><?php echo esc_html( $model ); ?></strong><?php if ( $effort !== '' ) : ?><br><small><?php echo esc_html( $this->reasoning_effort_label( $effort ) ); ?></small><?php endif; ?><?php if ( $plugin !== '' ) : ?><br><small><?php echo esc_html( $this->plugin_ui_format( 'プラグイン %s', $plugin ) ); ?></small><?php endif; ?></td>
				<td class="marr-technical-column"><?php if ( $input || $output || $searches || ! empty( $source_provenance ) ) : ?><?php echo esc_html( $this->plugin_ui_format( '入力 %s / 出力 %s', number_format_i18n( $input ), number_format_i18n( $output ) ) ); ?><br><small><?php echo esc_html( Admin_UI_Format::text( '検索 {searches}', array( 'searches'=>Admin_UI_Format::count( $searches, 'call' ) ) ) ); ?></small><?php if ( ! empty( $source_provenance ) ) : ?><br><small><?php echo esc_html( $this->plugin_ui_format( '出典URL %d（検索元 %d） / 検索 %d / ページ表示 %d / ページ内検索 %d / その他 %d / 不一致 %d', max( 0, (int) ( $source_provenance['collected_url_count'] ?? 0 ) ), max( 0, (int) ( $source_provenance['search_source_url_count'] ?? 0 ) ), max( 0, (int) ( $source_actions['search'] ?? 0 ) ), max( 0, (int) ( $source_actions['open_page'] ?? 0 ) ), max( 0, (int) ( $source_actions['find_in_page'] ?? 0 ) ), max( 0, (int) ( $source_actions['other'] ?? 0 ) ), max( 0, (int) ( $source_provenance['mismatch_source_count'] ?? 0 ) ) ) ); ?></small><?php endif; ?><?php else : ?>—<?php endif; ?></td>
				<td>$<?php echo esc_html( number_format( (float) $run['estimated_cost_usd'], 4 ) ); ?></td>
				<td><?php if ( $run['draft_post_id'] && $this->can_read_run_targets( $run ) ) : ?><?php if ( 'new_article' !== (string) $run['execution_type'] && 'completed' === (string) $run['status'] ) : ?><a class="button button-small" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'compare', 'marr_draft_id'=>(int)$run['draft_post_id'] ), admin_url( 'admin.php' ) ) ); ?>">比較・差し替え</a> <?php endif; ?><a href="<?php echo esc_url( get_edit_post_link( $run['draft_post_id'] ) ); ?>">編集</a><?php else : ?>—<?php endif; ?></td>
				<td>
						<?php if ( in_array( $run['status'], array( 'paused', 'failed' ), true ) ) : ?>
							<?php if ( ! ( $is_new_article && 'AWAITING_NEW_ARTICLE_DECISION' === (string) $run['stage'] ) ) : ?><form class="marr-inline marr-discard-stopped" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="marr_discard_stopped_run"><input type="hidden" name="run_id" value="<?php echo (int) $run['id']; ?>"><?php wp_nonce_field( 'marr_discard_stopped_run' ); ?><button type="submit" class="button button-small"><?php echo esc_html( Admin_UI_Format::text( 'この停止処理を破棄して終了' ) ); ?></button></form><?php endif; ?>
					<?php endif; ?>
				</td>
			</tr>
			<?php if ( '' !== (string) ( $run['last_error_message'] ?? '' ) ) :
				$error_guide = $this->run_error_guidance( (string) $run['last_error_code'], (string) $run['last_error_message'], (int) $run['id'] );
				$is_discarded_run = 'discarded' === (string) $run['status'] || 'discarded_after_rejection' === (string) $run['stage'];
				$support_report_url = add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'advanced' ), admin_url( 'admin.php' ) ) . '#marr-support-diagnostics';
			?>
			<tr class="marr-error-row"><td></td><td colspan="10"><div class="marr-error-guide"><div><strong>何が起きた？</strong><span><?php echo esc_html( $error_guide['what'] ); ?></span></div><div><strong>記事はどうなった？</strong><span><?php echo esc_html( $error_guide['impact'] ); ?></span></div><div><strong>次にすること</strong><span><?php echo esc_html( $is_discarded_run ? 'この処理はすでに破棄されています。再開操作はありません。必要な場合は現在の最新状態から新しい処理として開始してください。' : $error_guide['next'] ); ?><?php if ( ! $is_discarded_run ) : ?><br><a class="button button-small" href="<?php echo esc_url( $error_guide['url'] ); ?>"><?php echo esc_html( $error_guide['label'] ); ?> →</a><?php endif; ?> <a class="button button-small" href="<?php echo esc_url( $support_report_url ); ?>"><?php echo esc_html__( 'この問題を開発者に報告', 'editorial-task-advisor' ); ?> →</a></span></div><details class="marr-technical-only"><summary>技術情報</summary><code><?php echo esc_html( (string) $run['last_error_code'] ); ?></code><?php if ( '' !== (string) ( $error_guide['technical_message'] ?? '' ) ) : ?><p data-aedfw-locale-preserve="user-content"><?php echo esc_html( (string) $error_guide['technical_message'] ); ?></p><?php endif; ?></details></div></td></tr>
			<?php endif; ?>
		<?php endforeach; ?></tbody></table></div></details></section>
		<?php
	}

	private static function friendly_status_label( $status ) {
		$labels = array(
			'advanced' => '次の段階へ進行',
			'draft' => '下書き',
			'recommendation_current' => 'おすすめは最新です',
			'recommendation_ready' => 'おすすめを更新しました',
			'waiting_retry' => '再試行待ち',
			'queued' => '開始待ち',
			'running' => '処理中',
			'waiting' => 'AIの応答待ち',
			'retry' => '再試行待ち',
			'paused' => '一時停止',
			'failed' => '要確認',
			'completed' => '完了',
			'discarded' => '破棄済み',
			'review_required' => '人の確認が必要',
			'ready_for_human_publish' => '公開前の人間確認待ち',
		);
		return class_exists( __NAMESPACE__ . '\\Admin_Legacy_Translator' ) ? Admin_Legacy_Translator::translate_plugin_value( $labels[ $status ] ?? '要確認' ) : ( $labels[ $status ] ?? '要確認' );
	}

	private static function friendly_stage_label( $stage ) {
		$labels = array(
			'queued' => '開始待ち',
			'preflight' => '原稿作成前の安全確認',
			'new_article_contract' => '原稿作成前の安全確認',
			'new_article_collect_ga4' => 'アクセスデータを確認',
			'new_article_analyze_existing' => '既存記事を分析',
			'new_article_decide' => '新規記事の方針を評価',
			'new_article_create_article_brief' => '記事の構成を準備',
			'new_article_category' => 'カテゴリを確認',
			'new_article_quality_review' => '原稿の品質を確認',
			'new_article_seo_review' => 'SEO情報を確認',
			'new_article_internal_links' => '内部リンクを確認',
			'new_article_final_audit' => '完成原稿を最終確認',
			'new_article_finalize_contract' => '完成原稿の安全条件を固定',
			'new_article_preflight' => '新規記事の編集評価を準備',
			'new_article_collect_corpus' => 'サイトの記事情報を確認',
			'new_article_collect_gsc' => 'Google検索データを確認',
			'new_article_collect_external_sources' => '外部の最新情報を確認',
			'new_article_launch_text' => '新しい原稿作成を開始',
			'new_article_poll_text' => 'AIの原稿を待っています',
			'new_article_verify_sources' => '情報源を確認',
			'new_article_wordpress_readback' => '下書きの保存結果を確認',
			'AWAITING_NEW_ARTICLE_DECISION' => '編集評価を確認して人間が判断',
			'discarded_after_rejection' => '人間が今回は作らないと判断',
			'NOT_RECOMMENDED_AS_NEW_ARTICLE' => '旧版：新規記事は作らない判断',
			'CATEGORY_REVIEW_REQUIRED' => 'カテゴリを人が確認',
			'READY_FOR_HUMAN_PUBLISH' => '公開前の人間確認待ち',
			'start_text' => '原稿作成前の安全確認',
			'launch_text' => '原稿作成を開始',
			'poll_text' => 'AIの原稿を待っています',
			'restart_text_cleanup' => '再作成の準備',
			'generate_cover' => 'カバー画像を作成',
			'verify_cover' => 'カバー画像を確認',
			'write_draft' => '確認用の下書きへ保存',
			'complete' => '完成・人間の確認待ち',
		);
		return class_exists( __NAMESPACE__ . '\\Admin_Legacy_Translator' ) ? Admin_Legacy_Translator::translate_plugin_value( $labels[ $stage ] ?? '要確認' ) : ( $labels[ $stage ] ?? '要確認' );
	}

	/** Free only: read existing recommendation evidence, never prepare or generate a draft. */
	private function free_rewrite_evidence_page() {
		$rows = $this->readable_decision_rows( Decision::recent( 5 ) );
		$localize_details = Admin_Legacy_Translator::should_translate();
		$today_url = add_query_arg( array( 'page' => self::PAGE, 'marr_view' => 'dashboard' ), admin_url( 'admin.php' ) );
		?>
		<div class="wrap" id="eta-free-rewrite-evidence">
			<h1><?php echo esc_html__( '改善候補と理由を見る', 'editorial-task-advisor' ); ?></h1>
			<p><a href="<?php echo esc_url( $today_url ); ?>"><?php echo esc_html__( '今日', 'editorial-task-advisor' ); ?></a></p>
			<p><?php echo esc_html__( '保存済みのサイト分析の結果です。この画面で記事や下書きは変更しません。', 'editorial-task-advisor' ); ?></p>
<a class="button" href="<?php echo esc_url( add_query_arg( array( 'page' => 'eta-free-draft' ), admin_url( 'edit.php' ) ) ); ?>"><?php echo esc_html__( 'Draft workspace', 'editorial-task-advisor' ); ?></a>
			<?php if ( empty( $rows ) ) : ?>
				<p><?php echo esc_html__( 'まだ表示できる分析結果がありません。「今日」でサイト分析の状況を確認してください。', 'editorial-task-advisor' ); ?></p>
			<?php else : ?>
				<ul>
					<?php foreach ( $rows as $row ) : ?>
						<li>
							<h2><?php echo esc_html( get_the_title( (int) $row['post_id'] ) ); ?></h2>
							<?php
							if ( $localize_details ) { ob_start(); }
							$this->recommendation_evidence_details( $row, __( '詳しい判断材料を見る', 'editorial-task-advisor' ) );
							if ( $localize_details ) {
								echo wp_kses( Admin_Legacy_Translator::translate_html( (string) ob_get_clean() ), $this->allowed_admin_html() );
							}
							?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
	}

	private function free_title_suggestions_page( $topic ) {
		// The form contains plain text, not HTML entities. Keep literal ampersands.
		$topic = mb_substr( wp_strip_all_tags( $topic, true ), 0, 120, 'UTF-8' );
		// WordPress escapes HTML but preserves equivalent entities. Encode the literal ampersand first.
		$suggestions = '' === $topic ? array() : self::title_suggestions_for_topic( $topic, Admin_UI_Localization::english_selected() && ! preg_match( '/[\p{Hiragana}\p{Katakana}\p{Han}]/u', $topic ) );
		$today_url = add_query_arg( array( 'page' => self::PAGE, 'marr_view' => 'dashboard' ), admin_url( 'admin.php' ) );
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'タイトル案を見る', 'editorial-task-advisor' ); ?></h1>
			<p><a href="<?php echo esc_url( $today_url ); ?>"><?php echo esc_html__( '今日', 'editorial-task-advisor' ); ?></a></p>
<a class="button" href="<?php echo esc_url( add_query_arg( array( 'page' => 'eta-free-draft' ), admin_url( 'edit.php' ) ) ); ?>"><?php echo esc_html__( 'Draft workspace', 'editorial-task-advisor' ); ?></a>
			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
				<input type="hidden" name="marr_view" value="new">
				<label for="eta-free-title-topic"><?php echo esc_html__( '記事テーマ', 'editorial-task-advisor' ); ?></label>
				<input type="text" id="eta-free-title-topic" name="marr_topic" maxlength="120" value="<?php echo esc_attr( str_replace( '&', '&amp;', $topic ) ); ?>" required>
				<button type="submit" class="button button-primary"><?php echo esc_html__( 'タイトル案を見る', 'editorial-task-advisor' ); ?></button>
			</form>
			<?php if ( $suggestions ) : ?>
				<ul>
					<?php foreach ( $suggestions as $suggestion ) : ?>
						<li><?php echo esc_html( str_replace( '&', '&amp;', $suggestion ) ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function title_suggestions_for_topic( $topic, $english = false ) {
		$topic = trim( (string) preg_replace( '/\s+/u', ' ', sanitize_text_field( (string) $topic ) ) );
		if ( '' === $topic ) { return array(); }
		$records = Corpus::active_records( 'post' );
		$titles = array();
		foreach ( is_array( $records ) ? $records : array() as $row ) {
			$title = trim( (string) ( $row['title'] ?? '' ) );
			if ( '' !== $title ) { $titles[] = $title; }
		}
		$count = count( $titles );
		$pipe = 0; $colon = 0; $question = 0; $bracket = 0; $lengths = array();
		foreach ( $titles as $title ) {
			$lengths[] = function_exists( 'mb_strlen' ) ? mb_strlen( $title, 'UTF-8' ) : strlen( $title );
			if ( false !== strpos( $title, '｜' ) || false !== strpos( $title, '|' ) ) { ++$pipe; }
			if ( false !== strpos( $title, '：' ) || false !== strpos( $title, ':' ) ) { ++$colon; }
			if ( false !== strpos( $title, '？' ) || false !== strpos( $title, '?' ) ) { ++$question; }
			if ( false !== strpos( $title, '【' ) ) { ++$bracket; }
		}
		$avg = $count > 0 ? (int) round( array_sum( $lengths ) / $count ) : 32;
		$use_pipe = $count > 0 && $pipe / $count >= 0.20;
		$use_colon = ! $use_pipe && $count > 0 && $colon / $count >= 0.20;
		$use_question = $count > 0 && $question / $count >= 0.20;
		$use_bracket = $count > 0 && $bracket / $count >= 0.20;
		$sep = $use_pipe ? '｜' : ( $use_colon ? '：' : '｜' );
		$max = max( 24, min( 70, $avg + 18 ) );
		$patterns = $english ? array(
			array( '', '' ),
			array( '', $use_pipe ? ' | A Practical Guide' : ': A Practical Guide' ),
			array( '', ': Key Points and Tips' ),
		) : array(
			array( '', '' ),
			array( '', $use_question ? 'とは？意味とポイントをわかりやすく解説' : $sep . '知っておきたいポイントをわかりやすく解説' ),
			array( $use_bracket ? '【わかりやすく解説】' : '', $sep . '基本から注意点まで解説' ),
		);
		$out = array();
		foreach ( $patterns as list( $prefix, $suffix ) ) {
			// Shorten the topic, not the words that distinguish the alternatives.
			$available = $max - mb_strlen( $prefix . $suffix, 'UTF-8' );
			if ( $available < 1 ) {
				$prefix = '';
				$available = $max - mb_strlen( $suffix, 'UTF-8' );
			}
			$stem = rtrim( mb_substr( $topic, 0, max( 1, $available ), 'UTF-8' ) );
			$candidate = trim( preg_replace( '/\s+/u', ' ', $prefix . $stem . $suffix ) );
			if ( '' === $candidate ) { continue; }
			$out[ $candidate ] = $candidate;
		}
		return array_values( array_slice( $out, 0, 3, true ) );
	}

	private function published_post_select( $selected = 0, $field_name = 'post_id' ) {
		$records = Corpus::active_records( 'post' );
		$readable = array();
		foreach ( is_array( $records ) ? $records : array() as $row ) {
			$post_id = (int) ( $row['post_id'] ?? 0 );
			$post = $this->readable_published_post( $post_id );
			if ( ! $post || Decision::post_has_open_rewrite_work( $post_id ) ) { continue; }
			$title = trim( (string) $post->post_title );
			if ( '' !== $title ) { $readable[] = array( 'post_id' => $post_id, 'title' => $title ); }
		}
		if ( empty( $readable ) ) {
			echo '<input type="number" name="' . esc_attr( $field_name ) . '" min="1" required> <span class="description">記事一覧データがないため記事IDを入力してください。</span>';
			return;
		}
		echo '<select name="' . esc_attr( $field_name ) . '" required class="marr-post-select"><option value="">選択してください</option>';
		foreach ( $readable as $row ) {
			$post_id = $row['post_id'];
			$title = $row['title'];
			echo '<option data-aedfw-locale-preserve="user-content" value="' . (int) $post_id . '" ' . selected( (int) $selected, $post_id, false ) . '>' . esc_html( $title ) . ' — ' . esc_html( $this->plugin_ui_format( '記事ID: %d', (int) $post_id ) ) . '</option>';
		}
		echo '</select>';
	}

	private function planning_cost_estimate( $execution_type ) {
		$settings = Settings::all();
		$post_ids = get_posts( array(
			'post_type' => 'post', 'post_status' => 'publish', 'posts_per_page' => 40,
			'fields' => 'ids', 'orderby' => 'modified', 'order' => 'DESC', 'no_found_rows' => true,
		) );
		$lengths = array();
		foreach ( (array) $post_ids as $post_id ) {
			$content = wp_strip_all_tags( strip_shortcodes( (string) get_post_field( 'post_content', (int) $post_id ) ) );
			$length = function_exists( 'mb_strlen' ) ? mb_strlen( $content, 'UTF-8' ) : strlen( $content );
			if ( $length > 500 ) { $lengths[] = $length; }
		}
		sort( $lengths );
		$typical_chars = ! empty( $lengths ) ? (int) $lengths[ (int) floor( ( count( $lengths ) - 1 ) / 2 ) ] : 8000;
		$typical_chars = max( 3000, min( 24000, $typical_chars ) );
		$output_tokens = max( 3500, min( min( 20000, (int) ( $settings['max_output_tokens'] ?? 40000 ) ), (int) ceil( $typical_chars * 1.10 ) ) );
		$search_calls = max( 1, min( 6, (int) ( $settings['max_web_search_calls'] ?? 10 ) ) );
		$source_tokens = 'remake' === (string) $execution_type ? (int) ceil( $typical_chars * 1.15 ) : 0;
		$input_tokens = 14000 + $source_tokens + ( $search_calls * 3500 );
		$input_rate = max( 0.0, (float) ( $settings['price_input_mtok_usd'] ?? 0 ) );
		$output_rate = max( 0.0, (float) ( $settings['price_output_mtok_usd'] ?? 0 ) );
		$search_rate = max( 0.0, (float) ( $settings['price_web_search_usd'] ?? 0 ) );
		$image_rate = max( 0.0, (float) ( $settings['price_image_usd'] ?? 0 ) );
		$base = ( $input_tokens / 1000000 ) * $input_rate
			+ ( $output_tokens / 1000000 ) * $output_rate
			+ ( $search_calls * $search_rate )
			+ $image_rate;
		return array(
			'chars' => $typical_chars,
			'search_calls' => $search_calls,
			'min_usd' => max( 0.01, $base * 0.70 ),
			'max_usd' => max( 0.02, $base * 1.60 ),
			'model' => (string) ( $settings['text_model'] ?? '' ),
		);
	}

	private function cost_guidance( $execution_type ) {
		global $wpdb;
		$execution_type = 'new_article' === (string) $execution_type ? 'new_article' : 'remake';
		$values = $wpdb->get_col( $wpdb->prepare( 'SELECT estimated_cost_usd FROM %i WHERE execution_type = %s AND status = %s AND estimated_cost_usd > 0 ORDER BY id DESC LIMIT 10', DB::table( 'runs' ), $execution_type, 'completed' ) );
		$cost_history_read_ok = is_array( $values ) && '' === $wpdb->last_error;
		$values = $cost_history_read_ok ? array_values( array_filter( array_map( 'floatval', $values ), static function ( $value ) { return is_finite( $value ) && $value > 0; } ) ) : array();
		$rate = max( 1, (float) Settings::get( 'budget_jpy_per_usd', 160 ) );
		$estimate = $this->planning_cost_estimate( $execution_type );
		$snapshot = Budget_Status::snapshot();
		$month_cap = max( 0.0, (float) ( $snapshot['month_cap_usd'] ?? 0 ) );
		$month_cost = max( 0.0, (float) ( $snapshot['month_cost_usd'] ?? 0 ) );
		$next_run = isset( $snapshot['next_run'] ) && is_array( $snapshot['next_run'] ) ? $snapshot['next_run'] : array();
		$required_reserve = max( 0.0, (float) ( $next_run['reserve_usd'] ?? 0 ) );
		$can_start = ! empty( $next_run['known'] ) && ! empty( $next_run['can_start'] ) && ! empty( $snapshot['read_ok'] ) && $month_cap > 0;
		$cost_url = $this->settings_url( 'cost', 'marr-monthly-budget' );
		?>
		<div class="marr-cost-guidance">
			<div class="marr-cost-guidance-main">
				<strong>この作業の費用目安</strong>
				<?php if ( ! $cost_history_read_ok ) : ?>
				<div class="notice notice-warning inline marr-cost-history-warning" role="status">
					<p><strong><?php echo esc_html( $this->plugin_ui_value( '費用の実績履歴を確認できません。' ) ); ?></strong></p>
					<p><?php echo esc_html( $this->plugin_ui_value( '履歴をデータベースから読み取れませんでした。表示している金額は参考予測です。この画面を再読み込みし、解消しない場合は「技術情報」で診断結果を確認してください。' ) ); ?></p>
					<p><a class="button" href="<?php echo esc_url( add_query_arg( array( 'page'=>self::PAGE, 'marr_view'=>'advanced' ), admin_url( 'admin.php' ) ) . '#marr-maintenance' ); ?>"><?php echo esc_html( $this->plugin_ui_value( '技術情報' ) ); ?></a></p>
				</div>
				<?php endif; ?>
				<?php if ( ! empty( $values ) ) : $min=min($values); $max=max($values); $avg=array_sum($values)/count($values); ?>
				<?php $recent_cost_line = $this->plugin_ui_format( 'このサイトの直近実績：1件平均 約¥%s。直近%d件は約¥%s〜¥%sでした。', number_format($avg*$rate), count($values), number_format($min*$rate), number_format($max*$rate) ); ?><span><b><?php echo esc_html( $this->plugin_ui_value( $recent_cost_line ) ); ?></b></span>
				<?php else : ?>
				<?php $estimate_line = $this->plugin_ui_format( '参考予測：約¥%s〜¥%s。公開記事の標準的な長さと現在のAI設定から計算した初回用の目安です。', number_format((float)$estimate['min_usd']*$rate), number_format((float)$estimate['max_usd']*$rate) ); ?><span><b><?php echo esc_html( $this->plugin_ui_value( $estimate_line ) ); ?></b></span>
				<?php if ( $cost_history_read_ok ) : ?>
				<?php $estimate_detail = $this->plugin_ui_format( '想定：約%s文字 ／ Web調査 %d回程度まで ／ %s。完成実績がたまると、このサイト自身の実績表示へ切り替わります。', number_format((int)$estimate['chars']), (int)$estimate['search_calls'], (string)$estimate['model'] ); ?><small><?php echo esc_html( $this->plugin_ui_value( $estimate_detail ) ); ?></small>
				<?php endif; ?>
				<?php endif; ?>
				<?php $month_cost_line = $this->plugin_ui_format( '実際の費用は記事量、Web調査、画像生成などで変わります。今月は約¥%s / 約¥%s を利用中です。', number_format($month_cost*$rate), number_format($month_cap*$rate) ); ?><small><?php echo esc_html( $this->plugin_ui_value( $month_cost_line ) ); ?></small>
				<?php if ( ! $can_start && $required_reserve > 0 ) : ?>
				<div class="marr-budget-readiness is-blocked"><strong>現在の予算安全判定では開始できません。</strong><span>予想費用とは別に、通信断・長文化・再試行などの異常時まで守る内部安全枠で開始可否を確認しています。設定を確認してください。</span></div>
				<?php elseif ( $required_reserve > 0 ) : ?>
				<div class="marr-budget-readiness is-ready"><strong>現在の月間予算で開始できます。</strong><span>1件ごとの異常な費用は、予想費用とは別の内部安全枠で停止します。</span></div>
				<?php endif; ?>
				<?php if ( $required_reserve > 0 ) : $reserve_line = $this->plugin_ui_format( '開始判定用の最大安全枠：$%s（約¥%s）。これは予想請求額ではありません。', number_format($required_reserve,2), number_format($required_reserve*$rate) ); ?><details class="marr-technical-only marr-cost-safety-detail"><summary>内部の安全枠を見る</summary><p><?php echo esc_html( $this->plugin_ui_value( $reserve_line ) ); ?></p></details><?php endif; ?>
			</div>
			<a class="button" href="<?php echo esc_url( $cost_url ); ?>">今月のAI予算を確認</a>
		</div>
		<?php
	}

	private function worker_select( $selected ) {
		$users = get_users( array( 'orderby' => 'display_name', 'order' => 'ASC' ) );
		echo '<select id="worker_user_id" name="worker_user_id"><option value="0">選択してください</option>';
		foreach ( $users as $user ) {
			$roles = implode( ', ', $user->roles );
			echo '<option data-aedfw-locale-preserve="user-content" value="' . (int) $user->ID . '" ' . selected( (int) $selected, (int) $user->ID, false ) . '>' . esc_html( $user->display_name . ' (' . $user->user_login . ' / ' . $roles . ')' ) . '</option>';
		}
		echo '</select>';
	}

    private function importer_panel() {
        echo '<details class="marr-panel marr-fold marr-view-advanced" id="marr-importers"><summary>';
        echo esc_html__( 'Affiliate link source counts', 'editorial-task-advisor' );
        echo '</summary><p>' . esc_html__( 'Read-only counts. Nothing is imported or changed.', 'editorial-task-advisor' ) . '</p><ul>';
        foreach ( Importer_Counts::overview() as $source ) {
            echo '<li>' . esc_html( $source['source_plugin'] ) . ': ';
            echo esc_html( $source['importable_count'] === null
                ? __( 'Unavailable', 'editorial-task-advisor' ) : (string) $source['importable_count'] );
            echo '</li>';
        }
        echo '</ul></details>';
    }

	private function action_form( $action, $label, $class, array $hidden = array() ) {
		if ( ! in_array( $action, \MARR\Rebuild\Admin\ActionCatalog::registered(), true ) ) { return; }
		$capability = Capability_Registry::admin_action_capability( 'marr_' . $action );
		$context = array();
		if ( in_array( $capability, array( 'article.review.existing', 'internal_link.rollback', 'affiliate.rollback', 'importer.rollback' ), true ) ) {
			$context['existing_resource'] = true;
		}
		if ( '' === $capability || ! Entitlement_Resolver::can( $capability, 'ui', $context ) ) {
			return;
		}
		?>
		<form class="marr-inline" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="marr_<?php echo esc_attr( $action ); ?>"><?php foreach ( $hidden as $name => $value ) : ?><input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>"><?php endforeach; ?><?php wp_nonce_field( 'marr_' . $action ); ?><button class="button button-<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button></form>
		<?php
	}

	private function status_card( $label, $value, $tone, $detail, $preserve_user_text = false ) {
		if ( class_exists( __NAMESPACE__ . '\\Admin_Diagnostic_Localization' ) ) {
			$label = Admin_Diagnostic_Localization::system_text( $label, 'Status' );
			$value = Admin_Diagnostic_Localization::system_text( $value, 'Needs review' );
			$detail = $preserve_user_text
				? Admin_Diagnostic_Localization::user_content_aware_text( $detail )
				: Admin_Diagnostic_Localization::system_text( $detail, 'See Technical Information for details.' );
		}
		echo '<div class="marr-status ' . esc_attr( $tone ) . '"><span>' . esc_html( $label ) . '</span><strong>' . esc_html( $value ) . '</strong><small' . ( $preserve_user_text ? ' data-aedfw-locale-preserve="user-content"' : '' ) . '>' . esc_html( $detail ) . '</small></div>';
	}

	private function support_status_label( $status ) {
		$labels = array(
			'received' => '受付済み',
			'checking' => '確認中',
			'waiting_for_info' => '追加情報待ち',
			'fix_preparing' => '修正版準備中',
			'resolved' => '解決済み',
			'out_of_scope' => '対応対象外',
		);
		$status = sanitize_key( (string) $status );
		return $this->plugin_ui_value( isset( $labels[ $status ] ) ? $labels[ $status ] : '未確認' );
	}


	/** Called only after the action's POST and manage_options checks. */
}
