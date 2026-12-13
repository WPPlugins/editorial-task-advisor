<?php
namespace MARR;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Expandable inventory for external-AI access into MARR.
 *
 * The registry describes connection transports. It does not grant authority by
 * itself. Every transport remains responsible for authentication, permissions,
 * allowlists and fail-closed behavior. MCP is the first real transport.
 */
final class External_AI_Registry {
	const VERSION = 'external-ai-registry-v2';

	public static function status() {
		$transports = self::transports();
		$active = 0;
		$attention = 0;
		foreach ( $transports as $row ) {
			if ( Connection_State::ACTIVE === (string) ( $row['state'] ?? '' ) ) { ++$active; }
			if ( Connection_State::ATTENTION === (string) ( $row['state'] ?? '' ) ) { ++$attention; }
		}
		return array(
			'version' => self::VERSION,
			'transports' => $transports,
			'supported_transport_count' => count( $transports ),
			'active_transport_count' => $active,
			'attention_transport_count' => $attention,
			'default_transport' => 'mcp',
			'authority_model' => 'transport-cannot-expand-authority',
		);
	}

	public static function transports() {
		return array( 'mcp' => self::mcp() );
	}

	public static function get( $id ) {
		$id = sanitize_key( (string) $id );
		$all = self::transports();
		return isset( $all[ $id ] ) ? $all[ $id ] : array();
	}

	private static function mcp() {
		$status = MCP_Bridge::status();
		$enabled = ! empty( $status['enabled'] );
		$compatible = ! empty( $status['dependency_compatible'] );
		$role_ready = ! empty( $status['reader_role_ready'] );
		if ( ! $enabled ) {
			$state = Connection_State::OFF;
		} elseif ( ! $compatible || ! $role_ready ) {
			$state = Connection_State::ATTENTION;
		} else {
			// The MCP server is ready to accept authenticated read-only clients.
			// Do not claim that a particular external AI is currently connected.
			$state = Connection_State::CONNECTED_INACTIVE;
		}
		return array(
			'id' => 'mcp',
			'label' => 'MCP',
			'state' => $state,
			'enabled' => $enabled,
			'dependency_compatible' => $compatible,
			'reader_role_ready' => $role_ready,
			'allowlist_count' => (int) ( $status['allowlist_count'] ?? count( MCP_Bridge::allowlist() ) ),
			'allowlist' => MCP_Bridge::allowlist(),
			'endpoint_url' => (string) ( $status['endpoint_url'] ?? '' ),
			'managed_by_constant' => ! empty( $status['managed_by_constant'] ),
			'direction' => 'inbound-read-only',
			'publication_authority' => 'none',
			'replacement_authority' => 'none',
			'deletion_authority' => 'none',
			'settings_write_authority' => 'none',
			'budget_write_authority' => 'none',
			'paid_generation_authority' => 'none',
			'bridge' => $status,
		);
	}
}
