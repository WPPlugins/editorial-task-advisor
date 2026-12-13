<?php
namespace MARR;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Separates administration UI locale from the language of content MARR writes. */
final class Language_Context {
	const VERSION = 'language-context-v4';

	/**
	 * @param array $task Optional task hints: task_type, source_title, source_text.
	 */
	public static function snapshot( array $task = array() ) {
		$ui_locale = function_exists( 'get_user_locale' ) ? (string) get_user_locale() : ( function_exists( 'determine_locale' ) ? (string) determine_locale() : (string) get_locale() );
		$site_locale = function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US';
		$task_type_raw = (string) ( $task['task_type'] ?? 'generic' );
		$task_type = function_exists( 'sanitize_key' ) ? sanitize_key( $task_type_raw ) : strtolower( preg_replace( '/[^a-z0-9_-]/i', '', $task_type_raw ) );
		$raw_mode = class_exists( __NAMESPACE__ . '\\Settings' ) ? (string) Settings::get( 'content_language_mode', 'auto' ) : 'auto';
		$mode = class_exists( __NAMESPACE__ . '\\Language_Registry' ) ? Language_Registry::normalize_mode( $raw_mode ) : 'auto';
		$custom = class_exists( __NAMESPACE__ . '\\Settings' ) ? (string) Settings::get( 'content_language_custom', '' ) : '';

		$site_entry = class_exists( __NAMESPACE__ . '\\Language_Registry' ) ? Language_Registry::entry_from_locale( $site_locale ) : array( 'key'=>'en', 'tag'=>'en', 'english_name'=>'English', 'locale'=>'en_US', 'rtl'=>false );
		$site_tag = (string) ( $site_entry['tag'] ?? 'en' );
		$output_strategy = 'site_language';
		$output_tag = $site_tag;
		$output_entry = $site_entry;
		$source_hint = '';

		if ( 'auto' === $mode ) {
			if ( 'rewrite' === $task_type ) {
				$output_strategy = 'preserve_source_language';
				$source_hint = self::detect_script_language( (string) ( $task['source_title'] ?? '' ) . "\n" . (string) ( $task['source_text'] ?? '' ) );
				$output_tag = '' !== $source_hint ? $source_hint : 'und';
				$output_entry = '' !== $source_hint && class_exists( __NAMESPACE__ . '\\Language_Registry' ) ? Language_Registry::entry_from_locale( $source_hint ) : array();
			} elseif ( 'new_article' === $task_type ) {
				// The human-entered title is the strongest language signal. Site locale
				// remains the deterministic fallback for short/ambiguous titles.
				$output_strategy = 'title_language_or_site_language';
				$title_hint = self::detect_script_language( (string) ( $task['source_title'] ?? '' ) );
				if ( '' !== $title_hint ) {
					$output_tag = $title_hint;
					$output_entry = class_exists( __NAMESPACE__ . '\\Language_Registry' ) ? Language_Registry::entry_from_locale( $title_hint ) : $site_entry;
				}
			}
		} else {
			$output_strategy = 'explicit_language';
			$explicit = 'custom' === $mode && class_exists( __NAMESPACE__ . '\\Language_Registry' ) ? Language_Registry::normalize_custom( $custom ) : Language_Registry::canonical_tag( $mode );
			if ( '' === $explicit ) { $explicit = $site_tag; }
			$output_tag = $explicit;
			$output_entry = class_exists( __NAMESPACE__ . '\\Language_Registry' ) ? Language_Registry::entry_from_locale( $explicit ) : $site_entry;
		}

		$filtered_content = (string) apply_filters( 'marr_content_language', $output_tag );
		if ( 'und' !== $filtered_content ) {
			$filtered_tag = self::canonical_tag( $filtered_content );
			if ( '' !== $filtered_tag ) {
				$output_tag = $filtered_tag;
				$output_entry = Language_Registry::entry_from_locale( $filtered_tag );
			}
		}
		$filtered_output = (string) apply_filters( 'marr_output_locale', $output_tag );
		if ( 'und' === $filtered_output ) {
			$output_tag = 'und';
		} else {
			$filtered_tag = self::canonical_tag( $filtered_output );
			if ( '' !== $filtered_tag ) {
				$output_tag = $filtered_tag;
				$output_entry = Language_Registry::entry_from_locale( $filtered_tag );
			}
		}

		$research_seed = array();
		if ( 'und' !== $output_tag ) { $research_seed[] = $output_tag; }
		$research_seed[] = $site_tag;
		$research_seed[] = 'en';
		$research_languages = (array) apply_filters( 'marr_research_languages', array_values( array_unique( array_filter( $research_seed ) ) ) );
		$research_languages = array_values( array_unique( array_filter( array_map( array( __CLASS__, 'canonical_tag' ), $research_languages ) ) ) );

		if ( 'preserve_source_language' === $output_strategy ) {
			$output_name = '' !== $source_hint ? (string) ( $output_entry['english_name'] ?? $source_hint ) : 'Same language as the source article';
		} else {
			$output_name = (string) ( $output_entry['english_name'] ?? $output_tag );
		}

		return array(
			'registry_version' => Language_Registry::VERSION,
			'context_version' => self::VERSION,
			'ui_locale' => $ui_locale,
			'site_locale' => $site_locale,
			'task_type' => $task_type,
			'content_language_mode' => $mode,
			'content_language' => 'und' === $output_tag ? 'source' : strtolower( $output_tag ),
			'content_language_name' => $output_name,
			'output_strategy' => $output_strategy,
			'source_language_hint' => $source_hint,
			'research_languages' => $research_languages,
			'output_locale' => $output_tag,
			'output_language_name' => $output_name,
			'rtl' => ! empty( $output_entry['rtl'] ),
		);
	}

	public static function canonical_tag( $locale ) {
		if ( 'und' === strtolower( trim( (string) $locale ) ) ) { return 'und'; }
		return class_exists( __NAMESPACE__ . '\\Language_Registry' ) ? Language_Registry::canonical_tag( $locale ) : self::canonical_tag_without_registry( $locale );
	}

	/** Pure single-article override. Only an independently validated fresh approval may use it. */
	public static function approved_task_language( array $snapshot, $language ) {
		if ( ! in_array( $language, array( 'ja', 'en' ), true ) ) { return new \WP_Error( 'marr_owned_language', '今回の記事で承認した言語を確認できません。' ); }
		$entry = Language_Registry::entry_from_locale( $language );
		$snapshot['content_language'] = $language;
		$snapshot['content_language_name'] = (string) ( $entry['english_name'] ?? $language );
		$snapshot['output_strategy'] = 'explicit_language';
		$snapshot['output_locale'] = $language;
		$snapshot['output_language_name'] = (string) ( $entry['english_name'] ?? $language );
		$snapshot['rtl'] = false;
		$snapshot['approved_task_language'] = $language;
		$snapshot['language_scope'] = 'one_explicit_private_evaluation_article_only_not_site_translation_or_multilingual_default';
		return $snapshot;
	}

	/** Backward-compatible helper retained for callers/tests that need a base language. */
	public static function language_tag( $locale ) {
		$tag = self::canonical_tag_without_registry( $locale );
		if ( '' === $tag ) { return 'en'; }
		$parts = explode( '-', $tag );
		return strtolower( (string) $parts[0] );
	}

	/** Conservative local hinting for scripts that uniquely identify a language family. */
	private static function detect_script_language( $text ) {
		$text = (string) $text;
		if ( '' === trim( $text ) ) { return ''; }
		if ( preg_match( '/[ぁ-ゖァ-ヺ]/u', $text ) ) { return 'ja'; }
		if ( preg_match( '/[가-힣]/u', $text ) ) { return 'ko'; }
		if ( preg_match( '/[ก-๙]/u', $text ) ) { return 'th'; }
		if ( preg_match( '/[֐-׿]/u', $text ) ) { return 'he'; }
		if ( preg_match( '/[؀-ۿ]/u', $text ) ) { return 'ar'; }
		if ( preg_match( '/[ऀ-ॿ]/u', $text ) ) { return 'hi'; }
		if ( preg_match( '/[一-龯]/u', $text ) ) { return ''; } // Chinese/Japanese ambiguity: let the model/site context decide.
		return '';
	}

	private static function canonical_tag_without_registry( $locale ) {
		$locale = trim( str_replace( '_', '-', (string) $locale ) );
		if ( '' === $locale ) { return 'en'; }
		$parts = array_values( array_filter( explode( '-', $locale ), 'strlen' ) );
		if ( empty( $parts ) ) { return 'en'; }
		$parts[0] = strtolower( (string) $parts[0] );
		for ( $i=1; $i<count($parts); $i++ ) { $parts[$i] = 2 === strlen((string)$parts[$i]) ? strtoupper((string)$parts[$i]) : (string)$parts[$i]; }
		return implode( '-', $parts );
	}
}
