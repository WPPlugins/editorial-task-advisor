<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Content {
	public static function validate_package( array $package, $source_limit = 15, ?array $presentation = null ) {
		unset( $package['_aed_article_presentation'], $package['_aed_presentation_warnings'], $package['_aed_internal_link_review_warnings'], $package['_aed_site_style_inheritance'], $package['_aed_site_style_profile'] );
		if ( null !== $presentation ) { $presentation = Article_Presentation::normalize_rules( $presentation ); if ( is_wp_error( $presentation ) ) { return $presentation; } }
		if ( ! is_int( $source_limit ) || ! in_array( $source_limit, array( 15, 40 ), true ) ) { return new \WP_Error( 'marr_source_limit', '参考文献の件数上限を確認できません。' ); }
		$required = array( 'meta_description', 'cover_headline', 'cover_prompt', 'cover_alt', 'outline', 'blocks', 'faq', 'sources', 'internal_links', 'risk_flags' );
		foreach ( $required as $key ) {
			if ( ! array_key_exists( $key, $package ) ) {
				return new \WP_Error( 'marr_package_missing_' . $key, 'AI応答に必須項目がありません: ' . $key );
			}
		}

		$meta_length = self::length( wp_strip_all_tags( $package['meta_description'] ) );
		if ( $meta_length < 50 || $meta_length > 180 ) {
			return new \WP_Error( 'marr_meta_length', 'メタディスクリプションの長さが基準外です。' );
		}
		if ( ! is_array( $package['blocks'] ) || count( $package['blocks'] ) < 20 || count( $package['blocks'] ) > 160 ) {
			return new \WP_Error( 'marr_block_count', '記事本文のブロック数が基準外です。' );
		}
		$residue = self::validate_no_ai_citation_residue( $package );
		if ( is_wp_error( $residue ) ) {
			return $residue;
		}
		if ( ! is_array( $package['faq'] ) || count( $package['faq'] ) < 5 || count( $package['faq'] ) > 8 ) {
			return new \WP_Error( 'marr_faq_count', 'FAQは5〜8問必要です。' );
		}
		$clean_faq = array();
		foreach ( $package['faq'] as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$question   = isset( $item['question'] ) ? trim( wp_strip_all_tags( (string) $item['question'] ) ) : '';
			$answer_raw = isset( $item['answer_html'] ) ? (string) $item['answer_html'] : '';
			// FAQ内の出典リンクは本文と参考文献欄へ集約する。リンク文字は残す。
			$answer_raw = preg_replace( '~</?a\b[^>]*>~isu', '', $answer_raw );
			$answer     = self::sanitize_inline( $answer_raw, array() );
			if ( is_wp_error( $answer ) ) {
				return $answer;
			}
			if ( $question === '' || $answer === '' ) {
				continue;
			}
			$clean_faq[] = array( 'question' => $question, 'answer_html' => $answer );
		}
		if ( count( $clean_faq ) < 5 ) {
			return new \WP_Error( 'marr_faq_valid_count', '内容のあるFAQが5問未満です。原稿を修復または再生成してください。' );
		}
		$package['faq'] = $clean_faq;
		if ( ! is_array( $package['sources'] ) || count( $package['sources'] ) < 3 || count( $package['sources'] ) > $source_limit ) {
			return new \WP_Error( 'marr_source_count', '主要な参考文献の件数が今回の上限を超えています。' );
		}

		$allowed_types = array( 'heading', 'paragraph', 'list', 'quote', 'balloon' );
		if ( null !== $presentation ) {
			$visual_urls = array(); foreach ( $package['sources'] as $source ) { if ( is_array( $source ) && is_string( $source['url'] ?? null ) ) { $visual_urls[] = $source['url']; } }
			$visual_blocks = array(); $visual_warnings = array();
			foreach ( $package['blocks'] as $block ) {
				if ( is_array( $block ) && in_array( $block['type'] ?? null, array( 'table', 'chart' ), true ) ) {
					$type = $block['type']; if ( empty( $presentation[ $type === 'table' ? 'tables_enabled' : 'charts_enabled' ] ) ) { return new \WP_Error( 'marr_presentation_visual_disabled', '今回の表示設定で許可していない表・グラフがあります。' ); }
					// Hosted rewrite has no retained full-text source packet. Never infer chart data from model claims.
					$checked = Article_Presentation::visual_block( $block, array(), $visual_urls ); if ( is_wp_error( $checked ) ) { return $checked; }
					$visual_blocks[] = $checked['block']; $visual_warnings = array_merge( $visual_warnings, $checked['warnings'] );
				} else { $visual_blocks[] = $block; }
			}
			$package['blocks'] = $visual_blocks; $package['_aed_presentation_warnings'] = $visual_warnings;
			if ( $presentation['tables_enabled'] ) { $allowed_types[] = 'table'; }
		}
		foreach ( $package['blocks'] as $block ) {
			if ( ! is_array( $block ) || empty( $block['type'] ) || ! in_array( (string) $block['type'], $allowed_types, true ) ) {
				return new \WP_Error( 'marr_invalid_block', 'AI応答に許可されていない本文ブロックがあります。' );
			}
			$type  = (string) $block['type'];
			if ( 'table' === $type && null !== $presentation ) { continue; }
			$level = isset( $block['level'] ) ? (int) $block['level'] : 0;
			$html  = isset( $block['html'] ) ? (string) $block['html'] : '';
			$items = isset( $block['items'] ) && is_array( $block['items'] ) ? $block['items'] : array();

			if ( $type === 'heading' ) {
				if ( $level < 2 || $level > 4 || trim( wp_strip_all_tags( $html ) ) === '' || ! empty( $items ) ) {
					return new \WP_Error( 'marr_invalid_heading_block', '見出しブロックのレベル・本文・itemsが基準外です。' );
				}
			} elseif ( $type === 'list' ) {
				if ( count( $items ) < 2 || count( $items ) > 20 ) {
					return new \WP_Error( 'marr_invalid_list_block', 'リストブロックの項目数が2〜20件ではありません。' );
				}
				foreach ( $items as $item ) {
					if ( ! is_string( $item ) || trim( wp_strip_all_tags( $item ) ) === '' ) {
						return new \WP_Error( 'marr_invalid_list_item', 'リストブロックに空または不正な項目があります。' );
					}
				}
			} else {
				if ( trim( wp_strip_all_tags( $html ) ) === '' || ! empty( $items ) ) {
					return new \WP_Error( 'marr_invalid_text_block', '本文ブロックのhtmlまたはitemsが基準外です。' );
				}
			}

		}
		if ( ! is_array( $package['outline'] ) || count( $package['outline'] ) < 2 || count( $package['outline'] ) > 24 ) {
			return new \WP_Error( 'marr_outline_count', '記事構成outlineは2〜24見出し必要です。' );
		}
		$outline = array();
		foreach ( $package['outline'] as $item ) {
			if ( ! is_array( $item ) ) {
				return new \WP_Error( 'marr_outline_invalid', '記事構成outlineの形式が不正です。' );
			}
			$level = isset( $item['level'] ) ? (int) $item['level'] : 0;
			$heading = isset( $item['heading'] ) ? trim( wp_strip_all_tags( (string) $item['heading'] ) ) : '';
			$purpose = isset( $item['purpose'] ) ? trim( wp_strip_all_tags( (string) $item['purpose'] ) ) : '';
			if ( $level < 2 || $level > 4 || '' === $heading || '' === $purpose ) {
				return new \WP_Error( 'marr_outline_invalid', '記事構成outlineの見出し・階層・目的が基準外です。' );
			}
			$outline[] = array( 'level' => $level, 'heading' => $heading, 'purpose' => $purpose );
		}
		$body_headings = array();
		foreach ( $package['blocks'] as $block ) {
			if ( is_array( $block ) && 'heading' === (string) ( $block['type'] ?? '' ) ) {
				$body_headings[] = array(
					'level' => (int) ( $block['level'] ?? 0 ),
					'heading' => trim( wp_strip_all_tags( (string) ( $block['html'] ?? '' ) ) ),
				);
			}
		}
		$outline_headings = array_map(
			static function ( $item ) {
				return array( 'level' => (int) $item['level'], 'heading' => (string) $item['heading'] );
			},
			$outline
		);
		if ( $outline_headings !== $body_headings ) {
			// The validated body is the reader-facing document. Reconcile only its
			// redundant internal outline; never add, remove or rewrite body sections.
			if ( count( $body_headings ) < 2 || count( $body_headings ) > 24 ) {
				return new \WP_Error( 'marr_outline_body_mismatch', '完成本文の見出し数が2〜24件の範囲ではないため、記事構成を照合できません。' );
			}
			$derived_outline = array();
			$used_outline_items = array();
			foreach ( $body_headings as $body_heading ) {
				$purpose = 'Describe the validated content under this heading.';
				foreach ( $outline as $index => $old_item ) {
					if ( ! isset( $used_outline_items[ $index ] )
						&& $old_item['level'] === $body_heading['level']
						&& $old_item['heading'] === $body_heading['heading'] ) {
						$purpose = $old_item['purpose'];
						$used_outline_items[ $index ] = true;
						break;
					}
				}
				$derived_outline[] = array( 'level' => $body_heading['level'], 'heading' => $body_heading['heading'], 'purpose' => $purpose );
			}
			$outline = $derived_outline;
		}
		$package['outline'] = $outline;

		$clean_sources = array();
		foreach ( $package['sources'] as $source ) {
			if ( empty( $source['url'] ) || empty( $source['title'] ) ) {
				return new \WP_Error( 'marr_invalid_source', 'URLまたは名称が空の参考文献があります。' );
			}
			$url = self::clean_url( $source['url'] );
			if ( ! self::is_public_http_url( $url ) ) {
				return new \WP_Error( 'marr_unsafe_source_url', '安全に利用できない参考文献URLがあります。' );
			}
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( Settings::host_matches_site( $host, true ) ) {
				return new \WP_Error( 'marr_source_is_internal', '参考文献欄に内部リンクが混在しています。' );
			}
			if ( self::is_personal_publishing_host( $host ) ) {
				return new \WP_Error( 'marr_source_personal_platform', '主要参考文献に個人投稿・ブログ系プラットフォームが含まれています。公的資料・査読論文・一次資料へ置き換えてください。' );
			}
			$source['url']   = $url;
			$source['title'] = trim( wp_strip_all_tags( $source['title'] ) );
			$source['claim'] = isset( $source['claim'] ) ? trim( wp_strip_all_tags( (string) $source['claim'] ) ) : '';
			if ( $source['title'] === '' || $source['claim'] === '' ) {
				return new \WP_Error( 'marr_invalid_source_text', '参考文献の名称または根拠要約が空です。' );
			}
			$clean_sources[ self::source_identity_key( $url ) ] = $source;
		}
		$package['sources'] = array_values( $clean_sources );
		if ( count( $package['sources'] ) < 3 ) {
			return new \WP_Error( 'marr_source_count_after_dedupe', '重複URLを除くと主要な参考文献が3件未満です。' );
		}
		$preferred_evidence = 0;
		foreach ( $package['sources'] as $source ) {
			$host = strtolower( (string) wp_parse_url( $source['url'], PHP_URL_HOST ) );
			if ( self::is_preferred_evidence_host( $host ) ) {
				++$preferred_evidence;
			}
		}
		if ( $preferred_evidence < 1 ) {
			return new \WP_Error( 'marr_source_evidence_quality', '主要参考文献に公的機関・大学/学術基盤・査読系資料・主要な公式技術資料が1件もありません。少なくとも1件を高品質な一次・学術資料へ置き換えてください。' );
		}

		$allowed_internal = self::public_internal_url_map();
		$clean_internal   = array();
		foreach ( (array) $package['internal_links'] as $url ) {
			$url = self::clean_url( $url );
			$key = self::url_key( $url );
			if ( $key !== '' && isset( $allowed_internal[ $key ] ) ) {
				// Canonicalize to the exact URL captured by the current public corpus.
				$clean_internal[ $key ] = $allowed_internal[ $key ];
			}
		}
		$used_body_hrefs = self::body_href_keys( (array) $package['blocks'] );
		if ( is_wp_error( $used_body_hrefs ) ) { return $used_body_hrefs; }
		$unused_internal_count = 0;
		foreach ( $clean_internal as $key => $url ) {
			if ( ! isset( $used_body_hrefs[ $key ] ) ) { unset( $clean_internal[ $key ] ); ++$unused_internal_count; }
		}
		$package['internal_links'] = array_values( $clean_internal );
		if ( $unused_internal_count > 0 ) {
			// Private review metadata only; never insert an irrelevant reader link.
			$package['_aed_internal_link_review_warnings'] = array( array( 'code'=>'unused_declared_internal_links_removed', 'removed_count'=>$unused_internal_count, 'scope'=>'metadata_only_reader_body_unchanged' ) );
		}
		$package['meta_description'] = trim( wp_strip_all_tags( $package['meta_description'] ) );
		$headline_raw = preg_replace( '/\s+/u', ' ', trim( wp_strip_all_tags( (string) $package['cover_headline'] ) ) );
		$package['cover_headline'] = is_string( $headline_raw ) ? $headline_raw : '';
		$package['cover_alt']      = trim( wp_strip_all_tags( $package['cover_alt'] ) );
		$package['cover_prompt']   = trim( wp_strip_all_tags( $package['cover_prompt'] ) );
		if ( self::length( $package['cover_prompt'] ) < 20 || self::length( $package['cover_prompt'] ) > 600 ) {
			return new \WP_Error( 'marr_cover_prompt_length', 'カバー背景指示は20〜600文字で指定してください。' );
		}
		if ( self::length( $package['cover_alt'] ) < 3 || self::length( $package['cover_alt'] ) > 200 ) {
			return new \WP_Error( 'marr_cover_alt_length', 'カバー画像のaltは3〜200文字で指定してください。' );
		}

		$allowed_risk_flags = array( 'medical', 'legal', 'crisis', 'commercial', 'time_sensitive' );
		if ( ! is_array( $package['risk_flags'] ) || count( $package['risk_flags'] ) > 5 ) {
			return new \WP_Error( 'marr_risk_flags_invalid', 'risk_flagsの形式または件数が基準外です。' );
		}
		$clean_risk_flags = array();
		foreach ( $package['risk_flags'] as $flag ) {
			$flag = sanitize_key( (string) $flag );
			if ( ! in_array( $flag, $allowed_risk_flags, true ) ) {
				return new \WP_Error( 'marr_risk_flag_unknown', '許可されていないrisk_flagがあります。' );
			}
			$clean_risk_flags[ $flag ] = $flag;
		}
		$package['risk_flags'] = array_values( $clean_risk_flags );

		$editorial_style = self::validate_editorial_style_package( $package );
		if ( is_wp_error( $editorial_style ) ) {
			return $editorial_style;
		}

		$headline_visible = preg_replace( '/\s+/u', '', $package['cover_headline'] );
		if ( self::length( $headline_visible ) < 4 || self::length( $headline_visible ) > 120 ) {
			return new \WP_Error( 'marr_cover_headline_length', 'カバー画像の見出しが4〜120文字ではありません。記事タイトルをそのまま使用できる長さである必要があります。' );
		}
		if ( null !== $presentation ) { $package['_aed_article_presentation'] = $presentation; }
		return $package;
	}


	private static function validate_no_ai_citation_residue( array $package ) {
		$stack = array( $package );
		while ( $stack ) {
			$value = array_pop( $stack );
			if ( is_array( $value ) ) {
				foreach ( $value as $child ) {
					$stack[] = $child;
				}
				continue;
			}
			if ( ! is_string( $value ) ) {
				continue;
			}
			if ( preg_match( '~utm_source\s*=\s*openai~iu', $value ) ) {
				return new \WP_Error( 'marr_openai_tracking_residue', '本文・出典・メタデータにutm_source=openaiが残っているため採用しません。' );
			}
			if ( preg_match( '~\[[^\]\r\n]{1,240}\]\(\s*https?://[^)\s]+(?:\s+"[^"]*")?\s*\)~iu', $value ) ) {
				return new \WP_Error( 'marr_markdown_citation_residue', '本文にMarkdown形式の外部リンクまたはAI由来citation表現が残っているため採用しません。' );
			}
			if ( preg_match( '~(?:cite|filecite|memcite|genui)|turn\d+(?:search|open|view|fetch|news|file)\d+~u', $value ) ) {
				return new \WP_Error( 'marr_ai_reference_token_residue', '本文にAI内部参照トークンが残っているため採用しません。' );
			}
		}
		return true;
	}


	private static function validate_editorial_style_package( array $package ) {
		$texts = array( isset( $package['meta_description'] ) ? (string) $package['meta_description'] : '' );
		foreach ( isset( $package['blocks'] ) && is_array( $package['blocks'] ) ? $package['blocks'] : array() as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$texts[] = isset( $block['html'] ) ? (string) $block['html'] : '';
			foreach ( isset( $block['items'] ) && is_array( $block['items'] ) ? $block['items'] : array() as $item ) {
				$texts[] = (string) $item;
			}
		}
		foreach ( isset( $package['faq'] ) && is_array( $package['faq'] ) ? $package['faq'] : array() as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$texts[] = isset( $item['question'] ) ? (string) $item['question'] : '';
			$texts[] = isset( $item['answer_html'] ) ? (string) $item['answer_html'] : '';
		}

		/* Site-specific wording belongs in the administrator's editable profile,
		 * not in the portable core. Hard-coded language/domain rules were removed
		 * in 0.6.0 so another WordPress site does not inherit this site's vocabulary. */
		return true;
	}

	/**
	 * New existing-article rewrites are title-first rebuilds. No source-body
	 * block, ad, image, shortcode, custom box or old visible text is carried
	 * into the generated draft. Site-level ad insertion remains outside MARR.
	 * Historical recovery paths use legacy_protected_blocks() below only to
	 * validate an already-generated legacy draft without regenerating it.
	 */
	public static function rewrite_preserved_blocks() {
		return array();
	}

	public static function protected_blocks( $post_content ) {
		return self::rewrite_preserved_blocks();
	}

	public static function legacy_protected_blocks( $post_content ) {
		$blocks    = parse_blocks( (string) $post_content );
		$protected = array();
		$total     = max( 1, count( $blocks ) );
		$tail      = false;

		foreach ( $blocks as $index => $block ) {
			$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
			$text = trim( wp_strip_all_tags( isset( $block['innerHTML'] ) ? $block['innerHTML'] : '' ) );
			$raw  = serialize_block( $block );
			if ( $name === 'core/heading' && ( self::contains_text( $text, 'よくある質問' ) || self::contains_text( $text, '主な引用元・参考文献' ) ) ) {
				$tail = true;
			}

			$is_core_protected = self::contains_protected_core_block( $block );
			$is_commercial     = (bool) preg_match( '~a8\.net|moshimo|もしもアフィリエイト|affiliate|アフィリエイト|ad[_-]?tag|広告タグ|data-ad|<script~iu', $raw );
			if ( self::is_rebuilt_native_block( $name, $raw ) || ( $tail && ! $is_core_protected && ! $is_commercial ) ) {
				continue;
			}
			$is_unknown_custom = self::contains_preservable_custom_block( $block );
			if ( $is_core_protected || $is_commercial || $is_unknown_custom ) {
				$protected[] = array(
					'name'     => $name,
					'raw'      => $raw,
					'position' => min( 0.95, max( 0.05, $index / $total ) ),
					'summary'  => self::mb_substr( $text, 0, 300 ),
					'hash'     => hash( 'sha256', $raw ),
				);
			}
		}
		return $protected;
	}

	public static function normalized_url_key( $url ) { return self::url_key( self::clean_url( $url ) ); }

	public static function assemble( array $package, array $protected, ?array $presentation = null, $quality_policy = null ) {
		if ( null !== $presentation ) { return self::assemble_presented( $package, $protected, $presentation, $quality_policy ); }
		$source_urls = array();
		foreach ( $package['sources'] as $source ) {
			$source_urls[] = $source['url'];
		}
		$allowed_urls = array_merge( $source_urls, $package['internal_links'] );
		$body = array();
		$style_rules = Article_Presentation::defaults(); $style_state = Article_Presentation::style_state( $style_rules );
		$style_warnings = $style_state['warnings']; $style_faq = ''; $style_sources = array();

		foreach ( $package['blocks'] as $block ) {
			$type = $block['type'];
			if ( $type === 'heading' ) {
				$body[] = self::heading( (int) $block['level'], wp_strip_all_tags( $block['html'] ) );
			} elseif ( $type === 'paragraph' ) {
				$html = self::sanitize_inline( $block['html'], $allowed_urls );
				if ( is_wp_error( $html ) ) {
					return $html;
				}
				$body[] = self::paragraph( $html );
			} elseif ( $type === 'list' ) {
				$list = self::list_block( (array) $block['items'], ! empty( $block['ordered'] ), $allowed_urls );
				if ( is_wp_error( $list ) ) {
					return $list;
				}
				$body[] = Article_Presentation::render_inherited_list( $list, $style_rules, $style_warnings, $style_state );
			} elseif ( $type === 'quote' ) {
				$html = self::sanitize_inline( $block['html'], $allowed_urls );
				if ( is_wp_error( $html ) ) {
					return $html;
				}
				$body[] = self::quote( $html );
			} elseif ( $type === 'internal_link_card' ) {
				$card = Editor_Adapter::build_internal_link_card( (string) ( $block['url'] ?? '' ), (string) ( $block['title'] ?? '' ), (int) ( $block['post_id'] ?? 0 ) );
				if ( is_wp_error( $card ) ) { return $card; }
				$body[] = $card;
			} elseif ( $type === 'balloon' ) {
				$balloon = Editor_Adapter::build_balloon( $block['html'] );
				if ( is_wp_error( $balloon ) ) {
					return $balloon;
				}
				$body[] = $balloon;
			}
		}

		$body = self::insert_protected( $body, $protected );
		$faq_mode = class_exists( __NAMESPACE__ . '\\Content_Rules' ) ? Content_Rules::mode( 'article_faq_mode' ) : 'auto';
		if ( 'never' !== $faq_mode ) {
			if ( $style_state['active'] ) { $made = Article_Presentation::render_faq_items( $package['faq'], $style_rules, $allowed_urls, $style_state ); if ( is_wp_error( $made ) ) { return $made; } $faq = $made['html']; $style_warnings = array_merge( $style_warnings, $made['warnings'] ); }
			else { $faq = Editor_Adapter::build_faq( $package['faq'] ); if ( is_wp_error( $faq ) ) { return $faq; } }
			$style_faq = $faq;
			$faq_card = Editor_Adapter::faq_card();
			if ( is_wp_error( $faq_card ) ) { return $faq_card; }
			$body[] = self::heading( 2, 'よくある質問' );
			$body[] = $faq;
			if ( '' !== trim( (string) $faq_card ) ) {
				$body[] = self::paragraph( 'その他の質問はこちら：' );
				$body[] = $faq_card;
			}
		}
		$reference_mode = class_exists( __NAMESPACE__ . '\\Content_Rules' ) ? Content_Rules::mode( 'reference_links_mode' ) : 'auto';
		if ( 'never' !== $reference_mode ) {
			$body[] = self::heading( 2, '主な引用元・参考文献' );
			foreach ( $package['sources'] as $source ) {
				$card = Editor_Adapter::build_source_card( $source['url'], $source['title'] );
				if ( is_wp_error( $card ) ) { return $card; }
				$body[] = $card; $style_sources[] = $card;
			}
		}

		$content = implode( "\n\n", array_filter( $body ) );
		foreach ( $protected as $item ) {
			if ( empty( $item['raw'] ) || false === strpos( $content, $item['raw'] ) ) {
				return new \WP_Error( 'marr_protected_block_missing', '広告・画像・カスタムブロックの完全な再挿入を確認できません。' );
			}
		}
		$length  = self::length( Corpus::normalize_text( $content ) );
		$validation = $style_state['active'] ? self::style_assembled_validation( $content, $style_faq, $style_sources, $style_state, $protected, $style_warnings ) : self::validate_serialized_content( $content, count( $package['sources'] ) );
		if ( is_wp_error( $validation ) ) {
			return $validation;
		}
		$validation['article_style_warnings'] = Article_Presentation::unique_style_warnings( $style_warnings );

		return array(
			'content'          => $content,
			'character_count'  => $length,
			'validation'       => $validation,
			'protected_hashes' => wp_list_pluck( $protected, 'hash' ),
		);
	}


	/** Fresh, frozen display choices use portable blocks; protected bytes are never formatted. */
	private static function assemble_presented( array $package, array $protected, array $input, $quality_policy = null ) {
		$rules = Article_Presentation::normalize_rules( $input ); if ( is_wp_error( $rules ) ) { return $rules; }
		$style_state = Article_Presentation::style_state( $rules ); $style_warnings = $style_state['warnings']; $style_faq = ''; $style_sources = array(); $faq_outline = array();
		$allowed_urls = array_merge( wp_list_pluck( $package['sources'], 'url' ), (array) $package['internal_links'] );
		$blocks = array();
		foreach ( $package['blocks'] as $block ) {
			$type = $block['type'];
			if ( in_array( $type, array( 'paragraph', 'quote', 'balloon' ), true ) ) {
				$html = self::sanitize_inline( (string) $block['html'], $allowed_urls ); if ( is_wp_error( $html ) ) { return $html; } $block['html'] = $html;
			} elseif ( 'list' === $type ) {
				foreach ( $block['items'] as $index => $item ) { $html = self::sanitize_inline( $item, $allowed_urls ); if ( is_wp_error( $html ) ) { return $html; } $block['items'][ $index ] = $html; }
			} elseif ( 'internal_link_card' === $type ) {
				$url = (string) ( $block['url'] ?? '' ); if ( ! in_array( $url, $allowed_urls, true ) ) { return new \WP_Error( 'marr_unapproved_inline_link', '内部リンクカードの対象を確認できません。' ); }
				$block = array( 'type'=>'paragraph', 'html'=>'<a href="'.esc_url($url).'">'.esc_html((string)($block['title']??$url)).'</a>' );
			}
			$blocks[] = $block;
		}
		$render = Article_Presentation::render_blocks( $blocks, $rules ); if ( is_wp_error( $render ) ) { return $render; }
		$body = self::insert_protected( array_map( 'serialize_block', parse_blocks( $render['html'] ) ), $protected ); $footer = array();
		$faq_mode = class_exists( __NAMESPACE__ . '\\Content_Rules' ) ? Content_Rules::mode( 'article_faq_mode' ) : 'auto';
		if ( 'never' !== $faq_mode ) {
			$heading = Article_Presentation::render_blocks( array(array('type'=>'heading','level'=>2,'html'=>'よくある質問')), $rules ); if ( is_wp_error( $heading ) ) { return $heading; }
			$made = Article_Presentation::render_faq_items( $package['faq'], $rules, $allowed_urls, $style_state ); if ( is_wp_error( $made ) ) { return $made; }
			$style_faq = $made['html']; $body[] = $heading['html']; $body[] = $style_faq; $faq_outline = array_merge( $heading['outline'], self::serialized_style_outline( $style_faq ) );
			$style_warnings = array_merge( $style_warnings, $heading['warnings'], $made['warnings'] );
			$faq_url = Editor_Adapter::faq_url(); if ( '' !== $faq_url ) { $safe = self::sanitize_inline('<a href="'.esc_url($faq_url).'">その他の質問はこちら</a>',array($faq_url)); if(is_wp_error($safe)){return $safe;} $footer[]=array('type'=>'paragraph','html'=>$safe); }
		}
		$reference_mode = class_exists( __NAMESPACE__ . '\\Content_Rules' ) ? Content_Rules::mode( 'reference_links_mode' ) : 'auto';
		if ( 'never' !== $reference_mode ) {
			$footer[] = array('type'=>'heading','level'=>2,'html'=>'主な引用元・参考文献');
			foreach ( $package['sources'] as $source ) {
				$safe=self::sanitize_inline('<a href="'.esc_url($source['url']).'">'.esc_html($source['title']).'</a>',$allowed_urls); if(is_wp_error($safe)){return $safe;}
				$source_block=array('type'=>'paragraph','html'=>$safe); $footer[]=$source_block;
				$fragment=Article_Presentation::render_blocks(array($source_block),$rules);if(is_wp_error($fragment)){return$fragment;}$style_sources[]=$fragment['html'];
			}
		}
		$end = Article_Presentation::render_blocks( $footer, $rules ); if(is_wp_error($end)){return $end;} if(''!==$end['html']){$body[]=$end['html'];}
		$content = implode("\n\n",array_filter($body));
		foreach($protected as$item){if(empty($item['raw'])||strpos($content,$item['raw'])===false){return new \WP_Error('marr_protected_block_missing','保護対象ブロックの完全な再挿入を確認できません。');}}
		$validation=$style_state['active']?self::style_assembled_validation($content,$style_faq,$style_sources,$style_state,$protected,$style_warnings):self::validate_presented_serialization($content);if(is_wp_error($validation)){return$validation;}
		$validation['article_presentation']=array('schema'=>Article_Presentation::VERSION,'rules_sha256'=>hash('sha256',wp_json_encode($rules,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)),'outline'=>array_merge($render['outline'],$faq_outline,$end['outline']),'warnings'=>array_merge((array)($package['_aed_presentation_warnings']??array()),$render['warnings'],$style_warnings,$end['warnings']));
		return array('content'=>$content,'character_count'=>self::length(Corpus::normalize_text($content)),'validation'=>$validation,'protected_hashes'=>wp_list_pluck($protected,'hash'));
	}
	private static function serialized_style_outline($content) {
		$out=array();$walk=static function($blocks)use(&$walk,&$out){foreach($blocks as$block){if(($block['blockName']??null)==='core/heading'){$out[]=array('level'=>(int)($block['attrs']['level']??2),'heading'=>trim(wp_strip_all_tags((string)($block['innerHTML']??''))));}$walk((array)($block['innerBlocks']??array()));}};$walk(parse_blocks($content));return$out;
	}
	private static function style_assembled_validation($content,$faq,array $sources,array $state,array $protected,array $warnings) {
		$style=Article_Presentation::validate_style_content($content,array_merge(array($faq),$sources),$state,$protected);if(is_wp_error($style)){return$style;}
		$style['faq_fragment_sha256']=$faq===''?null:hash('sha256',Article_Presentation::style_equivalence_key($faq));$style['source_fragment_count']=count($sources);$style['warnings']=Article_Presentation::unique_style_warnings($warnings);
		return array('parse_ok'=>true,'editor_provider'=>'site-style-inheritance','block_count'=>$style['block_count'],'native_templates'=>$style['block_names'],'source_card_count'=>count($sources),'site_style_inheritance'=>$style);
	}

	/** Display choices do not require an H2 or a theme's FAQ/card styling. */
	private static function validate_presented_serialization( $content ) {
		$names=self::all_block_names(parse_blocks((string)$content));
		if(!$names||!in_array('core/paragraph',$names,true)){return new \WP_Error('marr_presentation_serialization','編集可能な記事本文のブロックを確認できません。');}
		return array('parse_ok'=>true,'editor_provider'=>'portable-presentation','block_count'=>count($names),'native_templates'=>array(),'source_card_count'=>0);
	}


	public static function quality_review_rewrite( array $package, array $assembled, $locked_title ) {
		if ( ! empty( $assembled['protected_hashes'] ) ) {
			return new \WP_Error( 'marr_legacy_body_carryover', '全面リライトへ旧記事由来ブロックが再挿入されているため停止します。' );
		}
		$content = isset( $assembled['content'] ) ? (string) $assembled['content'] : '';
		if ( '' === $content ) {
			return new \WP_Error( 'marr_rewrite_quality_content_missing', '品質確認対象の完成本文がありません。' );
		}
		$residue = self::validate_no_ai_citation_residue( array( 'content' => $content ) );
		if ( is_wp_error( $residue ) ) {
			return $residue;
		}

		$body_inline = '';
		foreach ( (array) $package['blocks'] as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$body_inline .= "\n" . (string) ( $block['html'] ?? '' );
			foreach ( isset( $block['items'] ) && is_array( $block['items'] ) ? $block['items'] : array() as $item ) {
				$body_inline .= "\n" . (string) $item;
			}
		}
		$body_inline = html_entity_decode( $body_inline, ENT_QUOTES, 'UTF-8' );
		$used_body_hrefs = self::body_href_keys( (array) $package['blocks'] );
		if ( is_wp_error( $used_body_hrefs ) ) { return $used_body_hrefs; }
		foreach ( (array) $package['internal_links'] as $url ) {
			if ( ! isset( $used_body_hrefs[ self::url_key( $url ) ] ) ) {
				return new \WP_Error( 'marr_rewrite_internal_link_not_used', '選定した内部リンクが本文中へ実際に配置されていません。' );
			}
		}
		$source_links_used = 0;
		foreach ( (array) $package['sources'] as $source ) {
			if ( is_array( $source ) && false !== strpos( $body_inline, (string) ( $source['url'] ?? '' ) ) ) {
				++$source_links_used;
			}
		}
		if ( $source_links_used < max( 2, (int) ceil( count( (array) $package['sources'] ) / 2 ) ) ) {
			return new \WP_Error( 'marr_rewrite_source_links_thin', '主要な根拠URLが本文中の該当説明へ十分配置されていません。' );
		}

		$promised_count = self::promised_list_count_from_title( (string) $locked_title );
		if ( $promised_count > 0 ) {
			$numbered = self::numbered_main_headings( (array) $package['outline'] );
			if ( count( $numbered ) !== $promised_count ) {
				return new \WP_Error( 'marr_rewrite_title_count_mismatch', 'タイトルで約束した項目数と本文の番号付きH3構成が一致しません。' );
			}
			foreach ( $numbered as $index => $row ) {
				if ( (int) $row['number'] !== $index + 1 ) {
					return new \WP_Error( 'marr_rewrite_number_sequence', '番号付きH3の連番がタイトルで約束した構成と一致しません。' );
				}
			}
			$lead = self::lead_list_before_intro( (array) $package['blocks'], $promised_count );
			if ( is_array( $lead ) ) {
				foreach ( $lead as $index => $item ) {
					$lead_key = self::comparison_label( $item );
					$heading_key = self::comparison_label( (string) $numbered[ $index ]['label'] );
					if ( '' === $lead_key || '' === $heading_key || ( false === strpos( $lead_key, $heading_key ) && false === strpos( $heading_key, $lead_key ) ) ) {
						return new \WP_Error( 'marr_rewrite_lead_outline_mismatch', '冒頭の要点リストと本文の番号付きH3項目が一致しません。' );
					}
				}
			}
		}

		return array(
			'verified' => true,
			'legacy_body_carryover_count' => 0,
			'source_links_used' => $source_links_used,
			'promised_list_count' => $promised_count,
			'warnings' => (array) ( $package['_aed_internal_link_review_warnings'] ?? array() ),
		);
	}

	/** Same href decoding and URL-key semantics used by sanitize_inline(). */
	private static function body_href_keys( array $blocks ) {
		// The initial model limit stays160; native presentation may append cards.
		if ( count( $blocks ) > 672 ) { return new \WP_Error( 'marr_rewrite_anchor_bound', '本文リンクの確認範囲を超えています。' ); }
		$used = array(); $bytes = 0; $anchor_count = 0;
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) { return new \WP_Error( 'marr_rewrite_anchor_shape', '本文リンクを含むブロックの形式を確認できません。' ); }
			$items = isset( $block['items'] ) && is_array( $block['items'] ) ? $block['items'] : array();
			if ( count( $items ) > 20 ) { return new \WP_Error( 'marr_rewrite_anchor_bound', '本文リンクの確認範囲を超えています。' ); }
			$parts = array_merge( array( $block['html'] ?? '' ), $items );
			foreach ( $parts as $html ) {
				if ( ! is_string( $html ) || ( $bytes += strlen( $html ) ) > 1048576 ) { return new \WP_Error( 'marr_rewrite_anchor_bound', '本文リンクの確認範囲を超えています。' ); }
				// Match the quoted href form already accepted by sanitize_inline().
				$matched = preg_match_all( '~<a\s[^>]*href=(["\'])(.*?)\1[^>]*>~isu', $html, $matches );
				if ( false === $matched || ( $anchor_count += $matched ) > 512 ) { return new \WP_Error( 'marr_rewrite_anchor_bound', '本文リンクの確認範囲を超えています。' ); }
				foreach ( $matches[2] as $href ) {
					$key = self::url_key( self::clean_url( html_entity_decode( $href, ENT_QUOTES, 'UTF-8' ) ) );
					if ( '' !== $key ) { $used[ $key ] = true; }
				}
			}
		}
		return $used;
	}

	private static function promised_list_count_from_title( $title ) {
		if ( preg_match( '~(?:^|[^0-9])([2-9]|1[0-9]|20)\s*(?:選|つの|つ|個の|個|項目|方法|特徴|理由|サイン|ポイント)~u', (string) $title, $match ) ) {
			return (int) $match[1];
		}
		return 0;
	}

	private static function numbered_main_headings( array $outline ) {
		$circle = array( '①'=>1,'②'=>2,'③'=>3,'④'=>4,'⑤'=>5,'⑥'=>6,'⑦'=>7,'⑧'=>8,'⑨'=>9,'⑩'=>10,'⑪'=>11,'⑫'=>12,'⑬'=>13,'⑭'=>14,'⑮'=>15,'⑯'=>16,'⑰'=>17,'⑱'=>18,'⑲'=>19,'⑳'=>20 );
		$out = array();
		foreach ( $outline as $item ) {
			if ( ! is_array( $item ) || 3 !== (int) ( $item['level'] ?? 0 ) ) {
				continue;
			}
			$heading = trim( wp_strip_all_tags( (string) ( $item['heading'] ?? '' ) ) );
			if ( preg_match( '~^([0-9]{1,2})\s*[\.．、:：\)]\s*(.+)$~u', $heading, $match ) ) {
				$out[] = array( 'number' => (int) $match[1], 'label' => trim( $match[2] ) );
			} elseif ( preg_match( '~^([①②③④⑤⑥⑦⑧⑨⑩⑪⑫⑬⑭⑮⑯⑰⑱⑲⑳])\s*(.+)$~u', $heading, $match ) ) {
				$out[] = array( 'number' => (int) $circle[ $match[1] ], 'label' => trim( $match[2] ) );
			}
		}
		return $out;
	}

	private static function lead_list_before_intro( array $blocks, $expected_count ) {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( 'heading' === (string) ( $block['type'] ?? '' ) && 2 === (int) ( $block['level'] ?? 0 ) && 'はじめに' === trim( wp_strip_all_tags( (string) ( $block['html'] ?? '' ) ) ) ) {
				break;
			}
			if ( 'list' === (string) ( $block['type'] ?? '' ) && count( (array) ( $block['items'] ?? array() ) ) === (int) $expected_count ) {
				return array_values( (array) $block['items'] );
			}
		}
		return null;
	}

	private static function comparison_label( $value ) {
		$value = html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' );
		$value = preg_replace( '~^(?:[0-9]{1,2}\s*[\.．、:：\)]|[①②③④⑤⑥⑦⑧⑨⑩⑪⑫⑬⑭⑮⑯⑰⑱⑲⑳])\s*~u', '', trim( $value ) );
		return (string) preg_replace( '~[^\p{L}\p{N}]+~u', '', $value );
	}


	/**
	 * Project the generated serialization through the same core post-KSES filter
	 * that a least-privilege worker receives on content_save_pre. Only two
	 * serialization-only normalizations are accepted: whitespace before a
	 * self-closing "/>" and whitespace/trailing-semicolon normalization inside a
	 * style attribute. Any other byte change fails closed before cover or draft
	 * completion. Protected source blocks must remain present under the same narrow equivalence.
	 */
	public static function prepare_for_wordpress_storage( array $assembled, array $protected, $source_count, $force_post_kses = null ) {
		$content = isset( $assembled['content'] ) ? (string) $assembled['content'] : '';
		if ( '' === $content ) {
			return new \WP_Error( 'marr_wordpress_storage_content_missing', 'WordPress保存用に確認する完成本文がありません。' );
		}
		$style_validation = isset( $assembled['validation']['site_style_inheritance'] ) && is_array( $assembled['validation']['site_style_inheritance'] ) ? $assembled['validation']['site_style_inheritance'] : null;
		if ( null !== $style_validation ) { $verified = Article_Presentation::validate_style_storage( $content, $style_validation, $protected ); if ( is_wp_error( $verified ) ) { return $verified; } }
		$use_post_kses = null === $force_post_kses ? ! current_user_can( 'unfiltered_html' ) : (bool) $force_post_kses;
		$stored = $use_post_kses ? wp_unslash( wp_filter_post_kses( wp_slash( $content ) ) ) : $content;
		if ( '' === $stored ) {
			return new \WP_Error( 'marr_wordpress_storage_empty', 'WordPress保存前フィルター後の本文が空になったため停止します。' );
		}
		if ( ! hash_equals( $content, $stored ) ) {
			if ( ! self::benign_wordpress_storage_normalization( $content, $stored ) ) {
				return new \WP_Error( 'marr_wordpress_storage_material_change', 'WordPress保存前フィルターが完成本文を許可済みの表記正規化以外で変更するため停止します。' );
			}
			$stored_equivalence = self::wordpress_storage_equivalence_key( $stored );
			foreach ( $protected as $item ) {
				$raw = isset( $item['raw'] ) ? (string) $item['raw'] : '';
				if ( '' === $raw ) {
					continue;
				}
				$protected_present = false !== strpos( $stored, $raw )
					|| false !== strpos( $stored_equivalence, self::wordpress_storage_equivalence_key( $raw ) );
				if ( ! $protected_present ) {
					return new \WP_Error( 'marr_wordpress_storage_protected_changed', 'WordPress保存前フィルターが保護対象ブロックを許可済みの表記正規化を超えて変更するため停止します。' );
				}
			}
			$presentation_validation = isset( $assembled['validation']['article_presentation'] ) && ( $assembled['validation']['article_presentation']['schema'] ?? null ) === Article_Presentation::VERSION ? $assembled['validation']['article_presentation'] : null;
			$validation = null !== $style_validation ? Article_Presentation::validate_style_storage( $stored, $style_validation, $protected ) : ( null !== $presentation_validation ? self::validate_presented_serialization( $stored ) : self::validate_serialized_content( $stored, max( 0, (int) $source_count ) ) );
			if ( null !== $presentation_validation && ! is_wp_error( $validation ) ) { $validation['article_presentation'] = $presentation_validation; }
			if ( is_wp_error( $validation ) ) {
				return $validation;
			}
			$assembled['content'] = $stored;
			$assembled['character_count'] = self::length( Corpus::normalize_text( $stored ) );
			$assembled['validation'] = $validation;
			$assembled['wordpress_save_normalization'] = array(
				'policy'          => 'core-post-kses-serialization-v1',
				'original_sha256' => hash( 'sha256', $content ),
				'stored_sha256'   => hash( 'sha256', $stored ),
				'changed'         => true,
			);
		} else {
			$assembled['wordpress_save_normalization'] = array(
				'policy'          => 'core-post-kses-serialization-v1',
				'original_sha256' => hash( 'sha256', $content ),
				'stored_sha256'   => hash( 'sha256', $stored ),
				'changed'         => false,
			);
		}
		return $assembled;
	}

	private static function benign_wordpress_storage_normalization( $before, $after ) {
		return hash_equals(
			hash( 'sha256', self::wordpress_storage_equivalence_key( (string) $before ) ),
			hash( 'sha256', self::wordpress_storage_equivalence_key( (string) $after ) )
		);
	}

	private static function wordpress_storage_equivalence_key( $content ) {
		$content = (string) $content;
		$content = preg_replace_callback(
			'~\\sstyle=(["\\\'])(.*?)\\1~isu',
			static function ( $match ) {
				$style = trim( (string) $match[2] );
				$style = preg_replace( '~;\\s*~u', ';', $style );
				$style = rtrim( $style, "; \t\n\r\0\x0B" );
				return ' style=' . $match[1] . $style . $match[1];
			},
			$content
		);
		$content = preg_replace( '~\\s+/>~u', '/>', $content );
		return (string) $content;
	}

	public static function sanitize_inline( $html, array $allowed_urls ) {
		$html = trim( (string) $html );
		$html = preg_replace( '~^\s*<p(?:\s[^>]*)?>(.*)</p>\s*$~isu', '$1', $html );
		$html = wp_kses(
			$html,
			array(
				'a'      => array( 'href' => true, 'title' => true, 'target' => true, 'rel' => true ),
				'strong' => array(),
				'em'     => array(),
				'br'     => array(),
				'code'   => array(),
			)
		);

		$allowed = array();
		foreach ( $allowed_urls as $url ) {
			$allowed[ self::url_key( $url ) ] = true;
		}
		if ( preg_match_all( '~<a\s[^>]*href=(["\'])(.*?)\1[^>]*>~isu', $html, $matches ) ) {
			foreach ( $matches[2] as $href ) {
				$url = self::clean_url( html_entity_decode( $href, ENT_QUOTES, 'UTF-8' ) );
				if ( ! self::is_public_http_url( $url ) || ( ! empty( $allowed_urls ) && empty( $allowed[ self::url_key( $url ) ] ) ) || ( empty( $allowed_urls ) && $url !== '' ) ) {
					return new \WP_Error( 'marr_unapproved_inline_link', '本文中に参考文献・内部リンク一覧と一致しないURLがあります。' );
				}
			}
		}

		if ( class_exists( '\\WP_HTML_Tag_Processor' ) ) {
			$processor = new \WP_HTML_Tag_Processor( '<p>' . $html . '</p>' );
			while ( $processor->next_tag( 'A' ) ) {
				$href = (string) $processor->get_attribute( 'href' );
				$host = strtolower( (string) wp_parse_url( $href, PHP_URL_HOST ) );
				if ( $host && ! Settings::host_matches_site( $host, true ) ) {
					$processor->set_attribute( 'target', '_blank' );
					$processor->set_attribute( 'rel', 'noopener noreferrer' );
				}
			}
			$updated = $processor->get_updated_html();
			$updated = preg_replace( '~^<p>(.*)</p>$~isu', '$1', $updated );
			$html    = $updated;
		}

		return trim( $html );
	}

	public static function clean_url( $url ) {
		$url   = esc_url_raw( trim( (string) $url ) );
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		if ( ! empty( $parts['query'] ) ) {
			parse_str( $parts['query'], $query );
			foreach ( array_keys( $query ) as $key ) {
				if ( 0 === stripos( $key, 'utm_' ) || in_array( strtolower( $key ), array( 'gclid', 'fbclid', 'msclkid', 'yclid', 'mc_cid', 'mc_eid' ), true ) ) {
					unset( $query[ $key ] );
				}
			}
			$base = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . ( isset( $parts['path'] ) ? $parts['path'] : '' );
			if ( ! empty( $query ) ) {
				$base = add_query_arg( $query, $base );
			}
			if ( ! empty( $parts['fragment'] ) ) {
				$base .= '#' . rawurlencode( rawurldecode( $parts['fragment'] ) );
			}
			$url = $base;
		}
		return esc_url_raw( $url );
	}

	public static function is_public_http_url( $url ) {
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = (string) wp_parse_url( $url, PHP_URL_HOST );
		return in_array( $scheme, array( 'http', 'https' ), true ) && $host !== '' && wp_http_validate_url( $url );
	}

	private static function insert_protected( array $body, array $protected ) {
		if ( empty( $protected ) || empty( $body ) ) {
			return $body;
		}
		$count  = count( $body );
		$groups = array();
		foreach ( $protected as $item ) {
			$at = min( $count - 1, max( 1, (int) floor( (float) $item['position'] * $count ) ) );
			$groups[ $at ][] = $item['raw'];
		}
		$out = array();
		foreach ( $body as $index => $raw ) {
			$out[] = $raw;
			if ( isset( $groups[ $index ] ) ) {
				foreach ( $groups[ $index ] as $protected_raw ) {
					$out[] = $protected_raw;
				}
			}
		}
		return $out;
	}

	private static function validate_serialized_content( $content, $source_count ) {
		return Editor_Adapter::validate_serialized_content( $content, $source_count );
	}

	private static function all_block_names( array $blocks ) {
		$out = array();
		foreach ( $blocks as $block ) {
			if ( ! empty( $block['blockName'] ) ) {
				$out[] = $block['blockName'];
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$out = array_merge( $out, self::all_block_names( $block['innerBlocks'] ) );
			}
		}
		return $out;
	}

	private static function is_rebuilt_native_block( $name, $raw ) {
		$faq_url = Editor_Adapter::faq_url();
		return false !== stripos( $name, 'faq' )
			|| false !== stripos( $name, 'balloon' )
			|| (bool) preg_match( '~<!--\s+wp:[^\s]*(?:faq|balloon)~iu', (string) $raw )
			|| (bool) preg_match( '/marr-(?:faq|balloon|source-link)/', (string) $raw )
			|| ( '' !== $faq_url && false !== strpos( html_entity_decode( $raw, ENT_QUOTES, 'UTF-8' ), $faq_url ) );
	}

	private static function contains_protected_core_block( array $block ) {
		$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
		$protected_names = array(
			'core/shortcode',
			'core/html',
			'core/buttons',
			'core/button',
			'core/embed',
			'core/image',
			'core/gallery',
			'core/cover',
			'core/media-text',
			'core/file',
			'core/video',
			'core/audio',
		);
		if ( in_array( $name, $protected_names, true ) ) {
			return true;
		}
		foreach ( isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ? $block['innerBlocks'] : array() as $inner ) {
			if ( self::contains_protected_core_block( $inner ) ) {
				return true;
			}
		}
		return false;
	}

	private static function contains_preservable_custom_block( array $block ) {
		$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
		if ( $name !== '' && 0 !== strpos( $name, 'core/' ) && false === stripos( $name, 'faq' ) && false === stripos( $name, 'balloon' ) ) {
			return true;
		}
		foreach ( isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ? $block['innerBlocks'] : array() as $inner ) {
			if ( self::contains_preservable_custom_block( $inner ) ) {
				return true;
			}
		}
		return false;
	}

	private static function heading( $level, $text ) {
		$level = min( 4, max( 2, (int) $level ) );
		$tag   = 'h' . $level;
		return serialize_block(
			array(
				'blockName'    => 'core/heading',
				'attrs'        => array( 'level' => $level ),
				'innerBlocks'  => array(),
				'innerHTML'    => '<' . $tag . ' class="wp-block-heading">' . esc_html( trim( $text ) ) . '</' . $tag . '>',
				'innerContent' => array( '<' . $tag . ' class="wp-block-heading">' . esc_html( trim( $text ) ) . '</' . $tag . '>' ),
			)
		);
	}

	private static function paragraph( $html ) {
		$inner = '<p>' . $html . '</p>';
		return serialize_block( array( 'blockName' => 'core/paragraph', 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => $inner, 'innerContent' => array( $inner ) ) );
	}

	private static function list_block( array $items, $ordered, array $allowed_urls ) {
		if ( count( $items ) < 2 || count( $items ) > 20 ) {
			return new \WP_Error( 'marr_list_size', '箇条書きの項目数が基準外です。' );
		}
		$children = array();
		$content  = array( $ordered ? '<ol class="wp-block-list">' : '<ul class="wp-block-list">' );
		foreach ( $items as $item ) {
			$html = self::sanitize_inline( $item, $allowed_urls );
			if ( is_wp_error( $html ) ) {
				return $html;
			}
			$inner      = '<li>' . $html . '</li>';
			$children[] = array( 'blockName' => 'core/list-item', 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => $inner, 'innerContent' => array( $inner ) );
			$content[]  = null;
		}
		$content[] = $ordered ? '</ol>' : '</ul>';
		return serialize_block(
			array(
				'blockName'    => 'core/list',
				'attrs'        => $ordered ? array( 'ordered' => true ) : array(),
				'innerBlocks'  => $children,
				'innerHTML'    => '',
				'innerContent' => $content,
			)
		);
	}

	private static function quote( $html ) {
		$paragraph = array( 'blockName' => 'core/paragraph', 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => '<p>' . $html . '</p>', 'innerContent' => array( '<p>' . $html . '</p>' ) );
		return serialize_block(
			array(
				'blockName'    => 'core/quote',
				'attrs'        => array(),
				'innerBlocks'  => array( $paragraph ),
				'innerHTML'    => '',
				'innerContent' => array( '<blockquote class="wp-block-quote">', null, '</blockquote>' ),
			)
		);
	}

	private static function is_personal_publishing_host( $host ) {
		$host = strtolower( trim( (string) $host, '.' ) );
		$blocked = array(
			'note.com', 'ameblo.jp', 'medium.com', 'wordpress.com', 'blogspot.com',
			'hatenablog.com', 'hatenablog.jp', 'hateblo.jp', 'livedoor.blog', 'blog.jp',
			'fc2.com', 'fc2blog.net', 'seesaa.net', 'qiita.com', 'zenn.dev',
		);
		foreach ( $blocked as $suffix ) {
			if ( $host === $suffix || self::host_ends_with( $host, '.' . $suffix ) ) {
				return true;
			}
		}
		return false;
	}

	private static function is_preferred_evidence_host( $host ) {
		$host = strtolower( trim( (string) $host, '.' ) );
		if ( $host === '' ) {
			return false;
		}
		foreach ( array( '.go.jp', '.gov', '.gov.uk', '.gov.au', '.gc.ca', '.ac.jp', '.edu' ) as $suffix ) {
			if ( self::host_ends_with( $host, $suffix ) ) {
				return true;
			}
		}
		$preferred = array(
			'doi.org', 'ncbi.nlm.nih.gov', 'nih.gov', 'jst.go.jp', 'jstage.jst.go.jp', 'nii.ac.jp',
			'who.int', 'ilo.org', 'oecd.org', 'un.org', 'europa.eu', 'cochranelibrary.com',
			'nature.com', 'springer.com', 'springerlink.com', 'sciencedirect.com', 'wiley.com',
			'tandfonline.com', 'sagepub.com', 'apa.org', 'jamanetwork.com', 'bmj.com', 'plos.org',
			'frontiersin.org', 'cambridge.org', 'oup.com', 'humankinetics.com', 'journals.lww.com', 'arxiv.org',
			'openai.com', 'developers.google.com', 'support.google.com', 'cloud.google.com', 'wordpress.org',
		);
		foreach ( $preferred as $suffix ) {
			if ( $host === $suffix || self::host_ends_with( $host, '.' . $suffix ) ) {
				return true;
			}
		}
		return false;
	}

	private static function host_ends_with( $host, $suffix ) {
		$host   = (string) $host;
		$suffix = (string) $suffix;
		if ( $suffix === '' || strlen( $host ) < strlen( $suffix ) ) {
			return false;
		}
		return substr( $host, -strlen( $suffix ) ) === $suffix;
	}

	private static function public_internal_url_map() {
		$allowed = array();
		foreach ( Corpus::active_records() as $row ) {
			foreach ( array( isset( $row['url'] ) ? $row['url'] : '', isset( $row['canonical_url'] ) ? $row['canonical_url'] : '' ) as $candidate ) {
				$url  = self::clean_url( $candidate );
				$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
				$key  = self::url_key( $url );
				if ( $key !== '' && self::is_public_http_url( $url ) && Settings::host_matches_site( $host, true ) ) {
					$allowed[ $key ] = $url;
				}
			}
		}
		return $allowed;
	}

	private static function source_identity_key( $url ) {
		$url = trim( (string) $url );
		if ( $url === '' ) {
			return '';
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : 'https';
		$host   = strtolower( rtrim( (string) $parts['host'], '.' ) );
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
		if ( ( $scheme === 'https' && 443 === $port ) || ( $scheme === 'http' && 80 === $port ) ) {
			$port = 0;
		}
		$path = isset( $parts['path'] ) && (string) $parts['path'] !== '' ? (string) $parts['path'] : '/';
		$path = '/' . ltrim( preg_replace( '~/{2,}~', '/', $path ), '/' );
		if ( '/' !== $path ) {
			$path = rtrim( $path, '/' );
		}
		$query = array();
		if ( isset( $parts['query'] ) && (string) $parts['query'] !== '' ) {
			parse_str( (string) $parts['query'], $query );
			foreach ( array_keys( $query ) as $name ) {
				$lower = strtolower( (string) $name );
				if ( 0 === strpos( $lower, 'utm_' ) || in_array( $lower, array( 'gclid', 'fbclid', 'msclkid', 'yclid', 'mc_cid', 'mc_eid' ), true ) ) {
					unset( $query[ $name ] );
				}
			}
			ksort( $query );
		}
		$query_string = http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		return $host . ( $port > 0 ? ':' . $port : '' ) . $path . ( $query_string !== '' ? '?' . $query_string : '' );
	}

	private static function url_key( $url ) {
		return untrailingslashit( strtolower( (string) self::clean_url( $url ) ) );
	}

	private static function contains_text( $haystack, $needle ) {
		if ( function_exists( 'mb_strpos' ) ) {
			return false !== mb_strpos( (string) $haystack, (string) $needle, 0, 'UTF-8' );
		}
		return false !== strpos( (string) $haystack, (string) $needle );
	}

	private static function length( $text ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $text, 'UTF-8' ) : strlen( (string) $text );
	}

	private static function mb_substr( $text, $start, $length ) {
		return function_exists( 'mb_substr' ) ? mb_substr( (string) $text, $start, $length, 'UTF-8' ) : substr( (string) $text, $start, $length );
	}
}
