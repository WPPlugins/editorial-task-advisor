<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Internal_Audit {
	public static function all() {
		global $wpdb;
		$records       = Corpus::active_records( 'post' );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $records ) ) {
			return new \WP_Error( 'marr_internal_audit_corpus_posts_unreadable', '内部リンクの確認に使う公開記事情報を読み取れないため、「0件」とは判断せず停止します。' );
		}
		$all_corpus    = Corpus::active_records();
		if ( ! empty( $wpdb->last_error ) || ! is_array( $all_corpus ) ) {
			return new \WP_Error( 'marr_internal_audit_corpus_unreadable', '内部リンクの確認に使うサイト全体の記事情報を読み取れないため、内部リンク数を「0件」とは判断せず停止します。' );
		}
		$inbound       = array();
		$inbound_sources = array();
		$active_outbound = array();
		$self_links    = array();
		$removed_hits  = array();
		$active_urls   = array();
		$removed_urls  = array();

		foreach ( $all_corpus as $row ) {
			$key = self::normalize_url( $row['canonical_url'] );
			if ( $key !== '' ) {
				$active_urls[ $key ] = (int) $row['post_id'];
			}
		}

		$removed_rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, canonical_url, title FROM %i WHERE status = 'removed'", DB::table( 'corpus' ) ), ARRAY_A );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $removed_rows ) ) {
			return new \WP_Error( 'marr_internal_audit_removed_unreadable', '削除済みURL台帳を読み取れないため、壊れた内部リンクが0件とは判断しません。' );
		}
		foreach ( is_array( $removed_rows ) ? $removed_rows : array() as $row ) {
			$key = self::normalize_url( isset( $row['canonical_url'] ) ? $row['canonical_url'] : '' );
			if ( $key !== '' && ! isset( $active_urls[ $key ] ) ) {
				$removed_urls[ $key ] = array(
					'post_id' => (int) ( $row['post_id'] ?? 0 ),
					'title'   => (string) ( $row['title'] ?? '' ),
					'url'     => (string) ( $row['canonical_url'] ?? '' ),
				);
			}
		}

		foreach ( $all_corpus as $row ) {
			$source_id = (int) $row['post_id'];
			$links = json_decode( (string) $row['outbound_links_json'], true );
			foreach ( is_array( $links ) ? $links : array() as $url ) {
				$key = self::normalize_url( $url );
				if ( isset( $active_urls[ $key ] ) ) {
					$target = (int) $active_urls[ $key ];
					if ( $target === $source_id ) {
						$self_links[ $source_id ] = isset( $self_links[ $source_id ] ) ? $self_links[ $source_id ] + 1 : 1;
						continue;
					}
					$active_outbound[ $source_id ] = isset( $active_outbound[ $source_id ] ) ? $active_outbound[ $source_id ] + 1 : 1;
					$inbound[ $target ] = isset( $inbound[ $target ] ) ? $inbound[ $target ] + 1 : 1;
					if ( ! isset( $inbound_sources[ $target ] ) ) { $inbound_sources[ $target ] = array(); }
					$inbound_sources[ $target ][ $source_id ] = true;
				} elseif ( isset( $removed_urls[ $key ] ) ) {
					if ( ! isset( $removed_hits[ $source_id ] ) ) {
						$removed_hits[ $source_id ] = array();
					}
					$removed_hits[ $source_id ][ $key ] = $removed_urls[ $key ];
				}
			}
		}

		$out = array();
		foreach ( $records as $record ) {
			$post_id = (int) $record['post_id'];
			$out[ $post_id ] = self::one(
				$record,
				isset( $inbound[ $post_id ] ) ? (int) $inbound[ $post_id ] : 0,
				isset( $active_outbound[ $post_id ] ) ? (int) $active_outbound[ $post_id ] : 0,
				isset( $self_links[ $post_id ] ) ? (int) $self_links[ $post_id ] : 0,
				isset( $removed_hits[ $post_id ] ) ? array_values( $removed_hits[ $post_id ] ) : array(),
				isset( $inbound_sources[ $post_id ] ) ? count( $inbound_sources[ $post_id ] ) : 0
			);
		}
		return $out;
	}

	private static function one( array $record, $inbound_count, $active_outbound_count = 0, $self_link_count = 0, array $removed_targets = array(), $inbound_source_count = 0 ) {
		$post        = get_post( (int) $record['post_id'] );
		$content     = $post ? (string) $post->post_content : '';
		$plain       = (string) $record['plain_text'];
		$links       = json_decode( (string) $record['outbound_links_json'], true );
		$links       = is_array( $links ) ? $links : array();
		$description = SEO::read_description( (int) $record['post_id'] );
		$description_missing = is_wp_error( $description ) || trim( (string) $description ) === '';
		$headings = array();
		if ( preg_match_all( '/<h([1-6])\b[^>]*>(.*?)<\/h\1>/isu', $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$headings[] = array( 'level' => (int) $match[1], 'text' => trim( wp_strip_all_tags( $match[2] ) ) );
			}
		}
		$heading_issue = false;
		$last          = 1;
		foreach ( $headings as $heading ) {
			if ( $heading['level'] === 1 || $heading['level'] > $last + 1 ) {
				$heading_issue = true;
			}
			$last = $heading['level'];
		}
		$heading_text = implode( ' ', array_map( static function ( $heading ) { return isset( $heading['text'] ) ? (string) $heading['text'] : ''; }, $headings ) );
		$risk_hits = self::time_sensitive_risk_hits( (string) $record['title'], $heading_text, $plain );
		$modified = strtotime( (string) $record['modified_at'] . ' UTC' );
		$age_days = $modified ? max( 0, (int) floor( ( time() - $modified ) / DAY_IN_SECONDS ) ) : 9999;
		$overlap  = Corpus::overlap_records( (int) $record['post_id'], 1 );
		$top_overlap = ! empty( $overlap[0] ) ? array(
			'post_id' => (int) $overlap[0]['post_id'],
			'title'   => (string) $overlap[0]['title'],
			'url'     => (string) $overlap[0]['url'],
			'score'   => (float) $overlap[0]['_overlap_score'],
		) : null;
		$char_count = function_exists( 'mb_strlen' ) ? mb_strlen( $plain, 'UTF-8' ) : strlen( $plain );
		$affiliate_links = self::affiliate_link_count( $content );

		$score    = 0;
		$findings = array();
		if ( 0 === (int) $active_outbound_count ) {
			$score += 15;
			$findings[] = '他の公開記事・固定ページへの有効な内部リンクが0件です。';
		}
		if ( ! empty( $removed_targets ) ) {
			$score += min( 30, 15 + count( $removed_targets ) * 5 );
			$findings[] = sprintf( '削除済みコンテンツを指す内部リンクを%d件検出しました。', count( $removed_targets ) );
		}
		if ( (int) $inbound_source_count === 0 ) {
			$score += 20;
			$findings[] = '他記事からの内部リンクを確認できません。';
		}
		if ( $description_missing ) {
			$score += 10;
			$findings[] = 'SEOメタディスクリプションが空です。';
		}
		if ( $heading_issue ) {
			$score += 10;
			$findings[] = '見出しレベルの飛び越しまたは本文内H1を検出しました。';
		}
		if ( ! empty( $risk_hits ) && $age_days >= 180 ) {
			$score += 25;
			$findings[] = '法律・健康・料金など時間依存性の高い内容が180日以上更新されていません。';
		}
		if ( is_array( $top_overlap ) && $top_overlap['score'] >= 0.25 ) {
			$score += 20;
			$findings[] = '別記事との内容重複が強く、統合可否の確認が必要です。';
		}

		return array(
			'score'               => min( 100, $score ),
			'findings'            => $findings,
			'internal_links_total' => count( $links ),
			'internal_outbound'   => (int) $active_outbound_count,
			'internal_inbound'    => (int) $inbound_count,
			'internal_inbound_sources' => (int) $inbound_source_count,
			'self_links'          => (int) $self_link_count,
			'removed_link_targets'=> array_slice( $removed_targets, 0, 10 ),
			'affiliate_outbound'  => (int) $affiliate_links,
			'meta_missing'        => (bool) $description_missing,
			'heading_issue'       => (bool) $heading_issue,
			'char_count'          => (int) $char_count,
			'age_days'            => (int) $age_days,
			'risk_hits'           => array_values( array_unique( $risk_hits ) ),
			'top_overlap'         => $top_overlap,
		);
	}


	/**
	 * Detect substantive time-sensitive content without treating a single CTA,
	 * related-link label, or incidental term as a freshness-critical article.
	 */
	private static function time_sensitive_risk_hits( $title, $heading_text, $plain ) {
		$surface = trim( (string) $title . ' ' . (string) $heading_text );
		$body    = (string) $plain;
		$hits    = array();
		$groups  = Site_Profile::risk_groups();

		$legal_terms = isset( $groups['legal'] ) && is_array( $groups['legal'] ) ? $groups['legal'] : array();
		if ( self::surface_has_any( $surface, $legal_terms ) || self::material_term_use( $body, $legal_terms, 3, 2 ) ) {
			$hits[] = '法律・制度';
		}

		$health_terms = isset( $groups['medical'] ) && is_array( $groups['medical'] ) ? $groups['medical'] : array();
		if ( self::surface_has_any( $surface, $health_terms ) || self::material_term_use( $body, $health_terms, 4, 2 ) ) {
			$hits[] = '健康・医療';
		}

		$price_terms = isset( $groups['commercial'] ) && is_array( $groups['commercial'] ) ? $groups['commercial'] : array();
		$price_surface = self::surface_has_any( $surface, $price_terms );
		$price_mentions = self::count_terms( $body, $price_terms );
		$has_money = Site_Profile::money_pattern_matches( $body );
		if ( $price_surface || $price_mentions >= 2 || ( $has_money && $price_mentions >= 1 ) ) {
			$hits[] = '料金・価格';
		}

		return array_values( array_unique( $hits ) );
	}

	private static function surface_has_any( $text, array $terms ) {
		foreach ( $terms as $term ) {
			$pos = function_exists( 'mb_stripos' ) ? mb_stripos( (string) $text, (string) $term, 0, 'UTF-8' ) : stripos( (string) $text, (string) $term );
			if ( false !== $pos ) {
				return true;
			}
		}
		return false;
	}

	private static function count_terms( $text, array $terms ) {
		$count = 0;
		foreach ( $terms as $term ) {
			$count += substr_count( self::lower_text( (string) $text ), self::lower_text( (string) $term ) );
		}
		return $count;
	}


	private static function lower_text( $text ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $text, 'UTF-8' ) : strtolower( (string) $text );
	}

	private static function material_term_use( $text, array $terms, $min_total, $min_distinct ) {
		$total = 0;
		$distinct = 0;
		$haystack = self::lower_text( (string) $text );
		foreach ( $terms as $term ) {
			$count = substr_count( $haystack, self::lower_text( (string) $term ) );
			if ( $count > 0 ) {
				$total += $count;
				++$distinct;
			}
		}
		return $total >= (int) $min_total && $distinct >= (int) $min_distinct;
	}



	/**
	 * Affiliate destination hosts used both by local link audit and GA4 click
	 * analysis. Additional networks can be added without editing the plugin.
	 */
	public static function affiliate_hosts() {
		$hosts = array( 'af.moshimo.com', 'px.a8.net', 't.afi-b.com', 'ck.jp.ap.valuecommerce.com', 'hb.afl.rakuten.co.jp', 'amzn.to', 'click.linksynergy.com', 'awin1.com', 'zenaps.com' );
		$hosts = function_exists( 'apply_filters' ) ? apply_filters( 'marr_affiliate_hosts', $hosts ) : $hosts;
		$out = array();
		foreach ( is_array( $hosts ) ? $hosts : array() as $host ) {
			$host = strtolower( trim( (string) $host ) );
			if ( $host !== '' && preg_match( '/^[a-z0-9.-]+$/', $host ) ) {
				$out[] = $host;
			}
		}
		return array_values( array_unique( $out ) );
	}

	private static function affiliate_link_count( $content ) {
		$count = 0;
		$hosts = self::affiliate_hosts();
		if ( preg_match_all( '~https?://[^\s"\'<>\)]+~iu', (string) $content, $matches ) ) {
			foreach ( $matches[0] as $url ) {
				$host = strtolower( (string) wp_parse_url( html_entity_decode( $url, ENT_QUOTES, 'UTF-8' ), PHP_URL_HOST ) );
				if ( in_array( $host, $hosts, true ) ) {
					++$count;
				}
			}
		}
		return $count;
	}

	private static function normalize_url( $url ) {
		$url = trim( (string) $url );
		if ( $url === '' ) {
			return '';
		}
		if ( 0 === strpos( $url, '//' ) ) {
			$url = 'https:' . $url;
		} elseif ( 0 === strpos( $url, '/' ) ) {
			$url = home_url( $url );
		}
		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		$host = preg_replace( '/^www\./i', '', $host );
		if ( ! Settings::host_matches_site( $host, true ) ) {
			return '';
		}
		$path = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
		$path = '/' . ltrim( $path, '/' );
		$path = untrailingslashit( $path );
		return home_url( $path === '' ? '/' : $path );
	}

}
