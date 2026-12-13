<?php
namespace MARR;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Optional, fail-closed bridge from MARR read abilities to the official
 * WordPress MCP Adapter. The bridge is disabled by default and becomes active
 * only after an explicit administrator opt-in or a server-side policy constant.
 * It never vendors the MCP dependency,
 * never exposes write abilities, and never enables paid generation.
 */
final class MCP_Bridge {
	const VERSION = 'mcp-bridge-v1';
	const SERVER_ID = 'marr-readonly-editorial';
	const SERVER_NAMESPACE = 'marr-ai-editorial';
	const SERVER_ROUTE = 'mcp';
	const READ_CAPABILITY = 'marr_read_editorial_ai';
	const READER_ROLE = 'marr_mcp_reader';
	const MIN_ADAPTER_VERSION = '0.6.1';
	const ACCEPTED_ADAPTER_VERSION = '0.6.1';
	const SERVICE_USER_META = 'marr_mcp_service_user';
	const APP_PASSWORD_NAME = 'AI Editorial Desk MCP';
	const MAX_INITIALIZE_PARAMS_BYTES = 4096;
	private static $registered_adapter_ids = array();
	private static $session_write_guards = array();
	private static $default_discovery_registration_known = false;
	private static $default_discovery_configuration_known = false;
	const MAX_LEGACY_SESSION_ROW_BYTES = 2097152;

	public static function register_hooks() {
		if ( ! self::enabled() ) { return; }
		// Observe the public registration/configuration boundaries without changing them.
		add_filter( 'wp_register_ability_args', array( __CLASS__, 'capture_default_discovery_registration' ), 20, 2 );
		add_filter( 'mcp_adapter_default_server_config', array( __CLASS__, 'capture_default_discovery_configuration' ), 20, 1 );
		add_filter( 'mcp_adapter_pre_tool_call', array( __CLASS__, 'normalize_default_discovery_tool_arguments' ), 20, 4 );
		// The official adapter fires this while initializing its server registry.
		add_action( 'mcp_adapter_init', array( __CLASS__, 'register_server' ), 20, 1 );
		// Validate browser Origins before Adapter versions that collapse WP_Error to false.
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'guard_request_origin' ), 9, 3 );
		// Runs after the registered route permission callback, before Adapter storage.
		add_filter( 'rest_dispatch_request', array( __CLASS__, 'guard_initialize_params' ), 9, 4 );
		add_filter( 'rest_dispatch_request', array( __CLASS__, 'guard_session_storage' ), 10, 4 );
		// Role creation/reconciliation is an explicit-opt-in side effect and only
		// occurs in an authenticated administration request.
		add_action( 'admin_init', array( __CLASS__, 'maybe_reconcile_reader_role' ), 20 );
	}

	/** Capture only the selected native no-schema registration; return every arg unchanged. */
	public static function capture_default_discovery_registration( $args, $name ) {
		if ( 'mcp-adapter/discover-abilities' !== $name ) { return $args; }
		self::$default_discovery_registration_known = false;
		if ( ! is_array( $args ) || array_key_exists( 'input_schema', $args ) || array_key_exists( 'ability_class', $args ) || ! self::default_discovery_compatibility_ready() ) { return $args; }
		$class = 'WP\\MCP\\Abilities\\DiscoverAbilitiesAbility';
		if ( ( $args['execute_callback'] ?? null ) !== array( $class, 'execute' ) || ( $args['permission_callback'] ?? null ) !== array( $class, 'check_permission' ) || ! class_exists( $class, false ) ) { return $args; }
		try {
			$reflection = new \ReflectionClass( $class );
			$file = $reflection->getFileName();
			$expected = defined( 'WP_PLUGIN_DIR' ) ? realpath( WP_PLUGIN_DIR . '/mcp-adapter/includes/Abilities/DiscoverAbilitiesAbility.php' ) : false;
			$actual = is_string( $file ) ? realpath( $file ) : false;
			if ( ! is_string( $expected ) || $actual !== $expected ) { return $args; }
		} catch ( \Throwable $error ) {
			return $args;
		}
		self::$default_discovery_registration_known = true;
		return $args;
	}

	/** Recognize only the stock default topology, without replacing any configuration. */
	public static function capture_default_discovery_configuration( $config ) {
		self::$default_discovery_configuration_known = false;
		if ( ! is_array( $config ) || ! self::default_discovery_compatibility_ready() ) { return $config; }
		$tools = array( 'mcp-adapter/discover-abilities', 'mcp-adapter/get-ability-info', 'mcp-adapter/execute-ability' );
		if ( ( $config['server_id'] ?? null ) !== 'mcp-adapter-default-server' || ( $config['server_route_namespace'] ?? null ) !== 'mcp' || ( $config['server_route'] ?? null ) !== 'mcp-adapter-default-server' || ( $config['tools'] ?? null ) !== $tools ) { return $config; }
		self::$default_discovery_configuration_known = true;
		return $config;
	}

	/** Drop only native Discover's ignored arguments after the native permission check. */
	public static function normalize_default_discovery_tool_arguments( $args, $tool_name, $unused_tool, $server ) {
		if ( 'mcp-adapter-discover-abilities' !== $tool_name || ! is_array( $args ) || empty( $args ) || ! self::$default_discovery_registration_known || ! self::$default_discovery_configuration_known || ! self::default_discovery_compatibility_ready() ) { return $args; }
		if ( ! is_object( $server ) || 'WP\\MCP\\Core\\McpServer' !== get_class( $server ) ) { return $args; }
		try {
			$reflection = new \ReflectionClass( $server );
			$file = $reflection->getFileName();
			$expected = defined( 'WP_PLUGIN_DIR' ) ? realpath( WP_PLUGIN_DIR . '/mcp-adapter/includes/Core/McpServer.php' ) : false;
			$actual = is_string( $file ) ? realpath( $file ) : false;
			if ( ! is_string( $expected ) || $actual !== $expected || 'mcp-adapter-default-server' !== $server->get_server_id() || 'mcp' !== $server->get_server_route_namespace() || 'mcp-adapter-default-server' !== $server->get_server_route() ) { return $args; }
		} catch ( \Throwable $error ) {
			return $args;
		}
		// The official callback ignores its input; its normalizer maps [] to NULL.
		return array();
	}

	/** Keep the existing supported Core/Adapter boundary and explicit opt-in. */
	private static function default_discovery_compatibility_ready() {
		if ( ! self::enabled() || ! function_exists( 'wp_get_wp_version' ) ) { return false; }
		$core = wp_get_wp_version();
		if ( ! is_string( $core ) || version_compare( $core, '6.9', '<' ) ) { return false; }
		$dependency = self::dependency_status();
		return true === ( $dependency['compatible'] ?? false );
	}

	public static function enabled() {
		// A server-side constant, when present, remains the highest-priority policy.
		// Otherwise an administrator can explicitly opt in from Connections.
		if ( defined( 'MARR_MCP_READONLY_ENABLED' ) ) {
			return true === MARR_MCP_READONLY_ENABLED;
		}
		return class_exists( __NAMESPACE__ . '\\Settings' ) && 1 === (int) Settings::get( 'mcp_external_ai_enabled', 0 );
	}

	public static function managed_by_constant() {
		return defined( 'MARR_MCP_READONLY_ENABLED' );
	}

	public static function endpoint_url() {
		return function_exists( 'rest_url' ) ? rest_url( self::SERVER_NAMESPACE . '/' . self::SERVER_ROUTE ) : '';
	}

	public static function allowlist() {
		// Deliberately explicit. New abilities never become externally reachable
		// merely because somebody adds them to Abilities_Adapter::definitions().
		return array(
			'marr/get-budget-status',
			'marr/get-site-editorial-status',
			'marr/get-today',
			'marr/get-review-queue',
			'marr/list-rewrite-candidates',
			'marr/get-post-evidence',
			'marr/get-google-signals',
			'marr/get-recent-activity',
			'marr/get-site-health',
			'marr/explain-recommendation',
		);
	}

	public static function dependency_status() {
		$core_class = class_exists( '\WP\MCP\Core\McpAdapter' );
		$http_class = class_exists( '\WP\MCP\Transport\HttpTransport' );
		$error_class = class_exists( '\WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler' );
		$observability_class = class_exists( '\WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler' );
		$global_version = defined( 'WP_MCP_VERSION' ) ? constant( 'WP_MCP_VERSION' ) : null;
		$version = is_string( $global_version ) ? sanitize_text_field( $global_version ) : '';
		$identity = self::dependency_identity_status( $core_class );
		$version_ok = $identity['version_coherent'] && $identity['version_supported'];
		$abilities_core = function_exists( 'wp_register_ability' ) && function_exists( 'wp_has_ability' );
		$api_ready = $core_class && $http_class && $error_class && $observability_class && $abilities_core;
		if ( 'adapter_ready_selected' === $identity['identity_state'] && ! $api_ready ) { $identity['identity_state'] = 'dependency_api_unavailable'; }
		return array(
			'present' => $core_class && $http_class,
			'version' => $version,
			'version_verified' => $version_ok,
			'abilities_core_available' => $abilities_core,
			'http_transport_available' => $http_class,
			'error_handler_available' => $error_class,
			'observability_handler_available' => $observability_class,
			'compatible' => $api_ready && $version_ok && 'adapter_ready_selected' === $identity['identity_state'],
			'identity_state' => $identity['identity_state'],
			'canonical_active' => $identity['canonical_active'],
			'class_origin_verified' => $identity['class_origin_verified'],
			'version_coherent' => $identity['version_coherent'],
			'version_supported' => $identity['version_supported'],
			'loaded_namespace_coherent' => $identity['loaded_namespace_coherent'],
		);
	}

	/** Verify the actual standalone implementation, not an installed version label. */
	private static function dependency_identity_status( $core_class ) {
		$identity = array( 'identity_state' => 'adapter_identity_unknown', 'canonical_active' => false, 'class_origin_verified' => false, 'version_coherent' => false, 'version_supported' => false, 'loaded_namespace_coherent' => false );
		$plugin = 'mcp-adapter/mcp-adapter.php';
		$plugin_directory = defined( 'WP_PLUGIN_DIR' ) ? constant( 'WP_PLUGIN_DIR' ) : null;
		if ( ! is_string( $plugin_directory ) || ! function_exists( 'get_option' ) || ! function_exists( 'get_file_data' ) ) { return $identity; }
		$main = rtrim( $plugin_directory, '/\\' ) . '/' . $plugin;
		if ( ! is_file( $main ) ) { $identity['identity_state'] = 'canonical_adapter_missing'; return $identity; }
		if ( ! is_readable( $main ) ) { return $identity; }
		$active = get_option( 'active_plugins', array() );
		if ( ! is_array( $active ) ) { return $identity; }
		$identity['canonical_active'] = in_array( $plugin, $active, true );
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			if ( ! function_exists( 'get_site_option' ) ) { return $identity; }
			$network_active = get_site_option( 'active_sitewide_plugins', array() );
			if ( ! is_array( $network_active ) ) { return $identity; }
			$identity['canonical_active'] = $identity['canonical_active'] || array_key_exists( $plugin, $network_active );
		}
		if ( ! $identity['canonical_active'] ) { $identity['identity_state'] = 'canonical_adapter_inactive'; return $identity; }
		if ( ! $core_class ) { return $identity; }
		$root = realpath( dirname( $main ) );
		if ( ! is_string( $root ) ) { return $identity; }
		$root = rtrim( str_replace( '\\', '/', $root ), '/' );
		try {
			$core = new \ReflectionClass( '\WP\MCP\Core\McpAdapter' );
			$file = $core->getFileName();
			$actual = is_string( $file ) ? realpath( $file ) : false;
			if ( ! is_string( $actual ) || $root . '/includes/Core/McpAdapter.php' !== str_replace( '\\', '/', $actual ) ) { $identity['identity_state'] = 'adapter_origin_mismatch'; return $identity; }
			$identity['class_origin_verified'] = true;
			if ( ! self::dependency_loaded_namespace_is_coherent( $root ) ) { $identity['identity_state'] = 'adapter_namespace_mixed'; return $identity; }
			$identity['loaded_namespace_coherent'] = true;
			$global_directory = defined( 'WP_MCP_DIR' ) ? constant( 'WP_MCP_DIR' ) : null;
			$directory = is_string( $global_directory ) ? realpath( $global_directory ) : false;
			if ( ! is_string( $directory ) || $root !== rtrim( str_replace( '\\', '/', $directory ), '/' ) ) { $identity['identity_state'] = 'adapter_origin_mismatch'; return $identity; }
			$header = get_file_data( $main, array( 'Version' => 'Version' ), 'plugin' );
			$header_version = isset( $header['Version'] ) ? $header['Version'] : null;
			$global_version = defined( 'WP_MCP_VERSION' ) ? constant( 'WP_MCP_VERSION' ) : null;
			$class_version = $core->getConstant( 'VERSION' );
			if ( ! is_string( $header_version ) || ! is_string( $global_version ) || ! is_string( $class_version ) || '' === $class_version ) { return $identity; }
			if ( $header_version !== $global_version || $global_version !== $class_version ) { $identity['identity_state'] = 'adapter_version_mismatch'; return $identity; }
			$identity['version_coherent'] = true;
			$identity['version_supported'] = self::ACCEPTED_ADAPTER_VERSION === $class_version;
			$identity['identity_state'] = $identity['version_supported'] ? 'adapter_ready_selected' : 'adapter_version_unsupported';
		} catch ( \Throwable $error ) {
			// Class/path diagnostics never return an exception or private filesystem path.
			$identity['identity_state'] = 'adapter_identity_unknown';
		}
		return $identity;
	}

	/** All already loaded Adapter types must come from the one canonical root. */
	private static function dependency_loaded_namespace_is_coherent( $root ) {
		$count = 0;
		foreach ( array_merge( get_declared_classes(), get_declared_interfaces(), get_declared_traits() ) as $name ) {
			if ( 0 !== stripos( $name, 'WP\\MCP\\' ) ) { continue; }
			if ( ++$count > 512 ) { return false; }
			$type = new \ReflectionClass( $name );
			$file = $type->getFileName();
			$actual = is_string( $file ) ? realpath( $file ) : false;
			if ( ! is_string( $actual ) || 0 !== strpos( str_replace( '\\', '/', $actual ), $root . '/' ) ) { return false; }
		}
		return $count > 0;
	}

	public static function status() {
		$dependency = self::dependency_status();
		$role = function_exists( 'get_role' ) ? get_role( self::READER_ROLE ) : null;
		$service_user = self::service_user();
		return array(
			'version' => self::VERSION,
			'enabled' => self::enabled(),
			'default_off' => true,
			'managed_by_constant' => self::managed_by_constant(),
			'endpoint_url' => self::endpoint_url(),
			'dependency_present' => ! empty( $dependency['present'] ),
			'dependency_version' => (string) ( $dependency['version'] ?? '' ),
			'dependency_compatible' => ! empty( $dependency['compatible'] ),
			'allowlist_count' => count( self::allowlist() ),
			'reader_role_ready' => self::reader_role_is_exact( $role ),
			'service_user_ready' => $service_user instanceof \WP_User,
			'service_username' => $service_user instanceof \WP_User ? (string) $service_user->user_login : '',
			'publication_authority' => 'none',
			'replacement_authority' => 'none',
			'paid_generation_authority' => 'none',
		);
	}

	public static function maybe_reconcile_reader_role() {
		if ( ! self::enabled() || ! current_user_can( 'manage_options' ) || ! current_user_can( 'promote_users' ) ) { return; }
		self::ensure_reader_role();
	}

	public static function ensure_reader_role() {
		if ( ! self::enabled() ) {
			return new \WP_Error( 'marr_mcp_disabled', __( 'The read-only MCP connection is disabled.', 'editorial-task-advisor' ) );
		}
		$required = array( 'read', self::READ_CAPABILITY );
		$role = get_role( self::READER_ROLE );
		if ( ! $role ) {
			$role = add_role(
				self::READER_ROLE,
				__( 'Editorial Task Advisor MCP Reader', 'editorial-task-advisor' ),
				array( 'read' => true, self::READ_CAPABILITY => true )
			);
			if ( ! $role ) { return new \WP_Error( 'marr_mcp_reader_role_create', __( 'The read-only MCP role could not be created safely.', 'editorial-task-advisor' ) ); }
		}
		foreach ( array_keys( (array) $role->capabilities ) as $cap ) {
			if ( ! in_array( (string) $cap, $required, true ) ) { $role->remove_cap( (string) $cap ); }
		}
		foreach ( $required as $cap ) { $role->add_cap( $cap, true ); }
		$readback = get_role( self::READER_ROLE );
		if ( ! self::reader_role_is_exact( $readback ) ) {
			return new \WP_Error( 'marr_mcp_reader_role_readback', __( 'The read-only MCP role could not be verified after saving.', 'editorial-task-advisor' ) );
		}
		return $readback;
	}



	/**
	 * Return the plugin-managed MCP service account, if one exists.
	 * The account is deliberately separate from administrator accounts.
	 */
	public static function service_user() {
		if ( ! function_exists( 'get_users' ) ) { return null; }
		$users = get_users( array(
			'number' => 1,
			'orderby' => 'ID',
			'order' => 'ASC',
			'meta_key' => self::SERVICE_USER_META,
			'meta_value' => '1',
		) );
		return ! empty( $users ) && $users[0] instanceof \WP_User ? $users[0] : null;
	}

	/**
	 * Create or reconcile a dedicated least-privilege service account.
	 * Its normal WordPress password is random and never displayed. External
	 * clients authenticate with a separately generated Application Password.
	 */
	public static function ensure_service_user( ?callable $authorization = null ) {
		$allowed = self::authorize_human_stage( $authorization, 'before_role' );
		if ( is_wp_error( $allowed ) ) { return $allowed; }
		$role = self::ensure_reader_role();
		if ( is_wp_error( $role ) ) { return $role; }

		$user = self::service_user();
		if ( $user ) {
			$allowed = self::authorize_human_stage( $authorization, 'existing', (int) $user->ID );
			if ( is_wp_error( $allowed ) ) { return $allowed; }
			// This is a plugin-managed account. Remove role/capability drift before
			// re-applying the exact reader role and rotate the unused login secret.
			$user->remove_all_caps();
			$user->set_role( self::READER_ROLE );
			$result = wp_update_user( array(
				'ID' => (int) $user->ID,
				'user_pass' => wp_generate_password( 64, true, true ),
				'display_name' => __( 'Editorial Task Advisor MCP Reader', 'editorial-task-advisor' ),
			) );
			if ( is_wp_error( $result ) ) { return $result; }
			$user = get_user_by( 'id', (int) $user->ID );
			return $user instanceof \WP_User ? $user : new \WP_Error( 'marr_mcp_service_user_readback', __( 'The MCP service account could not be verified after saving.', 'editorial-task-advisor' ) );
		}

		$host = function_exists( 'wp_parse_url' ) ? (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) : '';
		$base = 'marr_mcp_reader_' . substr( hash( 'sha256', $host . '|' . home_url( '/' ) ), 0, 8 );
		$login = sanitize_user( $base, true );
		if ( '' === $login ) { $login = 'marr_mcp_reader'; }
		$candidate = $login;
		$suffix = 1;
		while ( username_exists( $candidate ) ) {
			$candidate = $login . '_' . $suffix;
			++$suffix;
			if ( $suffix > 50 ) { return new \WP_Error( 'marr_mcp_service_user_name', __( 'A safe MCP service account name could not be allocated.', 'editorial-task-advisor' ) ); }
		}
		$allowed = self::authorize_human_stage( $authorization, 'before_create' );
		if ( is_wp_error( $allowed ) ) { return $allowed; }
		$user_id = wp_insert_user( array(
			'user_login' => $candidate,
			'user_pass' => wp_generate_password( 64, true, true ),
			'display_name' => __( 'Editorial Task Advisor MCP Reader', 'editorial-task-advisor' ),
			'role' => self::READER_ROLE,
			'user_email' => '',
		) );
		if ( is_wp_error( $user_id ) ) { return $user_id; }
		update_user_meta( (int) $user_id, self::SERVICE_USER_META, '1' );
		update_user_meta( (int) $user_id, 'show_admin_bar_front', 'false' );
		$allowed = self::authorize_human_stage( $authorization, 'created', (int) $user_id );
		if ( is_wp_error( $allowed ) ) { return $allowed; }
		$user = get_user_by( 'id', (int) $user_id );
		return $user instanceof \WP_User ? $user : new \WP_Error( 'marr_mcp_service_user_create_readback', __( 'The MCP service account could not be verified after creation.', 'editorial-task-advisor' ) );
	}

	private static function revoke_named_application_passwords( $user_id, ?callable $authorization = null ) {
		if ( ! class_exists( '\\WP_Application_Passwords' ) ) { return null === $authorization ? 0 : new \WP_Error( 'marr_application_passwords_unavailable', __( 'WordPress Application Passwords are not available in this environment.', 'editorial-task-advisor' ) ); }
		$allowed = self::authorize_human_stage( $authorization, 'list', (int) $user_id );
		if ( is_wp_error( $allowed ) ) { return $allowed; }
		$items = \WP_Application_Passwords::get_user_application_passwords( (int) $user_id );
		$revoked = 0;
		foreach ( (array) $items as $item ) {
			if ( self::APP_PASSWORD_NAME !== (string) ( $item['name'] ?? '' ) || empty( $item['uuid'] ) ) { continue; }
			$allowed = self::authorize_human_stage( $authorization, 'delete', (int) $user_id, (string) $item['uuid'] );
			if ( is_wp_error( $allowed ) ) { return $allowed; }
			$deleted = \WP_Application_Passwords::delete_application_password( (int) $user_id, (string) $item['uuid'] );
			if ( ! is_wp_error( $deleted ) && $deleted ) {
				++$revoked;
				$allowed = self::authorize_human_stage( $authorization, 'deleted', (int) $user_id, (string) $item['uuid'] );
				if ( is_wp_error( $allowed ) ) { return $allowed; }
			} elseif ( null !== $authorization ) {
				return new \WP_Error( 'marr_mcp_human_revoke_unverified', __( '以前のMCP認証情報の失効を確認できないため、新しい認証情報は発行しません。WordPressのApplication Passwordを確認してください。', 'editorial-task-advisor' ), array( 'status' => 409 ) );
			}
		}
		$allowed = self::authorize_human_stage( $authorization, 'revocation_complete', (int) $user_id );
		return is_wp_error( $allowed ) ? $allowed : $revoked;
	}

	/**
	 * Provision one fresh Application Password and return the plaintext only to
	 * the current request. WordPress persists only its verifier; MARR never saves
	 * the returned plaintext credential in settings, options, post meta, or logs.
	 */
	public static function provision_reader_credentials( ?callable $authorization = null ) {
		if ( ! self::enabled() ) {
			return new \WP_Error( 'marr_mcp_disabled', __( 'Enable the read-only MCP connection before preparing credentials.', 'editorial-task-advisor' ) );
		}
		$dependency = self::dependency_status();
		if ( empty( $dependency['compatible'] ) ) {
			return new \WP_Error( 'marr_mcp_dependency_required', __( 'A compatible WordPress MCP Adapter is required before preparing credentials.', 'editorial-task-advisor' ) );
		}
		if ( ! class_exists( '\\WP_Application_Passwords' ) || ! method_exists( '\\WP_Application_Passwords', 'create_new_application_password' ) ) {
			return new \WP_Error( 'marr_application_passwords_unavailable', __( 'WordPress Application Passwords are not available in this environment.', 'editorial-task-advisor' ) );
		}
		$user = self::ensure_service_user( $authorization );
		if ( is_wp_error( $user ) ) { return $user; }
		$allowed = self::authorize_human_stage( $authorization, 'user_ready', (int) $user->ID );
		if ( is_wp_error( $allowed ) ) { return $allowed; }
		$revoked = self::revoke_named_application_passwords( (int) $user->ID, $authorization );
		if ( is_wp_error( $revoked ) ) { return $revoked; }
		$allowed = self::authorize_human_stage( $authorization, 'create_password', (int) $user->ID );
		if ( is_wp_error( $allowed ) ) { return $allowed; }
		$created = \WP_Application_Passwords::create_new_application_password( (int) $user->ID, array(
			'name' => self::APP_PASSWORD_NAME,
			'app_id' => function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : '',
		) );
		if ( is_wp_error( $created ) ) { return $created; }
		if ( null !== $authorization && ! self::issued_password_verified( (int) $user->ID, $created ) ) {
			return new \WP_Error( 'marr_mcp_human_credential_readback', __( '新しいMCP認証情報の保存状態を確認できません。認証情報は表示しません。同じ操作を繰り返さず、WordPressのApplication Passwordを確認してください。', 'editorial-task-advisor' ), array( 'status' => 409 ) );
		}
		$uuid = isset( $created[1]['uuid'] ) ? (string) $created[1]['uuid'] : '';
		$allowed = self::authorize_human_stage( $authorization, 'created_password', (int) $user->ID, $uuid );
		if ( is_wp_error( $allowed ) ) { return $allowed; }
		$password = isset( $created[0] ) ? (string) $created[0] : '';
		if ( '' === $password ) { return new \WP_Error( 'marr_application_password_empty', __( 'WordPress did not return the new Application Password.', 'editorial-task-advisor' ) ); }
		return array(
			'endpoint_url' => self::endpoint_url(),
			'username' => (string) $user->user_login,
			'application_password' => $password,
			'user_id' => (int) $user->ID,
			'read_only' => true,
			'allowlist_count' => count( self::allowlist() ),
		);
	}

	/** Revoke only credentials created and named by Editorial Task Advisor. */
	public static function revoke_managed_credentials( ?callable $authorization = null ) {
		$user = self::service_user();
		if ( ! $user ) {
			$allowed = self::authorize_human_stage( $authorization, 'absent' );
			return is_wp_error( $allowed ) ? $allowed : 0;
		}
		return self::revoke_named_application_passwords( (int) $user->ID, $authorization );
	}



	/** Verify persistence and the returned plaintext without exporting either verifier. */
	private static function issued_password_verified( $user_id, $created ) {
		global $wpdb;
		if ( ! is_array( $created ) || ! isset( $created[0], $created[1]['uuid'], $created[1]['password'] ) || ! is_string( $created[0] ) || ! is_string( $created[1]['password'] ) || '' === $created[0] || '' === $created[1]['password'] ) { return false; }
		try {
			$db = new \MARR\Rebuild\Database\Connection( $wpdb );
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE user_id=%d AND meta_key=%s ORDER BY umeta_id ASC LIMIT 2', $wpdb->usermeta, $user_id, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS ), ARRAY_A );
			if ( count( $rows ) !== 1 ) { return false; }
			$items = maybe_unserialize( $rows[0]['meta_value'] );
			if ( ! is_array( $items ) ) { return false; }
			$found = 0;
			foreach ( $items as $item ) {
				if ( ! is_array( $item ) || ( $item['uuid'] ?? '' ) !== $created[1]['uuid'] ) { continue; }
				if ( ++$found !== 1 || ( $item['name'] ?? '' ) !== self::APP_PASSWORD_NAME || ! isset( $item['password'] ) || ! is_string( $item['password'] ) || ! hash_equals( $created[1]['password'], $item['password'] ) ) { return false; }
			}
			if ( $found !== 1 ) { return false; }
			$password = preg_replace( '/[^a-z\d]/i', '', $created[0] );
			return method_exists( '\\WP_Application_Passwords', 'check_password' )
				? \WP_Application_Passwords::check_password( $password, $created[1]['password'] )
				: wp_check_password( $password, $created[1]['password'] );
		} catch ( \MARR\Rebuild\Database\DatabaseException $error ) { return false; }
	}

	/** Default-null preserves service callers; explicit human callbacks must accept the exact stage. */
	private static function authorize_human_stage( ?callable $authorization, $stage, $user_id = 0, $uuid = '' ) {
		if ( null === $authorization ) { return true; }
		$result = call_user_func( $authorization, $stage, $user_id, $uuid );
		return true === $result || is_wp_error( $result ) ? $result : new \WP_Error( 'marr_mcp_human_target', __( 'MCP接続用ユーザーまたは認証情報を安全に確認できません。同じ操作を繰り返さず、WordPressのユーザーと認証情報を確認してください。', 'editorial-task-advisor' ), array( 'status' => 409 ) );
	}

	public static function reader_role_is_exact( $role ) {
		if ( ! ( $role instanceof \WP_Role ) ) { return false; }
		$actual = array();
		foreach ( (array) $role->capabilities as $cap => $granted ) {
			if ( $granted ) { $actual[] = (string) $cap; }
		}
		$required = array( 'read', self::READ_CAPABILITY );
		sort( $actual ); sort( $required );
		return $actual === $required;
	}

	/** Guard only the opted-in AED HTTP route; server clients may omit Origin. */
	public static function guard_request_origin( $result, $server, $request ) {
		unset( $server );
		if ( ! self::enabled() || ! ( $request instanceof \WP_REST_Request )
			|| 0 !== strcasecmp( rtrim( $request->get_route(), '/' ), '/' . self::SERVER_NAMESPACE . '/' . self::SERVER_ROUTE ) ) {
			return $result;
		}
		$permission = self::origin_permission( $request );
		return is_wp_error( $permission ) ? $permission : $result;
	}


	/** Bound initialize storage only after the native route permission succeeds. */
	public static function guard_initialize_params( $result, $request, $route, $handler ) {
		unset( $route, $handler );
		if ( null !== $result || ! self::enabled() || ! ( $request instanceof \WP_REST_Request )
			|| 'POST' !== $request->get_method()
			|| 0 !== strcasecmp( rtrim( $request->get_route(), '/' ), '/' . self::SERVER_NAMESPACE . '/' . self::SERVER_ROUTE ) ) {
			return $result;
		}
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) { return $result; }
		// Match the official Adapter's batch shape without using its internals.
		$is_batch = isset( $body[0] );
		$messages = $is_batch ? $body : array( $body );
		$oversized = false;
		foreach ( $messages as $message ) {
			// The official Adapter does not create sessions for notifications.
			if ( ! is_array( $message ) || 'initialize' !== ( $message['method'] ?? '' ) || ! isset( $message['id'] ) ) { continue; }
			$params = $message['params'] ?? array();
			$encoded = wp_json_encode( $params, JSON_UNESCAPED_SLASHES );
			if ( false === $encoded || strlen( $encoded ) > self::MAX_INITIALIZE_PARAMS_BYTES ) { $oversized = true; break; }
		}
		if ( ! $oversized ) { return $result; }
		// Reject the complete unsafe batch before any member can allocate a session.
		// Every request receives an error; notifications retain their no-response rule.
		$errors = array();
		foreach ( $messages as $message ) {
			if ( is_array( $message ) && isset( $message['method'] ) && ! isset( $message['id'] ) ) { continue; }
			$id = is_array( $message ) ? ( $message['id'] ?? null ) : null;
			if ( ! is_string( $id ) && ! is_int( $id ) && ! is_float( $id ) ) { $id = null; }
			$errors[] = array(
				'jsonrpc' => '2.0',
				'id' => $id,
				'error' => array( 'code' => -32602, 'message' => 'Initialize parameters exceed the 4096-byte limit. The request was not executed.' ),
			);
		}
		// Official Adapter0.6.1 maps invalid-params errors to HTTP200.
		return new \WP_REST_Response( $is_batch ? $errors : $errors[0], 200 );
	}

	/** Protect only authenticated AED POST/DELETE session writes, after native permission. */
	public static function guard_session_storage( $result, $request, $route, $handler ) {
		unset( $route, $handler );
		if ( null !== $result || ! self::enabled() || ! ( $request instanceof \WP_REST_Request )
			|| ! in_array( $request->get_method(), array( 'POST', 'DELETE' ), true )
			|| 0 !== strcasecmp( rtrim( $request->get_route(), '/' ), '/' . self::SERVER_NAMESPACE . '/' . self::SERVER_ROUTE ) ) { return $result; }
		$body = $request->get_json_params();
		$is_batch = is_array( $body ) && isset( $body[0] );
		$messages = $is_batch ? $body : array( $body );
		$dependency = self::dependency_status();
		$known_070 = '0.7.0' === ( $dependency['version'] ?? '' );
		// Its native decoder rejects a physical JSON root array before session work.
		// Do not mistake a JSON object's numeric property for a wire batch.
		if ( $known_070 && preg_match( '/\A[ \t\r\n]*\[/', $request->get_body() ) ) { return $result; }
		// Exact known 0.7.0 public wire selection: modern POSTs have no
		// SessionManager path, and modern-header DELETE returns native405.
		if ( $known_070 && '2026-07-28' === $request->get_header( 'MCP-Protocol-Version' ) ) { return $result; }
		$initializers = array();
		$may_write = 'DELETE' === $request->get_method();
		foreach ( $messages as $message ) {
			// Native 0.6.1 notifications/client responses do not mutate sessions.
			if ( ! is_array( $message ) || ! isset( $message['method'] )
				|| ( ! isset( $message['id'] ) && ! $known_070 ) ) { continue; }
			if ( $known_070 && 'POST' === $request->get_method()
				&& '2026-07-28' === ( $message['params']['_meta']['io.modelcontextprotocol/protocolVersion'] ?? null ) ) { continue; }
			$may_write = true;
			if ( 'initialize' === $message['method'] && is_array( $message['params'] ?? null ) ) { $initializers[] = $message['params']; }
		}
		if ( ! $may_write || self::prepare_session_storage( $initializers, $request ) ) { return $result; }
		$errors = array();
		foreach ( $messages as $message ) {
			if ( 'DELETE' !== $request->get_method() && is_array( $message ) && isset( $message['method'] ) && ! isset( $message['id'] ) ) { continue; }
			$id = is_array( $message ) ? ( $message['id'] ?? null ) : null;
			if ( ! is_string( $id ) && ! is_int( $id ) && ! is_float( $id ) ) { $id = null; }
			$errors[] = array( 'jsonrpc' => '2.0', 'id' => $id, 'error' => array( 'code' => -32603, 'message' => 'Session storage could not be prepared safely. Existing sessions were not removed.' ) );
		}
		return new \WP_REST_Response( $errors ? ( $is_batch ? $errors : $errors[0] ) : null, 500 );
	}

	/** Bound the known session shape; only verified 0.6.1 permits legacy minimization. */
	private static function prepare_session_storage( array $initializers, $request = null ) {
		global $wpdb;
		$user_id = (int) get_current_user_id();
		$dependency = self::dependency_status();
		if ( $user_id < 1 || ! ( current_user_can( 'manage_options' ) || current_user_can( self::READ_CAPABILITY ) )
			|| empty( $dependency['compatible'] )
			|| ! ( $wpdb instanceof \wpdb ) || ! is_string( $wpdb->usermeta ) ) { return false; }
		$key = 'mcp_adapter_sessions';
		if ( is_multisite() ) {
			$blog_id = (int) get_current_blog_id();
			if ( $blog_id < 1 ) { return false; }
			$key .= '_' . $blog_id;
		}
		$packet = self::with_session_storage_db( static function( $wpdb ) { return $wpdb->get_var( 'SELECT @@SESSION.max_allowed_packet' ); } );
		if ( ! is_scalar( $packet ) || ! ctype_digit( (string) $packet ) || (int) $packet < 8192 ) { return false; }
		$packet = (int) $packet;
		$pending_bytes = 0;
		foreach ( $initializers as $params ) { $pending_bytes += strlen( serialize( $params ) ) + 256; }
		// At most two attempts, always re-read; never overwrite a concurrent writer.
		for ( $attempt = 0; $attempt < 2; ++$attempt ) {
			$head = self::with_session_storage_db( static function( $wpdb ) use ( $user_id, $key ) {
				return $wpdb->get_results( $wpdb->prepare( 'SELECT umeta_id, OCTET_LENGTH(meta_value) AS bytes, SHA2(meta_value,256) AS digest FROM %i WHERE user_id=%d AND meta_key=%s ORDER BY umeta_id LIMIT 2', $wpdb->usermeta, $user_id, $key ), ARRAY_A );
			} );
			if ( ! is_array( $head ) || count( $head ) > 1 ) { return false; }
			if ( ! $head ) {
				if ( 2 * ( 12 + $pending_bytes ) + 2048 >= $packet - 1024 ) { return false; }
				wp_cache_delete( $user_id, 'user_meta' );
				return self::arm_session_write_guard( $user_id, $key, $packet, $request );
			}
			$row = $head[0];
			if ( empty( $row['umeta_id'] ) || ! ctype_digit( (string) $row['umeta_id'] )
				|| ! isset( $row['bytes'], $row['digest'] ) || ! ctype_digit( (string) $row['bytes'] )
				|| (int) $row['bytes'] < 6 || (int) $row['bytes'] > self::MAX_LEGACY_SESSION_ROW_BYTES
				|| ! is_string( $row['digest'] ) || ! preg_match( '/^[a-f0-9]{64}$/D', $row['digest'] ) ) { return false; }
			$raw = self::read_session_storage( (int) $row['umeta_id'], $user_id, $key, (int) $row['bytes'], $row['digest'] );
			if ( ! is_string( $raw ) ) { continue; }
			if ( strlen( $raw ) !== (int) $row['bytes'] || ! hash_equals( $row['digest'], hash( 'sha256', $raw ) ) ) { return false; }
			$projection = self::legacy_session_projection( $raw, '0.6.1' === ( $dependency['version'] ?? '' ) );
			if ( ! is_array( $projection ) ) { return false; }
			$after = $projection['raw'];
			// Both the old and new value appear in the Adapter's later native CAS.
			// SQL escaping expands each byte at most twice; include pending entries.
			if ( 2 * ( 2 * strlen( $after ) + $pending_bytes ) + 2048 >= $packet - 1024 ) { return false; }
			if ( ! $projection['changed'] ) {
				wp_cache_delete( $user_id, 'user_meta' );
				return self::arm_session_write_guard( $user_id, $key, $packet, $request );
			}
			$after_map = unserialize( $after, array( 'allowed_classes' => false, 'max_depth' => 512 ) );
			$before_map = unserialize( $raw, array( 'allowed_classes' => false, 'max_depth' => 512 ) );
			$sanitized = sanitize_meta( $key, $after_map, 'user', get_object_subtype( 'user', $user_id ) );
			// Recovery starts from canonical stored values: never double-unslash them.
			if ( serialize( $sanitized ) !== $after
				|| null !== apply_filters( 'update_user_metadata', null, $user_id, $key, $sanitized, $before_map ) ) { return false; }
			// Only the compact new value enters SQL. The old 1MiB value stays server-side.
			$sql = $wpdb->prepare( 'UPDATE %i SET meta_value=%s WHERE umeta_id=%d AND user_id=%d AND meta_key=%s AND OCTET_LENGTH(meta_value)=%d AND SHA2(meta_value,256)=%s', $wpdb->usermeta, $after, (int) $row['umeta_id'], $user_id, $key, (int) $row['bytes'], $row['digest'] );
			if ( ! is_string( $sql ) || strlen( $sql ) + 1024 >= min( $packet, 262144 ) ) { return false; }
			do_action( 'update_user_meta', (int) $row['umeta_id'], $user_id, $key, $after_map );
			$changed = self::with_session_storage_db( static function( $wpdb ) use ( $after, $row, $user_id, $key ) {
				return $wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_value=%s WHERE umeta_id=%d AND user_id=%d AND meta_key=%s AND OCTET_LENGTH(meta_value)=%d AND SHA2(meta_value,256)=%s', $wpdb->usermeta, $after, (int) $row['umeta_id'], $user_id, $key, (int) $row['bytes'], $row['digest'] ) );
			} );
			wp_cache_delete( $user_id, 'user_meta' );
			if ( false === $changed ) { return false; }
			if ( 1 !== $changed ) { continue; }
			do_action( 'updated_user_meta', (int) $row['umeta_id'], $user_id, $key, $after_map );
			$readback = self::read_session_storage( (int) $row['umeta_id'], $user_id, $key, strlen( $after ), hash( 'sha256', $after ) );
			if ( is_string( $readback ) && hash_equals( hash( 'sha256', $after ), hash( 'sha256', $readback ) ) && $readback === $after ) {
				wp_cache_delete( $user_id, 'user_meta' );
				return self::arm_session_write_guard( $user_id, $key, $packet, $request );
			}
		}
		return false;
	}

	/** No SID, timestamp, normal entry, or protocol metadata is removed. */
	private static function legacy_session_projection( $raw, $allow_minimize = true ) {
		if ( ! is_string( $raw ) || strlen( $raw ) > self::MAX_LEGACY_SESSION_ROW_BYTES ) { return false; }
		$map = @unserialize( $raw, array( 'allowed_classes' => false, 'max_depth' => 512 ) );
		if ( ! is_array( $map ) || serialize( $map ) !== $raw
			|| ! self::legacy_session_values_are_plain( $map ) ) { return false; }
		$changed = false;
		foreach ( $map as $sid => &$entry ) {
			if ( ! is_string( $sid ) || ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $sid )
				|| ! is_array( $entry ) || ! isset( $entry['created_at'], $entry['last_activity'], $entry['client_params'] )
				|| ! is_int( $entry['created_at'] ) || ! is_int( $entry['last_activity'] )
				|| $entry['created_at'] < 0 || $entry['last_activity'] < 0 || ! is_array( $entry['client_params'] ) ) { return false; }
			$encoded = wp_json_encode( $entry['client_params'], JSON_UNESCAPED_SLASHES );
			if ( ! is_string( $encoded ) ) { return false; }
			if ( strlen( $encoded ) <= self::MAX_INITIALIZE_PARAMS_BYTES ) { continue; }
			if ( ! $allow_minimize ) { return false; }
			$params = array();
			if ( array_key_exists( 'protocolVersion', $entry['client_params'] ) ) {
				$version = $entry['client_params']['protocolVersion'];
				if ( ! is_string( $version ) || strlen( $version ) > 64 ) { return false; }
				$params['protocolVersion'] = $version;
			}
			// In the verified 0.6.1 layout, client_params is stored but never read
			// for auth, expiry, tool dispatch, or protocol checks. Preserve its version.
			$entry['client_params'] = $params;
			$changed = true;
		}
		unset( $entry );
		return array( 'raw' => $changed ? serialize( $map ) : $raw, 'changed' => $changed );
	}


	/** Serialized aliases can otherwise mutate a different entry during projection. */
	private static function legacy_session_values_are_plain( $value, $depth = 0 ) {
		if ( $depth > 512 || ! class_exists( '\ReflectionReference' ) ) { return false; }
		if ( ! is_array( $value ) ) { return null === $value || is_scalar( $value ); }
		foreach ( $value as $key => $child ) {
			if ( null !== \ReflectionReference::fromArrayElement( $value, $key )
				|| ! self::legacy_session_values_are_plain( $child, $depth + 1 ) ) { return false; }
		}
		return true;
	}

	/** Normalize errors only around our small queries; restore the caller's policy. */
	/** Uncached row is accepted only for its exact current byte identity. */
	private static function read_session_storage( $id, $user_id, $key, $bytes, $digest ) {
		return self::with_session_storage_db( static function( $wpdb ) use ( $id, $user_id, $key, $bytes, $digest ) {
			return $wpdb->get_var( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE umeta_id=%d AND user_id=%d AND meta_key=%s AND OCTET_LENGTH(meta_value)=%d AND SHA2(meta_value,256)=%s LIMIT 1', $wpdb->usermeta, $id, $user_id, $key, $bytes, $digest ) );
		} );
	}

	/** Keep error disclosure and cleanup identical; callers do not supply arbitrary SQL. */
	private static function with_session_storage_db( callable $operation ) {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			$value = $operation( $wpdb );
			return '' === $wpdb->last_error ? $value : false;
		} catch ( \Throwable $error ) { return false; }
		finally { $wpdb->suppress_errors( $previous ); }
	}

	private static function arm_session_write_guard( $user_id, $key, $packet, $request = null ) {
		$id = is_object( $request ) ? spl_object_hash( $request ) : 'offline-model';
		if ( ! isset( self::$session_write_guards[ $id ] ) && count( self::$session_write_guards ) >= 16 ) { return false; }
		self::$session_write_guards[ $id ] = array( 'user_id' => $user_id, 'key' => $key, 'packet' => $packet );
		add_filter( 'update_user_metadata', array( __CLASS__, 'guard_native_session_metadata_update' ), PHP_INT_MAX, 5 );
		// dispatch() itself runs this even when rest_do_request() bypasses serve_request().
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'clear_session_write_guard' ), PHP_INT_MAX, 3 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'clear_session_write_guard' ), PHP_INT_MAX, 3 );
		return true;
	}

	/** A concurrent map expansion must not send an oversized native SQL query. */
	public static function guard_native_session_metadata_update( $check, $user_id, $key, $value, $previous ) {
		if ( null !== $check ) { return $check; }
		foreach ( self::$session_write_guards as $guard ) {
			if ( (int) $user_id !== $guard['user_id'] || $key !== $guard['key'] ) { continue; }
			if ( ! is_array( $value ) || ! is_array( $previous ) ) { return false; }
			$budget = 2 * ( strlen( serialize( $value ) ) + strlen( serialize( $previous ) ) ) + 2048;
			if ( $budget >= $guard['packet'] - 1024 ) { return false; }
		}
		return $check;
	}

	public static function clear_session_write_guard( $response, $handler = null, $request = null ) {
		unset( $handler );
		$id = is_object( $request ) ? spl_object_hash( $request ) : 'offline-model';
		unset( self::$session_write_guards[ $id ] );
		if ( ! self::$session_write_guards ) {
			remove_filter( 'update_user_metadata', array( __CLASS__, 'guard_native_session_metadata_update' ), PHP_INT_MAX );
			remove_filter( 'rest_request_after_callbacks', array( __CLASS__, 'clear_session_write_guard' ), PHP_INT_MAX );
			remove_filter( 'rest_post_dispatch', array( __CLASS__, 'clear_session_write_guard' ), PHP_INT_MAX );
		}
		return $response;
	}

	/** Shared by the dedicated route, transport and MARR ability permission. */
	public static function origin_permission( $request = null ) {
		if ( $request instanceof \WP_REST_Request ) {
			$headers = $request->get_headers();
			if ( ! array_key_exists( 'origin', $headers ) ) { return true; }
			$value = $request->get_header( 'origin' );
		} else {
			if ( ! array_key_exists( 'HTTP_ORIGIN', $_SERVER ) ) { return true; }
			$value = $_SERVER['HTTP_ORIGIN'];
		}
		$origin = self::normalized_origin( $value, true );
		$trusted = array( self::normalized_origin( home_url( '/' ) ), self::normalized_origin( site_url( '/' ) ) );
		if ( '' !== $origin && in_array( $origin, $trusted, true ) ) { return true; }
		// Do not echo the supplied Origin, credentials, request or site details.
		return new \WP_Error( 'marr_mcp_origin_denied', __( 'This origin cannot access the Editorial Task Advisor MCP server.', 'editorial-task-advisor' ), array( 'status' => 403 ) );
	}

	/** Compare scheme, host and effective port against trusted configured URLs. */
	private static function normalized_origin( $url, $header = false ) {
		if ( ! is_string( $url ) || '' === $url || strlen( $url ) > 2048
			|| preg_match( '/[\x00-\x20\x7f]/', $url ) ) { return ''; }
		if ( $header && ! preg_match( '#\Ahttps?://(?:\[[a-f0-9:.]+\]|[a-z0-9.-]+)(?::[0-9]{1,5})?\z#i', $url ) ) { return ''; }
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) { return ''; }
		$scheme = strtolower( $parts['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) { return ''; }
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );
		if ( $port < 1 || $port > 65535 ) { return ''; }
		return $scheme . '://' . strtolower( $parts['host'] ) . ':' . $port;
	}

	public static function transport_permission( $request = null ) {
		$capability = Entitlement_Resolver::gate( 'site_audit.discover', 'mcp' );
		$allowed = ! is_wp_error( $capability ) && self::enabled() && ( current_user_can( 'manage_options' ) || current_user_can( self::READ_CAPABILITY ) );
		if ( $allowed ) {
			$origin = self::origin_permission( $request );
			if ( is_wp_error( $origin ) ) {
				self::audit_transport_permission( false );
				return $origin;
			}
		}
		self::audit_transport_permission( $allowed );
		return $allowed ? true : new \WP_Error( 'marr_mcp_transport_denied', __( 'This account cannot use the read-only Editorial Task Advisor MCP server.', 'editorial-task-advisor' ) );
	}

	private static function audit_transport_permission( $allowed ) {
		if ( ! class_exists( __NAMESPACE__ . '\\DB' ) || ! method_exists( __NAMESPACE__ . '\\DB', 'event' ) ) { return; }
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		DB::event(
			0,
			$allowed ? 'info' : 'warning',
			$allowed ? 'mcp_read_access_allowed' : 'mcp_read_access_denied',
			$allowed ? 'Read-only MCP transport access was allowed.' : 'Read-only MCP transport access was denied.',
			array( 'server_id' => self::SERVER_ID, 'user_id' => $user_id, 'read_only' => true )
		);
	}

	public static function register_server( $adapter ) {
		if ( ! self::enabled() ) { return; }
		$status = self::dependency_status();
		if ( empty( $status['compatible'] ) ) { return; }
		if ( ! is_object( $adapter ) || ! method_exists( $adapter, 'create_server' ) ) { return; }
		// Avoid cross-dispatch from another vendored/prefixed MCP Adapter copy.
		if ( class_exists( '\\WP\\MCP\\Core\\McpAdapter' ) && ! ( $adapter instanceof \WP\MCP\Core\McpAdapter ) ) { return; }
		$adapter_id = function_exists( 'spl_object_id' ) ? (string) spl_object_id( $adapter ) : spl_object_hash( $adapter );
		if ( isset( self::$registered_adapter_ids[ $adapter_id ] ) ) { return; }
		if ( method_exists( $adapter, 'get_server' ) && $adapter->get_server( self::SERVER_ID ) ) {
			self::$registered_adapter_ids[ $adapter_id ] = true;
			return;
		}
		foreach ( self::allowlist() as $ability_name ) {
			if ( ! wp_has_ability( $ability_name ) ) { return; }
		}
		$adapter->create_server(
			self::SERVER_ID,
			self::SERVER_NAMESPACE,
			self::SERVER_ROUTE,
			'Editorial Task Advisor Read-only',
			'Read-only editorial evidence and status. No publish, replacement, deletion, settings write, or paid-generation authority.',
			defined( 'MARR_VERSION' ) ? (string) MARR_VERSION : '0.0.0',
			array( \WP\MCP\Transport\HttpTransport::class ),
			\WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler::class,
			\WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler::class,
			self::allowlist(),
			array(),
			array(),
			array( __CLASS__, 'transport_permission' )
		);
		self::$registered_adapter_ids[ $adapter_id ] = true;
	}
}
