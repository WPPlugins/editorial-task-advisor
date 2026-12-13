<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Pure presentation projection. Never retain or clone a source FAQ's prose. */
final class Article_FAQ_Style {
	const SCHEMA = 'aed-faq-style-v1';
	private static function warning( string $code ): array {
		$messages = array(
			'faq_style_core_fallback' => '既存のFAQ形式を使えないため、標準ブロックで表示します。',
			'faq_question_heading_disabled_core_paragraph' => '無効にしたFAQの質問見出しは、文章を残して段落にしました。',
			'faq_unapproved_link_removed' => '承認されていないリンク先だけを外し、リンクの文章は保持しました。',
			'faq_presentation_rules_fallback' => 'FAQ回答の表示設定を適用できなかったため、文章を保持しました。',
			'faq_items_bound' => 'FAQの表示量を確認できませんでした。元の質問と回答を保持して確認してください。',
			'faq_items_invalid' => 'FAQの表示形式を確認できませんでした。元の質問と回答を保持して確認してください。',
		);
		return array( 'code' => $code, 'message' => $messages[ $code ] ?? 'FAQの表示を確認してください。元の質問と回答は変更していません。' );
	}

	public static function extract( array $blocks, array $context = array() ): ?array {
		$pending = array( array( $blocks, 0, false, array() ) ); $seen = 0;
		while ( $pending ) {
			list( $rows, $depth, $in_faq, $group ) = array_shift( $pending );
			if ( $depth > 6 || count( $rows ) > 512 ) { return null; }
			foreach ( $rows as $i => $block ) {
				if ( ++$seen > 512 || ! is_array( $block ) ) { return null; }
				$name = $block['blockName'] ?? ''; $attrs = (array) ( $block['attrs'] ?? array() );
				$children = (array) ( $block['innerBlocks'] ?? array() );
				if ( 'loos/faq' === $name && self::registered( $name, $context ) && self::registered( 'loos/faq-item', $context ) && self::swell_items( $children ) ) {
					return self::profile( 'swell', $attrs, (array) ( $children[0]['attrs'] ?? array() ), array(), array(), 3, $group );
				}
				if ( 'core/details' === $name && self::registered( $name, $context ) && ( $in_faq || self::faq_marker( $attrs ) || true === ( $context['faq_sample_selected'] ?? false ) ) ) {
					$answer_attrs = array();
					foreach ( $children as $child ) { if ( is_array( $child ) && 'core/paragraph' === ( $child['blockName'] ?? '' ) ) { $answer_attrs = (array) ( $child['attrs'] ?? array() ); break; } }
					return self::profile( 'details', $attrs, array(), array(), $answer_attrs, 3, $group );
				}
				if ( 'core/heading' === $name ) {
					$text = trim( wp_strip_all_tags( (string) ( $block['innerHTML'] ?? '' ) ) );
					if ( preg_match( '/^(?:FAQ|よくある(?:ご)?質問|質問と回答|Frequently asked questions)\s*[:：]?$/iu', $text ) ) { $in_faq = true; continue; }
					$marked = self::faq_marker( $attrs );
					if ( ! $marked && (int) ( $attrs['level'] ?? 2 ) <= 2 ) { $in_faq = false; }
					$next = $rows[ $i + 1 ] ?? array();
					if ( ( $in_faq || $marked ) && 'core/paragraph' === ( $next['blockName'] ?? '' ) ) {
						return self::profile( 'heading', array(), array(), $attrs, (array) ( $next['attrs'] ?? array() ), (int) ( $attrs['level'] ?? 3 ), $group );
					}
					if ( (int) ( $attrs['level'] ?? 2 ) <= 2 ) { $in_faq = false; }
				}
				if ( $children ) {
					$wrapper = 'core/group' === $name ? self::attrs( $attrs ) : array();
					$pending[] = array( $children, $depth + 1, $in_faq || self::faq_marker( $attrs ), $wrapper );
				}
			}
		}
		return null;
	}

	public static function render( array $items, array $style, array $context = array() ): array {
		$warnings = array(); $kind = $style['kind'] ?? '';
		$explicit_core = 'core' === ( $context['faq_style'] ?? '' ) || 'core' === $kind;
		if ( $explicit_core ) { $kind = 'heading'; $style = array( 'schema' => self::SCHEMA, 'kind' => 'heading' ); }
		if ( self::SCHEMA !== ( $style['schema'] ?? '' ) || ! in_array( $kind, array( 'swell', 'details', 'heading' ), true ) || ( 'swell' === $kind && ( ! self::registered( 'loos/faq', $context ) || ! self::registered( 'loos/faq-item', $context ) ) ) || ( 'details' === $kind && ! self::registered( 'core/details', $context ) ) ) {
			$kind = 'heading'; $style = array(); $warnings[] = self::warning( 'faq_style_core_fallback' );
		}
		$style = self::profile( $kind, (array) ( $style['parent_attrs'] ?? array() ), (array) ( $style['item_attrs'] ?? array() ), (array) ( $style['question_attrs'] ?? array() ), (array) ( $style['answer_attrs'] ?? array() ), (int) ( $style['heading_level'] ?? 3 ), (array) ( $style['group_attrs'] ?? array() ) );
		if ( count( $items ) > 32 ) { return array( 'html' => '', 'warnings' => array( self::warning( 'faq_items_bound' ) ), 'style' => $style ); }
		$out = array(); $bytes = 0; $question_heading = self::heading_allowed( $style['heading_level'], $context );
		if ( 'heading' === $kind && ! $question_heading ) { $warnings[] = self::warning( 'faq_question_heading_disabled_core_paragraph' ); }
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! is_string( $item['question'] ?? null ) || ! is_string( $item['answer_html'] ?? null ) ) { return array( 'html' => '', 'warnings' => array( self::warning( 'faq_items_invalid' ) ), 'style' => $style ); }
			$q = $item['question']; $a = $item['answer_html']; $bytes += strlen( $q ) + strlen( $a );
			if ( strlen( $q ) > 8192 || strlen( $a ) > 131072 || $bytes > 524288 ) { return array( 'html' => '', 'warnings' => array( self::warning( 'faq_items_bound' ) ), 'style' => $style ); }
			$a = wp_kses( $a, array( 'a' => array( 'href' => true, 'title' => true, 'target' => true, 'rel' => true ), 'strong' => array(), 'em' => array(), 'code' => array(), 'br' => array() ) );
			if ( isset( $context['approved_urls'] ) && is_array( $context['approved_urls'] ) ) {
				$a = self::approved_anchors( $a, $context['approved_urls'], $warnings );
			}
			$aa = $style['answer_attrs'];
			if ( 'heading' === $kind ) { $aa['className'] = trim( ( $aa['className'] ?? '' ) . ' marr-faq-answer' ); }
			$paragraphs = array( array( 'type' => 'paragraph', 'html' => $a ) );
			if ( isset( $context['rules'] ) && is_array( $context['rules'] ) && is_callable( array( Article_Presentation::class, 'apply_blocks' ) ) ) {
				$formatted = Article_Presentation::apply_blocks( $paragraphs, $context['rules'] );
				if ( is_wp_error( $formatted ) ) { $warnings[] = self::warning( 'faq_presentation_rules_fallback' ); }
				else { $paragraphs = $formatted['blocks']; $warnings = array_merge( $warnings, $formatted['warnings'] ); }
			}
			$answers = array(); foreach ( $paragraphs as $paragraph ) { $answers[] = self::leaf( 'core/paragraph', $aa, 'p', (string) $paragraph['html'] ); }
			if ( 'swell' === $kind ) {
				$out[] = self::container( 'loos/faq-item', $style['item_attrs'], '<div' . self::html_attrs( $style['item_attrs'], 'swell-block-faq__item' ) . '><dt class="faq_q">' . esc_html( $q ) . '</dt><dd class="faq_a">', '</dd></div>', $answers );
			} elseif ( 'details' === $kind ) {
				$out[] = self::container( 'core/details', $style['parent_attrs'], '<details' . self::html_attrs( $style['parent_attrs'], 'wp-block-details' ) . ( true === ( $style['parent_attrs']['showContent'] ?? false ) ? ' open' : '' ) . '><summary>' . esc_html( $q ) . '</summary>', '</details>', $answers );
			} else {
				$qa = $style['question_attrs']; $qa['className'] = trim( ( $qa['className'] ?? '' ) . ' marr-faq-question' );
				if ( $question_heading ) { $qa['level'] = $style['heading_level']; $out[] = self::leaf( 'core/heading', $qa, 'h' . $style['heading_level'], esc_html( $q ), 'wp-block-heading' ); }
				else { $out[] = self::leaf( 'core/paragraph', $qa, 'p', '<strong>' . esc_html( $q ) . '</strong>' ); }
				foreach ( $answers as $answer ) { $out[] = $answer; }
			}
		}
		if ( 'swell' === $kind ) { $out = array( self::container( 'loos/faq', $style['parent_attrs'], '<dl' . self::html_attrs( $style['parent_attrs'], 'swell-block-faq' ) . ' data-q="' . esc_attr( $style['parent_attrs']['qIconStyle'] ?? 'col-text' ) . '" data-a="' . esc_attr( $style['parent_attrs']['aIconStyle'] ?? 'col-text' ) . '">', '</dl>', $out ) ); }
		if ( $style['group_attrs'] && self::registered( 'core/group', $context ) ) { $out = array( self::container( 'core/group', $style['group_attrs'], '<div' . self::html_attrs( $style['group_attrs'], 'wp-block-group' ) . '>', '</div>', $out ) ); }
		return array( 'html' => implode( "\n\n", array_map( 'serialize_block', $out ) ), 'warnings' => $warnings, 'style' => $style );
	}

	/** Already KSES-filtered inline input; assess links independently, never drop a good sibling. */
	private static function approved_anchors( string $html, array $approved, array &$warnings ): string {
		// Balance only markup so an unclosed rejected anchor cannot skip per-anchor approval.
		$html = force_balance_tags( $html );
		$native = is_callable( array( Content::class, 'sanitize_inline' ) ); $exact = array();
		foreach ( $approved as $url ) { if ( is_string( $url ) && strlen( $url ) <= 8192 ) { $exact[ $url ] = true; } }
		return (string) preg_replace_callback( '~<a\b[^>]*>.*?</a\s*>~isu', static function ( $match ) use ( $approved, $native, $exact, &$warnings ) {
			if ( $native ) {
				$checked = Content::sanitize_inline( $match[0], $approved );
				if ( ! is_wp_error( $checked ) && is_string( $checked ) ) { return $checked; }
			} elseif ( preg_match( '~<a\b[^>]*?\s+href\s*=\s*(["\'])(.*?)\1~isu', $match[0], $href ) ) {
				$url = html_entity_decode( $href[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$parts = strlen( $url ) <= 8192 ? wp_parse_url( $url ) : false;
				if ( is_array( $parts ) && in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true ) && ! empty( $parts['host'] ) && ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) && ! preg_match( '/[\s<>"\']/', $url ) && isset( $exact[ $url ] ) ) { return $match[0]; }
			}
			$warnings[] = self::warning( 'faq_unapproved_link_removed' );
			return preg_replace( '~</?a\b[^>]*>~isu', '', $match[0] );
		}, $html );
	}

	private static function swell_items( array $children ): bool {
		if ( ! $children || count( $children ) > 32 ) { return false; }
		foreach ( $children as $child ) {
			if ( ! is_array( $child ) || 'loos/faq-item' !== ( $child['blockName'] ?? '' ) || ! is_string( $child['innerHTML'] ?? null ) ) { return false; }
			$html = $child['innerHTML'];
			if ( strlen( $html ) > 131072 || 1 !== preg_match_all( '~<dt\b[^>]*class=["\'][^"\']*\bfaq_q\b~i', $html ) || 1 !== preg_match_all( '~<dd\b[^>]*class=["\'][^"\']*\bfaq_a\b~i', $html ) || ! preg_match( '~^\s*<div\b[^>]*>.*</dt>\s*<dd\b.*</dd>\s*</div>\s*$~is', $html ) ) { return false; }
			foreach ( (array) ( $child['innerBlocks'] ?? array() ) as $answer ) { if ( ! is_array( $answer ) || ! in_array( $answer['blockName'] ?? '', array( 'core/paragraph', 'core/list' ), true ) ) { return false; } }
		}
		return true;
	}

	private static function heading_allowed( int $level, array $context ): bool {
		if ( ! array_key_exists( 'heading_levels', $context ) && is_array( $context['rules']['heading_levels'] ?? null ) ) { $context['heading_levels'] = $context['rules']['heading_levels']; }
		if ( ! array_key_exists( 'heading_levels', $context ) ) { return true; }
		$levels = $context['heading_levels']; if ( ! is_array( $levels ) ) { return false; }
		if ( array_keys( $levels ) === range( 0, count( $levels ) - 1 ) ) { return in_array( $level, $levels, true ); }
		return true === ( $levels[ $level ] ?? $levels[ 'h' . $level ] ?? false );
	}

	private static function profile( $kind, $parent, $item, $question, $answer, $level, $group ): array {
		$parent_attrs = self::attrs( $parent );
		if ( 'details' === $kind && array_key_exists( 'showContent', $parent ) && is_bool( $parent['showContent'] ) ) { $parent_attrs['showContent'] = $parent['showContent']; }
		if ( 'swell' === $kind ) {
			foreach ( array( 'qIconStyle', 'aIconStyle' ) as $key ) { if ( in_array( $parent[ $key ] ?? null, array( 'fill-text', 'col-text' ), true ) ) { $parent_attrs[ $key ] = $parent[ $key ]; } }
			if ( array_key_exists( 'outputJsonLd', $parent ) && is_bool( $parent['outputJsonLd'] ) ) { $parent_attrs['outputJsonLd'] = $parent['outputJsonLd']; }
		}
		return array( 'schema' => self::SCHEMA, 'kind' => $kind, 'parent_attrs' => $parent_attrs, 'item_attrs' => self::attrs( $item ), 'question_attrs' => self::attrs( $question ), 'answer_attrs' => self::attrs( $answer ), 'heading_level' => in_array( $level, array( 2, 3, 4, 5, 6 ), true ) ? $level : 3, 'group_attrs' => self::attrs( $group ) );
	}

	private static function registered( string $name, array $context ): bool {
		if ( array_key_exists( 'registered_blocks', $context ) ) {
			if ( ! is_array( $context['registered_blocks'] ) ) { return false; }
			$blocks = $context['registered_blocks']; if ( in_array( $name, $blocks, true ) ) { return true; }
			$value = $blocks[ $name ] ?? null; return true === $value || is_array( $value ) || is_object( $value );
		}
		if ( class_exists( '\WP_Block_Type_Registry' ) ) { return \WP_Block_Type_Registry::get_instance()->is_registered( $name ); }
		return in_array( $name, array( 'core/heading', 'core/paragraph', 'core/details', 'core/group' ), true );
	}

	private static function faq_marker( array $attrs ): bool {
		return (bool) preg_match( '/(?:^|\s)(?:marr-faq-question|marr-faq|is-style-faq(?:-stripe|-box|-border)?)(?:\s|$)/', ( is_string( $attrs['className'] ?? null ) ? $attrs['className'] : '' ) );
	}

	private static function attrs( array $input ): array {
		$out = array(); $classes = array();
		$known = array( 'is-style-default', 'is-style-faq-stripe', 'is-style-faq-box', 'is-style-faq-border', '-icon-rounded', '-icon-circle', '-icon-square', '-icon-simple', 'has-border', '-border01', '-border02', '-border03', '-border04', 'marr-faq', 'marr-faq-question', 'marr-faq-answer' );
		foreach ( preg_split( '/\s+/', is_string( $input['className'] ?? null ) ? $input['className'] : '' ) as $class ) { if ( in_array( $class, $known, true ) ) { $classes[] = $class; } }
		if ( $classes ) { $out['className'] = implode( ' ', array_unique( $classes ) ); }
		foreach ( array( 'textColor', 'backgroundColor' ) as $key ) { if ( is_string( $input[ $key ] ?? null ) && preg_match( '/\A[A-Za-z0-9_-]{1,80}\z/D', $input[ $key ] ) ) { $out[ $key ] = $input[ $key ]; } }
		$style = is_array( $input['style'] ?? null ) ? $input['style'] : array();
		foreach ( array( 'text', 'background' ) as $key ) { $value = $style['color'][ $key ] ?? null; if ( is_string( $value ) && preg_match( '/^#(?:[a-f0-9]{3}|[a-f0-9]{6}|[a-f0-9]{8})$/i', $value ) ) { $out['style']['color'][ $key ] = $value; } }
		foreach ( array( 'margin', 'padding' ) as $key ) {
			$value = $style['spacing'][ $key ] ?? null;
			if ( self::size( $value ) ) { $out['style']['spacing'][ $key ] = $value; }
			elseif ( is_array( $value ) ) { foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) { if ( self::size( $value[ $side ] ?? null ) ) { $out['style']['spacing'][ $key ][ $side ] = $value[ $side ]; } } }
		}
		return $out;
	}

	private static function size( $value ): bool {
		return is_string( $value ) && ( '0' === $value || (bool) preg_match( '/^(?:\d{1,3}(?:\.\d{1,3})?(?:px|em|rem|%|vh|vw)|var:preset\|spacing\|\d{1,3})$/', $value ) );
	}

	private static function html_attrs( array $attrs, string $base = '' ): string {
		$classes = trim( $base . ' ' . ( $attrs['className'] ?? '' ) ); $css = array();
		foreach ( array( 'textColor' => 'color', 'backgroundColor' => 'background-color' ) as $key => $suffix ) { if ( isset( $attrs[ $key ] ) ) { $classes .= ' has-' . $attrs[ $key ] . '-' . $suffix; } }
		if ( isset( $attrs['textColor'] ) || isset( $attrs['style']['color']['text'] ) ) { $classes .= ' has-text-color'; }
		if ( isset( $attrs['backgroundColor'] ) || isset( $attrs['style']['color']['background'] ) ) { $classes .= ' has-background'; }
		foreach ( array( 'text' => 'color', 'background' => 'background-color' ) as $key => $property ) { if ( isset( $attrs['style']['color'][ $key ] ) ) { $css[] = $property . ':' . $attrs['style']['color'][ $key ]; } }
		foreach ( array( 'margin', 'padding' ) as $property ) {
			$value = $attrs['style']['spacing'][ $property ] ?? null;
			foreach ( is_array( $value ) ? $value : array( '' => $value ) as $side => $size ) { if ( is_string( $size ) ) { $size = preg_replace( '/^var:preset\|spacing\|(\d+)$/', 'var(--wp--preset--spacing--$1)', $size ); $css[] = $property . ( $side ? '-' . $side : '' ) . ':' . $size; } }
		}
		return ( '' !== trim( $classes ) ? ' class="' . esc_attr( trim( $classes ) ) . '"' : '' ) . ( $css ? ' style="' . esc_attr( implode( ';', $css ) ) . '"' : '' );
	}

	private static function leaf( string $name, array $attrs, string $tag, string $body, string $base = '' ): array {
		$html = '<' . $tag . self::html_attrs( $attrs, $base ) . '>' . $body . '</' . $tag . '>';
		return array( 'blockName' => $name, 'attrs' => $attrs, 'innerBlocks' => array(), 'innerHTML' => $html, 'innerContent' => array( $html ) );
	}

	private static function container( string $name, array $attrs, string $open, string $close, array $children ): array {
		$content = array( $open ); foreach ( $children as $_child ) { $content[] = null; } $content[] = $close;
		return array( 'blockName' => $name, 'attrs' => $attrs, 'innerBlocks' => $children, 'innerHTML' => $open . $close, 'innerContent' => $content );
	}
}
