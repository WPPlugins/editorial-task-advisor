<?php
namespace MARR;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Canonical article-completion rules shared by admin UI and generation context.
 * Defaults preserve the legacy behavior: MARR decides FAQ/reference usefulness
 * from the article/site unless the operator explicitly overrides it.
 */
final class Content_Rules {
	const VERSION = 'content-rules-v1';

	public static function mode( $key ) {
		$value = sanitize_key( (string) Settings::get( $key, 'auto' ) );
		return in_array( $value, array( 'auto', 'always', 'never' ), true ) ? $value : 'auto';
	}

	public static function snapshot() {
		$snapshot = array(
			'version' => self::VERSION,
			'faq_mode' => self::mode( 'article_faq_mode' ),
			'faq_page_id' => (int) Settings::get( 'faq_page_id', 0 ),
			'reference_links_mode' => self::mode( 'reference_links_mode' ),
			'research_source_rules' => trim( (string) Settings::get( 'research_source_rules', '' ) ),
			'reference_display_rules' => trim( (string) Settings::get( 'reference_display_rules', '' ) ),
			'editorial_rules' => trim( (string) Settings::get( 'custom_editorial_rules', '' ) ),
			'internal_link_presentation' => (string) Settings::get( 'internal_link_presentation', 'auto' ),
			'cover_rules' => trim( (string) Settings::get( 'custom_cover_rules', '' ) ),
		);
		$presentation = self::presentation_snapshot();
		if ( is_wp_error( $presentation ) ) { $snapshot['article_presentation_error'] = $presentation->get_error_code(); }
		elseif ( null !== $presentation ) {
			// The complete choices are frozen separately by the article's approval.
			// Keep a reference here instead of repeating up to 6000-character instructions in the prompt.
			$snapshot['article_presentation_sha256'] = hash( 'sha256', wp_json_encode( $presentation, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			$snapshot['article_presentation_scope'] = 'human_approved_per_article_snapshot';
		}
		return $snapshot;
	}

	/** Normalized editor choices; an absent setting intentionally keeps legacy behavior. */
	public static function presentation_snapshot( ?array $override = null ) {
		$value = null === $override ? Settings::get( 'article_presentation', null ) : $override;
		return null === $value ? null : self::presentation_input( $value, false );
	}

	/** Form normalization occurs before any settings or approval write. */
	public static function presentation_input( $value, $check_media = true ) {
		if ( ! is_array( $value ) || ! class_exists( Article_Presentation::class ) ) { return new \WP_Error( 'marr_presentation_input', '記事の書き方の入力形式を確認できません。以前の設定は保持しています。' ); }
		$boolean = static function ( $raw ) {
			if ( in_array( $raw, array( true, 1, '1' ), true ) ) { return true; }
			if ( in_array( $raw, array( false, 0, '0' ), true ) ) { return false; }
			return new \WP_Error( 'marr_presentation_boolean', '記事の書き方は、画面の選択肢から指定してください。' );
		};
		foreach ( array( 'sentence_breaks', 'tables_enabled', 'charts_enabled' ) as $key ) {
			if ( array_key_exists( $key, $value ) ) { $value[$key] = $boolean( $value[$key] ); if ( is_wp_error( $value[$key] ) ) { return $value[$key]; } }
		}
		if ( array_key_exists( 'heading_levels', $value ) ) {
			if ( ! is_array( $value['heading_levels'] ) ) { return new \WP_Error( 'marr_presentation_headings', '見出しの選択内容を確認してください。' ); }
			foreach ( $value['heading_levels'] as $key => $raw ) { $value['heading_levels'][$key] = $boolean( $raw ); if ( is_wp_error( $value['heading_levels'][$key] ) ) { return $value['heading_levels'][$key]; } }
		}
		if ( array_key_exists( 'balloons', $value ) ) {
			if ( ! is_array( $value['balloons'] ) ) { return new \WP_Error( 'marr_presentation_balloons', '吹き出しの指定内容を確認してください。' ); }
			if ( array_key_exists( 'enabled', $value['balloons'] ) ) { $value['balloons']['enabled'] = $boolean( $value['balloons']['enabled'] ); if ( is_wp_error( $value['balloons']['enabled'] ) ) { return $value['balloons']['enabled']; } }
		}
		foreach ( array( 'paragraph_target_chars', 'icon_media_id' ) as $key ) {
			$container = 'icon_media_id' === $key ? ( $value['balloons'] ?? array() ) : $value;
			if ( ! array_key_exists( $key, $container ) ) { continue; }
			$raw = $container[$key];
			if ( is_string( $raw ) && preg_match( '/\A(?:0|[1-9][0-9]{0,17})\z/D', $raw ) && (float) $raw <= PHP_INT_MAX ) { $raw = (int) $raw; }
			if ( ! is_int( $raw ) || $raw < 0 ) { return new \WP_Error( 'marr_presentation_number', '段落の目安と画像の指定は、画面で使える整数で入力してください。' ); }
			if ( 'icon_media_id' === $key ) { $value['balloons'][$key] = $raw; } else { $value[$key] = $raw; }
		}
		if ( array_key_exists( 'style_inheritance', $value ) ) {
			if ( ! is_array( $value['style_inheritance'] ) ) { return new \WP_Error( 'marr_presentation_style_inheritance', 'FAQ・箇条書きの形式を確認してください。' ); }
			if ( array_key_exists( 'sample_post_id', $value['style_inheritance'] ) ) {
				$sample = $value['style_inheritance']['sample_post_id'];
				if ( is_string( $sample ) && preg_match( '/\A(?:0|[1-9][0-9]{0,17})\z/D', $sample ) && (float) $sample <= PHP_INT_MAX ) { $sample = (int) $sample; }
				if ( ! is_int( $sample ) || $sample < 0 ) { return new \WP_Error( 'marr_presentation_style_sample', '見本の記事は0以上の整数で指定してください。' ); }
				$value['style_inheritance']['sample_post_id'] = $sample;
			}
		}
		$rules = Article_Presentation::normalize_rules( $value ); if ( is_wp_error( $rules ) ) { return $rules; }
		$id = (int) ( $rules['balloons']['icon_media_id'] ?? 0 );
		if ( $check_media && $id > 0 ) {
			$post = get_post( $id );
			if ( ! $post || 'attachment' !== (string) $post->post_type || ! wp_attachment_is_image( $id ) || ! current_user_can( 'edit_post', $id ) ) { return new \WP_Error( 'marr_presentation_icon', '吹き出しの画像をメディアライブラリで確認できません。利用できる画像を選び直してください。' ); }
		}
		return $rules;
	}

	/** AJAX preview text is plain data. Do not rewrite persisted writer instructions. */
	public static function presentation_preview_input( $value ) {
		$rules = self::presentation_input( $value, true );
		if ( is_wp_error( $rules ) ) { return $rules; }
		$rules['instructions'] = sanitize_textarea_field( $rules['instructions'] );
		$rules['balloons']['spec'] = sanitize_textarea_field( $rules['balloons']['spec'] );
		$rules['balloons']['speaker_name'] = sanitize_text_field( $rules['balloons']['speaker_name'] );
		return $rules;
	}

	/** Per-article choices are frozen by the existing human approval, never saved globally. */
	public static function presentation_override_from_request( array $raw ) {
		$mode = $raw['presentation_mode'] ?? 'inherit';
		if ( ! is_string( $mode ) || ! in_array( $mode, array( 'inherit', 'custom', 'default' ), true ) ) { return new \WP_Error( 'marr_presentation_mode', '今回の記事に使う書き方を選び直してください。' ); }
		if ( 'inherit' === $mode ) { return null; }
		if ( 'default' === $mode ) { return Article_Presentation::defaults(); }
		return self::presentation_input( $raw['article_presentation_override'] ?? null, true );
	}

	public static function prompt_context() {
		$s = self::snapshot();
		return array(
			'policy' => $s,
			'usage_instruction' => '調査に使う情報源と、記事末尾にまとめて表示する参考リンク一覧は別の判断です。research_source_rules は調査時の採用基準、reference_display_rules は記事の最後に「主な引用元・参考文献」として読者へ見せるリンクの基準として扱ってください。auto は記事とサイトの通常作法に合わせ、always / never は明示ルールとして扱います。',
		);
	}
}
