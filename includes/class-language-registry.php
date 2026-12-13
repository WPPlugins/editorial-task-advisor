<?php
namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Canonical registry for article-output languages.
 *
 * MARR does not impose a finite language allowlist. The built-ins are merely
 * convenient presets; installed WordPress locales and any valid BCP 47-style
 * language tag can be used without adding a new Settings/Admin/OpenAI branch.
 */
final class Language_Registry {
	const VERSION = 'language-registry-v2';

	/** Common presets shown even when the corresponding WordPress pack is absent. */
	private static function builtins() {
		return array(
			'ja'    => array( 'label'=>'日本語',             'english_name'=>'Japanese',              'locale'=>'ja_JP', 'tag'=>'ja',    'rtl'=>false ),
			'en'    => array( 'label'=>'English',            'english_name'=>'English',               'locale'=>'en_US', 'tag'=>'en',    'rtl'=>false ),
			'es'    => array( 'label'=>'Español',            'english_name'=>'Spanish',               'locale'=>'es_ES', 'tag'=>'es',    'rtl'=>false ),
			'de'    => array( 'label'=>'Deutsch',            'english_name'=>'German',                'locale'=>'de_DE', 'tag'=>'de',    'rtl'=>false ),
			'fr'    => array( 'label'=>'Français',           'english_name'=>'French',                'locale'=>'fr_FR', 'tag'=>'fr',    'rtl'=>false ),
			'it'    => array( 'label'=>'Italiano',           'english_name'=>'Italian',               'locale'=>'it_IT', 'tag'=>'it',    'rtl'=>false ),
			'pt-br' => array( 'label'=>'Português (Brasil)', 'english_name'=>'Portuguese (Brazil)',   'locale'=>'pt_BR', 'tag'=>'pt-BR', 'rtl'=>false ),
			'ko'    => array( 'label'=>'한국어',              'english_name'=>'Korean',                'locale'=>'ko_KR', 'tag'=>'ko',    'rtl'=>false ),
			'zh-cn' => array( 'label'=>'简体中文',            'english_name'=>'Chinese (Simplified)',  'locale'=>'zh_CN', 'tag'=>'zh-CN', 'rtl'=>false ),
			'zh-tw' => array( 'label'=>'繁體中文',            'english_name'=>'Chinese (Traditional)', 'locale'=>'zh_TW', 'tag'=>'zh-TW', 'rtl'=>false ),
			'nl'    => array( 'label'=>'Nederlands',         'english_name'=>'Dutch',                 'locale'=>'nl_NL', 'tag'=>'nl',    'rtl'=>false ),
			'pl'    => array( 'label'=>'Polski',             'english_name'=>'Polish',                'locale'=>'pl_PL', 'tag'=>'pl',    'rtl'=>false ),
			'id'    => array( 'label'=>'Bahasa Indonesia',   'english_name'=>'Indonesian',            'locale'=>'id_ID', 'tag'=>'id',    'rtl'=>false ),
			'th'    => array( 'label'=>'ไทย',                'english_name'=>'Thai',                  'locale'=>'th',    'tag'=>'th',    'rtl'=>false ),
			'vi'    => array( 'label'=>'Tiếng Việt',         'english_name'=>'Vietnamese',            'locale'=>'vi',    'tag'=>'vi',    'rtl'=>false ),
		);
	}

	public static function all() {
		$languages = self::builtins();
		// Backward-compatible extension point from 0.9.11. It now extends common
		// presets rather than defining the complete set of possible languages.
		if ( function_exists( 'apply_filters' ) ) {
			$languages = apply_filters( 'marr_supported_content_languages', $languages );
			$languages = apply_filters( 'marr_common_content_languages', $languages );
		}
		if ( ! is_array( $languages ) ) { $languages = self::builtins(); }

		$out = array();
		foreach ( $languages as $key => $row ) {
			$key = self::sanitize_key( $key );
			if ( '' === $key || in_array( $key, array( 'auto', 'custom' ), true ) || ! is_array( $row ) ) { continue; }
			$tag = self::normalize_tag( (string) ( $row['tag'] ?? $key ) );
			$locale = trim( (string) ( $row['locale'] ?? str_replace( '-', '_', $tag ) ) );
			$label = trim( (string) ( $row['label'] ?? $tag ) );
			$english_name = trim( (string) ( $row['english_name'] ?? $label ) );
			if ( '' === $tag || '' === $label ) { continue; }
			$out[ $key ] = array(
				'key' => $key,
				'label' => $label,
				'english_name' => '' !== $english_name ? $english_name : $tag,
				'locale' => $locale,
				'tag' => $tag,
				'rtl' => array_key_exists( 'rtl', $row ) ? ! empty( $row['rtl'] ) : self::is_rtl_tag( $tag ),
			);
		}

		foreach ( self::wordpress_locales() as $locale ) {
			$tag = self::normalize_tag( $locale );
			if ( '' === $tag || self::key_from_locale_in( $locale, $out ) !== '' ) { continue; }
			$key = self::sanitize_key( $tag );
			if ( '' === $key || isset( $out[ $key ] ) ) { continue; }
			$label = self::native_label( $locale, $tag );
			$out[ $key ] = array(
				'key' => $key,
				'label' => $label,
				'english_name' => self::english_label( $locale, $tag ),
				'locale' => str_replace( '-', '_', $tag ),
				'tag' => $tag,
				'rtl' => self::is_rtl_tag( $tag ),
			);
		}
		return $out;
	}

	public static function keys() { return array_keys( self::all() ); }

	public static function entry( $value ) {
		$value = trim( (string) $value );
		$key = self::sanitize_key( $value );
		$all = self::all();
		if ( isset( $all[ $key ] ) ) { return $all[ $key ]; }
		$match = self::key_from_locale_in( $value, $all );
		if ( '' !== $match && isset( $all[ $match ] ) ) { return $all[ $match ]; }
		$tag = self::normalize_tag( $value );
		return '' !== $tag ? self::dynamic_entry( $tag ) : array();
	}

	/**
	 * Normalize stored UI mode. Any valid language tag is accepted; no finite
	 * MARR language list is used as an allowlist.
	 */
	public static function normalize_mode( $mode ) {
		$raw = trim( (string) $mode );
		$key = self::sanitize_key( $raw );
		if ( 'auto' === $key ) { return 'auto'; }
		if ( 'custom' === $key ) { return 'custom'; }
		$all = self::all();
		if ( isset( $all[ $key ] ) ) { return $key; }
		$tag = self::normalize_tag( $raw );
		return '' !== $tag ? $tag : 'auto';
	}

	public static function normalize_custom( $value ) {
		return self::normalize_tag( $value );
	}

	/** Exact lookup only: regional/script variants must never collapse to base. */
	public static function key_from_locale( $locale ) {
		return self::key_from_locale_in( $locale, self::all() );
	}

	private static function key_from_locale_in( $locale, array $all ) {
		$needle_tag = strtolower( self::normalize_tag( $locale ) );
		$needle_locale = strtolower( str_replace( '-', '_', trim( (string) $locale ) ) );
		$needle_key = self::sanitize_key( $locale );
		foreach ( $all as $key => $row ) {
			if ( $needle_key === $key || ( '' !== $needle_tag && $needle_tag === strtolower( (string) ( $row['tag'] ?? '' ) ) ) || $needle_locale === strtolower( (string) ( $row['locale'] ?? '' ) ) ) {
				return $key;
			}
		}
		return '';
	}

	public static function entry_from_locale( $locale ) {
		$key = self::key_from_locale( $locale );
		if ( '' !== $key ) { return self::entry( $key ); }
		$tag = self::normalize_tag( $locale );
		return '' !== $tag ? self::dynamic_entry( $tag ) : self::entry( 'en' );
	}

	public static function selector_options( $current_mode = '' ) {
		$auto = function_exists( '__' ) ? __( '自動（新規記事は入力・サイト言語、リライトは元記事の言語）', 'editorial-task-advisor' ) : '自動（新規記事は入力・サイト言語、リライトは元記事の言語）';
		$custom = function_exists( '__' ) ? __( 'その他の言語を指定', 'editorial-task-advisor' ) : 'その他の言語を指定';
		$options = array( 'auto' => $auto );
		foreach ( self::all() as $key => $row ) { $options[ $key ] = (string) $row['label']; }

		$current = self::normalize_mode( $current_mode );
		if ( ! in_array( $current, array( '', 'auto', 'custom' ), true ) && ! isset( $options[ $current ] ) ) {
			$entry = self::entry( $current );
			$options[ $current ] = (string) ( $entry['label'] ?? $current );
		}
		$options['custom'] = $custom;
		return $options;
	}

	public static function canonical_tag( $value ) {
		$value = trim( (string) $value );
		$key = self::key_from_locale( $value );
		if ( '' !== $key ) {
			$row = self::all()[ $key ] ?? array();
			return (string) ( $row['tag'] ?? '' );
		}
		return self::normalize_tag( $value );
	}

	private static function dynamic_entry( $tag ) {
		$tag = self::normalize_tag( $tag );
		if ( '' === $tag ) { return array(); }
		$locale = str_replace( '-', '_', $tag );
		return array(
			'key' => self::sanitize_key( $tag ),
			'label' => self::native_label( $locale, $tag ),
			'english_name' => self::english_label( $locale, $tag ),
			'locale' => $locale,
			'tag' => $tag,
			'rtl' => self::is_rtl_tag( $tag ),
		);
	}

	private static function wordpress_locales() {
		$locales = array();
		if ( function_exists( 'get_locale' ) ) { $locales[] = (string) get_locale(); }
		if ( function_exists( 'get_user_locale' ) ) { $locales[] = (string) get_user_locale(); }
		if ( function_exists( 'get_available_languages' ) ) {
			foreach ( (array) get_available_languages() as $locale ) { $locales[] = (string) $locale; }
		}
		return array_values( array_unique( array_filter( array_map( 'trim', $locales ) ) ) );
	}

	private static function native_label( $locale, $fallback ) {
		if ( function_exists( 'locale_get_display_name' ) ) {
			$label = @locale_get_display_name( str_replace( '-', '_', (string) $locale ), str_replace( '-', '_', (string) $locale ) );
			if ( is_string( $label ) && '' !== trim( $label ) ) { return trim( $label ); }
		}
		return (string) $fallback;
	}

	private static function english_label( $locale, $fallback ) {
		if ( function_exists( 'locale_get_display_name' ) ) {
			$label = @locale_get_display_name( str_replace( '-', '_', (string) $locale ), 'en' );
			if ( is_string( $label ) && '' !== trim( $label ) ) { return trim( $label ); }
		}
		return (string) $fallback;
	}

	private static function is_rtl_tag( $tag ) {
		$base = strtolower( (string) strtok( self::normalize_tag( $tag ), '-' ) );
		return in_array( $base, array( 'ar','arc','ckb','dv','fa','he','khw','ks','ku','ps','sd','ug','ur','yi' ), true );
	}

	private static function sanitize_key( $value ) {
		$value = strtolower( str_replace( '_', '-', trim( (string) $value ) ) );
		return preg_replace( '/[^a-z0-9-]/', '', $value );
	}

	/** Accept practical BCP 47 / WordPress locale forms without enumerating languages. */
	private static function normalize_tag( $value ) {
		$value = trim( str_replace( '_', '-', (string) $value ) );
		if ( '' === $value ) { return ''; }
		$parts = array_values( array_filter( explode( '-', $value ), 'strlen' ) );
		if ( empty( $parts ) ) { return ''; }
		if ( ! preg_match( '/^[A-Za-z]{2,8}$/', (string) $parts[0] ) ) { return ''; }
		$parts[0] = strtolower( (string) $parts[0] );
		for ( $i = 1; $i < count( $parts ); $i++ ) {
			$part = (string) $parts[ $i ];
			if ( ! preg_match( '/^[A-Za-z0-9]{1,8}$/', $part ) ) { return ''; }
			if ( 4 === strlen( $part ) && ctype_alpha( $part ) ) {
				$parts[ $i ] = ucfirst( strtolower( $part ) );
			} elseif ( ( 2 === strlen( $part ) && ctype_alpha( $part ) ) || ( 3 === strlen( $part ) && ctype_digit( $part ) ) ) {
				$parts[ $i ] = strtoupper( $part );
			} else {
				$parts[ $i ] = strtolower( $part );
			}
		}
		return implode( '-', $parts );
	}
}
