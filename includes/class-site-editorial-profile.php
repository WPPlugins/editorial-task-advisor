<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only editorial profile built from the site's current published corpus.
 *
 * Every published post is scanned locally on each call. Full article bodies stay
 * in the local MARR corpus; the AI context receives aggregate style/structure
 * signals plus a small deterministic set of representative excerpts. This keeps
 * the whole-site view while avoiding sending every full article to the model.
 */
final class Site_Editorial_Profile {
	const CONTRACT_VERSION = 'site-editorial-profile-v1';

	public static function build( $exclude_post_id = 0, $sample_limit = 8 ) {
		$records = Corpus::active_records( 'post' );
		if ( ! is_array( $records ) || empty( $records ) ) {
			$records = Corpus::active_records();
		}
		if ( ! is_array( $records ) || empty( $records ) ) {
			return new \WP_Error( 'marr_site_editorial_profile_empty', 'サイトの公開記事を確認できないため、文体・構成の参考情報を作れません。' );
		}

		$exclude_post_id = max( 0, (int) $exclude_post_id );
		$sample_limit = max( 1, min( 12, (int) $sample_limit ) );
		$lengths = array();
		$heading_counts = array( 2 => 0, 3 => 0, 4 => 0 );
		$heading_labels = array();
		$article_heading_counts = array();
		$polite = 0;
		$plain_endings = 0;
		$first_person = array( '私' => 0, '僕' => 0, '当サイト' => 0, '当社' => 0, 'I' => 0, 'we' => 0 );
		$reader_terms = array( 'あなた' => 0, '読者' => 0, 'ユーザー' => 0, 'you' => 0, 'reader' => 0 );
		$self_reference_terms = array( 'この記事' => 0, '本記事' => 0, '当記事' => 0, '本稿' => 0, 'this article' => 0, 'this guide' => 0 );
		$list_articles = 0;
		$quote_articles = 0;
		$faq_articles = 0;
		$intro_articles = 0;
		$summary_articles = 0;
		$balloon_articles = 0;
		$eligible_samples = array();

		foreach ( $records as $row ) {
			$plain_text = (string) ( $row['plain_text'] ?? '' );
			$body_html = (string) ( $row['body_html'] ?? '' );
			$length = self::length( $plain_text );
			$lengths[] = $length;

			$headings = json_decode( (string) ( $row['headings_json'] ?? '' ), true );
			$headings = is_array( $headings ) ? $headings : array();
			$article_heading_counts[] = count( $headings );
			foreach ( $headings as $heading ) {
				if ( ! is_array( $heading ) ) {
					continue;
				}
				$level = (int) ( $heading['level'] ?? 0 );
				$text = trim( (string) ( $heading['text'] ?? '' ) );
				if ( isset( $heading_counts[ $level ] ) ) {
					++$heading_counts[ $level ];
				}
				if ( '' !== $text ) {
					$key = self::lower( preg_replace( '/\s+/u', ' ', $text ) );
					$heading_labels[ $key ] = isset( $heading_labels[ $key ] ) ? $heading_labels[ $key ] + 1 : 1;
				}
			}

			$polite += preg_match_all( '/(?:です|ます|でした|ました|ません)(?:。|！|!|？|\?|$)/u', $plain_text, $unused );
			$plain_endings += preg_match_all( '/(?:だ|である|だった|ではない)(?:。|！|!|？|\?|$)/u', $plain_text, $unused );
			foreach ( $first_person as $term => $count ) {
				$first_person[ $term ] += self::count_profile_term( $plain_text, $term );
			}
			foreach ( $reader_terms as $term => $count ) {
				$reader_terms[ $term ] += self::count_profile_term( $plain_text, $term );
			}
			foreach ( $self_reference_terms as $term => $count ) {
				$self_reference_terms[ $term ] += self::count_profile_term( $plain_text, $term );
			}

			if ( preg_match( '/<!--\s*wp:list\b|<ul\b|<ol\b/iu', $body_html ) ) { ++$list_articles; }
			if ( preg_match( '/<!--\s*wp:quote\b|<blockquote\b/iu', $body_html ) ) { ++$quote_articles; }
			if ( preg_match( '/(?:swell|loos)[^\n>]*(?:balloon|speech)|wp:.*balloon/iu', $body_html ) ) { ++$balloon_articles; }
			if ( self::has_heading_match( $headings, '/FAQ|よくある質問/u' ) ) { ++$faq_articles; }
			if ( self::has_heading_match( $headings, '/^(?:はじめに|導入|序章)$/u' ) ) { ++$intro_articles; }
			if ( self::has_heading_match( $headings, '/(?:まとめ|結論|おわり|最後に)/u' ) ) { ++$summary_articles; }

			if ( $exclude_post_id > 0 && (int) ( $row['post_id'] ?? 0 ) === $exclude_post_id ) {
				continue;
			}
			$eligible_samples[] = $row;
		}

		sort( $lengths, SORT_NUMERIC );
		sort( $article_heading_counts, SORT_NUMERIC );
		arsort( $heading_labels, SORT_NUMERIC );
		$common_headings = array();
		foreach ( array_slice( $heading_labels, 0, 12, true ) as $label => $count ) {
			$common_headings[] = array( 'heading' => (string) $label, 'articles_or_occurrences' => (int) $count );
		}

		$samples = array();
		foreach ( self::representative_indices( count( $eligible_samples ), $sample_limit ) as $index ) {
			$row = $eligible_samples[ $index ];
			$sample_headings = json_decode( (string) ( $row['headings_json'] ?? '' ), true );
			$sample_headings = is_array( $sample_headings ) ? $sample_headings : array();
			$sample_text = trim( (string) ( $row['plain_text'] ?? '' ) );
			$samples[] = array(
				'post_id' => (int) ( $row['post_id'] ?? 0 ),
				'title' => (string) ( $row['title'] ?? '' ),
				'headings' => array_slice( $sample_headings, 0, 18 ),
				'opening_excerpt' => self::substr( $sample_text, 0, 900 ),
				'closing_excerpt' => self::substr( $sample_text, max( 0, self::length( $sample_text ) - 500 ), 500 ),
			);
		}

		$count = count( $records );
		$polite_total = $polite + $plain_endings;
		$status = Corpus::status();
		$administrator_rules = trim( (string) Settings::get( 'custom_editorial_rules', '' ) );
		$cover_rules = trim( (string) Settings::get( 'custom_cover_rules', '' ) );
		return array(
			'contract' => self::CONTRACT_VERSION,
			'site_name' => class_exists( Site_Profile::class ) ? Site_Profile::brand_name() : (string) get_bloginfo( 'name' ),
			'site_language' => class_exists( Site_Profile::class ) ? Site_Profile::locale() : ( function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US' ),
			'site_language_tag' => class_exists( Site_Profile::class ) ? Site_Profile::language_tag() : ( function_exists( 'get_locale' ) ? str_replace( '_', '-', (string) get_locale() ) : 'en-US' ),
			'captured_at' => DB::now_mysql(),
			'corpus_version' => (string) ( $status['version'] ?? '' ),
			'source_signature' => (string) ( $status['source_signature'] ?? '' ),
			'all_published_articles_scanned_locally' => true,
			'analyzed_article_count' => $count,
			'full_bodies_sent_to_ai' => false,
			'representative_sample_count' => count( $samples ),
			'administrator_rules' => $administrator_rules,
			'administrator_rules_present' => '' !== $administrator_rules,
			'profile_semantics' => array( 'declared_rules_priority'=>'operator_over_observed', 'observed_site_trends_are_policy'=>false, 'declared_rules_are_ai_rewritten'=>false ),
			'content_rules' => class_exists( __NAMESPACE__ . '\\Content_Rules' ) ? Content_Rules::prompt_context() : array(),
			'cover_rules' => $cover_rules,
			'cover_rules_present' => '' !== $cover_rules,
			'length' => array(
				'average_characters' => $count > 0 ? (int) round( array_sum( $lengths ) / $count ) : 0,
				'median_characters' => self::median( $lengths ),
			),
			'structure' => array(
				'average_headings_per_article' => $count > 0 ? round( array_sum( $article_heading_counts ) / $count, 2 ) : 0,
				'heading_level_counts' => $heading_counts,
				'articles_using_lists' => $list_articles,
				'articles_using_quotes' => $quote_articles,
				'articles_using_faq' => $faq_articles,
				'articles_using_intro_heading' => $intro_articles,
				'articles_using_summary_heading' => $summary_articles,
				'articles_using_balloon_blocks' => $balloon_articles,
				'common_headings' => $common_headings,
			),
			'voice' => array(
				'polite_sentence_endings' => $polite,
				'plain_sentence_endings' => $plain_endings,
				'polite_ratio' => $polite_total > 0 ? round( $polite / $polite_total, 4 ) : null,
				'first_person_terms' => $first_person,
				'reader_address_terms' => $reader_terms,
				'self_reference_terms' => $self_reference_terms,
			),
			'representative_samples' => $samples,
			'usage_instruction' => '全公開記事をローカルで確認して作った文体・構成プロフィールです。語調、一人称、読者への呼びかけ、記事自体の呼び方、見出し構成、記事長、リスト等の傾向を参考にし、代表サンプルの文章はコピーしないでください。administrator_rulesが空でなければ、文体・構成に関しては公開記事から観測した傾向より運営者の明示方針を優先してください。観測した傾向は現在の実態であり、運営者の意図そのものではありません。content_rulesがあれば、FAQ・調査情報源・読者へ表示する参考リンク・内部リンク・カバーのサイトルールとして扱い、調査に使う情報源と読者に表示する参考リンクを同一視しないでください。cover_rulesが空でなければ、カバー画像の構図・雰囲気・色・象徴物等はその明示ルールを優先してください。ただし安全・権限・情報源・予算等のシステム条件は上書きしません。',
		);
	}

	private static function representative_indices( $count, $limit ) {
		$count = max( 0, (int) $count );
		$limit = max( 1, min( (int) $limit, $count ) );
		if ( 0 === $count ) { return array(); }
		if ( 1 === $limit ) { return array( 0 ); }
		$out = array();
		for ( $i = 0; $i < $limit; ++$i ) {
			$index = (int) round( $i * ( $count - 1 ) / ( $limit - 1 ) );
			$out[ $index ] = $index;
		}
		ksort( $out, SORT_NUMERIC );
		return array_values( $out );
	}

	/** Optional fresh-policy style evidence; the default build() and its samples are unchanged. */
	public static function matched_owned_samples( $title, $language, $genre, $reader ) {
		if ( ! in_array( $language, array( 'ja', 'en' ), true ) || ! in_array( $genre, array( 'procedure', 'explanation' ), true ) || ! is_string( $title ) || ! is_string( $reader ) ) { return new \WP_Error( 'marr_owned_style_input', '今回の記事の文体資料を選択できません。' ); }
		$rows = Corpus::active_records( 'post' );
		if ( ! is_array( $rows ) ) { return new \WP_Error( 'marr_owned_style_corpus', '公開記事の文体資料を読み取れません。' ); }
		$ranked = array();
		foreach ( $rows as $row ) {
			$text = $row['plain_text'] ?? null;
			if ( ! is_string( $text ) || strlen( $text ) < 200 || 1 !== preg_match( '//u', $text ) || ( $row['status'] ?? null ) !== 'publish' ) { continue; }
			$kana = preg_match_all( '/[ぁ-ゖァ-ヺ]/u', $text, $unused );
			$latin = preg_match_all( '/[A-Za-z]/', $text, $unused );
			// Conservative script qualification, not author identity or semantic language certification.
			$qualified = 'ja' === $language ? $kana >= 20 : ( 0 === $kana && $latin >= 200 && ! preg_match( '/[一-龯가-힣]/u', $text ) );
			if ( ! $qualified ) { continue; }
			$score = Corpus::new_title_similarity( $title, (string) ( $row['title'] ?? '' ), '' );
			$reader_score = Corpus::new_title_similarity( $reader, (string) ( $row['title'] ?? '' ), '' );
			$has_steps = 1 === preg_match( '/<ol\b|"ordered"\s*:\s*true|<!--\s*wp:list[^>]*ordered/iu', (string) ( $row['body_html'] ?? '' ) );
			if ( $score <= 0 && $reader_score <= 0 ) { continue; }
			$ranked[] = array( 'row'=>$row, 'score'=>$score+$reader_score*0.25+( ( 'procedure' === $genre ) === $has_steps ? 0.05 : 0 ) );
		}
		usort( $ranked, static function ( $a, $b ) { return abs( $a['score']-$b['score'] ) < 0.000001 ? (int)$a['row']['post_id']<=>(int)$b['row']['post_id'] : ( $a['score']>$b['score'] ? -1 : 1 ); } );
		$out = array();
		foreach ( array_slice( $ranked, 0, 2 ) as $item ) {
			$row = $item['row']; $full = $row['plain_text'];
			$excerpt = self::substr( $full, 0, 220 );
			$out[] = array( 'post_id'=>(int)$row['post_id'], 'url'=>(string)($row['url']??''), 'language'=>$language, 'language_basis'=>'conservative_script_qualification_not_identity_proof', 'rights_basis'=>'current_owned_published_corpus', 'full_text_sha256'=>hash('sha256',$full), 'start_byte'=>0, 'end_byte'=>strlen($excerpt), 'text'=>$excerpt, 'text_sha256'=>hash('sha256',$excerpt), 'selection_basis'=>'bounded_title_reader_lexical_and_list_genre_proxy_not_semantic_proof' );
		}
		return $out;
	}

	private static function has_heading_match( array $headings, $pattern ) {
		foreach ( $headings as $heading ) {
			if ( is_array( $heading ) && preg_match( $pattern, (string) ( $heading['text'] ?? '' ) ) ) {
				return true;
			}
		}
		return false;
	}

	private static function count_profile_term( $haystack, $needle ) {
		$haystack = (string) $haystack;
		$needle = trim( (string) $needle );
		if ( '' === $needle ) {
			return 0;
		}

		// ASCII profile terms are words/phrases, not arbitrary byte substrings.
		// This prevents a standalone first-person "I" from being counted inside
		// words such as "AI" or "API", while still matching "I'm" and "we're".
		if ( preg_match( '/^[\x20-\x7E]+$/', $needle ) && preg_match( '/[A-Za-z0-9]/', $needle ) ) {
			$pattern = '/(?<![\p{L}\p{N}_])' . preg_quote( $needle, '/' ) . '(?![\p{L}\p{N}_])/iu';
			$count = preg_match_all( $pattern, $haystack, $unused );
			return false === $count ? 0 : (int) $count;
		}

		return self::count_text( $haystack, $needle );
	}

	private static function count_text( $haystack, $needle ) {
		if ( function_exists( 'mb_substr_count' ) ) {
			return (int) mb_substr_count( (string) $haystack, (string) $needle, 'UTF-8' );
		}
		return (int) substr_count( (string) $haystack, (string) $needle );
	}

	private static function length( $value ) {
		return function_exists( 'mb_strlen' ) ? (int) mb_strlen( (string) $value, 'UTF-8' ) : (int) strlen( (string) $value );
	}

	private static function substr( $value, $start, $length ) {
		return function_exists( 'mb_substr' ) ? (string) mb_substr( (string) $value, (int) $start, (int) $length, 'UTF-8' ) : (string) substr( (string) $value, (int) $start, (int) $length );
	}

	private static function lower( $value ) {
		return function_exists( 'mb_strtolower' ) ? (string) mb_strtolower( (string) $value, 'UTF-8' ) : strtolower( (string) $value );
	}

	private static function median( array $values ) {
		$count = count( $values );
		if ( 0 === $count ) { return 0; }
		$middle = (int) floor( $count / 2 );
		return $count % 2 ? (int) $values[ $middle ] : (int) round( ( (int) $values[ $middle - 1 ] + (int) $values[ $middle ] ) / 2 );
	}
}
