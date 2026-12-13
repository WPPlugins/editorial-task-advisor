<?php
namespace MARR;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Safe compatibility boundary for WordPress Core AI Client / Connectors.
 *
 * This adapter only inspects local registry/capability state. WordPress documents
 * is_supported_*() as deterministic capability matching that does not perform an
 * AI request. MARR's paid generation remains on its existing provider boundary
 * until provenance, budget, duplicate-send, source identity and recovery behavior
 * can be preserved through the provider-agnostic route.
 */
final class WP_AI_Client_Adapter {
    const VERSION = 'wp-ai-client-adapter-v2';

    public static function status() {
        $available = function_exists( 'wp_ai_client_prompt' );
        $connectors_available = function_exists( 'wp_get_connectors' );
        $providers = array();
        if ( $connectors_available ) {
            $connectors = wp_get_connectors();
            if ( is_array( $connectors ) ) {
                foreach ( $connectors as $id => $connector ) {
                    if ( ! is_array( $connector ) || 'ai_provider' !== (string) ( $connector['type'] ?? '' ) ) { continue; }
                    $provider_id = sanitize_key( (string) $id );
                    if ( '' === $provider_id ) { continue; }
                    $label = trim( wp_strip_all_tags( (string) ( $connector['name'] ?? $provider_id ) ) );
                    if ( '' === $label ) { $label = $provider_id; }
                    $providers[] = array( 'id' => $provider_id, 'label' => $label );
                }
            }
        }
        $text_supported = false;
        $image_supported = false;
        if ( $available ) {
            try {
                $builder = wp_ai_client_prompt( 'Editorial Task Advisor local capability check' );
                if ( is_object( $builder ) ) {
                    if ( method_exists( $builder, 'is_supported_for_text_generation' ) ) { $text_supported = (bool) $builder->is_supported_for_text_generation(); }
                    if ( method_exists( $builder, 'is_supported_for_image_generation' ) ) { $image_supported = (bool) $builder->is_supported_for_image_generation(); }
                }
            } catch ( \Throwable $e ) {
                $text_supported = false;
                $image_supported = false;
            }
        }
        return array(
            'available' => $available,
            'connectors_available' => $connectors_available,
            'active' => $available && ( $text_supported || $image_supported ),
            'core_api' => $available ? 'wp_ai_client_prompt' : '',
            'registered_providers' => $providers,
            'text_supported' => $text_supported,
            'image_supported' => $image_supported,
            'live_probe_performed' => false,
            'paid_generation_route' => 'existing-marr-provider',
            'reason' => $available
                ? 'WordPress標準AI基盤を検出しました。Connectorsの登録状況と、料金の発生しない対応可否判定をAI編集部へ反映します。記事本文・画像の有料生成は、AI編集部独自の予算・情報源・重複送信防止・回復条件を維持するため、現在も既存の安全経路を使用します。'
                : 'WordPress標準AI Clientを利用できない環境です。AI編集部の既存AI経路は引き続き利用できます。',
        );
    }

    public static function connectors_url() {
        return function_exists( 'wp_get_connectors' ) ? admin_url( 'options-connectors.php' ) : '';
    }
}
