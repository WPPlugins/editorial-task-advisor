<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Read-only provider inventory. It is not a credential store and does not
 * duplicate Integration_Registry; external credentials remain owned by the
 * service-specific connection layer.
 */
final class Provider_Registry {
	const VERSION = 'provider-registry-v2';
	const STATE_UNAVAILABLE = Provider_State::UNAVAILABLE;
	const STATE_NEEDS_AUTH = Provider_State::AUTH_REQUIRED;
	const STATE_UNVERIFIED = Provider_State::UNVERIFIED;
	const STATE_AVAILABLE = Provider_State::AVAILABLE;

	public static function descriptors() {
		$rows = array(
			'manual-affiliate' => array('id'=>'manual-affiliate','family'=>'affiliate','label'=>'Manual Affiliate Provider','class'=>__NAMESPACE__.'\\Manual_Affiliate_Provider_Adapter','auth'=>'none','state'=>Provider_State::AVAILABLE,'write_external'=>false,'capabilities'=>array('discover','preview','execute_local_record')),
			'rakuten-advertising' => array('id'=>'rakuten-advertising','family'=>'affiliate','label'=>'Rakuten Advertising','class'=>__NAMESPACE__.'\\Rakuten_Advertising_Affiliate_Provider_Adapter','auth'=>'provider-account','state'=>Provider_State::UNVERIFIED,'write_external'=>false,'capabilities'=>array('discover','preview','execute_local_record')),
			'awin' => array('id'=>'awin','family'=>'affiliate','label'=>'Awin','class'=>__NAMESPACE__.'\\Awin_Affiliate_Provider_Adapter','auth'=>'provider-account','state'=>Provider_State::UNVERIFIED,'write_external'=>false,'capabilities'=>array('discover','preview','execute_local_record')),
			'x' => array('id'=>'x','family'=>'social','label'=>'X','class'=>__NAMESPACE__.'\\X_Social_Connector','auth'=>'none-for-web-intent','state'=>Provider_State::AVAILABLE,'write_external'=>false,'capabilities'=>array('detect','prepare','share')),
			'threads' => array('id'=>'threads','family'=>'social','label'=>'Threads','class'=>__NAMESPACE__.'\\Threads_Social_Connector','auth'=>'none-for-web-intent','state'=>Provider_State::AVAILABLE,'write_external'=>false,'capabilities'=>array('detect','prepare','share')),
			'linkedin' => array('id'=>'linkedin','family'=>'social','label'=>'LinkedIn','class'=>__NAMESPACE__.'\\LinkedIn_Social_Connector','auth'=>'manual-composer','state'=>Provider_State::AVAILABLE,'write_external'=>false,'capabilities'=>array('detect','prepare','share')),
			'facebook' => array('id'=>'facebook','family'=>'social','label'=>'Facebook','class'=>__NAMESPACE__.'\\Facebook_Social_Connector','auth'=>'manual-composer','state'=>Provider_State::AVAILABLE,'write_external'=>false,'capabilities'=>array('detect','prepare','share')),
			'youtube-evidence' => array('id'=>'youtube-evidence','family'=>'youtube','label'=>'YouTube evidence','class'=>__NAMESPACE__.'\\YouTube_Article_Evidence','auth'=>'none','state'=>Provider_State::AVAILABLE,'write_external'=>false,'capabilities'=>array('discover','evidence')),
			'health-core' => array('id'=>'health-core','family'=>'health','label'=>'Published Article Health','class'=>__NAMESPACE__.'\\Published_Article_Health','auth'=>'google-optional','state'=>Provider_State::AVAILABLE,'write_external'=>false,'capabilities'=>array('discover','explain','refresh')),
			'pretty-links-importer' => array('id'=>'pretty-links-importer','family'=>'importer','label'=>'PrettyLinks Importer','class'=>__NAMESPACE__.'\\Pretty_Links_Importer_Adapter','auth'=>'none','state'=>Provider_State::AVAILABLE,'write_external'=>false,'capabilities'=>array('discover','preview','test_import','execute_local_copy','rollback_owned_copy')),
			'thirstyaffiliates-importer' => array('id'=>'thirstyaffiliates-importer','family'=>'importer','label'=>'ThirstyAffiliates Importer','class'=>__NAMESPACE__.'\\ThirstyAffiliates_Importer_Adapter','auth'=>'none','state'=>Provider_State::AVAILABLE,'write_external'=>false,'capabilities'=>array('discover','preview','test_import','execute_local_copy','rollback_owned_copy')),
		);
        if ( ! class_exists( Social_Preparation::class ) ) {
            unset( $rows['x'], $rows['threads'], $rows['linkedin'], $rows['facebook'] );
        }
        if ( ! class_exists( __NAMESPACE__ . '\Affiliate_Workflow' ) ) {
            unset( $rows['manual-affiliate'], $rows['rakuten-advertising'], $rows['awin'] );
        }
        if ( ! class_exists( __NAMESPACE__ . '\Importer_Workflow' ) ) {
            unset( $rows['pretty-links-importer'], $rows['thirstyaffiliates-importer'] );
        }
		if ( function_exists( 'apply_filters' ) ) { $filtered = apply_filters( 'marr_provider_registry', $rows ); if ( is_array( $filtered ) ) { $rows = $filtered; } }
		return $rows;
	}

	public static function all() {
		$out = array();
		foreach ( self::descriptors() as $id => $descriptor ) {
			if ( ! is_array( $descriptor ) ) { continue; }
			$out[] = self::status( (string) $id, $descriptor );
		}
		return $out;
	}

	public static function get( $id ) {
		$id = sanitize_key( (string) $id );
		$rows = self::descriptors();
		return isset( $rows[ $id ] ) && is_array( $rows[ $id ] ) ? self::status( $id, $rows[ $id ] ) : array();
	}

	private static function status( $id, array $descriptor ) {
		$class = trim( (string) ( $descriptor['class'] ?? '' ) );
		$implemented = '' !== $class && class_exists( $class, false );
		$auth = sanitize_key( (string) ( $descriptor['auth'] ?? 'none' ) );
		$declared_state = Provider_State::normalize( (string) ( $descriptor['state'] ?? '' ), '' );
		if ( $implemented && '' !== $declared_state ) {
			$state = $declared_state;
		} elseif ( $implemented ) {
			$state = self::STATE_UNVERIFIED;
		} elseif ( 'none' !== $auth && '' !== $auth ) {
			$state = self::STATE_NEEDS_AUTH;
		} else {
			$state = self::STATE_UNAVAILABLE;
		}
		return array(
			'registry_version' => self::VERSION,
			'id' => sanitize_key( (string) ( $descriptor['id'] ?? $id ) ),
			'family' => sanitize_key( (string) ( $descriptor['family'] ?? '' ) ),
			'label' => wp_strip_all_tags( (string) ( $descriptor['label'] ?? $id ) ),
			'state' => $state,
			'implemented' => $implemented,
			'auth' => $auth,
			'write_external' => ! empty( $descriptor['write_external'] ),
			'capabilities' => array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) ( $descriptor['capabilities'] ?? array() ) ) ) ) ),
			'credential_storage' => 'service_specific_existing_boundary',
		);
	}
}
