<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only inventory of external dependencies used by Editorial Task Advisor.
 *
 * This registry contains public compatibility metadata only. It is not a
 * credential store, it does not make network requests, and it does not change
 * runtime state merely because a dependency is listed here.
 */
final class Dependency_Registry {
	const CONTRACT_VERSION = 'dependency-registry-v1';

	public static function descriptors() {
		$rows = array(
			'wordpress-core' => array(
				'id' => 'wordpress-core',
				'provider' => 'WordPress',
				'component' => 'WordPress Core',
				'usage' => 'Plugin runtime platform and admin/runtime APIs.',
				'supported_versions' => '>=6.8; tested through the 7.1 series in this source line',
				'documentation_url' => 'https://developer.wordpress.org/',
				'changelog_release_feed' => 'https://wordpress.org/news/category/releases/feed/',
				'security_advisory_source' => 'https://wordpress.org/news/category/security/',
				'github_repository' => 'https://github.com/WordPress/wordpress-develop',
				'auth_type' => 'none',
				'endpoint' => '',
				'criticality' => 'critical',
				'fallback' => 'none',
				'affected_modules' => array(),
				'credential_owner' => 'none',
				'last_verified' => '2026-08-20',
				'deprecation_state' => 'active',
				'sunset_date' => '',
			),
			'freemius-sdk' => array(
				'id' => 'freemius-sdk',
				'provider' => 'Freemius',
				'component' => 'Freemius WordPress SDK',
				'usage' => 'Licensing/account and premium update distribution boundary.',
				'supported_versions' => '2.13.5 pinned by Composer in this source line',
				'documentation_url' => 'https://freemius.com/help/documentation/wordpress-sdk/',
				'changelog_release_feed' => 'https://github.com/Freemius/wordpress-sdk/releases',
				'security_advisory_source' => 'https://github.com/Freemius/wordpress-sdk/security',
				'github_repository' => 'https://github.com/Freemius/wordpress-sdk',
				'auth_type' => 'product-license-and-sdk',
				'endpoint' => 'https://api.freemius.com',
				'criticality' => 'high',
				'fallback' => 'free-features-remain-local; premium-account/update operations may pause',
				'affected_modules' => array( 'licensing.account', 'updates.premium' ),
				'credential_owner' => 'split-vendor-and-site-owner',
				'last_verified' => '2026-08-20',
				'deprecation_state' => 'active',
				'sunset_date' => '',
			),
			'wordpress-mcp-adapter' => array(
				'id' => 'wordpress-mcp-adapter',
				'provider' => 'WordPress',
				'component' => 'WordPress MCP Adapter',
				'usage' => 'Optional read-only external-AI transport when explicitly enabled.',
				'supported_versions' => '0.6.1 only; canonical standalone active plugin with coherent implementation identity',
				'documentation_url' => 'https://github.com/WordPress/mcp-adapter',
				'changelog_release_feed' => 'https://github.com/WordPress/mcp-adapter/releases',
				'security_advisory_source' => 'https://github.com/WordPress/mcp-adapter/security',
				'github_repository' => 'https://github.com/WordPress/mcp-adapter',
				'auth_type' => 'wordpress-role-and-explicit-opt-in',
				'endpoint' => '',
				'criticality' => 'high',
				'fallback' => 'disable only the optional read-only MCP transport',
				'affected_modules' => array( 'external-ai.mcp-readonly' ),
				'credential_owner' => 'site-owner',
				'last_verified' => '2026-08-20',
				'deprecation_state' => 'active',
				'sunset_date' => '',
			),
		);
		if ( defined( 'MARR_DIR' ) && is_file( MARR_DIR . 'editorial/dependency-openai.php' ) ) {
			$rows['openai-api'] = require MARR_DIR . 'editorial/dependency-openai.php';
		}
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'marr_dependency_registry', $rows );
			if ( is_array( $filtered ) ) {
				$rows = $filtered;
			}
		}
		return $rows;
	}

	public static function all() {
		$out = array();
		foreach ( self::descriptors() as $id => $row ) {
			$normalized = self::normalize( (string) $id, $row );
			if ( ! empty( $normalized ) ) {
				$out[ $normalized['id'] ] = $normalized;
			}
		}
		return $out;
	}

	public static function get( $id ) {
		$id = strtolower( trim( (string) $id ) );
		$all = self::all();
		return isset( $all[ $id ] ) ? $all[ $id ] : array();
	}

	public static function validate() {
		$raw = self::descriptors();
		$errors = array();
		foreach ( $raw as $id => $row ) {
			if ( empty( self::normalize( (string) $id, $row ) ) ) {
				$errors[] = (string) $id;
			}
		}
		return array(
			'ok' => empty( $errors ),
			'errors' => $errors,
			'count' => count( self::all() ),
			'contract_version' => self::CONTRACT_VERSION,
		);
	}

	public static function module_allowed( $dependency_id, $module ) {
		$row = self::get( $dependency_id );
		return ! empty( $row ) && in_array( (string) $module, (array) $row['affected_modules'], true );
	}

	private static function normalize( $key, $row ) {
		if ( ! is_array( $row ) ) {
			return array();
		}
		$id = strtolower( trim( (string) ( isset( $row['id'] ) ? $row['id'] : $key ) ) );
		if ( ! preg_match( '/^[a-z][a-z0-9-]{1,63}$/', $id ) || $id !== strtolower( trim( $key ) ) ) {
			return array();
		}
		$required = array(
			'provider', 'component', 'usage', 'supported_versions', 'documentation_url',
			'changelog_release_feed', 'security_advisory_source', 'github_repository',
			'auth_type', 'endpoint', 'criticality', 'fallback', 'affected_modules',
			'credential_owner', 'last_verified', 'deprecation_state', 'sunset_date',
		);
		foreach ( $required as $field ) {
			if ( ! array_key_exists( $field, $row ) ) {
				return array();
			}
		}
		$criticality = strtolower( trim( (string) $row['criticality'] ) );
		if ( ! in_array( $criticality, array( 'info', 'notice', 'high', 'critical' ), true ) ) {
			return array();
		}
		$modules = array();
		foreach ( (array) $row['affected_modules'] as $module ) {
			$module = strtolower( trim( (string) $module ) );
			if ( ! preg_match( '/^[a-z][a-z0-9-]*(?:\.[a-z][a-z0-9-]*)+$/', $module ) ) {
				return array();
			}
			$modules[] = $module;
		}
		$modules = array_values( array_unique( $modules ) );
		return array(
			'id' => $id,
			'provider' => trim( (string) $row['provider'] ),
			'component' => trim( (string) $row['component'] ),
			'usage' => trim( (string) $row['usage'] ),
			'supported_versions' => trim( (string) $row['supported_versions'] ),
			'documentation_url' => trim( (string) $row['documentation_url'] ),
			'changelog_release_feed' => trim( (string) $row['changelog_release_feed'] ),
			'security_advisory_source' => trim( (string) $row['security_advisory_source'] ),
			'github_repository' => trim( (string) $row['github_repository'] ),
			'auth_type' => trim( (string) $row['auth_type'] ),
			'endpoint' => trim( (string) $row['endpoint'] ),
			'criticality' => $criticality,
			'fallback' => trim( (string) $row['fallback'] ),
			'affected_modules' => $modules,
			'credential_owner' => trim( (string) $row['credential_owner'] ),
			'last_verified' => trim( (string) $row['last_verified'] ),
			'deprecation_state' => strtolower( trim( (string) $row['deprecation_state'] ) ),
			'sunset_date' => trim( (string) $row['sunset_date'] ),
			'registry_contract' => self::CONTRACT_VERSION,
		);
	}
}
