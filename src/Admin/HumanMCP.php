<?php
namespace MARR\Rebuild\Admin;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Explicit-human MCP lifecycle checks; no service/cron policy is inferred here. */
final class HumanMCP {
	public static function authorization( $provision, array &$receipt ) {
		$actor = get_current_user_id();
		$receipt = array( 'target_user_id' => null, 'created_user_id' => 0, 'user_update_attempted' => false, 'user_create_attempted' => false, 'role_reconciliation_attempted' => false, 'credential_create_attempted' => false, 'credential_create_verified' => false, 'delete_attempts' => array(), 'deleted_verified' => array() );
		if ( $actor < 1 || ! current_user_can( 'manage_options' ) ) { return self::permission_error(); }
		$initial = self::descriptor();
		if ( is_wp_error( $initial ) ) { return $initial; }
		$allowed = self::preflight( $initial, $provision );
		if ( is_wp_error( $allowed ) ) { return $allowed; }
		$expected = (int) $initial['id']; $receipt['target_user_id'] = $expected;
		return static function ( $stage, $user_id = 0, $uuid = '' ) use ( $actor, $provision, &$expected, &$receipt ) {
			if ( get_current_user_id() !== $actor || ! current_user_can( 'manage_options' ) ) { return self::permission_error(); }
			$user_id = (int) $user_id;
			if ( 'created' === $stage ) {
				if ( ! $provision || $expected !== 0 || $user_id < 1 ) { return self::target_error(); }
				$expected = $user_id; $receipt['created_user_id'] = $user_id; $receipt['target_user_id'] = $user_id;
			}
			$current = self::descriptor();
			if ( is_wp_error( $current ) ) { return $current; }
			if ( (int) $current['id'] !== $expected ) { return self::target_error(); }
			if ( 'before_role' === $stage || 'before_create' === $stage ) {
				if ( ! $provision || ( 'before_create' === $stage && $expected !== 0 ) ) { return self::target_error(); }
				$result = self::preflight( $current, true );
				if ( true === $result ) { $receipt[ 'before_role' === $stage ? 'role_reconciliation_attempted' : 'user_create_attempted' ] = true; }
				return $result;
			}
			if ( 'absent' === $stage ) { return $expected === 0 && $user_id === 0 ? true : self::target_error(); }
			if ( $user_id < 1 || $user_id !== $expected ) { return self::target_error(); }
			if ( in_array( $stage, array( 'existing', 'created' ), true ) ) {
				if ( ! $provision ) { return self::target_error(); }
				$result = self::preflight( $current, true );
				if ( true === $result && 'existing' === $stage ) { $receipt['user_update_attempted'] = true; }
				return $result;
			}
			if ( $provision && ! self::safe_reader( $user_id ) ) { return self::target_error(); }
			if ( 'user_ready' === $stage ) { return $provision ? true : self::target_error(); }
			if ( ! current_user_can( 'list_app_passwords', $user_id ) ) { return self::permission_error(); }
			if ( 'list' === $stage ) { return true; }
			if ( 'revocation_complete' === $stage ) { return in_array( \MARR\MCP_Bridge::APP_PASSWORD_NAME, $current['items'], true ) ? self::target_error() : true; }
			if ( in_array( $stage, array( 'delete', 'deleted', 'created_password' ), true ) ) {
				if ( ! is_string( $uuid ) || ! wp_is_uuid( $uuid ) ) { return self::target_error(); }
				$entry = $current['items'][ $uuid ] ?? null;
				if ( 'deleted' === $stage ) {
					if ( null !== $entry ) { return self::target_error(); }
					$receipt['deleted_verified'][] = $uuid; return true;
				}
				if ( null === $entry || $entry !== \MARR\MCP_Bridge::APP_PASSWORD_NAME ) { return self::target_error(); }
				if ( 'created_password' === $stage ) {
					if ( ! $provision || ! $receipt['credential_create_attempted'] ) { return self::target_error(); }
					$managed = array_filter( $current['items'], static function ( $name ) { return $name === \MARR\MCP_Bridge::APP_PASSWORD_NAME; } );
					if ( count( $managed ) !== 1 ) { return self::target_error(); }
					$receipt['credential_create_verified'] = true; return true;
				}
				if ( ! current_user_can( 'delete_app_password', $user_id, $uuid ) ) { return self::permission_error(); }
				$receipt['delete_attempts'][] = $uuid; return true;
			}
			if ( 'create_password' === $stage ) {
				if ( ! $provision || ! current_user_can( 'create_app_password', $user_id ) ) { return self::permission_error(); }
				if ( in_array( \MARR\MCP_Bridge::APP_PASSWORD_NAME, $current['items'], true ) ) { return self::target_error(); }
				$receipt['credential_create_attempted'] = true; return true;
			}
			return self::target_error();
		};
	}

	private static function preflight( array $state, $provision ) {
		$id = (int) $state['id'];
		if ( $provision && ( ! current_user_can( 'promote_users' ) || ( $id === 0 && ! current_user_can( 'create_users' ) ) ) ) { return self::permission_error(); }
		if ( $id === 0 ) { return true; }
		if ( ! current_user_can( 'list_app_passwords', $id ) ) { return self::permission_error(); }
		if ( $provision && ( ! current_user_can( 'edit_user', $id ) || ! current_user_can( 'promote_user', $id ) || ! current_user_can( 'create_app_password', $id ) ) ) { return self::permission_error(); }
		foreach ( $state['items'] as $uuid => $name ) {
			if ( $name === \MARR\MCP_Bridge::APP_PASSWORD_NAME && ! current_user_can( 'delete_app_password', $id, $uuid ) ) { return self::permission_error(); }
		}
		return true;
	}

	/** Checked raw reads avoid the core list API's legacy UUID-writing side effect. */
	private static function descriptor() {
		global $wpdb;
		try {
			$db = new \MARR\Rebuild\Database\Connection( $wpdb );
			$owners = $db->get_results( $db->prepare( 'SELECT user_id FROM %i WHERE meta_key=%s AND meta_value=%s ORDER BY umeta_id ASC LIMIT 2', $wpdb->usermeta, \MARR\MCP_Bridge::SERVICE_USER_META, '1' ), ARRAY_A );
			if ( count( $owners ) === 0 ) { return array( 'id' => 0, 'items' => array() ); }
			if ( count( $owners ) !== 1 || ! preg_match( '/\A[1-9][0-9]*\z/D', (string) $owners[0]['user_id'] ) ) { return self::target_error(); }
			$id = (int) $owners[0]['user_id'];
			if ( $id < 1 || (string) $id !== (string) $owners[0]['user_id'] || $id === get_current_user_id() ) { return self::target_error(); }
			$user = $db->get_row( $db->prepare( 'SELECT ID FROM %i WHERE ID=%d', $wpdb->users, $id ), ARRAY_A );
			if ( ! is_array( $user ) || (int) $user['ID'] !== $id ) { return self::target_error(); }
			if ( is_multisite() && is_super_admin( $id ) ) { return self::target_error(); }
			if ( ! current_user_can( 'list_app_passwords', $id ) ) { return self::permission_error(); }
			if ( ! class_exists( '\\WP_Application_Passwords' ) ) { return self::target_error(); }
			$rows = $db->get_results( $db->prepare( 'SELECT meta_key,meta_value FROM %i WHERE user_id=%d AND meta_key IN (%s,%s) ORDER BY umeta_id ASC', $wpdb->usermeta, $id, \MARR\MCP_Bridge::SERVICE_USER_META, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS ), ARRAY_A );
			$marker = 0; $password_rows = 0; $items = array();
			foreach ( $rows as $row ) {
				if ( $row['meta_key'] === \MARR\MCP_Bridge::SERVICE_USER_META ) {
					if ( ++$marker !== 1 || $row['meta_value'] !== '1' ) { return self::target_error(); }
					continue;
				}
				if ( ++$password_rows !== 1 ) { return self::target_error(); }
				$passwords = maybe_unserialize( $row['meta_value'] );
				if ( ! is_array( $passwords ) ) { return self::target_error(); }
				foreach ( $passwords as $item ) {
					if ( ! is_array( $item ) || ! isset( $item['uuid'], $item['name'], $item['password'] ) || ! is_string( $item['uuid'] ) || ! wp_is_uuid( $item['uuid'] ) || ! is_string( $item['name'] ) || ! is_string( $item['password'] ) || '' === $item['password'] || array_key_exists( $item['uuid'], $items ) ) { return self::target_error(); }
					$items[ $item['uuid'] ] = $item['name'];
				}
			}
			return $marker === 1 ? array( 'id' => $id, 'items' => $items ) : self::target_error();
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) { return self::target_error(); }
	}


	/** Fresh durable role/cap checks before a human path can issue credentials. */
	private static function safe_reader( $id ) {
		global $wpdb;
		try {
			$db = new \MARR\Rebuild\Database\Connection( $wpdb );
			$rows = $db->get_results( $db->prepare( 'SELECT meta_value FROM %i WHERE user_id=%d AND meta_key=%s ORDER BY umeta_id ASC LIMIT 2', $wpdb->usermeta, $id, $wpdb->get_blog_prefix() . 'capabilities' ), ARRAY_A );
			if ( count( $rows ) !== 1 || maybe_unserialize( $rows[0]['meta_value'] ) !== array( \MARR\MCP_Bridge::READER_ROLE => true ) ) { return false; }
			$row = $db->get_row( $db->prepare( 'SELECT option_value FROM %i WHERE option_name=%s LIMIT 1', $wpdb->options, $wpdb->get_blog_prefix() . 'user_roles' ), ARRAY_A );
			$roles = is_array( $row ) ? maybe_unserialize( $row['option_value'] ) : null;
			$caps = is_array( $roles ) ? ( $roles[ \MARR\MCP_Bridge::READER_ROLE ]['capabilities'] ?? null ) : null;
			if ( ! is_array( $caps ) ) { return false; }
			$active = array_keys( array_filter( $caps ) ); sort( $active, SORT_STRING );
			$required = array( 'read', \MARR\MCP_Bridge::READ_CAPABILITY ); sort( $required, SORT_STRING );
			return $active === $required;
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) { return false; }
	}

	private static function permission_error() {
		return new \WP_Error( 'marr_mcp_human_permission', __( 'MCP接続用ユーザーと認証情報を管理する権限がありません。サイト管理者にユーザーとApplication Passwordの権限を確認してください。', 'editorial-task-advisor' ), array( 'status' => 403 ) );
	}
	private static function target_error() {
		return new \WP_Error( 'marr_mcp_human_target', __( 'MCP接続用ユーザーまたは認証情報を安全に確認できません。同じ操作を繰り返さず、WordPressのユーザーと認証情報を確認してください。', 'editorial-task-advisor' ), array( 'status' => 409 ) );
	}
}
