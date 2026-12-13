<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Physical package boundary for capability implementations.
 *
 * Entitlement assignment and file inclusion are deliberately separate. A
 * matrix edit can move an already-common capability between Free and Pro, but
 * moving a premium-only executor also requires a package rebuild and actual
 * Free/Premium validation.
 */
final class Package_Inclusion_Policy {
	const CONTRACT_VERSION = 'package-inclusion-policy-v1';

	public static function definitions() {
		return array(
			'common.core' => self::component( true, self::all_channels(), array( 'MARR\\Settings' ) ),
			'common.compatibility_watch' => self::component( true, self::all_channels(), array( 'MARR\\Dependency_Registry', 'MARR\\Compatibility_Trusted_Keys', 'MARR\\Compatibility_Watch', 'MARR\\Compatibility_Verified_Cache', 'MARR\\Compatibility_Transport_Policy' ) ),
			'common.site_audit' => self::component( true, self::all_channels(), array( 'MARR\\Corpus', 'MARR\\Decision', 'MARR\\Daily_Brief' ) ),
			'common.context' => self::component( true, self::all_channels(), array( 'MARR\\Site_Profile', 'MARR\\Language_Context', 'MARR\\Market_Context', 'MARR\\Monetization_Profile' ) ),
			'common.integrations' => self::component( true, self::all_channels(), array( 'MARR\\Integration_Registry', 'MARR\\Service_Connection' ) ),
			'common.providers' => self::component( true, self::all_channels(), array( 'MARR\\Provider_State', 'MARR\\Provider_Registry', 'MARR\\Affiliate_Record_Store', 'MARR\\YouTube_Article_Evidence' ) ),
			'common.internal_links' => self::component( true, self::all_channels(), array( 'MARR\\Internal_Links' ) ),
			'common.health' => self::component( true, self::all_channels(), array( 'MARR\Diagnostics', 'MARR\Preflight', 'MARR\Published_Article_Health' ) ),
			'common.scheduler' => self::component( true, self::all_channels(), array( 'MARR\Job_Supervisor' ) ),
			'common.activity' => self::component( true, self::all_channels(), array( 'MARR\\DB', 'MARR\\Article_Artifact_Metadata', 'MARR\\Article_Context', 'MARR\\Provider_Registry' ) ),
			'common.run_recovery' => self::component( true, self::all_channels(), array( 'MARR\\DB', 'MARR\\Run_Recovery' ) ),
			'common.revenue' => self::component( true, self::all_channels(), array( 'MARR\\Revenue_Import' ) ),
			'common.support' => self::component( true, self::all_channels(), array( 'MARR\\Support_Diagnostics' ) ),
			'contract.affiliate' => self::component( false, self::all_channels(), array() ),
			'contract.importer_discovery' => self::component( true, self::all_channels(), array( 'MARR\\Importer_Counts' ) ),
			'contract.social' => self::component( false, self::all_channels(), array() ),
			'contract.health_repair' => self::component( false, self::all_channels(), array() ),
		);
	}

	private static function component( $implemented, array $channels, array $required_classes, array $files = array() ) {
		return array(
			'implemented' => (bool) $implemented,
			'included_in' => array_values( $channels ),
			'required_classes' => array_values( $required_classes ),
			'physical_files' => array_values( $files ),
		);
	}

	private static function all_channels() {
		return array( 'free-preview' );
	}

	public static function get( $component ) {
		$component = (string) $component;
		$all = self::definitions();
		return isset( $all[ $component ] ) && is_array( $all[ $component ] ) ? $all[ $component ] : array();
	}

	public static function availability( $component ) {
		$component = (string) $component;
		$definition = self::get( $component );
		$channel = class_exists( __NAMESPACE__ . '\\Commercial' ) ? Commercial::build_channel() : 'engineering';
		if ( empty( $definition ) ) {
			return array( 'available'=>false, 'included'=>false, 'implemented'=>false, 'requirements_met'=>false, 'reason'=>'unknown_component', 'component'=>$component, 'channel'=>$channel );
		}
		$implemented = ! empty( $definition['implemented'] );
		$included = in_array( $channel, (array) $definition['included_in'], true );
		$requirements_met = true;
		foreach ( (array) $definition['required_classes'] as $class_name ) {
			if ( ! class_exists( (string) $class_name, false ) && ! interface_exists( (string) $class_name, false ) ) {
				$requirements_met = false;
				break;
			}
		}
		$reason = 'available';
		if ( ! $implemented ) {
			$reason = 'contract_only';
		} elseif ( ! $included ) {
			$reason = 'not_in_package';
		} elseif ( ! $requirements_met ) {
			$reason = 'physical_requirement_missing';
		}
		return array(
			'available' => $implemented && $included && $requirements_met,
			'included' => $included,
			'implemented' => $implemented,
			'requirements_met' => $requirements_met,
			'reason' => $reason,
			'component' => $component,
			'channel' => $channel,
		);
	}

	public static function premium_only_files() {
		$files = array();
		foreach ( self::definitions() as $definition ) {
			$included = (array) ( $definition['included_in'] ?? array() );
			if ( in_array( 'free-preview', $included, true ) ) {
				continue;
			}
			$files = array_merge( $files, (array) ( $definition['physical_files'] ?? array() ) );
		}
		$files = array_values( array_unique( array_filter( array_map( 'strval', $files ) ) ) );
		sort( $files );
		return $files;
	}
}
