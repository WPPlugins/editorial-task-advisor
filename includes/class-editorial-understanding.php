<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-admin-ui-localization.php';

/**
 * Human-auditable view of what Editorial Task Advisor currently knows about a site.
 *
 * This class deliberately does not create a second profile store and does not
 * call an external AI. Operator input remains in Settings, observed tendencies
 * remain in Site_Editorial_Profile, and this class only assembles a current,
 * provenance-labelled view of those canonical sources plus hard product rules.
 */
final class Editorial_Understanding {
	const CONTRACT_VERSION = 'editorial-understanding-v1';
	const GOOGLE_GUIDANCE_VERSION = 'google-ai-features-current';
	const GOOGLE_GUIDANCE_URL = 'https://developers.google.com/search/docs/appearance/ai-features?hl=ja';

	public static function text( $text ) {
		return class_exists( __NAMESPACE__ . '\\Admin_UI_Localization' ) ? Admin_UI_Localization::translate_known( (string) $text ) : (string) $text;
	}

	private static function t( $text ) {
		return self::text( $text );
	}

	/** Canonical structured operator fields stored inside the existing Settings option. */
	public static function operator_field_definitions() {
		return array(
			'editorial_site_purpose' => array( 'label' => self::t( 'サイトの目的' ), 'prompt' => self::t( 'このサイトはなぜ存在し、何を解決したいですか？' ) ),
			'editorial_audience' => array( 'label' => self::t( '想定読者' ), 'prompt' => self::t( '主な読者は誰で、どんな状況にいますか？' ) ),
			'editorial_operator_background' => array( 'label' => self::t( '運営者の背景・経験' ), 'prompt' => self::t( '記事へ反映してよい運営者の経験や専門性を書いてください。' ) ),
			'editorial_site_history' => array( 'label' => self::t( 'サイトの経緯' ), 'prompt' => self::t( 'このサイトが現在の方針になった経緯を書いてください。' ) ),
			'editorial_reader_outcome' => array( 'label' => self::t( '読者にどうなってほしいか' ), 'prompt' => self::t( '記事を読んだ人に、最終的にどうなってほしいですか？' ) ),
			'editorial_values_promises' => array( 'label' => self::t( '大切にする価値観・読者への約束' ), 'prompt' => self::t( '読者に対して守りたい姿勢や約束を書いてください。' ) ),
			'editorial_never_do' => array( 'label' => self::t( '絶対にしないこと・慎重に扱うこと' ), 'prompt' => self::t( '煽り、恐怖訴求、一般化したくない経験など、避けることを書いてください。' ) ),
			'editorial_seo_ai_search_stance' => array( 'label' => self::t( 'SEO・GoogleのAI検索への姿勢' ), 'prompt' => self::t( '検索需要と読者利益が衝突した時の方針などを書いてください。' ) ),
			'editorial_monetization_stance' => array( 'label' => self::t( '収益化・商品紹介への姿勢' ), 'prompt' => self::t( '広告、アフィリエイト、商品・サービス紹介で守りたい方針を書いてください。' ) ),
		);
	}

	public static function build( $exclude_post_id = 0, $sample_limit = 4 ) {
		$profile = Site_Editorial_Profile::build( $exclude_post_id, $sample_limit );
		if ( is_wp_error( $profile ) ) {
			$profile = array(
				'contract' => Site_Editorial_Profile::CONTRACT_VERSION,
				'site_name' => class_exists( Site_Profile::class ) ? Site_Profile::brand_name() : (string) get_bloginfo( 'name' ),
				'site_language' => function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US',
				'captured_at' => DB::now_mysql(),
				'corpus_version' => '',
				'source_signature' => '',
				'analyzed_article_count' => 0,
				'observation_error' => $profile->get_error_message(),
			);
		}
		return self::build_from_profile( $profile );
	}

	public static function build_from_profile( array $profile ) {
		$settings = Settings::all();
		$operator_fields = array();
		$missing = array();
		$status_cards = array();
		foreach ( self::operator_field_definitions() as $key => $definition ) {
			$value = trim( (string) ( $settings[ $key ] ?? '' ) );
			$operator_fields[ $key ] = array(
				'label' => (string) $definition['label'],
				'value' => $value,
				'source' => 'operator_provided',
				'status' => '' !== $value ? 'confirmed' : 'missing',
			);
			if ( '' === $value ) {
				$missing[] = (string) $definition['label'];
			}
			$status_cards[] = array(
				'key' => $key,
				'label' => (string) $definition['label'],
				'status' => '' !== $value ? 'confirmed' : 'missing',
				'status_label' => '' !== $value ? self::t( '確認済み' ) : self::t( '情報不足' ),
			);
		}

		$custom_rules = trim( (string) ( $settings['custom_editorial_rules'] ?? '' ) );
		$research_rules = trim( (string) ( $settings['research_source_rules'] ?? '' ) );
		$reference_rules = trim( (string) ( $settings['reference_display_rules'] ?? '' ) );
		$observed = self::observed_summary( $profile );
		$status_cards[] = array(
			'key' => 'editorial_rules',
			'label' => self::t( '編集ルール' ),
			'status' => '' !== $custom_rules ? 'confirmed' : 'missing',
			'status_label' => '' !== $custom_rules ? self::t( '確認済み' ) : self::t( '情報不足' ),
		);
		$status_cards[] = array(
			'key' => 'source_policy',
			'label' => self::t( '情報源方針' ),
			'status' => '' !== $research_rules ? 'confirmed' : 'partial',
			'status_label' => '' !== $research_rules ? self::t( '確認済み' ) : self::t( '既定の安全基準を使用' ),
		);
		$status_cards[] = array(
			'key' => 'site_observation',
			'label' => self::t( '公開サイトの傾向' ),
			'status' => ! empty( $observed['available'] ) ? 'confirmed' : 'missing',
			'status_label' => ! empty( $observed['available'] ) ? self::t( '確認済み' ) : self::t( '情報不足' ),
		);

		$signature = self::signature( $settings, $profile );
		$confirmed_signature = trim( (string) ( $settings['editorial_understanding_confirmed_signature'] ?? '' ) );
		$confirmed_at = trim( (string) ( $settings['editorial_understanding_confirmed_at'] ?? '' ) );
		if ( '' === $confirmed_signature ) {
			$confirmation_state = 'unconfirmed';
			$confirmation_label = self::t( '要確認' );
		} elseif ( ! hash_equals( $confirmed_signature, $signature ) ) {
			$confirmation_state = 'stale';
			$confirmation_label = self::t( '更新後・要確認' );
		} else {
			$confirmation_state = 'current';
			$confirmation_label = self::t( '確認済み' );
		}

		$seo_operator = trim( (string) ( $settings['editorial_seo_ai_search_stance'] ?? '' ) );
		$monetization = trim( (string) ( $settings['editorial_monetization_stance'] ?? '' ) );
		$sections = array(
			self::operator_section( 'purpose', self::t( 'このサイトの目的' ), $operator_fields['editorial_site_purpose'] ),
			self::operator_section( 'audience', self::t( '想定読者と読者の状況' ), $operator_fields['editorial_audience'] ),
			self::operator_section( 'operator_background', self::t( '運営者の背景・経験' ), $operator_fields['editorial_operator_background'] ),
			self::operator_section( 'history', self::t( 'このサイトの経緯' ), $operator_fields['editorial_site_history'] ),
			self::operator_section( 'reader_outcome', self::t( '読者にどうなってほしいか' ), $operator_fields['editorial_reader_outcome'] ),
			self::operator_section( 'values', self::t( '大切にする価値観・読者への約束' ), $operator_fields['editorial_values_promises'] ),
			self::operator_section( 'never_do', self::t( '絶対にしないこと・慎重に扱うこと' ), $operator_fields['editorial_never_do'] ),
			array(
				'key' => 'editorial_rules',
				'title' => self::t( '文章・構成の編集ルール' ),
				'status' => '' !== $custom_rules ? 'confirmed' : 'missing',
				'text' => '' !== $custom_rules ? $custom_rules : self::t( '運営者が明示した継続的な文章・構成ルールはまだ登録されていません。' ),
				'sources' => array( 'operator_provided' ),
			),
			array(
				'key' => 'source_policy',
				'title' => self::t( '情報源の方針' ),
				'status' => '' !== $research_rules ? 'confirmed' : 'partial',
				'text' => '' !== $research_rules ? $research_rules : self::t( '運営者独自の情報源ルールは未登録です。原稿作成時は、内容に応じて公的機関、現行法令、査読論文、企業公式一次情報などを優先し、必要な根拠を確認できない場合は処理を停止する既定ルールを使います。' ),
				'sources' => '' !== $research_rules ? array( 'operator_provided', 'hard_contract' ) : array( 'hard_contract' ),
			),
			array(
				'key' => 'seo_ai_search',
				'title' => self::t( 'SEO・GoogleのAI検索への姿勢' ),
				'status' => '' !== $seo_operator ? 'confirmed' : 'partial',
				'text' => '' !== $seo_operator ? $seo_operator : self::t( '運営者独自の方針は未登録です。製品側は通常のSEOをGoogleの生成AI検索から切り離さず、読者第一の有用性、固有の経験・価値、クロール可能性、内部リンク、検索データなど確認できる根拠を使います。AI検索専用の謎のスコアや掲載保証は使いません。' ),
				'sources' => '' !== $seo_operator ? array( 'operator_provided', 'external_official_guidance', 'hard_contract' ) : array( 'external_official_guidance', 'hard_contract' ),
			),
			array(
				'key' => 'monetization',
				'title' => self::t( '収益化・商品紹介への姿勢' ),
				'status' => '' !== $monetization ? 'confirmed' : 'missing',
				'text' => '' !== $monetization ? $monetization : self::t( '収益化や商品・サービス紹介について、運営者独自の継続方針はまだ登録されていません。' ),
				'sources' => array( 'operator_provided' ),
			),
			array(
				'key' => 'observed_site',
				'title' => self::t( '現在の公開サイトから観測した傾向' ),
				'status' => ! empty( $observed['available'] ) ? 'confirmed' : 'missing',
				'text' => (string) $observed['summary'],
				'render_segments' => (array) ( $observed['render_segments'] ?? array() ),
				'sources' => array( 'site_observed' ),
			),
			array(
				'key' => 'human_ai_boundary',
				'title' => self::t( 'AIと人間の役割分担' ),
				'status' => 'confirmed',
				'text' => self::t( 'AI編集部はサイト分析とおすすめを行い、有料の原稿・画像生成は人間が開始します。生成結果は確認用の下書き・レビューで止まり、公開、予約公開、公開記事の差し替え、削除は人間だけが行います。理解が深くなっても、この権限境界は広がりません。' ),
				'sources' => array( 'hard_contract' ),
			),
			array(
				'key' => 'ai_interpretation',
				'title' => self::t( 'AIによる整理・推定の扱い' ),
				'status' => 'confirmed',
				'text' => self::t( 'この確認画面を作るためだけに外部AIへ送信したり、AI推定を運営者の事実として保存したりしません。運営者入力、公開サイトの観測、製品の安全ルールを区別したまま整理します。分からない項目は補完せず「情報不足」として残します。' ),
				'sources' => array( 'hard_contract' ),
			),
		);

		$generation_usage = array(
			array( 'label' => self::t( 'サイトの目的・読者・運営者背景' ), 'state' => 'used', 'state_label' => self::t( '反映' ), 'detail' => self::t( '登録済みの運営者情報を、原稿の目的・読者像・経験の扱いへ反映します。未登録項目は推測で埋めません。' ) ),
			array( 'label' => self::t( '編集ルール・情報源方針' ), 'state' => 'used', 'state_label' => self::t( '反映' ), 'detail' => self::t( '運営者が明示したルールを、公開記事から観測した文体傾向より優先します。' ) ),
			array( 'label' => self::t( '公開サイトの文体・構成' ), 'state' => ! empty( $observed['available'] ) ? 'reference' : 'unavailable', 'state_label' => ! empty( $observed['available'] ) ? self::t( '参考' ) : self::t( '情報不足' ), 'detail' => self::t( '現在のサイト傾向は参考情報であり、運営者の意図そのものとして扱いません。' ) ),
			array( 'label' => self::t( 'SEO・GoogleのAI検索' ), 'state' => 'used', 'state_label' => self::t( '原則を反映' ), 'detail' => self::t( '通常SEOの基礎とGoogle公式の生成AI検索ガイドを分断せず、根拠のある編集判断に使います。専用掲載保証や独自AIOスコアは使いません。' ) ),
			array( 'label' => self::t( '公開権限' ), 'state' => 'human_only', 'state_label' => self::t( '人間のみ' ), 'detail' => self::t( 'この理解を使っても公開・予約公開・差し替え・削除は自動化しません。' ) ),
		);

		return array(
			'contract' => self::CONTRACT_VERSION,
			'generated_at' => DB::now_mysql(),
			'signature' => $signature,
			'confirmation' => array(
				'state' => $confirmation_state,
				'label' => $confirmation_label,
				'confirmed_at' => $confirmed_at,
				'confirmed_signature' => $confirmed_signature,
			),
			'authority' => array(
				'system_hard_safety',
				'operator_declared_editorial_profile',
				'observed_current_site_tendencies',
				'generic_defaults',
			),
			'operator' => array(
				'fields' => $operator_fields,
				'custom_editorial_rules' => $custom_rules,
				'research_source_rules' => $research_rules,
				'reference_display_rules' => $reference_rules,
			),
			'observed' => $observed,
			'status_cards' => $status_cards,
			'sections' => $sections,
			'missing_information' => $missing,
			'source_legend' => self::source_legend(),
			'generation_usage' => $generation_usage,
			'ai_inference_used_for_display' => false,
			'free_openai_required' => false,
			'google_guidance' => array(
				'version' => self::GOOGLE_GUIDANCE_VERSION,
				'url' => self::GOOGLE_GUIDANCE_URL,
				'principle' => self::t( 'Google検索の生成AI機能でもSEOの基礎は引き続き重要で、独自のAI専用ハックや特別なschemaは前提にしない。' ),
			),
			'usage_instruction' => self::t( 'これは第二の運営者プロフィールではありません。operator_providedは運営者が明示した正本、site_observedは公開サイトの現在傾向、hard_contractは製品の安全・権限ルールです。AI推定をoperator_providedへ昇格させず、missing_informationは推測で補完しないでください。文章・構成ではoperator_providedをsite_observedより優先し、system hard safetyはすべてより優先してください。' ),
		);
	}


	/** Bounded projection for Article Artifact context; no corpus scan and no second store. */
	public static function artifact_context_snapshot() {
		$settings = Settings::all();
		$operator_present = 0;
		$operator_missing = array();
		foreach ( self::operator_field_definitions() as $key => $definition ) {
			if ( '' !== trim( (string) ( $settings[ $key ] ?? '' ) ) ) {
				++$operator_present;
			} else {
				$operator_missing[] = (string) $key;
			}
		}
		$confirmed_signature = trim( (string) ( $settings['editorial_understanding_confirmed_signature'] ?? '' ) );
		return array(
			'contract_version' => self::CONTRACT_VERSION,
			'canonical_source' => Settings::OPTION,
			'confirmed_signature' => preg_match( '/^[a-f0-9]{64}$/i', $confirmed_signature ) ? strtolower( $confirmed_signature ) : '',
			'confirmed_at' => trim( (string) ( $settings['editorial_understanding_confirmed_at'] ?? '' ) ),
			'operator_field_count' => count( self::operator_field_definitions() ),
			'operator_present_count' => $operator_present,
			'missing_operator_fields' => $operator_missing,
			'custom_rules_present' => '' !== trim( (string) ( $settings['custom_editorial_rules'] ?? '' ) ),
			'research_rules_present' => '' !== trim( (string) ( $settings['research_source_rules'] ?? '' ) ),
			'ai_inference_promoted_to_operator_fact' => false,
		);
	}

	public static function confirm_current() {
		$snapshot = self::build( 0, 4 );
		if ( ! is_array( $snapshot ) || empty( $snapshot['signature'] ) ) {
			return new \WP_Error( 'marr_editorial_understanding_unavailable', self::t( '現在のサイト理解を安全に作れないため、確認状態を更新しません。' ) );
		}
		$ok = Settings::set_editorial_understanding_confirmation_verified( (string) $snapshot['signature'], DB::now_mysql() );
		return $ok ? $snapshot : new \WP_Error( 'marr_editorial_understanding_confirmation_save_failed', self::t( 'サイト理解の確認状態を保存して読み戻せなかったため、確認済みにしません。' ) );
	}

	private static function operator_section( $key, $title, array $field ) {
		$value = trim( (string) ( $field['value'] ?? '' ) );
		return array(
			'key' => (string) $key,
			'title' => (string) $title,
			'status' => '' !== $value ? 'confirmed' : 'missing',
			'text' => '' !== $value ? $value : self::t( 'まだ運営者から明示されていません。AIが推測で事実を補完しません。' ),
			'sources' => array( 'operator_provided' ),
		);
	}

	private static function observed_summary( array $profile ) {
		$count = max( 0, (int) ( $profile['analyzed_article_count'] ?? 0 ) );
		if ( $count <= 0 ) {
			$detail = trim( (string) ( $profile['observation_error'] ?? '' ) );
			return array(
				'available' => false,
				'article_count' => 0,
				'summary' => '' !== $detail ? self::t( '公開サイトの傾向は現在確認できません。' ) . $detail : self::t( '公開記事を確認できないため、現在の文体・構成傾向は情報不足です。' ),
				'render_segments' => array( array( 'template' => '' !== $detail ? '公開サイトの傾向は現在確認できません。' : '公開記事を確認できないため、現在の文体・構成傾向は情報不足です。', 'values' => array(), 'user_indices' => array() ) ),
			);
		}
		$voice = isset( $profile['voice'] ) && is_array( $profile['voice'] ) ? $profile['voice'] : array();
		$length = isset( $profile['length'] ) && is_array( $profile['length'] ) ? $profile['length'] : array();
		$structure = isset( $profile['structure'] ) && is_array( $profile['structure'] ) ? $profile['structure'] : array();
		$polite_ratio = isset( $voice['polite_ratio'] ) && null !== $voice['polite_ratio'] ? (float) $voice['polite_ratio'] : null;
		$tone_source = null === $polite_ratio ? '語尾の傾向は十分に判定できません' : ( $polite_ratio >= 0.70 ? 'です・ます調が中心です' : ( $polite_ratio <= 0.30 ? '常体が中心です' : 'です・ます調と常体が混在しています' ) );
		$tone = self::t( $tone_source );
		$first = self::top_term( (array) ( $voice['first_person_terms'] ?? array() ) );
		$reader = self::top_term( (array) ( $voice['reader_address_terms'] ?? array() ) );
		$median = max( 0, (int) ( $length['median_characters'] ?? 0 ) );
		$headings = max( 0, (float) ( $structure['average_headings_per_article'] ?? 0 ) );
		$render_segments = array(
			array( 'template' => '公開記事のローカル確認: {posts}。', 'arguments' => array( 'posts'=>array( 'type'=>'count', 'value'=>$count, 'unit'=>'post' ) ) ),
			array( 'template' => $tone_source . '。', 'values' => array(), 'user_indices' => array() ),
		);
		$parts = array(
			Admin_UI_Format::text( '公開記事のローカル確認: {posts}。', array( 'posts'=>array( 'type'=>'count', 'value'=>$count, 'unit'=>'post' ) ) ),
			$tone . '。',
		);
		if ( '' !== $first ) { $parts[] = sprintf( self::t( 'よく使う一人称は「%s」です。' ), $first ); $render_segments[] = array( 'template' => 'よく使う一人称は「%s」です。', 'values' => array( $first ), 'user_indices' => array( 0 ) ); }
		if ( '' !== $reader ) { $parts[] = sprintf( self::t( '読者への呼びかけでは「%s」が多く使われています。' ), $reader ); $render_segments[] = array( 'template' => '読者への呼びかけでは「%s」が多く使われています。', 'values' => array( $reader ), 'user_indices' => array( 0 ) ); }
		if ( $median > 0 ) { $arguments = array( 'characters'=>array( 'type'=>'count', 'value'=>$median, 'unit'=>'character' ) ); $parts[] = Admin_UI_Format::text( '記事長の中央値: 約{characters}。', $arguments ); $render_segments[] = array( 'template'=>'記事長の中央値: 約{characters}。', 'arguments'=>$arguments ); }
		if ( $headings > 0 ) { $arguments = array( 'headings'=>array( 'type'=>'unit', 'value'=>$headings, 'unit'=>'heading', 'decimals'=>1 ) ); $parts[] = Admin_UI_Format::text( '1記事あたりの平均見出し数: {headings}。', $arguments ); $render_segments[] = array( 'template'=>'1記事あたりの平均見出し数: {headings}。', 'arguments'=>$arguments ); }
		$parts[] = self::t( 'これは現在の実態を観測した参考情報で、運営者が今後も同じ書き方を望むという意味ではありません。' );
		$render_segments[] = array( 'template' => 'これは現在の実態を観測した参考情報で、運営者が今後も同じ書き方を望むという意味ではありません。', 'values' => array(), 'user_indices' => array() );
		return array(
			'available' => true,
			'article_count' => $count,
			'captured_at' => (string) ( $profile['captured_at'] ?? '' ),
			'corpus_version' => (string) ( $profile['corpus_version'] ?? '' ),
			'source_signature' => (string) ( $profile['source_signature'] ?? '' ),
			'summary' => implode( ' ', $parts ),
			'render_segments' => $render_segments,
		);
	}

	private static function top_term( array $terms ) {
		$best = '';
		$best_count = 0;
		foreach ( $terms as $term => $count ) {
			$count = max( 0, (int) $count );
			if ( $count > $best_count ) {
				$best = (string) $term;
				$best_count = $count;
			}
		}
		return $best_count > 0 ? $best : '';
	}

	private static function signature( array $settings, array $profile ) {
		$operator = array();
		foreach ( array_keys( self::operator_field_definitions() ) as $key ) {
			$operator[ $key ] = self::normalize_text( (string) ( $settings[ $key ] ?? '' ) );
		}
		$payload = array(
			'contract' => self::CONTRACT_VERSION,
			'site_name' => (string) ( $profile['site_name'] ?? '' ),
			'site_language' => (string) ( $profile['site_language'] ?? '' ),
			// A no-content-change corpus refresh receives a new corpus_version. Confirmation
			// must become stale only when the canonical content fingerprint changes.
			'source_signature' => (string) ( $profile['source_signature'] ?? '' ),
			'operator' => $operator,
			'custom_editorial_rules' => self::normalize_text( (string) ( $settings['custom_editorial_rules'] ?? '' ) ),
			'research_source_rules' => self::normalize_text( (string) ( $settings['research_source_rules'] ?? '' ) ),
			'reference_display_rules' => self::normalize_text( (string) ( $settings['reference_display_rules'] ?? '' ) ),
			'content_rules' => class_exists( __NAMESPACE__ . '\\Content_Rules' ) ? Content_Rules::snapshot() : array(),
		);
		$encoded = wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return hash( 'sha256', is_string( $encoded ) ? $encoded : maybe_serialize( $payload ) );
	}

	private static function normalize_text( $value ) {
		$value = preg_replace( '/\r\n?|\n/u', "\n", trim( (string) $value ) );
		return preg_replace( '/[ \t]+$/mu', '', (string) $value );
	}

	public static function source_legend() {
		return array(
			'operator_provided' => array( 'label' => self::t( 'あなたが登録' ), 'detail' => self::t( '運営者が編集プロファイルへ明示した事実・方針です。' ) ),
			'site_observed' => array( 'label' => self::t( 'サイトから確認' ), 'detail' => self::t( '公開中のWordPress記事からローカルで観測した現在の傾向です。' ) ),
			'ai_interpretation' => array( 'label' => self::t( 'AIによる整理・推定' ), 'detail' => self::t( 'AIが意味を整理した情報です。運営者の事実には昇格させません。現在の確認画面では外部AI推定を使用していません。' ) ),
			'hard_contract' => array( 'label' => self::t( '変更できない安全ルール' ), 'detail' => self::t( '権限、公開境界、情報源確認、予算など製品の安全契約です。' ) ),
			'external_measured' => array( 'label' => self::t( '外部の実測データ' ), 'detail' => self::t( 'Search ConsoleやAnalyticsなど、接続済みサービスから取得した実測値です。' ) ),
			'external_official_guidance' => array( 'label' => self::t( '外部サービスの公式基準' ), 'detail' => self::t( 'Google Search Centralなど、公式一次情報の原則です。' ) ),
			'unknown' => array( 'label' => self::t( '情報不足' ), 'detail' => self::t( '根拠がなく、AIが勝手に補完しない項目です。' ) ),
		);
	}
}
