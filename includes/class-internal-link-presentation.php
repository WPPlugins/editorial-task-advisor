<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Presentation policy for internal links inside generated drafts.
 *
 * Link destination selection remains the model/content validator's job. This
 * layer only decides how already-validated internal URLs are rendered by the
 * active Editor Adapter. It never writes links into existing published posts.
 */
final class Internal_Link_Presentation {
	const POLICY_VERSION = 'internal-link-presentation-v1';

	public static function modes() {
		return array( 'auto', 'inline', 'mixed', 'card' );
	}

	public static function sanitize_mode( $mode, $allow_inherit = false ) {
		$mode = sanitize_key( (string) $mode );
		$allowed = self::modes();
		if ( $allow_inherit ) { array_unshift( $allowed, 'inherit' ); }
		return in_array( $mode, $allowed, true ) ? $mode : ( $allow_inherit ? 'inherit' : 'auto' );
	}

	public static function global_mode() {
		return self::sanitize_mode( Settings::get( 'internal_link_presentation', 'auto' ) );
	}

	public static function site_observation() {
		$inline = 0;
		$cards = 0;
		$sampled = 0;
		$host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		foreach ( (array) Corpus::active_records( 'post' ) as $row ) {
			$html = (string) ( $row['body_html'] ?? '' );
			if ( '' === $html ) { continue; }
			++$sampled;
			$cards += preg_match_all( '/\[post_link\b[^\]]*\bid\s*=|wp:[^\s]+(?:related|post-link|blog-card)|swell[^\n]{0,80}(?:関連記事|blog.?card)/iu', $html, $dummy );
			if ( preg_match_all( '~<a\b[^>]*href=["\']([^"\']+)["\'][^>]*>~iu', $html, $links ) ) {
				foreach ( (array) ( $links[1] ?? array() ) as $url ) {
					$link_host = strtolower( (string) wp_parse_url( html_entity_decode( (string) $url, ENT_QUOTES, 'UTF-8' ), PHP_URL_HOST ) );
					if ( '' !== $link_host && '' !== $host && Settings::host_matches_site( $link_host, true ) ) { ++$inline; }
				}
			}
			if ( $sampled >= 160 ) { break; }
		}
		$mode = 'inline';
		if ( $cards >= 2 && $inline >= 2 ) {
			$ratio = $cards / max( 1, $cards + $inline );
			$mode = $ratio >= 0.58 ? 'card' : 'mixed';
		} elseif ( $cards >= 2 ) {
			$mode = 'card';
		}
		return array( 'mode'=>$mode, 'inline_links'=>$inline, 'card_links'=>$cards, 'sampled_posts'=>$sampled );
	}

	public static function effective_mode( $run_mode = 'inherit' ) {
		$run_mode = self::sanitize_mode( $run_mode, true );
		$mode = 'inherit' === $run_mode ? self::global_mode() : $run_mode;
		if ( 'auto' === $mode ) {
			$observed = self::site_observation();
			return (string) ( $observed['mode'] ?? 'inline' );
		}
		return $mode;
	}

	public static function run_mode( $run_id, $execution_type = '' ) {
		$run_id = (int) $run_id;
		if ( $run_id <= 0 ) { return 'inherit'; }
		if ( 'new_article' === (string) $execution_type ) {
			$approval = DB::run_artifact_payload( $run_id, 'human_article_approval' );
			if ( is_array( $approval ) ) { return self::sanitize_mode( $approval['internal_link_presentation'] ?? 'inherit', true ); }
			return 'inherit';
		}
		$preparation = DB::run_artifact_payload( $run_id, 'rewrite_preparation' );
		return is_array( $preparation ) ? self::sanitize_mode( $preparation['internal_link_presentation'] ?? 'inherit', true ) : 'inherit';
	}

	public static function prompt_context( $run_mode = 'inherit' ) {
		$effective = self::effective_mode( $run_mode );
		return array(
			'policy_version' => self::POLICY_VERSION,
			'requested_mode' => self::sanitize_mode( $run_mode, true ),
			'effective_mode' => $effective,
			'link_destination_rule' => '公開中の記事全体から内容の関連性、読者の次の行動、既存記事との重複を見て必要な内部リンクだけを選ぶ。数を増やす目的では貼らない。',
			'generation_rule' => '内部リンクは検証可能な通常のHTMLアンカーとして本文へ配置する。SWELLやテーマ固有のブロック記法は生成しない。表示形式は保存前にEditor Adapterが処理する。',
		);
	}

	public static function user_selection_text() {
		return '公開中の記事全体から内容の関連性・読者の次の行動・重複を確認し、必要なリンクだけに絞ります。数を増やすためには貼りません。';
	}

	public static function apply_to_package( array $package, $run_mode = 'inherit' ) {
		$effective = self::effective_mode( $run_mode );
		if ( 'inline' === $effective || empty( $package['internal_links'] ) || empty( $package['blocks'] ) ) {
			$package['_internal_link_presentation'] = array( 'policy_version'=>self::POLICY_VERSION, 'effective_mode'=>$effective, 'card_count'=>0 );
			return $package;
		}
		$urls = array_values( array_filter( array_map( 'strval', (array) $package['internal_links'] ) ) );
		$target_count = 'card' === $effective ? count( $urls ) : min( 2, max( 1, (int) ceil( count( $urls ) / 3 ) ) );
		$targets = array_slice( $urls, 0, $target_count );
		$target_lookup = array_fill_keys( $targets, true );
		$new_blocks = array();
		$converted = array();

		foreach ( (array) $package['blocks'] as $block ) {
			$new_blocks[] = $block;
			if ( ! is_array( $block ) || ! in_array( (string) ( $block['type'] ?? '' ), array( 'paragraph','quote','balloon' ), true ) ) { continue; }
			$html = (string) ( $block['html'] ?? '' );
			if ( '' === $html ) { continue; }
			$cards_after = array();
			foreach ( $target_lookup as $url => $unused ) {
				if ( isset( $converted[ $url ] ) || false === strpos( html_entity_decode( $html, ENT_QUOTES, 'UTF-8' ), $url ) ) { continue; }
				$found_anchor = '';
				$pattern = '~<a\b([^>]*?)href=(["\'])' . preg_quote( $url, '~' ) . '\2([^>]*)>(.*?)</a>~isu';
				$replaced = preg_replace_callback(
					$pattern,
					static function ( $matches ) use ( &$found_anchor ) {
						$found_anchor = trim( wp_strip_all_tags( (string) ( $matches[4] ?? '' ) ) );
						return (string) ( $matches[4] ?? '' );
					},
					$html,
					1,
					$count
				);
				if ( $count < 1 ) { continue; }
				$html = (string) $replaced;
				$record = self::record_for_url( $url );
				$title = is_array( $record ) && ! empty( $record['title'] ) ? (string) $record['title'] : ( $found_anchor !== '' ? $found_anchor : '関連記事' );
				$post_id = is_array( $record ) ? (int) ( $record['post_id'] ?? 0 ) : 0;
				$cards_after[] = array( 'type'=>'internal_link_card', 'html'=>'<a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>', 'url'=>$url, 'title'=>$title, 'post_id'=>$post_id, 'items'=>array() );
				$converted[ $url ] = true;
			}
			if ( $html !== (string) ( $block['html'] ?? '' ) ) {
				$new_blocks[ count( $new_blocks ) - 1 ]['html'] = $html;
			}
			foreach ( $cards_after as $card ) { $new_blocks[] = $card; }
		}
		$package['blocks'] = $new_blocks;
		$package['_internal_link_presentation'] = array( 'policy_version'=>self::POLICY_VERSION, 'effective_mode'=>$effective, 'card_count'=>count( $converted ), 'card_urls'=>array_keys( $converted ) );
		return $package;
	}

	private static function record_for_url( $url ) {
		$target = self::url_key( $url );
		foreach ( (array) Corpus::active_records( 'post' ) as $row ) {
			if ( hash_equals( $target, self::url_key( (string) ( $row['url'] ?? '' ) ) ) ) { return $row; }
		}
		return array();
	}

	private static function url_key( $url ) {
		$url = trim( html_entity_decode( (string) $url, ENT_QUOTES, 'UTF-8' ) );
		if ( '' === $url ) { return ''; }
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) { return ''; }
		$scheme = strtolower( (string) ( $parts['scheme'] ?? 'https' ) );
		$host = strtolower( (string) $parts['host'] );
		$path = isset( $parts['path'] ) ? '/' . ltrim( (string) $parts['path'], '/' ) : '/';
		return $scheme . '://' . $host . untrailingslashit( $path );
	}
}
