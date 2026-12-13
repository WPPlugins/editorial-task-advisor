<?php
namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Presentation only. The caller supplies already-sanitized inline HTML.
 * This is not an HTML sanitizer, an editor, or a content/semantic verifier.
 * Unsupported or ambiguous markup is returned unchanged as one fragment.
 */
final class Article_Text_Formatter {
	const MAX_BYTES = 131072;
	const MAX_TOKENS = 4096;
	const MAX_FRAGMENTS = 256;

	/** @return string[] Balanced inline fragments; original text is never removed. */
	public static function sentence_fragments( $html ) {
		if ( ! is_string( $html ) ) { return array(); }
		$original = array( $html );
		if ( '' === $html || strlen( $html ) > self::MAX_BYTES || 1 !== preg_match( '//u', $html )
			|| preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $html ) ) { return $original; }
		$raw_tokens = function_exists( 'wp_html_split' ) ? wp_html_split( $html ) : preg_split( '/(<[^>]*>)/s', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $raw_tokens ) || count( $raw_tokens ) > self::MAX_TOKENS ) { return $original; }
		$tokens = array(); $stack = array(); $plain = '';
		foreach ( $raw_tokens as $raw ) {
			if ( '' === $raw ) { continue; }
			if ( '<' === $raw[0] ) {
				$tag = self::tag( $raw );
				if ( null === $tag ) { return $original; }
				if ( 'close' === $tag['kind'] ) {
					$open = array_pop( $stack );
					if ( ! is_array( $open ) || $open['name'] !== $tag['name'] ) { return $original; }
				} elseif ( 'open' === $tag['kind'] ) { $stack[] = $tag; }
				$tokens[] = $tag;
			} else {
				if ( false !== strpos( $raw, '<' ) || ! preg_match_all( '/&(?:\#[0-9]+|\#x[a-f0-9]+|[a-z][a-z0-9]+);|./uis', $raw, $parts ) ) { return $original; }
				$protected = false; foreach ( $stack as $open ) { if ( $open['protected'] ) { $protected = true; break; } }
				$tokens[] = array( 'kind'=>'text', 'parts'=>$parts[0], 'protected'=>$protected );
				foreach ( $parts[0] as $part ) { $plain .= self::decode( $part ); }
			}
		}
		if ( $stack ) { return $original; }
		$urls = array();
		if ( false === preg_match_all( '~(?:https?://|www\.)[^\s<>"\'。！？]+|[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}~iu', $plain, $matches, PREG_OFFSET_CAPTURE ) ) { return $original; }
		if ( count( $matches[0] ) > 1024 ) { return $original; }
		foreach ( $matches[0] as $match ) { $urls[] = array( $match[1], $match[1]+strlen( $match[0] ) ); }
		$out = array(); $buffer = ''; $stack = array(); $offset = 0; $url_index = 0; $pending = false; $pending_space = false; $visible = false;
		foreach ( $tokens as $token ) {
			if ( 'text' !== $token['kind'] ) {
				if ( 'open' === $token['kind'] && $pending ) {
					if ( ! self::flush( $out, $buffer, $stack, $visible ) ) { return $original; }
					$pending = false; $pending_space = false;
				}
				$buffer .= $token['raw'];
				if ( 'open' === $token['kind'] ) { $stack[] = $token; }
				elseif ( 'close' === $token['kind'] ) { array_pop( $stack ); }
				else { $pending = false; $pending_space = false; } // An explicit existing <br> is already a break.
				continue;
			}
			foreach ( $token['parts'] as $raw ) {
				$char = self::decode( $raw );
				$space = 1 === preg_match( '/\A[\p{Z}\s]+\z/u', $char );
				$ambiguous_open_quote = $pending_space && in_array( $char, array( '"', "'" ), true );
				if ( $pending && ! $space && ( ! self::closing( $char ) || $ambiguous_open_quote ) && ! in_array( $char, array( '.', '?', '!', '。', '！', '？' ), true ) ) {
					if ( ! self::flush( $out, $buffer, $stack, $visible ) ) { return $original; }
					$pending = false; $pending_space = false;
				}
				$buffer .= $raw;
				if ( ! $space ) { $visible = true; } elseif ( $pending ) { $pending_space = true; }
				while ( isset( $urls[$url_index] ) && $urls[$url_index][1] <= $offset ) { ++$url_index; }
				$in_url = isset( $urls[$url_index] ) && $urls[$url_index][0] <= $offset && $offset < $urls[$url_index][1];
				if ( ! $pending && ! $token['protected'] && ! $in_url && self::sentence_end( $char, $plain, $offset ) ) { $pending = true; $pending_space = false; }
				$offset += strlen( $char );
			}
		}
		if ( $visible ) {
			if ( count( $out ) >= self::MAX_FRAGMENTS ) { return $original; }
			$out[] = $buffer;
		} elseif ( $out ) { $out[count( $out )-1] .= $buffer; }
		return $out ? $out : $original;
	}

	private static function decode( $text ) { return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ); }

	/** Attribute spelling and quoting are retained exactly, never reconstructed. */
	private static function tag( $raw ) {
		if ( ! preg_match( '~\A<(/?)([a-z][a-z0-9]*)([\s\S]*)>\z~i', $raw, $match ) ) { return null; }
		$name = strtolower( $match[2] ); $tail = $match[3]; $close = '/' === $match[1];
		if ( ! in_array( $name, array( 'a','strong','em','span','br','code' ), true ) ) { return null; }
		if ( $close ) { return 'br' !== $name && '' === trim( $tail ) ? array( 'kind'=>'close','name'=>$name,'raw'=>$raw ) : null; }
		$self_closing = 1 === preg_match( '~/\s*\z~', $tail );
		if ( $self_closing ) { $tail = preg_replace( '~/\s*\z~', '', $tail ); }
		if ( $self_closing && 'br' !== $name ) { return null; }
		$attributes = array(); $allowed = array( 'class','title','lang','dir','id' );
		if ( 'a' === $name ) { $allowed = array_merge( $allowed, array( 'href','rel','target','name' ) ); }
		while ( '' !== trim( $tail ) ) {
			if ( ! preg_match( '~\A\s+([a-z_:][a-z0-9:_.\-]*)\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>\x60]+)~is', $tail, $attribute ) ) { return null; }
			$key = strtolower( $attribute[1] );
			if ( ! in_array( $key, $allowed, true ) || isset( $attributes[$key] ) ) { return null; }
			$attributes[$key] = true; $tail = substr( $tail, strlen( $attribute[0] ) );
		}
		if ( 'br' === $name ) { return $attributes ? null : array( 'kind'=>'br','name'=>'br','raw'=>$raw ); }
		return array( 'kind'=>'open','name'=>$name,'raw'=>$raw,'protected'=>in_array( $name, array( 'a','code' ), true ) || isset( $attributes['id'] ) || isset( $attributes['name'] ) );
	}

	private static function closing( $char ) {
		return in_array( $char, array( '"', "'", ')', ']', '}', '”', '’', '»', '」', '』', '）', '】', '》', '〉', '〕', '〗' ), true );
	}

	private static function sentence_end( $char, $plain, $offset ) {
		if ( in_array( $char, array( '。','！','？' ), true ) ) { return true; }
		if ( ! in_array( $char, array( '.','!','?' ), true ) ) { return false; }
		$after = $offset + strlen( $char ); $next = $plain[$after] ?? '';
		$next_boundary = '' === $next || false !== strpos( " \t\r\n!?\"')]} ", $next )
			|| self::starts_with_closer( $plain, $after ) || 0 === substr_compare( $plain, "\xC2\xA0", $after, 2 ) || 0 === substr_compare( $plain, '　', $after, 3 );
		if ( ! $next_boundary ) { return false; }
		if ( '.' !== $char ) { return true; }
		$previous = $offset > 0 ? $plain[$offset-1] : '';
		if ( '.' === $previous || '.' === $next || ( '' !== $previous && false !== strpos( '0123456789', $previous ) ) ) { return false; }
		$before = substr( $plain, max( 0, $offset-128 ), min( 128, $offset ) );
		if ( preg_match( '/(?:\b[a-z]\.)+[a-z]\z/i', $before ) || preg_match( '/\b[A-Z]\z/', $before ) ) { return false; }
		if ( preg_match( '/([a-z][a-z.]*)\z/i', $before, $word ) ) {
			$abbreviations = array( 'mr','mrs','ms','dr','prof','sr','jr','st','vs','etc','e.g','i.e','a.m','p.m','u.s','u.k','inc','ltd','co','fig','no','approx','cf','dept','est' );
			if ( in_array( strtolower( $word[1] ), $abbreviations, true ) ) { return false; }
		}
		return true;
	}

	private static function starts_with_closer( $plain, $offset ) {
		foreach ( array( '”','’','»','」','』','）','】','》','〉','〕','〗' ) as $closer ) {
			if ( 0 === substr_compare( $plain, $closer, $offset, strlen( $closer ) ) ) { return true; }
		}
		return false;
	}

	private static function flush( array &$out, &$buffer, array $stack, &$visible ) {
		if ( ! $visible || count( $out ) >= self::MAX_FRAGMENTS-1 ) { return false; }
		$closed = $buffer; foreach ( array_reverse( $stack ) as $open ) { $closed .= '</'.$open['name'].'>'; }
		$out[] = $closed; $buffer = ''; foreach ( $stack as $open ) { $buffer .= $open['raw']; }
		$visible = false;
		return true;
	}
}
