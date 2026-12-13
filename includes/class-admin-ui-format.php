<?php
namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Format owned presentation templates before inserting data or inline markup.
 *
 * This is deliberately not a translator for assembled HTML. It follows the
 * current AED Display language on every call, never WordPress's number locale.
 * Text values are data by default; owned enum labels require the explicit ui
 * type. HTML values are an explicit trusted-renderer boundary and still pass
 * WordPress's KSES policy. Callers escape text() and unit() for their context.
 */
final class Admin_UI_Format {
    private static $units = array(
        'item' => array( 'item', 'items', '件' ),
        'article' => array( 'article', 'articles', '記事' ),
        'post' => array( 'post', 'posts', '記事' ),
        'page' => array( 'page', 'pages', '固定ページ' ),
        'adapter' => array( 'adapter', 'adapters', 'アダプター' ),
        'character' => array( 'character', 'characters', '文字' ),
        'heading' => array( 'heading', 'headings', '見出し' ),
        'impression' => array( 'impression', 'impressions', '表示' ),
        'click' => array( 'click', 'clicks', 'クリック' ),
        'day' => array( 'day', 'days', '日' ),
        'image' => array( 'image', 'images', '枚' ),
        'site' => array( 'site', 'sites', 'サイト' ),
        'task' => array( 'task', 'tasks', 'タスク' ),
        'call' => array( 'call', 'calls', '回' ),
        'position' => array( 'position', 'positions', '位' ),
        'row' => array( 'row', 'rows', '行' ),
        'link' => array( 'link', 'links', 'リンク' ),
        'process' => array( 'process', 'processes', '処理' ),
        'record' => array( 'record', 'records', '記録' ),
        'candidate' => array( 'candidate', 'candidates', '候補' ),
        'second' => array( 'second', 'seconds', '秒' ),
        'query' => array( 'query', 'queries', '検索語' ),
        'percentage-point' => array( 'percentage point', 'percentage points', 'ポイント' ),
    );

    /** Validate the numeric data before applying presentation precision. */
    private static function numeric( $number ) {
        if ( ! is_scalar( $number ) || is_bool( $number ) || ! is_numeric( $number ) || ! is_finite( (float) $number ) ) {
            throw new \InvalidArgumentException( 'UI number must be a finite numeric value.' );
        }
        return (float) $number;
    }

    public static function number( $number, $decimals = null ) {
        $value = self::numeric( $number );
        if ( null === $decimals ) {
            // Preserve significant decimal data rather than truncate to an
            // integer before deciding the unit (28.7 must not become 28).
            $raw = rtrim( sprintf( '%.10F', $value ), '0' );
            $dot = strpos( $raw, '.' );
            $decimals = false === $dot ? 0 : strlen( $raw ) - $dot - 1;
        }
        if ( ! is_int( $decimals ) || $decimals < 0 || $decimals > 10 ) {
            throw new \InvalidArgumentException( 'UI decimal precision must be an integer from 0 to 10.' );
        }
        // Both currently supported display locales use comma grouping and a
        // decimal point. Never inherit a conflicting WordPress user locale.
        return number_format( $value, $decimals, '.', ',' );
    }

    public static function count( $number, $unit = 'item' ) {
        return self::unit( $number, $unit );
    }

    public static function unit( $number, $unit, $decimals = null ) {
        self::numeric( $number );
        if ( ! isset( self::$units[ $unit ] ) ) {
            throw new \InvalidArgumentException( 'UI unit must be explicitly registered.' );
        }
        $labels = self::$units[ $unit ];
        $formatted = self::number( $number, $decimals );
        if ( Admin_UI_Localization::japanese_selected() ) { return $formatted . $labels[2]; }
        // Explicit precision may render 1.04 as 1.0. Agreement belongs to the
        // displayed number, never an integer cast of the underlying fraction.
        // Default precision preserves significant fractional count data.
        $displayed_number = (float) str_replace( ',', '', $formatted );
        return $formatted . ' ' . $labels[ 1.0 === $displayed_number ? 0 : 1 ];
    }

    /** Metric values retain their data format; labels live in whole templates. */
    public static function metric_value( $value, $format ) {
        $number = self::numeric( $value );
        switch ( (string) $format ) {
            case 'count':
            case 'number': return self::number( $value, 0 );
            case 'percent': return self::number( $value, 1 ) . '%';
            case 'rate': return self::number( $number * 100, 1 ) . '%';
            case 'position': return $number > 0 ? self::number( $value, 1 ) : '—';
            case 'seconds': return self::unit( $value, 'second', 0 );
            case 'days': return self::unit( $value, 'day', 0 );
            case 'articles': return self::unit( $value, 'article', 0 );
            case 'links': return self::unit( $value, 'link', 0 );
            case 'risk_score': return self::number( $value, 0 ) . '/100';
        }
        return self::number( $value, 1 );
    }

    public static function metric_change( $current, $previous, $format, $lower_is_better = false, $unit = null ) {
        if ( null === $previous ) { return array( 'label' => '', 'tone' => 'neutral' ); }
        $current = self::numeric( $current );
        $previous = self::numeric( $previous );
        $delta = $current - $previous;
        if ( 'position' === (string) $format && ( $current <= 0 || $previous <= 0 ) ) {
            return array( 'label' => '', 'tone' => 'neutral' );
        }
        if ( abs( $delta ) < 0.000001 ) { return array( 'label' => self::text( '変化なし' ), 'tone' => 'neutral' ); }
        if ( 'position' === (string) $format ) {
            $improved = $lower_is_better ? $delta < 0 : $delta > 0;
            return array(
                'label' => self::text( $improved ? '{positions}改善' : '{positions}低下', array( 'positions' => self::unit( abs( $delta ), 'position', 1 ) ) ),
                'tone' => $improved ? 'improved' : 'declined',
            );
        }
        // Counts, CTR and engagement are contextual signals. Preserve the
        // existing neutral semantics rather than turn an increase into success.
        if ( 'percent' === (string) $format || 'rate' === (string) $format ) {
            $points = 'rate' === (string) $format ? $delta * 100 : $delta;
            if ( 0.0 === round( $points, 1 ) ) { return array( 'label' => self::text( 'ほぼ変化なし' ), 'tone' => 'neutral' ); }
            return array( 'label' => ( $points > 0 ? '+' : '' ) . self::unit( $points, 'percentage-point', 1 ), 'tone' => 'neutral' );
        }
        if ( abs( $previous ) < 0.000001 ) {
            // The baseline is displayed separately exactly once by the metric
            // renderer; this field is the delta, never another baseline sentence.
            $value = null !== $unit && in_array( (string) $format, array( 'count', 'number' ), true )
                ? self::unit( $delta, (string) $unit, 0 ) : self::metric_value( $delta, $format );
            return array( 'label' => ( $delta > 0 ? '+' : '' ) . $value, 'tone' => 'neutral' );
        }
        $rate = ( $delta / abs( $previous ) ) * 100;
        if ( 0.0 === round( $rate, 1 ) ) { return array( 'label' => self::text( 'ほぼ変化なし' ), 'tone' => 'neutral' ); }
        return array( 'label' => ( $rate > 0 ? '+' : '' ) . self::number( $rate, 1 ) . '%', 'tone' => 'neutral' );
    }

    public static function text( $source, array $args = array() ) {
        return self::format( (string) $source, $args, false );
    }

    public static function html( $source, array $args = array() ) {
        $formatted = self::format( (string) $source, $args, true );
        return self::safe_html( $formatted );
    }

    public static function allowed_html_policy() {
        $allowed = function_exists( 'wp_kses_allowed_html' ) ? wp_kses_allowed_html( 'post' ) : array();
        // Source-owned glossary dialogs use buttons, which the generic
        // post-content policy does not promise to retain. Permit only the
        // exact nonexecuting control/ARIA attributes from that renderer.
        $shared = array( 'class' => true, 'id' => true, 'title' => true, 'role' => true, 'hidden' => true, 'aria-label' => true, 'aria-hidden' => true, 'aria-expanded' => true, 'aria-controls' => true, 'data-aedfw-locale-preserve' => true );
        $allowed['span'] = array_merge( $allowed['span'] ?? array(), $shared, array( 'data-marr-term-help' => true, 'data-marr-term-help-bubble' => true ) );
        $allowed['button'] = array_merge( $shared, array( 'type' => true, 'data-marr-term-help-toggle' => true, 'data-marr-term-help-close' => true ) );
        return $allowed;
    }

    private static function safe_html( $value ) {
        if ( function_exists( 'wp_kses' ) ) {
            return wp_kses( (string) $value, self::allowed_html_policy() );
        }
        return function_exists( 'wp_kses_post' ) ? wp_kses_post( (string) $value ) : self::escape( $value );
    }

    private static function escape( $value ) {
        return function_exists( 'esc_html' ) ? esc_html( (string) $value ) : htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' );
    }

    private static function argument( $arg, $html ) {
        $type = 'text';
        $options = array();
        if ( is_array( $arg ) ) {
            if ( ! isset( $arg['type'] ) || ! array_key_exists( 'value', $arg ) ) {
                throw new \InvalidArgumentException( 'UI typed arguments require type and value.' );
            }
            $options = $arg;
            $type = (string) $arg['type'];
            $arg = $arg['value'];
        }
        switch ( $type ) {
            case 'text':
            case 'user':
                if ( ! is_scalar( $arg ) && null !== $arg ) { throw new \InvalidArgumentException( 'UI text must be scalar.' ); }
                $value = (string) $arg;
                if ( ! $html ) { return $value; }
                $value = self::escape( $value );
                return 'user' === $type ? '<span data-aedfw-locale-preserve="user-content">' . $value . '</span>' : $value;
            case 'ui':
                $value = Admin_UI_Localization::translate_known( (string) $arg );
                return $html ? self::escape( $value ) : $value;
            case 'number':
                $value = self::number( $arg, $options['decimals'] ?? null );
                return $html ? self::escape( $value ) : $value;
            case 'count':
            case 'unit':
                $value = self::unit( $arg, $options['unit'] ?? 'item', $options['decimals'] ?? null );
                return $html ? self::escape( $value ) : $value;
            case 'url':
                if ( ! $html ) { return (string) $arg; }
                return function_exists( 'esc_url' ) ? esc_url( (string) $arg ) : self::escape( $arg );
            case 'html':
                if ( ! $html ) { throw new \InvalidArgumentException( 'HTML values require html() formatting.' ); }
                // Product renderer output only; article/user text belongs in
                // the user type, which creates a preserved escaped span.
                return self::safe_html( $arg );
            default:
                throw new \InvalidArgumentException( 'Unknown UI argument type.' );
        }
    }

    private static function format( $source, array $args, $html ) {
        $template = Admin_UI_Localization::translate_known( $source );
        // A catalog entry must not silently remove/reassign a data slot. Named
        // source and target templates keep precisely the same slot identities.
        preg_match_all( '/\{([a-zA-Z][a-zA-Z0-9_]*)\}/', $source, $source_slots );
        preg_match_all( '/\{([a-zA-Z][a-zA-Z0-9_]*)\}/', $template, $target_slots );
        $source_names = array_unique( $source_slots[1] );
        $target_names = array_unique( $target_slots[1] );
        sort( $source_names ); sort( $target_names );
        if ( $source_names !== $target_names ) { throw new \InvalidArgumentException( 'UI catalog changed named argument identities.' ); }
        $values = array();
        foreach ( $args as $key => $arg ) { $values[ $key ] = self::argument( $arg, $html ); }
        if ( preg_match( '/\{[a-zA-Z][a-zA-Z0-9_]*\}/', $template ) ) {
            return preg_replace_callback( '/\{([a-zA-Z][a-zA-Z0-9_]*)\}/', static function ( $match ) use ( $values ) {
                if ( ! array_key_exists( $match[1], $values ) ) { throw new \InvalidArgumentException( 'Missing UI named argument.' ); }
                return (string) $values[ $match[1] ];
            }, $template );
        }
        if ( empty( $values ) ) { return $template; }
        // Existing printf templates remain compatible, including reordered
        // positional slots; values are inserted only after template selection.
        return vsprintf( $template, array_values( $values ) );
    }
}
