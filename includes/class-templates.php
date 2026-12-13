<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Templates {
	const OPTION  = 'marr_swell_templates';

	public static function faq_url() {
		$state = self::faq_page_state();
		$default = (string) ( $state['url'] ?? '' );
		$filtered = esc_url_raw( (string) apply_filters( 'marr_faq_url', $default ) );
		if ( '' === $filtered ) {
			return '';
		}
		$host = (string) wp_parse_url( $filtered, PHP_URL_HOST );
		return Settings::host_matches_site( $host, true ) ? $filtered : '';
	}

	public static function faq_page_state() {
		$configured = (int) Settings::get( 'faq_page_id', 0 );
		if ( -1 === $configured ) {
			return array( 'mode'=>'disabled', 'page_id'=>0, 'url'=>'', 'title'=>'', 'source'=>'disabled' );
		}
		if ( $configured > 0 ) {
			$page = self::published_faq_page( $configured );
			if ( $page ) {
				return array( 'mode'=>'selected', 'page_id'=>(int)$page->ID, 'url'=>esc_url_raw( (string) get_permalink( $page ) ), 'title'=>(string)$page->post_title, 'source'=>'selected' );
			}
			return array( 'mode'=>'invalid', 'page_id'=>$configured, 'url'=>'', 'title'=>'', 'source'=>'selected_missing' );
		}
		$page = self::detect_faq_page();
		if ( $page ) {
			return array( 'mode'=>'auto', 'page_id'=>(int)$page->ID, 'url'=>esc_url_raw( (string) get_permalink( $page ) ), 'title'=>(string)$page->post_title, 'source'=>'auto_detected' );
		}
		return array( 'mode'=>'auto', 'page_id'=>0, 'url'=>'', 'title'=>'', 'source'=>'not_found' );
	}

	private static function published_faq_page( $page_id ) {
		$page = get_post( (int) $page_id );
		return $page && 'page' === (string) $page->post_type && 'publish' === (string) $page->post_status ? $page : null;
	}

	private static function detect_faq_page() {
		if ( ! function_exists( 'get_pages' ) ) {
			return null;
		}
		$pages = get_pages( array( 'post_status'=>'publish', 'sort_column'=>'post_title', 'number'=>300 ) );
		$slug_markers = (array) apply_filters( 'marr_faq_slug_markers', array( 'faq', 'faqs', 'frequently-asked-questions', 'frequently-asked-question', 'q-and-a', 'questions-and-answers' ) );
		$title_markers = (array) apply_filters( 'marr_faq_title_markers', array( 'faq', 'faqs', 'frequently asked questions', 'frequently asked question', 'よくある質問', 'よくあるご質問', '質問と回答' ) );
		$slug_markers = array_values( array_unique( array_filter( array_map( 'sanitize_title', $slug_markers ) ) ) );
		$title_markers = array_values( array_unique( array_filter( array_map( static function( $value ) {
			$value = trim( wp_strip_all_tags( (string) $value ) );
			return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
		}, $title_markers ) ) ) );
		$best = null;
		$best_score = 0;
		foreach ( (array) $pages as $page ) {
			if ( ! $page || 'page' !== (string) $page->post_type || 'publish' !== (string) $page->post_status ) { continue; }
			$slug = sanitize_title( (string) $page->post_name );
			$title = trim( wp_strip_all_tags( (string) $page->post_title ) );
			$title = function_exists( 'mb_strtolower' ) ? mb_strtolower( $title, 'UTF-8' ) : strtolower( $title );
			$score = in_array( $slug, $slug_markers, true ) ? 100 : 0;
			if ( in_array( $title, $title_markers, true ) ) { $score = max( $score, 90 ); }
			if ( $score > $best_score || ( $score === $best_score && $score > 0 && ( ! $best || (int)$page->ID < (int)$best->ID ) ) ) {
				$best = $page;
				$best_score = $score;
			}
		}
		return $best_score > 0 ? $best : null;
	}

	public static function get() {
		$value = get_option( self::OPTION, array() );
		return is_array( $value ) ? $value : array();
	}

	public static function swell_version() {
		$theme  = wp_get_theme();
		$parent = $theme->parent();
		return (string) ( $parent ? $parent->get( 'Version' ) : $theme->get( 'Version' ) );
	}

	public static function is_current() {
		$templates = self::get();
		if ( empty( $templates['swell_version'] ) || (string) $templates['swell_version'] !== self::swell_version() ) {
			return false;
		}
		foreach ( array( 'faq', 'balloon', 'source_card' ) as $key ) {
			if ( empty( $templates[ $key ] ) || ! self::valid_record( $templates[ $key ] ) || empty( $templates[ $key ]['hash'] ) || ! hash_equals( (string) $templates[ $key ]['hash'], hash( 'sha256', (string) $templates[ $key ]['raw'] ) ) ) {
				return false;
			}
		}
		return true;
	}

	public static function capture( $preferred_post_id = 0 ) {
		$owner = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'marr-template-', true );
		if ( ! DB::acquire_lock( $owner, 900 ) ) {
			return new \WP_Error( 'marr_templates_locked', 'リライト処理または別のテンプレート取得が進行中のため、SWELLテンプレートを変更しません。処理完了後に再試行してください。' );
		}
		try {
			return self::capture_locked( $preferred_post_id );
		} finally {
			if ( ! DB::release_lock( $owner ) ) {
				DB::event( 0, 'warning', 'template_capture_lock_release_failed', 'SWELLテンプレート取得ロックを正常に解放できませんでした。TTL失効までリライト処理を停止します。' );
			}
		}
	}

	private static function capture_locked( $preferred_post_id = 0 ) {
		$ids = array();
		if ( $preferred_post_id > 0 && get_post( $preferred_post_id ) ) {
			$ids[] = (int) $preferred_post_id;
		}

		$query = new \WP_Query(
			array(
				'post_type'              => array( 'post', 'page' ),
				'post_status'            => 'publish',
				'posts_per_page'         => 200,
				'orderby'                => 'modified',
				'order'                  => 'DESC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		foreach ( $query->posts as $id ) {
			if ( ! in_array( (int) $id, $ids, true ) ) {
				$ids[] = (int) $id;
			}
		}

		$found      = array();
		$card_pool  = array();
		$source_ids = array();
		$faq_url    = self::faq_url();

		foreach ( $ids as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post ) {
				continue;
			}
			$blocks = parse_blocks( $post->post_content );
			foreach ( self::flatten( $blocks ) as $block ) {
				$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
				if ( $name === '' ) {
					continue;
				}
				$raw = serialize_block( $block );

				if ( empty( $found['faq'] ) && self::is_faq_parent( $name, $block ) ) {
					$found['faq'] = self::record( $post_id, $name, $raw );
					$source_ids[] = $post_id;
				}
				if ( empty( $found['balloon'] ) && false !== stripos( $name, 'balloon' ) ) {
					$found['balloon'] = self::record( $post_id, $name, $raw );
					$source_ids[]     = $post_id;
				}
				if ( empty( $found['faq_card'] ) && '' !== $faq_url && false !== strpos( html_entity_decode( $raw, ENT_QUOTES, 'UTF-8' ), $faq_url ) && 0 !== strpos( $name, 'core/' ) ) {
					$found['faq_card'] = self::record( $post_id, $name, $raw );
					$source_ids[]      = $post_id;
				}

				if ( self::looks_like_card( $name ) ) {
					$url = self::first_external_url( $raw );
					if ( $url ) {
						$card_pool[] = array(
							'post_id' => $post_id,
							'name'    => $name,
							'raw'     => $raw,
							'url'     => $url,
							'title'   => trim( wp_strip_all_tags( (string) $block['innerHTML'] ) ),
						);
					}
				}
			}

			if ( ! empty( $found['faq'] ) && ! empty( $found['balloon'] ) && ( '' === $faq_url || ! empty( $found['faq_card'] ) ) && ! empty( $card_pool ) ) {
				break;
			}
		}

		if ( ! empty( $card_pool ) ) {
			$preferred_name = ! empty( $found['faq_card']['name'] ) ? $found['faq_card']['name'] : '';
			usort(
				$card_pool,
				static function ( $a, $b ) use ( $preferred_name ) {
					$a_match = ( $a['name'] === $preferred_name ) ? 1 : 0;
					$b_match = ( $b['name'] === $preferred_name ) ? 1 : 0;
					return $b_match - $a_match;
				}
			);
			$source                = $card_pool[0];
			$found['source_card']   = self::record( $source['post_id'], $source['name'], $source['raw'] );
			$found['source_card']['sample_url']   = $source['url'];
			$found['source_card']['sample_title'] = $source['title'];
			$source_ids[] = $source['post_id'];
		}

		$required = array( 'faq', 'balloon', 'source_card' );
		$missing  = array();
		foreach ( $required as $key ) {
			if ( empty( $found[ $key ] ) || ! self::valid_record( $found[ $key ] ) ) {
				$missing[] = $key;
			}
		}
		if ( ! empty( $missing ) ) {
			return new \WP_Error( 'marr_templates_missing', 'SWELL標準ブロックを取得できませんでした: ' . implode( ', ', $missing ) );
		}

		$found['captured_at']     = DB::now_mysql();
		$found['swell_version']   = self::swell_version();
		$found['source_post_ids'] = array_values( array_unique( array_map( 'intval', $source_ids ) ) );
		$found['signature']       = hash( 'sha256', wp_json_encode( $found, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		update_option( self::OPTION, $found, false );
		$stored = get_option( self::OPTION, null );
		if ( ! is_array( $stored )
			|| empty( $stored['signature'] )
			|| ! hash_equals( (string) $found['signature'], (string) $stored['signature'] )
			|| ! self::is_current() ) {
			return new \WP_Error( 'marr_templates_persist', 'SWELLテンプレートの保存結果を読み戻し確認できません。自動処理は有効化せず、DB保存状態を確認してください。' );
		}
		DB::event( 0, 'info', 'templates_captured', 'SWELL標準ブロックを取得しました。', array( 'sources' => $found['source_post_ids'] ) );

		return $stored;
	}

	public static function build_faq( array $items ) {
		$templates = self::get();
		if ( empty( $templates['faq']['raw'] ) ) {
			return new \WP_Error( 'marr_no_faq_template', 'FAQテンプレートがありません。' );
		}
		$raw = $templates['faq']['raw'];
		$pattern = '~<!--\s+wp:([a-z0-9_-]+/[a-z0-9_-]*faq-item)\b.*?-->.*?<!--\s+/wp:\1\s+-->~isu';
		if ( ! preg_match_all( $pattern, $raw, $matches, PREG_OFFSET_CAPTURE ) || empty( $matches[0] ) ) {
			return new \WP_Error( 'marr_faq_schema_unknown', 'FAQ項目の構造を安全に解析できません。SWELL更新後はテンプレートを再取得してください。' );
		}

		$first       = $matches[0][0];
		$last        = $matches[0][ count( $matches[0] ) - 1 ];
		$item_sample = $first[0];
		$prefix      = substr( $raw, 0, $first[1] );
		$suffix      = substr( $raw, $last[1] + strlen( $last[0] ) );
		$built       = array();

		foreach ( $items as $item ) {
			$question = isset( $item['question'] ) ? wp_strip_all_tags( (string) $item['question'] ) : '';
			$answer   = isset( $item['answer_html'] ) ? Content::sanitize_inline( $item['answer_html'], array() ) : '';
			if ( is_wp_error( $answer ) || $question === '' || $answer === '' ) {
				return new \WP_Error( 'marr_invalid_faq_item', 'FAQの質問または回答が空です。' );
			}

			$escaped_question = esc_html( $question );
			$custom = preg_replace_callback(
				'~(<[^>]+class=(["\'])[^"\']*faq_q__content[^"\']*\2[^>]*>).*?(</[^>]+>)~isu',
				static function ( $match ) use ( $escaped_question ) {
					return $match[1] . $escaped_question . $match[3];
				},
				$item_sample,
				1,
				$q_count
			);
			if ( $q_count < 1 ) {
				$custom = preg_replace_callback(
					'~(<dt\b[^>]*class=(["\'])[^"\']*\bfaq_q\b[^"\']*\2[^>]*>).*?(</dt>)~isu',
					static function ( $match ) use ( $escaped_question ) {
						return $match[1] . $escaped_question . $match[3];
					},
					$item_sample,
					1,
					$q_count
				);
			}
			if ( $q_count < 1 ) {
				return new \WP_Error( 'marr_faq_question_schema', 'FAQ質問欄を安全に差し替えられません。' );
			}

			$custom = preg_replace_callback(
				'~(<[^>]+class=(["\'])[^"\']*faq_a__content[^"\']*\2[^>]*>)(.*)~isu',
				static function ( $match ) use ( $answer ) {
					$tail = preg_replace_callback(
						'~(<p(?:\s[^>]*)?>).*?(</p>)~isu',
						static function ( $paragraph ) use ( $answer ) {
							return $paragraph[1] . $answer . $paragraph[2];
						},
						$match[3],
						1,
						$a_count
					);
					return $a_count > 0 ? $match[1] . $tail : $match[0];
				},
				$custom,
				1,
				$a_wrapper_count
			);
			if ( $a_wrapper_count < 1 ) {
				$custom = preg_replace_callback(
					'~(<dd\b[^>]*class=(["\'])[^"\']*\bfaq_a\b[^"\']*\2[^>]*>)(.*?)(</dd>)~isu',
					static function ( $match ) use ( $answer ) {
						$inner = preg_replace_callback(
							'~(<p(?:\s[^>]*)?>).*?(</p>)~isu',
							static function ( $paragraph ) use ( $answer ) {
								return $paragraph[1] . $answer . $paragraph[2];
							},
							$match[3],
							1,
							$paragraph_count
						);
						if ( $paragraph_count < 1 ) {
							$inner = '<p class="wp-block-paragraph">' . $answer . '</p>';
						}
						return $match[1] . $inner . $match[4];
					},
					$custom,
					1,
					$a_wrapper_count
				);
			}
			if ( $a_wrapper_count < 1 || false === strpos( $custom, $answer ) ) {
				return new \WP_Error( 'marr_faq_answer_schema', 'FAQ回答欄を安全に差し替えられません。' );
			}
			$built[] = $custom;
		}

		$output = $prefix . implode( "\n", $built ) . $suffix;
		$parsed = parse_blocks( $output );
		if ( empty( $parsed[0]['blockName'] ) || $parsed[0]['blockName'] !== $templates['faq']['name'] ) {
			return new \WP_Error( 'marr_faq_invalid_after_build', '生成後のFAQブロックを検証できません。' );
		}
		return $output;
	}

	public static function build_balloon( $text ) {
		$templates = self::get();
		if ( empty( $templates['balloon']['raw'] ) ) {
			return new \WP_Error( 'marr_no_balloon_template', 'サイトで使用する吹き出しテンプレートがありません。' );
		}
		$inline = Content::sanitize_inline( $text, array() );
		if ( is_wp_error( $inline ) || $inline === '' ) {
			return new \WP_Error( 'marr_invalid_balloon', '吹き出し本文が空です。' );
		}

		$raw = preg_replace_callback(
			'~(<!--\s+wp:paragraph\b.*?-->\s*<p[^>]*>).*?(</p>\s*<!--\s+/wp:paragraph\s+-->)~isu',
			static function ( $match ) use ( $inline ) {
				return $match[1] . $inline . $match[2];
			},
			$templates['balloon']['raw'],
			1,
			$count
		);
		if ( $count < 1 ) {
			$raw = preg_replace_callback(
				'~(<p(?:\s[^>]*)?>).*?(</p>)~isu',
				static function ( $match ) use ( $inline ) {
					return $match[1] . $inline . $match[2];
				},
				$templates['balloon']['raw'],
				1,
				$count
			);
		}
		if ( $count < 1 ) {
			return new \WP_Error( 'marr_balloon_schema_unknown', '吹き出し本文を安全に差し替えられません。' );
		}
		$parsed = parse_blocks( $raw );
		if ( empty( $parsed[0]['blockName'] ) || $parsed[0]['blockName'] !== $templates['balloon']['name'] ) {
			return new \WP_Error( 'marr_balloon_invalid_after_build', '生成後の吹き出しブロックを検証できません。' );
		}
		return $raw;
	}

	public static function faq_card() {
		$templates = self::get();
		return ! empty( $templates['faq_card']['raw'] ) ? $templates['faq_card']['raw'] : new \WP_Error( 'marr_no_faq_card', 'FAQ案内カードのテンプレートがありません。' );
	}

	public static function build_source_card( $url, $title ) {
		$templates = self::get();
		if ( empty( $templates['source_card']['raw'] ) ) {
			return new \WP_Error( 'marr_no_source_card', '参考リンクカードのテンプレートがありません。' );
		}
		$template = $templates['source_card'];
		$old_url  = isset( $template['sample_url'] ) ? $template['sample_url'] : '';
		$old_title= isset( $template['sample_title'] ) ? $template['sample_title'] : '';
		if ( $old_url === '' ) {
			return new \WP_Error( 'marr_source_card_schema', '参考リンクカードの元URLが不明です。' );
		}

		$raw = str_replace(
			array( $old_url, esc_url( $old_url ), esc_attr( $old_url ) ),
			array( $url, esc_url( $url ), esc_attr( $url ) ),
			$template['raw']
		);
		if ( $old_title !== '' ) {
			$raw = str_replace(
				array( $old_title, esc_html( $old_title ), esc_attr( $old_title ) ),
				array( wp_strip_all_tags( $title ), esc_html( $title ), esc_attr( $title ) ),
				$raw
			);
		}
		if ( false === strpos( html_entity_decode( $raw, ENT_QUOTES, 'UTF-8' ), $url ) ) {
			return new \WP_Error( 'marr_source_card_replace_failed', '参考リンクカードのURLを差し替えられません。' );
		}
		$parsed = parse_blocks( $raw );
		if ( empty( $parsed[0]['blockName'] ) || $parsed[0]['blockName'] !== $template['name'] ) {
			return new \WP_Error( 'marr_source_card_invalid', '生成後の参考リンクカードを検証できません。' );
		}
		return $raw;
	}

	private static function flatten( array $blocks ) {
		$out = array();
		foreach ( $blocks as $block ) {
			$out[] = $block;
			if ( ! empty( $block['innerBlocks'] ) ) {
				$out = array_merge( $out, self::flatten( $block['innerBlocks'] ) );
			}
		}
		return $out;
	}

	private static function is_faq_parent( $name, array $block ) {
		return false !== stripos( $name, 'faq' ) && false === stripos( $name, 'faq-item' ) && ! empty( $block['innerBlocks'] );
	}

	private static function looks_like_card( $name ) {
		return 0 !== strpos( $name, 'core/' ) && ( false !== stripos( $name, 'link' ) || false !== stripos( $name, 'card' ) || false !== stripos( $name, 'post' ) );
	}

	private static function first_external_url( $raw ) {
		if ( ! preg_match_all( '~https?://[^\s"\'<>]+~iu', html_entity_decode( (string) $raw, ENT_QUOTES, 'UTF-8' ), $matches ) ) {
			return '';
		}
		foreach ( $matches[0] as $url ) {
			$url  = rtrim( $url, '.,;:)]}' );
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( $host && ! Settings::host_matches_site( $host, true ) ) {
				return esc_url_raw( $url );
			}
		}
		return '';
	}

	private static function record( $post_id, $name, $raw ) {
		return array(
			'post_id' => (int) $post_id,
			'name'    => (string) $name,
			'raw'     => (string) $raw,
			'hash'    => hash( 'sha256', (string) $raw ),
		);
	}

	private static function valid_record( array $record ) {
		if ( empty( $record['raw'] ) || empty( $record['name'] ) ) {
			return false;
		}
		$blocks = parse_blocks( $record['raw'] );
		return ! empty( $blocks[0]['blockName'] ) && $blocks[0]['blockName'] === $record['name'];
	}
}
