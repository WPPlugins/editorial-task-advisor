<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SWELL compatibility observer and safe template refresh layer.
 */
final class SWELL_Integration {
	const OPTION = 'marr_swell_integration_status';

	public static function register() {
		add_action( 'upgrader_process_complete', array( __CLASS__, 'after_upgrade' ), 20, 2 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_auto_refresh' ), 25 );
	}

	public static function is_active() {
		$theme = wp_get_theme();
		return 'swell' === strtolower( (string) $theme->get_template() );
	}

	public static function status() {
		$theme = wp_get_theme();
		$templates = Templates::get();
		$cached = get_option( self::OPTION, array() );
		$cached = is_array( $cached ) ? $cached : array();
		$current = Templates::swell_version();
		$captured = (string) ( $templates['swell_version'] ?? '' );
		$update = self::available_update();
		return array(
			'active'            => self::is_active(),
			'theme_name'        => (string) $theme->get( 'Name' ),
			'current_version'   => $current,
			'captured_version'  => $captured,
			'templates_current' => Templates::is_current(),
			'update_available'  => ! empty( $update['new_version'] ),
			'new_version'       => (string) ( $update['new_version'] ?? '' ),
			'last_auto_refresh' => (string) ( $cached['last_auto_refresh'] ?? '' ),
			'last_result'       => (string) ( $cached['last_result'] ?? '' ),
			'last_message'      => (string) ( $cached['last_message'] ?? '' ),
			'pending_after_update' => ! empty( $cached['pending_after_update'] ),
		);
	}

	public static function after_upgrade( $upgrader, $hook_extra ) {
		if ( ! is_array( $hook_extra ) || 'update' !== (string) ( $hook_extra['action'] ?? '' ) || 'theme' !== (string) ( $hook_extra['type'] ?? '' ) ) {
			return;
		}
		$themes = isset( $hook_extra['themes'] ) && is_array( $hook_extra['themes'] ) ? $hook_extra['themes'] : array();
		if ( empty( $themes ) && ! empty( $hook_extra['theme'] ) ) {
			$themes[] = (string) $hook_extra['theme'];
		}
		$themes = array_map( 'strtolower', array_map( 'strval', $themes ) );
		if ( ! in_array( 'swell', $themes, true ) ) {
			return;
		}
		self::save_status( array(
			'pending_after_update' => true,
			'last_result'          => 'pending',
			'last_message'         => 'SWELL更新を検出しました。次の管理画面表示または記事生成前に標準ブロックを再確認します。',
			'updated_at'           => DB::now_mysql(),
		) );
	}

	public static function maybe_auto_refresh() {
		if ( ! current_user_can( 'manage_options' ) || ! self::is_active() || Templates::is_current() ) {
			return;
		}
		self::ensure_current();
	}

	public static function ensure_current() {
		if ( ! self::is_active() ) {
			return new \WP_Error( 'marr_swell_not_active', 'SWELLまたはSWELL子テーマが有効ではありません。' );
		}
		if ( Templates::is_current() ) {
			return Templates::get();
		}
		$preferred = (int) Settings::get( 'template_source_post_id', 0 );
		$result = Templates::capture( $preferred );
		if ( is_wp_error( $result ) ) {
			self::save_status( array(
				'pending_after_update' => true,
				'last_result'          => 'error',
				'last_message'         => $result->get_error_message(),
				'updated_at'           => DB::now_mysql(),
			) );
			return $result;
		}
		self::save_status( array(
			'pending_after_update' => false,
			'last_result'          => 'ok',
			'last_message'         => '現在のSWELL版に合わせてFAQ・吹き出し・カード形式を再取得しました。',
			'last_auto_refresh'    => DB::now_mysql(),
			'updated_at'           => DB::now_mysql(),
		) );
		return $result;
	}

	private static function available_update() {
		$updates = get_site_transient( 'update_themes' );
		if ( ! is_object( $updates ) || empty( $updates->response ) || ! is_array( $updates->response ) ) {
			return array();
		}
		foreach ( $updates->response as $slug => $row ) {
			$stylesheet = is_array( $row ) ? (string) ( $row['theme'] ?? $slug ) : ( is_object( $row ) ? (string) ( $row->theme ?? $slug ) : (string) $slug );
			if ( 'swell' !== strtolower( $stylesheet ) ) {
				continue;
			}
			$new_version = is_array( $row ) ? (string) ( $row['new_version'] ?? '' ) : ( is_object( $row ) ? (string) ( $row->new_version ?? '' ) : '' );
			return array( 'new_version' => $new_version );
		}
		return array();
	}

	private static function save_status( array $new ) {
		$old = get_option( self::OPTION, array() );
		$old = is_array( $old ) ? $old : array();
		DB::write_state_option_verified( self::OPTION, array_merge( $old, $new ) );
	}
}
