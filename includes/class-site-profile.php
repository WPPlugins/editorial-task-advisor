<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Portable site identity and lightweight language/topic signals.
 *
 * Nothing in this class is tied to one domain, hosting company, theme, author,
 * or editorial niche. Site-specific behavior is derived from WordPress state
 * and can be extended through filters without changing MARR Core.
 */
final class Site_Profile {
	const CONTRACT_VERSION = 'site-profile-v1';
	private static $topic_terms = null;
	private static $record_topic_terms = array();

	public static function brand_name() {
		$name = trim( wp_strip_all_tags( (string) get_bloginfo( 'name' ) ) );
		if ( '' !== $name ) {
			return $name;
		}
		$host = Settings::expected_site_host();
		return '' !== $host ? $host : 'WordPress';
	}

	public static function locale() {
		return function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US';
	}

	public static function language_tag() {
		$tag = trim( (string) get_bloginfo( 'language' ) );
		return '' !== $tag ? $tag : str_replace( '_', '-', self::locale() );
	}

	public static function brand_terms() {
		$terms = array( self::brand_name() );
		$host = Settings::expected_site_host();
		if ( '' !== $host ) {
			$terms[] = $host;
			$labels = explode( '.', preg_replace( '/^www\./i', '', $host ) );
			if ( ! empty( $labels[0] ) ) {
				$terms[] = (string) $labels[0];
			}
		}
		$terms = function_exists( 'apply_filters' ) ? apply_filters( 'marr_site_brand_terms', $terms ) : $terms;
		return self::clean_terms( is_array( $terms ) ? $terms : array() );
	}

	/**
	 * Infer vocabulary only from taxonomy assignments in published post records.
	 * Short components of parallel category labels need independent title support;
	 * unused terms and private diagnostic drafts cannot establish a site topic.
	 */
	public static function topic_terms( $limit = 160 ) {
		if ( is_array( self::$topic_terms ) ) {
			return array_slice( self::$topic_terms, 0, max( 1, (int) $limit ) );
		}
		$terms = array();
		$assigned = array();
		$records = Corpus::active_records( 'post' );
		foreach ( is_array( $records ) ? $records : array() as $record ) {
			if ( ! is_array( $record ) || 'publish' !== ( $record['status'] ?? '' ) || 'post' !== ( $record['post_type'] ?? '' ) || (int) ( $record['post_id'] ?? 0 ) <= 0 ) {
				continue;
			}
			foreach ( array( 'categories_json', 'tags_json' ) as $field ) {
				foreach ( self::record_labels( $record, $field ) as $label ) {
					$key = $field . '|' . self::lower( $label );
					if ( ! isset( $assigned[ $key ] ) ) {
						$assigned[ $key ] = array( 'label' => $label, 'field' => $field, 'titles' => array() );
					}
					$assigned[ $key ]['titles'][ (int) $record['post_id'] ] = self::lower( wp_strip_all_tags( (string) ( $record['title'] ?? '' ) ) );
				}
			}
		}
		foreach ( $assigned as $key => $item ) {
			$label_terms = array( $item['label'] );
			if ( 'categories_json' === $item['field'] ) {
				foreach ( self::category_components( $item['label'] ) as $component ) {
					$needle = self::lower( $component );
					$support = 0;
					foreach ( $item['titles'] as $title ) {
						if ( false !== self::strpos( $title, $needle ) && ++$support >= 2 ) {
							$label_terms[] = $component;
							break;
						}
					}
				}
			}
			self::$record_topic_terms[ $key ] = $label_terms;
			$terms = array_merge( $terms, $label_terms );
		}
		$terms = function_exists( 'apply_filters' ) ? apply_filters( 'marr_site_topic_terms', $terms ) : $terms;
		self::$topic_terms = self::clean_terms( is_array( $terms ) ? $terms : array(), 2 );
		return array_slice( self::$topic_terms, 0, max( 1, (int) $limit ) );
	}

	/** Retain category-only link support, using each post's own qualified title. */
	public static function record_topic_terms( array $record ) {
		if ( 'publish' !== ( $record['status'] ?? '' ) || 'post' !== ( $record['post_type'] ?? '' ) ) {
			return array();
		}
		self::topic_terms();
		$terms = array();
		foreach ( array( 'categories_json' ) as $field ) {
			foreach ( self::record_labels( $record, $field ) as $label ) {
				$key = $field . '|' . self::lower( $label );
				if ( isset( self::$record_topic_terms[ $key ] ) ) {
					foreach ( self::$record_topic_terms[ $key ] as $index => $term ) {
						if ( 0 === $index || false !== self::strpos( self::lower( (string) ( $record['title'] ?? '' ) ), self::lower( $term ) ) ) {
							$terms[] = $term;
						}
					}
				}
			}
		}
		return self::clean_terms( $terms, 2 );
	}

	private static function record_labels( array $record, $field ) {
		$labels = json_decode( is_string( $record[ $field ] ?? null ) ? $record[ $field ] : '[]', true );
		$out = array();
		foreach ( is_array( $labels ) ? $labels : array() as $label ) {
			if ( is_string( $label ) ) {
				$label = trim( wp_strip_all_tags( $label ) );
				if ( preg_match_all( '/./us', $label ) >= 2 ) {
					$out[ self::lower( $label ) ] = $label;
				}
			}
		}
		return array_values( $out );
	}

	private static function category_components( $label ) {
		$parts = preg_split( '/(?:\s+(?:and|or)\s+|[・／\/&＆、]|と)/iu', (string) $label );
		if ( ! is_array( $parts ) || count( $parts ) < 2 || count( $parts ) > 4 ) {
			return array();
		}
		foreach ( $parts as &$part ) {
			$part = trim( $part );
			if ( preg_match_all( '/./us', $part ) < 2 || preg_match_all( '/./us', self::compact( $part ) ) < 2 ) {
				return array();
			}
		}
		unset( $part );
		return $parts;
	}

	public static function title_matches_site_topic( $title ) {
		$title = self::lower( (string) $title );
		foreach ( self::topic_terms() as $term ) {
			$needle = self::lower( $term );
			if ( '' !== $needle && false !== self::strpos( $title, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	public static function is_brand_query( $query ) {
		$query = self::compact( $query );
		foreach ( self::brand_terms() as $brand ) {
			$brand = self::compact( $brand );
			if ( '' !== $brand && false !== self::strpos( $query, $brand ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Generic safety/freshness hints. These are deliberately not a complete
	 * multilingual classifier. They are a conservative pre-generation hint and
	 * remain filterable; the generated package must still carry explicit risk
	 * flags and claim-level evidence.
	 */
	public static function risk_groups() {
		$groups = array(
			'legal' => array( '法律','法的','弁護士','裁判','規制','条例','契約','law','legal','lawyer','attorney','court','regulation','statute','contract' ),
			'medical' => array( '医療','病気','治療','診断','薬','医師','健康','うつ','自殺','medical','medicine','disease','diagnosis','treatment','drug','doctor','health','depression','suicide' ),
			'crisis' => array( '自殺','死にたい','希死念慮','暴力','緊急','suicide','self-harm','emergency','violence','crisis' ),
			'commercial' => array( '料金','価格','費用','値段','税込','price','pricing','cost','fee','subscription','plan' ),
			'time_sensitive' => array( '最新','現在','改正','施行','期限','料金','価格','latest','current','updated','update','effective date','deadline','price','pricing' ),
		);
		$filtered = function_exists( 'apply_filters' ) ? apply_filters( 'marr_risk_term_groups', $groups ) : $groups;
		return is_array( $filtered ) ? $filtered : $groups;
	}

	public static function risk_flags( $text ) {
		$text = self::lower( (string) $text );
		$flags = array();
		foreach ( self::risk_groups() as $flag => $terms ) {
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				$needle = self::lower( (string) $term );
				if ( '' !== $needle && false !== self::strpos( $text, $needle ) ) {
					$flags[] = sanitize_key( (string) $flag );
					break;
				}
			}
		}
		return array_values( array_unique( array_filter( $flags ) ) );
	}

	public static function money_pattern_matches( $text ) {
		return 1 === preg_match( '/(?:[$€£¥￥₹₩]\s*[0-9][0-9.,]*|[0-9][0-9.,]*\s*(?:USD|EUR|GBP|JPY|CNY|KRW|INR|AUD|CAD|円|ドル|ユーロ|ポンド))/iu', (string) $text );
	}

	private static function clean_terms( array $terms, $minimum_length = 1 ) {
		$out = array();
		foreach ( $terms as $term ) {
			$term = trim( wp_strip_all_tags( (string) $term ) );
			$length = function_exists( 'mb_strlen' ) ? mb_strlen( $term, 'UTF-8' ) : strlen( $term );
			if ( '' !== $term && $length >= (int) $minimum_length ) {
				$out[ self::compact( $term ) ] = $term;
			}
		}
		return array_values( $out );
	}

	private static function compact( $value ) {
		$value = self::lower( html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' ) );
		return (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', $value );
	}

	private static function lower( $value ) {
		return function_exists( 'mb_strtolower' ) ? (string) mb_strtolower( (string) $value, 'UTF-8' ) : strtolower( (string) $value );
	}

	private static function strpos( $haystack, $needle ) {
		return function_exists( 'mb_strpos' ) ? mb_strpos( (string) $haystack, (string) $needle, 0, 'UTF-8' ) : strpos( (string) $haystack, (string) $needle );
	}
}
