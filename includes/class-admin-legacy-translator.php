<?php
namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Presentation-only bridge for plugin-owned legacy markup in both locales.
 * Exact/structured messages precede fragments. User/native subtrees, machine
 * attributes and unknown user values never become translation source material.
 */
final class Admin_Legacy_Translator {
    private static $maps = array();
    private static $templates = array();
    private static $fragment_regex = array();
    private static $fixed_tokens = null;

    public static function should_translate() {
        return class_exists( __NAMESPACE__ . '\\Admin_UI_Localization' );
    }

    private static function locale() { return Admin_UI_Localization::effective_locale(); }

    private static function map() {
        $locale = self::locale();
        if ( isset( self::$maps[ $locale ] ) ) { return self::$maps[ $locale ]; }
        $map = Admin_UI_Localization::fragment_catalog( $locale );
        // Fragments that are only punctuation cannot establish ownership or
        // determine grammar. They are allowed only as exact standalone msgids.
        foreach ( $map as $source => $translated ) {
            if ( ! preg_match( '/[A-Za-zぁ-んァ-ヶ一-龠]/u', (string) $source ) || false !== strpos( (string) $source, '<' ) ) { unset( $map[ $source ] ); }
        }
        uksort( $map, static function ( $a, $b ) { return strlen( $b ) - strlen( $a ) ?: strcmp( $a, $b ); } );
        self::$maps[ $locale ] = $map;
        return $map;
    }

    private static function structured_templates() {
        $locale = self::locale();
        if ( isset( self::$templates[ $locale ] ) ) { return self::$templates[ $locale ]; }
        $out = array();
        $catalog = Admin_UI_Localization::structured_catalog( $locale );
        // Counts rendered by older screens now share the same template path.
        if ( 'en_US' === $locale ) {
            $catalog += array( '解決が必要な項目が%d件あります' => '%d items require resolution', 'ほか%d件の要対応' => '%d more items require attention', '%d/%d件・%s' => '%d/%d items · %s' );
        } else {
            $catalog += array( '%d items require resolution' => '解決が必要な項目が%d件あります', '%d more items require attention' => 'ほか%d件の要対応', '%d/%d items · %s' => '%d/%d件・%s' );
        }
        foreach ( $catalog as $source => $translated ) {
            if ( false === strpos( (string) $source, '%' ) ) { continue; }
            $cursor = 0; $regex = ''; $types = array(); $positions = array(); $sequential = 0;
            if ( ! preg_match_all( '/%(?:(\d+)\$)?(?:[-+0-9.]*)([sdif%])/', (string) $source, $matches, PREG_OFFSET_CAPTURE ) ) { continue; }
            foreach ( $matches[0] as $i => $match ) {
                $token = $match[0]; $offset = (int) $match[1];
                $regex .= preg_quote( substr( (string) $source, $cursor, $offset - $cursor ), '/' );
                if ( '%%' === $token ) { $regex .= '%'; }
                else {
                    $type = substr( $token, -1 );
                    $position = '' !== $matches[1][ $i ][0] ? (int) $matches[1][ $i ][0] - 1 : $sequential++;
                    $types[] = $type; $positions[] = $position;
                    $regex .= in_array( $type, array( 'd', 'i' ), true ) ? '(-?\d+)' : ( 'f' === $type ? '(-?\d+(?:\.\d+)?)' : '(.*?)' );
                }
                $cursor = $offset + strlen( $token );
            }
            $regex .= preg_quote( substr( (string) $source, $cursor ), '/' );
            $literals = preg_split( '/%(?:\d+\$)?(?:[-+0-9.]*)(?:[sdif]|%)/', (string) $source );
            usort( $literals, static function ( $a, $b ) { return strlen( $b ) - strlen( $a ); } );
            $needle = isset( $literals[0] ) ? $literals[0] : '';
            $out[] = array( 'needle' => $needle, 'regex' => '/^' . $regex . '$/us', 'source' => $source, 'translated' => (string) $translated, 'types' => $types, 'positions' => $positions );
        }
        // Longer structural context wins; a broad one-slot template never
        // shadows a more precise message or captures a whole unrelated value.
        usort( $out, static function ( $a, $b ) { return strlen( $b['source'] ) - strlen( $a['source'] ); } );
        self::$templates[ $locale ] = $out;
        return $out;
    }

    private static function owned_argument( $source, $position ) {
        $rules = array(
            '%sに関わる時間依存情報があり、最終更新から%d日経過しています。' => array( 0 ),
            '%sに関わる時間依存情報が含まれるため、まず現在の情報を確認します。' => array( 0 ),
            'There is time-sensitive information related to %s, and %d days have passed since the last update.' => array( 0 ),
            'Because this contains time-sensitive information related to %s, check the current information first.' => array( 0 ),
            '公開中の記事 %d件 / 固定ページ %d件 / 合計 %d件を確認済み。記事情報は%s' => array( 3 ),
            'Checked %d published posts / %d pages / %d total. Article information is %s' => array( 3 ),
            '%d/%d件・%s' => array( 2 ), '%d/%d items · %s' => array( 2 ),
        );
        return isset( $rules[ $source ] ) && in_array( $position, $rules[ $source ], true );
    }

    public static function translate_plugin_value( $text ) {
        $text = (string) $text;
        if ( '' === $text || ! self::should_translate() ) { return $text; }
        // Legacy standalone count nodes still carry an explicit unit. Resolve
        // number and noun together before a generic %d template loses plurality.
        if ( preg_match( '/^\s*([+-]?[0-9][0-9,]*(?:\.[0-9]+)?)\s*(件|記事|文字|個|日|秒|本|Adapter|adapters?)\s*$/u', $text, $unit ) ) {
            $units = array( '件'=>'item', '記事'=>'article', '文字'=>'character', '個'=>'item', '日'=>'day', '秒'=>'second', '本'=>'link', 'Adapter'=>'adapter', 'adapter'=>'adapter', 'adapters'=>'adapter' );
            return Admin_UI_Format::count( str_replace( ',', '', $unit[1] ), $units[ $unit[2] ] );
        }
        $exact = Admin_UI_Localization::translate_known( $text );
        if ( $exact !== $text ) { return $exact; }
        foreach ( self::structured_templates() as $template ) {
            if ( '' !== $template['needle'] && false === strpos( $text, $template['needle'] ) ) { continue; }
            if ( ! preg_match( $template['regex'], $text, $captures ) ) { continue; }
            array_shift( $captures ); $values = array(); $consistent = true;
            foreach ( $captures as $i => $value ) {
                $position = $template['positions'][ $i ];
                if ( isset( $values[ $position ] ) && $values[ $position ] !== $value ) { $consistent = false; break; }
                // %s defaults to user/data preservation. Only explicitly typed
                // owned arguments may recurse through UI localization.
                $values[ $position ] = self::owned_argument( $template['source'], $position ) ? self::translate_owned_list( $value ) : $value;
            }
            if ( ! $consistent ) { continue; }
            ksort( $values );
            try { $formatted = vsprintf( $template['translated'], array_values( $values ) ); }
            catch ( \Throwable $error ) { continue; }
            if ( false !== $formatted ) { return (string) $formatted; }
        }
        return self::translate_text( $text );
    }

    private static function translate_owned_list( $text ) {
        $delimiter = false !== strpos( $text, '、' ) ? '、' : ', ';
        $segments = array_map( 'trim', explode( $delimiter, $text ) );
        $map = Admin_UI_Localization::catalog(); $out = array();
        foreach ( $segments as $segment ) {
            if ( ! isset( $map[ $segment ] ) ) { return self::translate_text( $text ); }
            $out[] = $map[ $segment ];
        }
        return implode( 'en_US' === self::locale() ? ', ' : '、', $out );
    }

    private static function translate_text( $text ) {
        $text = (string) $text;
        if ( '' === $text ) { return $text; }
        $catalog = Admin_UI_Localization::catalog();
        if ( isset( $catalog[ $text ] ) ) { return (string) $catalog[ $text ]; }
        $trimmed = trim( $text );
        if ( isset( $catalog[ $trimmed ] ) ) {
            return substr( $text, 0, strlen( $text ) - strlen( ltrim( $text ) ) ) . $catalog[ $trimmed ] . substr( $text, strlen( rtrim( $text ) ) );
        }
        if ( 'en_US' === self::locale() ) {
            if ( ! preg_match( '/[ぁ-んァ-ヶ一-龠]/u', $text ) ) { return $text; }
            $candidate = strtr( $text, self::map() );
            return $candidate !== $text && preg_match( '/[ぁ-んァ-ヶ一-龠]/u', $candidate ) ? $text : $candidate;
        }
        // English tokens in Japanese source are plugin UI only within this
        // owned renderer. Word boundaries protect identifiers and fixed names.
        $locale = self::locale(); $map = self::map();
        // Protect exact service/product/technical tokens while translating the
        // surrounding owned sentence. A service mention never exempts a row.
        if ( null === self::$fixed_tokens ) {
            $path = dirname( __DIR__ ) . '/languages/admin-ui-ownership-allowlist.json';
            $data = is_file( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : array(); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
            self::$fixed_tokens = array_merge( (array) ( $data['fixed_product_names'] ?? array() ), (array) ( $data['service_names'] ?? array() ) );
            usort( self::$fixed_tokens, static function ( $a, $b ) { return strlen( $b ) - strlen( $a ); } );
        }
        $protected = array(); $index = 0;
        $token_pattern = '~(?<![A-Za-z0-9_])(?:' . implode( '|', array_map( static function ( $token ) { return preg_quote( $token, '~' ); }, self::$fixed_tokens ) ) . ')(?![A-Za-z0-9_])~u';
        $scoped_text = preg_replace_callback( $token_pattern, static function ( $m ) use ( &$protected, &$index ) {
            $marker = "\x1F" . $index++ . "\x1F"; $protected[ $marker ] = $m[0]; return $marker;
        }, $text );
        if ( ! isset( self::$fragment_regex[ $locale ] ) ) {
            $keys = array();
            foreach ( $map as $source => $translated ) {
                if ( $source === $translated || false !== strpos( $source, '%' ) ) { continue; }
                $keys[] = preg_quote( $source, '~' );
            }
            self::$fragment_regex[ $locale ] = empty( $keys ) ? '' : '~(?<![A-Za-z0-9_])(?:' . implode( '|', $keys ) . ')(?![A-Za-z0-9_])~u';
        }
        if ( '' === self::$fragment_regex[ $locale ] ) { return $text; }
        $candidate = preg_replace_callback( self::$fragment_regex[ $locale ], static function ( $m ) use ( $map ) { return $map[ $m[0] ]; }, $scoped_text );
        return null === $candidate ? $text : strtr( $candidate, $protected );
    }

    private static function translate_tag_attributes( $tag ) {
        $tag = preg_replace_callback( '/\b(placeholder|title|aria-label|data-marr-copy-label|data-marr-confirm)=("|\')(.*?)\2/isu', static function ( $m ) {
            $decoded = html_entity_decode( $m[3], ENT_QUOTES, 'UTF-8' );
            $translated = self::translate_plugin_value( $decoded );
            return $translated === $decoded ? $m[0] : $m[1] . '=' . $m[2] . esc_attr( $translated ) . $m[2];
        }, (string) $tag );
        // Translate only string literals passed to confirm, never executable
        // handler structure or unrelated machine attributes.
        $tag = preg_replace_callback( '/\b(onsubmit|onclick)=("|\')(.*?)\2/isu', static function ( $m ) {
            $handler = html_entity_decode( $m[3], ENT_QUOTES, 'UTF-8' );
            $translated = preg_replace_callback( '/confirm\(\s*([\'\"])((?:\\\\.|(?!\1).)*)\1\s*\)/us', static function ( $c ) {
                $value = stripcslashes( $c[2] );
                $new_value = self::translate_plugin_value( $value );
                return $new_value === $value ? $c[0] : 'confirm(' . $c[1] . addcslashes( $new_value, '\\' . $c[1] ) . $c[1] . ')';
            }, $handler );
            return $translated === $handler ? $m[0] : $m[1] . '=' . $m[2] . esc_attr( $translated ) . $m[2];
        }, $tag );
        if ( preg_match( '/^<\s*input\b/i', $tag ) && preg_match( '/\btype=("|\')(?:submit|button|reset)\1/i', $tag ) ) {
            $tag = preg_replace_callback( '/\bvalue=("|\')(.*?)\1/isu', static function ( $m ) {
                $decoded = html_entity_decode( $m[2], ENT_QUOTES, 'UTF-8' ); $translated = self::translate_plugin_value( $decoded );
                return $translated === $decoded ? $m[0] : 'value=' . $m[1] . esc_attr( $translated ) . $m[1];
            }, $tag );
        }
        return $tag;
    }

    public static function translate_html( $html ) {
        $html = (string) $html;
        if ( '' === $html || ! self::should_translate() ) { return $html; }
        $parts = preg_split( '/(<(?:[^"\'<>]|"[^"]*"|\'[^\']*\')*>)/s', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
        if ( ! is_array( $parts ) ) { return $html; }
        $stack = array(); $out = '';
        $void = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr' );
        foreach ( $parts as $part ) {
            if ( '' === $part ) { continue; }
            $inherited = ! empty( $stack ) && end( $stack )['preserve'];
            if ( '<' !== $part[0] ) {
                if ( $inherited ) { $out .= $part; continue; }
                $decoded = html_entity_decode( $part, ENT_QUOTES, 'UTF-8' ); $translated = self::translate_plugin_value( $decoded );
                $out .= $translated === $decoded ? $part : htmlspecialchars( $translated, ENT_NOQUOTES, 'UTF-8' );
                continue;
            }
            if ( preg_match( '/^<\s*\/\s*([a-z0-9:-]+)/i', $part, $close ) ) {
                for ( $i = count( $stack ) - 1; $i >= 0; $i-- ) { if ( $stack[ $i ]['tag'] === strtolower( $close[1] ) ) { $stack = array_slice( $stack, 0, $i ); break; } }
                $out .= $part; continue;
            }
            if ( ! preg_match( '/^<\s*([a-z0-9:-]+)/i', $part, $open ) ) { $out .= $part; continue; }
            $tag = strtolower( $open[1] );
            $explicit = (bool) preg_match( '/\bdata-aedfw-locale-preserve=("|\')(?:user-content|wordpress-native|browser-native|service-name|technical-token)\1/i', $part )
                || (bool) preg_match( '/\btranslate=("|\')no\1/i', $part );
            $body_preserve = $inherited || $explicit || in_array( $tag, array( 'script', 'style', 'textarea', 'pre', 'code' ), true );
            // A textarea body is user input, but its placeholder is owned UI.
            $out .= $inherited || $explicit || in_array( $tag, array( 'script', 'style', 'pre', 'code' ), true ) ? $part : self::translate_tag_attributes( $part );
            if ( ! in_array( $tag, $void, true ) && ! preg_match( '/\/\s*>$/', $part ) ) { $stack[] = array( 'tag' => $tag, 'preserve' => $body_preserve ); }
        }
        return $out;
    }
}
