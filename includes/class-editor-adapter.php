<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Portable article-serialization boundary.
 *
 * SWELL remains the deep adapter. Other WordPress themes use the Gutenberg
 * adapter built only from core blocks and WordPress's own block serializer.
 */
final class Editor_Adapter {
	const CONTRACT_VERSION = 'editor-adapter-v2';
	const GUTENBERG_POLICY_VERSION = 'gutenberg-core-v1';

    /** Read-only, request-local format evidence. Never captures templates or changes settings. */
    public static function article_style_profile( array $rules = array() ) {
        static $cache = array();
        $choice = is_array( $rules['style_inheritance'] ?? null ) ? $rules['style_inheritance'] : array();
        $preferred = max( 0, (int) ( $choice['sample_post_id'] ?? 0 ) );
        if ( 0 === $preferred ) { $preferred = max( 0, (int) Settings::get( 'template_source_post_id', 0 ) ); }
        $registered = array();
        if ( class_exists( '\WP_Block_Type_Registry' ) ) {
            foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type ) {
                if ( is_string( $name ) && ( is_object( $type ) || is_array( $type ) || true === $type ) ) { $registered[] = $name; }
            }
        }
        sort( $registered, SORT_STRING );
        $contract = self::contract_state();
        $theme = hash( 'sha256', wp_json_encode( array( 'editor'=>$contract, 'registered'=>$registered ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
        $context = array(
            'registered_blocks'=>$registered,
            'theme_signature'=>$theme,
            'preferred_post_id'=>$preferred,
            'faq_style'=>in_array( $choice['faq'] ?? 'inherit', array('inherit','core'), true ) ? ( $choice['faq'] ?? 'inherit' ) : 'inherit',
            'list_style'=>in_array( $choice['list_boxes'] ?? 'inherit', array('inherit','plain'), true ) ? ( $choice['list_boxes'] ?? 'inherit' ) : 'inherit',
            'heading_levels'=>is_array( $rules['heading_levels'] ?? null ) ? $rules['heading_levels'] : array('h2'=>true,'h3'=>true,'h4'=>true),
            'rules'=>$rules,
        );
        $key = hash( 'sha256', wp_json_encode( array( 'blog'=>get_current_blog_id(), 'context'=>$context ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
        if ( isset( $cache[$key] ) ) { return $cache[$key]; }
        $warnings = array();
        $warn = static function( $code, $message ) {
            return array( 'code'=>$code, 'message'=>class_exists(Admin_UI_Format::class) ? Admin_UI_Format::text($message) : $message );
        };
        if ( ! class_exists( Article_Style_Profile::class ) || ! function_exists( 'parse_blocks' ) || ! function_exists( 'serialize_block' ) ) {
            return $cache[$key] = array('profile'=>array(),'context'=>$context,'warnings'=>array($warn('style_helper_unavailable','既存記事の形式を読み取る機能を確認できないため、標準形式を使います。')));
        }
        if ( ! $registered ) { $warnings[] = $warn('style_registry_unavailable','このサイトで使えるブロックを確認できないため、装飾の引き継ぎを省きます。'); }
        $examples = array(); $seen = array(); $bytes = 0;
        $append = static function( $post ) use ( &$examples, &$seen, &$bytes ) {
            if ( ! is_object($post) || (int)($post->ID ?? 0) < 1 || isset($seen[(int)$post->ID]) || 'publish' !== ($post->post_status ?? '') || ! in_array($post->post_type ?? '', array('post','page'), true) || ! empty($post->post_password) || ! is_string($post->post_content ?? null) ) { return false; }
            $length = strlen($post->post_content);
            if ( $length > 262144 || $bytes + $length > 1048576 || count($examples) >= 20 ) { return false; }
            $seen[(int)$post->ID] = true; $bytes += $length;
            $examples[] = array('post_id'=>(int)$post->ID,'content'=>$post->post_content,'modified'=>(string)($post->post_modified_gmt ?? ''));
            return true;
        };
        try {
            $preferred_sample = $preferred > 0 ? self::visible_style_samples( 1, $preferred ) : array();
            if ( $preferred > 0 && ( empty( $preferred_sample ) || ! $append( $preferred_sample[0] ) ) ) {
                $warnings[] = $warn('style_sample_unavailable','指定した見本記事は公開済みの記事として確認できないため、ほかの公開記事から形式を探します。');
                $context['preferred_post_id'] = 0;
            }
            foreach ( self::visible_style_samples( 20 ) as $post ) { $append( $post ); }
            $profile = Article_Style_Profile::derive($examples,$context);
            if ( ! is_array($profile) ) { $profile = array(); $warnings[] = $warn('style_profile_unavailable','既存記事の形式を確認できなかった部分は、標準形式で表示します。'); }
        } catch ( \Throwable $error ) {
            // A presentation evidence failure never authorizes an extra AI request.
            $profile = array(); $warnings[] = $warn('style_profile_unavailable','既存記事の形式を確認できなかった部分は、標準形式で表示します。');
        }
        if ( is_array($profile['warnings'] ?? null) ) { $warnings = array_merge($warnings,$profile['warnings']); }
        return $cache[$key] = array('profile'=>$profile,'context'=>$context,'warnings'=>$warnings);
    }

    /** Return only host-visible, published, unprotected format examples. */
    public static function visible_style_samples( $limit, $post_id = 0 ) {
        $limit = max( 1, min( 200, (int) $limit ) );
        $post_id = max( 0, (int) $post_id );
        $args = array(
            'post_type' => array( 'post', 'page' ),
            'post_status' => 'publish',
            'has_password' => false,
            'posts_per_page' => $limit,
            'orderby' => 'modified',
            'order' => 'DESC',
            'suppress_filters' => false,
            'no_found_rows' => true,
            'update_post_term_cache' => false,
        );
        if ( $post_id > 0 ) { $args['post__in'] = array( $post_id ); }
        $visible = array();
        foreach ( (array) get_posts( $args ) as $post ) {
            if ( $post instanceof \WP_Post && (int) $post->ID > 0
                && ( 0 === $post_id || $post_id === (int) $post->ID )
                && 'publish' === $post->post_status && '' === (string) $post->post_password
                && in_array( $post->post_type, array( 'post', 'page' ), true )
                && is_post_publicly_viewable( $post ) ) {
                $visible[] = $post;
            }
        }
        return array_slice( $visible, 0, $limit );
    }

	public static function provider() {
		$theme = wp_get_theme();
		if ( strtolower( (string) $theme->get_template() ) === 'swell' ) {
			return 'swell';
		}
		return function_exists( 'serialize_block' ) && function_exists( 'parse_blocks' ) ? 'gutenberg' : 'unsupported';
	}

	public static function status() {
		$theme = wp_get_theme();
		$provider = self::provider();
		if ( 'swell' === $provider ) {
			$status = SWELL_Integration::status();
			$status['provider'] = 'swell';
			$status['ok'] = ! empty( $status['active'] ) && ! empty( $status['templates_current'] );
			$status['detail'] = $status['ok']
				? 'SWELL Adapter・現行テンプレート確認済み'
				: (string) ( $status['last_message'] ?? 'SWELL Adapterの互換性を確認できません。' );
			return $status;
		}
		if ( 'gutenberg' === $provider ) {
			return array(
				'ok' => true,
				'active' => true,
				'provider' => 'gutenberg',
				'theme_name' => (string) $theme->get( 'Name' ),
				'current_version' => (string) $theme->get( 'Version' ),
				'captured_version' => self::GUTENBERG_POLICY_VERSION,
				'templates_current' => true,
				'detail' => 'Gutenberg標準Adapter・WordPress core blocksで記事生成できます。',
				'last_message' => '',
			);
		}
		return array(
			'ok' => false,
			'active' => false,
			'provider' => 'unsupported',
			'theme_name' => (string) $theme->get( 'Name' ),
			'current_version' => (string) $theme->get( 'Version' ),
			'captured_version' => '',
			'templates_current' => false,
			'detail' => 'WordPressの標準ブロック保存APIを確認できないため記事生成を停止します。',
			'last_message' => 'WordPress標準ブロックを安全に保存できる状態を確認できません。',
		);
	}

	public static function capabilities() {
		$supported = in_array( self::provider(), array( 'swell', 'gutenberg' ), true );
		return array(
			'core_blocks' => $supported,
			'faq' => $supported,
			'balloon' => $supported,
			'faq_card' => $supported,
			'source_card' => $supported,
			'internal_link_card' => $supported,
			'validated_serialization' => $supported,
		);
	}

	public static function contract_state() {
		$theme = wp_get_theme();
		$provider = self::provider();
		$payload = array(
			'contract_version' => self::CONTRACT_VERSION,
			'provider' => $provider,
			'theme_template' => method_exists( $theme, 'get_template' ) ? (string) $theme->get_template() : '',
			'theme_stylesheet' => method_exists( $theme, 'get_stylesheet' ) ? (string) $theme->get_stylesheet() : '',
			'theme_version' => (string) $theme->get( 'Version' ),
			'gutenberg_policy' => 'gutenberg' === $provider ? self::GUTENBERG_POLICY_VERSION : '',
		);
		if ( 'swell' === $provider ) {
			$templates = Templates::get();
			$payload['template_signature'] = (string) ( $templates['signature'] ?? '' );
			$payload['swell_version'] = (string) ( $templates['swell_version'] ?? '' );
		} else {
			$payload['template_signature'] = '';
			$payload['swell_version'] = '';
		}
		$encoded = function_exists( 'wp_json_encode' ) ? wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : json_encode( $payload );
		$payload['signature'] = is_string( $encoded ) && '' !== $encoded ? hash( 'sha256', $encoded ) : '';
		return $payload;
	}

	public static function register() {
		if ( 'swell' === self::provider() ) {
			SWELL_Integration::register();
		}
	}

	public static function ensure_current() {
		if ( 'swell' === self::provider() ) {
			return SWELL_Integration::ensure_current();
		}
		if ( 'gutenberg' === self::provider() ) {
			return self::contract_state();
		}
		return new \WP_Error( 'marr_editor_adapter_unsupported', 'WordPress標準ブロック保存APIを確認できません。' );
	}

	public static function is_current() {
		if ( 'swell' === self::provider() ) { return Templates::is_current(); }
		return 'gutenberg' === self::provider();
	}

	public static function templates() {
		if ( 'swell' === self::provider() ) { return Templates::get(); }
		$state = self::contract_state();
		return array(
			'swell_version' => '',
			'signature' => (string) ( $state['signature'] ?? '' ),
			'editor_provider' => (string) ( $state['provider'] ?? '' ),
			'editor_contract' => (string) ( $state['contract_version'] ?? '' ),
		);
	}

	public static function faq_url() {
		return Templates::faq_url();
	}

	public static function build_balloon( $html ) {
		if ( 'swell' === self::provider() ) { return Templates::build_balloon( $html ); }
		if ( 'gutenberg' !== self::provider() ) { return new \WP_Error( 'marr_editor_balloon_unsupported', '吹き出し相当ブロックを安全に出力できません。' ); }
		$inline = Content::sanitize_inline( $html, array() );
		if ( is_wp_error( $inline ) || '' === trim( (string) $inline ) ) { return new \WP_Error( 'marr_invalid_balloon', '吹き出し本文が空です。' ); }
		$inner = '<p>' . $inline . '</p>';
		$paragraph = array( 'blockName'=>'core/paragraph', 'attrs'=>array(), 'innerBlocks'=>array(), 'innerHTML'=>$inner, 'innerContent'=>array( $inner ) );
		return serialize_block( array(
			'blockName'=>'core/quote',
			'attrs'=>array( 'className'=>'marr-balloon' ),
			'innerBlocks'=>array( $paragraph ),
			'innerHTML'=>'',
			'innerContent'=>array( '<blockquote class="wp-block-quote marr-balloon">', null, '</blockquote>' ),
		) );
	}

	/** Optional display adapter. Missing templates/media preserve an editable draft. */
	public static function build_presentation_balloon( $html, array $options, array &$warnings=array() ) {
		$inline=wp_kses((string)$html,array('a'=>array('href'=>true,'title'=>true,'target'=>true,'rel'=>true),'strong'=>array(),'em'=>array(),'br'=>array(),'code'=>array()));
		$custom=!empty($options['icon_media_id'])||!empty($options['speaker_name'])||($options['side']??'left')!=='left';
		if(($options['style']??'auto')!=='quote'&&!$custom&&self::provider()==='swell'&&class_exists(Content::class)&&Templates::is_current()){
			$templates=Templates::get();$parsed=parse_blocks((string)($templates['balloon']['raw']??''));$attrs=$parsed[0]['attrs']??array();
			// Only a captured explicit alignment can establish the requested side.
			if(($attrs['align']??null)===($options['side']??'left')){$native=Templates::build_balloon($inline);if(!is_wp_error($native)){return$native;}}
		}
		if(($options['style']??'auto')==='swell'){$warnings[]=Article_Presentation::warning('balloon_template_fallback','指定した見た目を安全に再現できる吹き出しテンプレートがないため、標準ブロックで保存しました。');}
		$side=($options['side']??'left')==='right'?'right':'left';$children=array();$parts=array('<div class="wp-block-group aed-balloon has-text-align-'.$side.'">');
		$make=static function($name,$html,array$attrs=array(),array$nested=array(),?array$content=null){return array('blockName'=>$name,'attrs'=>$attrs,'innerBlocks'=>$nested,'innerHTML'=>$html,'innerContent'=>null===$content?array($html):$content);};
		$id=(int)($options['icon_media_id']??0);
		if($id>0){$post=function_exists('get_post')?get_post($id):null;$image=null;
			if($post instanceof \WP_Post&&$post->post_type==='attachment'&&function_exists('wp_attachment_is_image')&&wp_attachment_is_image($id)&&function_exists('wp_get_attachment_image_src')){$image=wp_get_attachment_image_src($id,'thumbnail');}
			if(is_array($image)&&is_string($image[0]??null)&&preg_match('~^https?://~i',$image[0])){
				$alt=(string)($options['speaker_name']??'');$img='<figure class="wp-block-image align'.$side.' size-thumbnail"><img src="'.esc_url($image[0]).'" alt="'.esc_attr($alt).'" class="wp-image-'.$id.'"/></figure>';
				$children[]=$make('core/image',$img,array('id'=>$id,'sizeSlug'=>'thumbnail','linkDestination'=>'none','align'=>$side));$parts[]=null;
			}else{$warnings[]=Article_Presentation::warning('balloon_icon_unavailable','選択したアイコン画像を確認できなかったため、画像を追加せず本文を保持しました。');}
		}
		$name=(string)($options['speaker_name']??'');if($name!==''){$speaker='<p><strong>'.esc_html($name).'</strong></p>';$children[]=$make('core/paragraph',$speaker);$parts[]=null;}
		$p='<p>'.$inline.'</p>';$paragraph=$make('core/paragraph',$p);$quote=$make('core/quote','<blockquote class="wp-block-quote">'.$p.'</blockquote>',array(),array($paragraph),array('<blockquote class="wp-block-quote">',null,'</blockquote>'));$children[]=$quote;$parts[]=null;$parts[]='</div>';
		return serialize_block($make('core/group','',array('className'=>'aed-balloon has-text-align-'.$side),$children,$parts));
	}

	public static function build_faq( array $items ) {
		if ( 'swell' === self::provider() ) { return Templates::build_faq( $items ); }
		if ( 'gutenberg' !== self::provider() ) { return new \WP_Error( 'marr_editor_faq_unsupported', 'FAQを安全に出力できません。' ); }
		if ( empty( $items ) ) { return new \WP_Error( 'marr_invalid_faq_item', 'FAQが空です。' ); }
		$out = array();
		foreach ( $items as $item ) {
			$question = trim( wp_strip_all_tags( (string) ( $item['question'] ?? '' ) ) );
			$answer = Content::sanitize_inline( (string) ( $item['answer_html'] ?? '' ), array() );
			if ( '' === $question || is_wp_error( $answer ) || '' === trim( (string) $answer ) ) { return new \WP_Error( 'marr_invalid_faq_item', 'FAQの質問または回答が空です。' ); }
			$q_html = '<h3 class="wp-block-heading marr-faq-question">' . esc_html( $question ) . '</h3>';
			$out[] = serialize_block( array( 'blockName'=>'core/heading', 'attrs'=>array( 'level'=>3, 'className'=>'marr-faq-question' ), 'innerBlocks'=>array(), 'innerHTML'=>$q_html, 'innerContent'=>array( $q_html ) ) );
			$a_html = '<p class="marr-faq-answer">' . $answer . '</p>';
			$out[] = serialize_block( array( 'blockName'=>'core/paragraph', 'attrs'=>array( 'className'=>'marr-faq-answer' ), 'innerBlocks'=>array(), 'innerHTML'=>$a_html, 'innerContent'=>array( $a_html ) ) );
		}
		return implode( "\n\n", $out );
	}

	public static function faq_card() {
		$url = self::faq_url();
		if ( '' === $url ) { return ''; }
		if ( 'swell' === self::provider() ) {
			$native = Templates::faq_card();
			if ( ! is_wp_error( $native ) && false !== strpos( html_entity_decode( (string) $native, ENT_QUOTES, 'UTF-8' ), $url ) ) { return $native; }
		}
		if ( ! in_array( self::provider(), array( 'swell', 'gutenberg' ), true ) ) { return new \WP_Error( 'marr_editor_faq_card_unsupported', 'FAQ導線を安全に出力できません。' ); }
		return self::core_faq_link( $url );
	}

	private static function core_faq_link( $url ) {
		$url = esc_url_raw( (string) $url );
		if ( '' === $url ) { return ''; }
		$html = '<p class="marr-faq-link"><a href="' . esc_url( $url ) . '">よくある質問を見る</a></p>';
		return serialize_block( array( 'blockName'=>'core/paragraph', 'attrs'=>array( 'className'=>'marr-faq-link' ), 'innerBlocks'=>array(), 'innerHTML'=>$html, 'innerContent'=>array( $html ) ) );
	}

	public static function build_internal_link_card( $url, $title, $post_id = 0 ) {
		$url = esc_url_raw( (string) $url );
		$title = trim( wp_strip_all_tags( (string) $title ) );
		$post_id = (int) $post_id;
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post instanceof \WP_Post || 'post' !== (string) $post->post_type || 'publish' !== (string) $post->post_status ) {
			return new \WP_Error( 'marr_internal_link_card_post', '関連記事カードのリンク先を公開記事として確認できません。' );
		}
		$canonical = esc_url_raw( (string) get_permalink( $post_id ) );
		if ( '' === $url || '' === $canonical || ! hash_equals( Content::normalized_url_key( $canonical ), Content::normalized_url_key( $url ) ) ) {
			return new \WP_Error( 'marr_internal_link_card_identity', '関連記事カードのURLと公開記事の現在URLが一致しません。' );
		}
		if ( '' === $title ) { $title = (string) $post->post_title; }
		if ( 'swell' === self::provider() ) {
			// SWELL's long-lived post_link shortcode is serialized as a core shortcode
			// block so the theme controls the visual card while MARR keeps post identity.
			$shortcode = '[post_link id="' . $post_id . '"]';
			return serialize_block( array( 'blockName'=>'core/shortcode', 'attrs'=>array(), 'innerBlocks'=>array(), 'innerHTML'=>$shortcode, 'innerContent'=>array( $shortcode ) ) );
		}
		if ( 'gutenberg' !== self::provider() ) { return new \WP_Error( 'marr_internal_link_card_unsupported', '関連記事カードを安全に出力できません。' ); }
		$inline = Content::sanitize_inline( '<a href="' . esc_url( $canonical ) . '">' . esc_html( $title ) . '</a>', array( $canonical ) );
		if ( is_wp_error( $inline ) ) { return $inline; }
		$html = '<p class="marr-internal-link-card"><strong>関連記事：</strong>' . $inline . '</p>';
		return serialize_block( array( 'blockName'=>'core/paragraph', 'attrs'=>array( 'className'=>'marr-internal-link-card' ), 'innerBlocks'=>array(), 'innerHTML'=>$html, 'innerContent'=>array( $html ) ) );
	}

	public static function build_source_card( $url, $title ) {
		if ( 'swell' === self::provider() ) { return Templates::build_source_card( $url, $title ); }
		if ( 'gutenberg' !== self::provider() ) { return new \WP_Error( 'marr_editor_source_card_unsupported', '参考文献リンクを安全に出力できません。' ); }
		$url = esc_url_raw( (string) $url );
		$title = trim( wp_strip_all_tags( (string) $title ) );
		if ( '' === $url || '' === $title || ! Content::is_public_http_url( $url ) ) { return new \WP_Error( 'marr_source_card_schema', '参考文献URLまたはタイトルを確認できません。' ); }
		$inline = Content::sanitize_inline( '<a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>', array( $url ) );
		if ( is_wp_error( $inline ) ) { return $inline; }
		$html = '<p class="marr-source-link">' . $inline . '</p>';
		return serialize_block( array( 'blockName'=>'core/paragraph', 'attrs'=>array( 'className'=>'marr-source-link' ), 'innerBlocks'=>array(), 'innerHTML'=>$html, 'innerContent'=>array( $html ) ) );
	}

	public static function validate_serialized_content( $content, $source_count ) {
		if ( 'swell' === self::provider() ) { return self::validate_swell_content( $content, $source_count ); }
		if ( 'gutenberg' !== self::provider() ) { return new \WP_Error( 'marr_editor_validation_unsupported', '完成原稿のブロック検証を実行できません。' ); }
		$names = self::all_block_names( parse_blocks( (string) $content ) );
		if ( empty( $names ) ) { return new \WP_Error( 'marr_gutenberg_parse_empty', 'Gutenberg完成原稿をブロックとして解析できません。' ); }
		foreach ( $names as $name ) {
			if ( 0 !== strpos( (string) $name, 'core/' ) ) { return new \WP_Error( 'marr_gutenberg_non_core_block', 'Gutenberg標準Adapterの完成原稿に非coreブロックが含まれています: ' . $name ); }
		}
		foreach ( array( 'core/heading', 'core/paragraph' ) as $required ) {
			if ( ! in_array( $required, $names, true ) ) { return new \WP_Error( 'marr_gutenberg_required_block', 'Gutenberg完成原稿の必須ブロックがありません: ' . $required ); }
		}
		$faq_q = substr_count( (string) $content, 'marr-faq-question' );
		$faq_a = substr_count( (string) $content, 'marr-faq-answer' );
		$faq_link = substr_count( (string) $content, 'marr-faq-link' );
		$source_links = substr_count( (string) $content, 'marr-source-link' );
		$faq_url = self::faq_url();
		if ( $faq_q < 1 || $faq_a !== $faq_q || ( '' !== $faq_url && $faq_link < 1 ) ) { return new \WP_Error( 'marr_gutenberg_faq_missing', 'Gutenberg完成原稿のFAQ構造を確認できません。' ); }
		if ( $source_links < (int) $source_count ) { return new \WP_Error( 'marr_gutenberg_sources_missing', 'Gutenberg完成原稿の参考文献リンク数が不足しています。' ); }
		return array(
			'parse_ok'=>true,
			'editor_provider'=>'gutenberg',
			'block_count'=>count( $names ),
			'native_templates'=>array( 'core/heading', 'core/paragraph', 'core/quote' ),
			'source_card_count'=>$source_links,
			'faq_question_count'=>$faq_q,
		);
	}

	private static function validate_swell_content( $content, $source_count ) {
		$templates = Templates::get();
		foreach ( array( 'faq', 'source_card' ) as $key ) {
			if ( empty( $templates[ $key ]['name'] ) ) { return new \WP_Error( 'marr_editor_template_missing', 'SWELL Adapterの検証用テンプレートが不足しています: ' . $key ); }
		}
		$names = self::all_block_names( parse_blocks( (string) $content ) );
		$required = array( $templates['faq']['name'], $templates['source_card']['name'] );
		foreach ( $required as $name ) {
			if ( ! in_array( $name, $names, true ) ) { return new \WP_Error( 'marr_native_block_missing', '必須のSWELLブロックが完成原稿にありません: ' . $name ); }
		}
		$counts = array_count_values( $names );
		$required_source_cards = (int) $source_count;
		if ( empty( $counts[ $templates['source_card']['name'] ] ) || $counts[ $templates['source_card']['name'] ] < $required_source_cards ) { return new \WP_Error( 'marr_source_cards_missing', '参考文献のSWELLリンクカード数が不足しています。' ); }
		$faq_url = self::faq_url();
		if ( '' !== $faq_url && false === strpos( html_entity_decode( (string) $content, ENT_QUOTES, 'UTF-8' ), $faq_url ) ) { return new \WP_Error( 'marr_swell_faq_link_missing', 'FAQ導線のリンク先を完成原稿で確認できません。' ); }
		return array( 'parse_ok'=>true, 'editor_provider'=>'swell', 'block_count'=>count( $names ), 'native_templates'=>$required, 'source_card_count'=>(int) $counts[ $templates['source_card']['name'] ] );
	}

	private static function all_block_names( array $blocks ) {
		$out = array();
		foreach ( $blocks as $block ) {
			if ( ! empty( $block['blockName'] ) ) { $out[] = (string) $block['blockName']; }
			if ( ! empty( $block['innerBlocks'] ) ) { $out = array_merge( $out, self::all_block_names( $block['innerBlocks'] ) ); }
		}
		return $out;
	}
}
