<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Fail-closed resolver shared by UI and every execution surface. */
final class Entitlement_Resolver {
	const CONTRACT_VERSION = 'entitlement-resolver-v1';

	public static function resolve( $capability, array $context = array() ) {
		$capability = (string) $capability;
		$definition = Capability_Registry::get( $capability );
		$surface = sanitize_key( (string) ( $context['surface'] ?? 'ui' ) );
		if ( empty( $definition ) ) {
			return self::decision( false, 'unknown_capability', $capability, $surface, array(), array(), array() );
		}
		if ( ! in_array( $surface, (array) $definition['surfaces'], true ) ) {
			return self::decision( false, 'surface_not_allowed', $capability, $surface, $definition, array(), array() );
		}
		$package = Package_Inclusion_Policy::availability( (string) $definition['component'] );
		if ( empty( $package['available'] ) ) {
			return self::decision( false, (string) $package['reason'], $capability, $surface, $definition, $package, array() );
		}
		return self::decision( true, 'allowed_free', $capability, $surface, $definition, $package, Commercial::entitlement_state() );
	}

	private static function decision( $allowed, $reason, $capability, $surface, array $definition, array $package, array $entitlement ) {
		return array(
			'allowed' => (bool) $allowed,
			'reason' => (string) $reason,
			'capability' => (string) $capability,
			'surface' => (string) $surface,
			'required_entitlement' => (string) ( $definition['entitlement'] ?? '' ),
			'component' => (string) ( $definition['component'] ?? '' ),
			'license_loss' => (string) ( $definition['license_loss'] ?? '' ),
			'human_approval' => ! empty( $definition['human_approval'] ),
			'package' => $package,
			'entitlement_code' => (string) ( $entitlement['code'] ?? '' ),
			'registry_contract' => Capability_Registry::CONTRACT_VERSION,
			'resolver_contract' => self::CONTRACT_VERSION,
		);
	}

	public static function can( $capability, $surface = 'ui', array $context = array() ) {
		$context['surface'] = (string) $surface;
		$decision = self::resolve( $capability, $context );
		return ! empty( $decision['allowed'] );
	}

	public static function gate( $capability, $surface = 'admin_post', array $context = array() ) {
		$context['surface'] = (string) $surface;
		$decision = self::resolve( $capability, $context );
		if ( ! empty( $decision['allowed'] ) ) {
			return true;
		}
		$reason = (string) ( $decision['reason'] ?? 'denied' );
		if ( 'contract_only' === $reason ) {
			$message = 'この機能は共通契約だけが確定しており、実行機能はまだ実装されていません。';
		} elseif ( in_array( $reason, array( 'not_in_package', 'physical_requirement_missing' ), true ) ) {
			$message = 'この操作に必要な実装は現在のパッケージに含まれていません。既存の投稿・設定・履歴は変更しません。';
		} else {
			$message = 'この操作を許可するCapabilityを確認できないため、安全のため実行しません。';
		}
		return new \WP_Error( 'marr_capability_' . sanitize_key( $reason ), $message, $decision );
	}
}
