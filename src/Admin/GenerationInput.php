<?php
namespace MARR\Rebuild\Admin;

if ( ! defined( 'ABSPATH' ) ) { exit; }

final class GenerationInput {
    /** Optional fields distinguish absent/empty from present but invalid. */
    public static function token( array $fields, $key, $pattern, $limit ) {
        if ( ! array_key_exists( $key, $fields ) ) { return ''; }
        $posted = $fields[ $key ];
        if ( ! is_string( $posted ) || strlen( $posted ) > $limit ) { return null; }
        $value = wp_unslash( $posted );
        if ( '' === $value ) { return ''; }
        $clean = sanitize_text_field( $value );
        return $value === $clean && preg_match( $pattern, $clean ) === 1 ? $clean : null;
    }

    /** Only the presentation override fields cross this request boundary. */
    public static function presentation_override( array $post ) {
        $inputs = array_intersect_key( $post, array( 'presentation_mode' => true, 'article_presentation_override' => true ) );
        if ( array_key_exists( 'presentation_mode', $inputs ) && ! is_string( $inputs['presentation_mode'] ) ) {
            return new \WP_Error( 'marr_presentation_mode', '今回の記事に使う書き方を選び直してください。' );
        }
        return \MARR\Content_Rules::presentation_override_from_request( wp_unslash( $inputs ) );
    }

    /** Must not trim, change case, or sanitize-and-rewrite an integrity-bound identifier. */
    public static function cover_field( array $post, $key ) {
        if ( in_array( $key, array( 'post_id', 'job_id', 'max_cost_microusd' ), true ) ) {
            $value = self::token( $post, $key, '/^[1-9][0-9]{0,9}$/D', 10 );
            return is_string( $value ) && '' !== $value && $value === (string) (int) $value ? (int) $value : null;
        }
        if ( 'operation_uuid' === $key ) {
            $value = self::token( $post, $key, '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', 36 );
        } elseif ( in_array( $key, array( 'quote_sha256', 'settings_sha256', 'target_sha256' ), true ) ) {
            $value = self::token( $post, $key, '/^[a-f0-9]{64}$/D', 64 );
        } else {
            return null;
        }
        return '' === $value ? null : $value;
    }

    /** Bound the slashed transport before passing the canonical JSON to its verifier. */
    public static function confirmation_json( array $post ) {
        if ( ! array_key_exists( 'fixed_evidence_input_json', $post ) ) { return ''; }
        $value = $post['fixed_evidence_input_json'];
        if ( '' === $value ) { return ''; }
        if ( ! defined( '\MARR\New_Article_Research::FIXED_EVIDENCE_REVIEW_JSON_BYTES' ) ) { return null; }
        $limit = \MARR\New_Article_Research::FIXED_EVIDENCE_REVIEW_JSON_BYTES;
        if ( ! is_string( $value ) || strlen( $value ) > 2 * $limit ) { return null; }
        $json = wp_unslash( $value );
        if ( strlen( $json ) > $limit || 1 !== preg_match( '//u', $json ) || false !== strpos( $json, "\0" ) ) { return null; }
        // The domain verifier owns canonical JSON/nonce comparison and receives the original transport.
        return $value;
    }

    /** The domain verifier still validates bindings, data shape, URL, size, dates and cost. */
    public static function evidence_form( array $post ) {
        $accepted = array( 'fixed_evidence_review_confirmed', 'fixed_evidence_max_cost_usd', 'fixed_evidence_input_mode', 'fixed_evidence_sources_json' );
        $out = array();
        foreach ( $post as $key => $value ) {
            if ( ! is_string( $key ) ) { continue; }
            if ( 0 === strpos( $key, 'fixed_evidence_source_' ) ) {
                if ( ! preg_match( '/^fixed_evidence_source_[1-8]_(url|title|text|retrieved_at)$/D', $key ) ) {
                    return new \WP_Error( 'marr_fixed_evidence_form_source', '資料は8件以内で入力してください。' );
                }
            } elseif ( ! in_array( $key, $accepted, true ) ) {
                continue;
            }
            if ( ! is_string( $value ) ) {
                return new \WP_Error( 'marr_fixed_evidence_form_source', '資料の入力形式を確認できません。' );
            }
            // Source text and JSON are data, not HTML. Their validated bytes are fingerprinted.
            $out[ $key ] = wp_unslash( $value );
        }
        return $out;
    }

    public static function confirm( $posted, $run_id, $nonce ) {
        if ( ! is_callable( array( '\MARR\New_Article_Research', 'fixed_evidence_from_confirmation' ) ) ) { return null; }
        return \MARR\New_Article_Research::fixed_evidence_from_confirmation( $posted, $run_id, $nonce );
    }
}
