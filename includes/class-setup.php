<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Guided first-run setup state. This class does not bypass Preflight; it only
 * groups the existing safety checks into tasks that make sense to an operator.
 */
final class Setup {
	const REDIRECT_OPTION = 'marr_setup_redirect';

	public static function mark_fresh_install() {
		update_option( self::REDIRECT_OPTION, 1, false );
	}

	public static function maybe_redirect() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) || wp_doing_ajax() ) {
			return;
		}
		if ( ! (int) get_option( self::REDIRECT_OPTION, 0 ) ) {
			return;
		}
		delete_option( self::REDIRECT_OPTION );
		if ( isset( $_GET['activate-multi'] ) || isset( $_GET['networkwide'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		wp_safe_redirect( add_query_arg( array( 'page' => Admin::PAGE, 'marr_view' => 'setup' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function groups( array $preflight ) {
		$checks = array();
		foreach ( (array) ( $preflight['checks'] ?? array() ) as $check ) {
			$id = (string) ( $check['code'] ?? '' );
			if ( $id !== '' ) {
				$checks[ $id ] = $check;
			}
		}

		$groups = array(
			'environment' => array(
				'label' => __( '基本環境を確認', 'editorial-task-advisor' ),
				'level' => __( '通常利用に必要', 'editorial-task-advisor' ),
				'ids'   => array( 'host', 'https', 'wordpress', 'php', 'mbstring', 'database_schema', 'product_edition' ),
			),
			'google' => array(
				'label' => __( '判断材料を増やす', 'editorial-task-advisor' ),
				'level' => __( '任意・あとから設定できます', 'editorial-task-advisor' ),
				'ids'   => array( 'google_openssl', 'google_credentials', 'gsc_site', 'gsc_scope', 'ga4_property' ),
				'optional' => true,
			),
			'content' => array(
				'label' => __( 'サイト分析を準備する', 'editorial-task-advisor' ),
				'level' => __( 'おすすめ判断に必要', 'editorial-task-advisor' ),
				'ids'   => array( 'corpus' ),
			),
		);
		foreach ( $groups as $key => $group ) {
			$items = array();
			foreach ( $group['ids'] as $id ) {
				if ( isset( $checks[ $id ] ) ) {
					$items[] = $checks[ $id ];
				}
			}
			$group['items'] = $items;
			$group['ready'] = ! empty( $items );
			foreach ( $items as $item ) {
				if ( empty( $item['ok'] ) ) {
					$group['ready'] = false;
					break;
				}
			}
			$groups[ $key ] = $group;
		}
		return $groups;
	}

	public static function progress( array $groups ) {
		$total = count( $groups );
		$ready = 0;
		$required_total = 0;
		foreach ( $groups as $group ) {
			if ( ! empty( $group['optional'] ) ) {
				continue;
			}
			$required_total++;
			if ( ! empty( $group['ready'] ) ) {
				$ready++;
			}
		}
		return array( 'ready' => $ready, 'total' => $required_total, 'complete' => $required_total > 0 && $ready === $required_total );
	}
}
