<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Single source of truth for product capability assignment. */
final class Capability_Registry {
	const CONTRACT_VERSION = 'capability-registry-v1';

	public static function all() {
		$matrix = array(
			'site_audit.discover' => self::row( 'free', 'common.site_audit', 'deny', false, self::read_surfaces() ),
			'site_audit.explain' => self::row( 'free', 'common.site_audit', 'deny', false, self::read_surfaces() ),
			'run.recovery.discard' => self::row( 'free', 'common.run_recovery', 'allow', true, array( 'ui', 'admin_post' ) ),
			'internal_link.discover' => self::row( 'free', 'common.internal_links', 'deny', false, self::read_surfaces() ),
			'internal_link.preview' => self::row( 'free', 'common.internal_links', 'deny', true, array( 'ui', 'admin_post', 'cli' ) ),
			'internal_link.rollback' => self::row( 'free', 'common.internal_links', 'allow', true, array( 'ui', 'admin_post', 'cli' ) ),
			'affiliate.discover' => self::row( 'free', 'common.providers', 'deny', false, self::read_surfaces() ),
			'affiliate.rollback' => self::row( 'free', 'common.providers', 'allow', true, array( 'ui', 'admin_post' ) ),
			'importer.discover' => self::row( 'free', 'contract.importer_discovery', 'deny', false, self::read_surfaces() ),
			'social.detect' => self::row( 'free', 'common.providers', 'deny', false, self::read_surfaces() ),
			'health.discover' => self::row( 'free', 'common.health', 'deny', false, self::read_surfaces() ),
			'health.explain' => self::row( 'free', 'common.health', 'deny', false, self::read_surfaces() ),
			'health.refresh' => self::row( 'free', 'common.health', 'deny', true, array( 'ui', 'admin_post' ) ),
			'youtube.discover' => self::row( 'free', 'common.providers', 'deny', false, self::read_surfaces() ),
			'editorial_understanding.discover' => self::row( 'free', 'common.site_audit', 'deny', false, self::read_surfaces() ),
			'editorial_understanding.explain' => self::row( 'free', 'common.site_audit', 'deny', false, self::read_surfaces() ),
			'editorial_understanding.manage' => self::row( 'free', 'common.site_audit', 'deny', true, array( 'ui', 'admin_post' ) ),
			'language_context.discover' => self::row( 'free', 'common.context', 'deny', false, self::read_surfaces() ),
			'market_context.discover' => self::row( 'free', 'common.context', 'deny', false, self::read_surfaces() ),
			'monetization_profile.discover' => self::row( 'free', 'common.context', 'deny', false, self::read_surfaces() ),
			'site_profile.discover' => self::row( 'free', 'common.context', 'deny', false, self::read_surfaces() ),
			'site_profile.refresh' => self::row( 'free', 'common.context', 'deny', true, array( 'ui', 'admin_post', 'cli' ) ),
			'external_connection.discover' => self::row( 'free', 'common.integrations', 'deny', false, self::read_surfaces() ),
			'external_connection.explain' => self::row( 'free', 'common.integrations', 'deny', false, self::read_surfaces() ),
			'external_connection.manage' => self::row( 'free', 'common.integrations', 'deny', true, array( 'ui', 'admin_post' ) ),
			'external_connection.verify' => self::row( 'free', 'common.integrations', 'deny', true, array( 'ui', 'admin_post', 'cli' ) ),
			'article_artifact.read' => self::row( 'free', 'common.activity', 'deny', false, self::read_surfaces() ),
			'activity.read' => self::row( 'free', 'common.activity', 'deny', false, self::read_surfaces() ),
			'revenue.import.execute' => self::row( 'free', 'common.revenue', 'deny', true, array( 'ui', 'admin_post', 'cli' ) ),
			'support.diagnostics.execute' => self::row( 'free', 'common.support', 'deny', true, array( 'ui', 'admin_post' ) ),
			'settings.manage' => self::row( 'free', 'common.core', 'deny', true, array( 'ui', 'admin_post', 'cli' ) ),
		);
		if ( function_exists( 'apply_filters' ) ) {
			$matrix = apply_filters( 'marr_capability_matrix', $matrix );
		}
		return is_array( $matrix ) ? $matrix : array();
	}

	private static function row( $entitlement, $component, $license_loss, $human_approval, array $surfaces ) {
		return array(
			'entitlement' => $entitlement,
			'component' => $component,
			'license_loss' => $license_loss,
			'human_approval' => (bool) $human_approval,
			'surfaces' => array_values( $surfaces ),
		);
	}

	private static function read_surfaces() {
		return array( 'ui', 'admin_post', 'rest', 'cron', 'background', 'cli', 'mcp' );
	}

	public static function get( $capability ) {
		$capability = (string) $capability;
		$all = self::all();
		if ( ! isset( $all[ $capability ] ) || ! self::valid_definition( $capability, $all[ $capability ] ) ) {
			return array();
		}
		return $all[ $capability ];
	}

	public static function validate() {
		$errors = array();
		foreach ( self::all() as $key => $definition ) {
			if ( ! self::valid_definition( $key, $definition ) ) {
				$errors[] = (string) $key;
			}
		}
		return array( 'ok'=>empty( $errors ), 'errors'=>$errors, 'count'=>count( self::all() ), 'contract_version'=>self::CONTRACT_VERSION );
	}

	private static function valid_definition( $key, $definition ) {
		if ( ! is_string( $key ) || 1 !== preg_match( '/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+$/', $key ) || ! is_array( $definition ) ) {
			return false;
		}
		if ( 'free' !== ( $definition['entitlement'] ?? '' ) ) {
			return false;
		}
		if ( empty( $definition['component'] ) || empty( Package_Inclusion_Policy::get( (string) $definition['component'] ) ) ) {
			return false;
		}
		if ( ! in_array( (string) ( $definition['license_loss'] ?? '' ), array( 'allow', 'deny', 'existing_only' ), true ) ) {
			return false;
		}
		$allowed_surfaces = array( 'ui', 'admin_post', 'rest', 'cron', 'background', 'cli', 'mcp' );
		$surfaces = (array) ( $definition['surfaces'] ?? array() );
		return ! empty( $surfaces ) && empty( array_diff( $surfaces, $allowed_surfaces ) );
	}

	public static function admin_action_capability( $action ) {
		$map = array(
			'add_draft_cover'=>'article.generate.execute', 'arm_draft_cover'=>'article.generate.execute', 'attach_draft_cover'=>'article.review.existing',
			'save_settings'=>'settings.manage', 'preflight'=>'site_audit.discover', 'sync_corpus'=>'site_audit.discover', 'capture_templates'=>'site_profile.refresh',
			'test_api'=>'article.generate.execute', 'send_support_diagnostics'=>'support.diagnostics.execute', 'check_support_diagnostics'=>'support.diagnostics.execute',
			'test_notification'=>'settings.manage', 'test_google'=>'external_connection.verify', 'import_revenue'=>'revenue.import.execute',
			'refresh_decisions'=>'site_audit.discover', 'internal_links_observe'=>'internal_link.discover', 'internal_links_confirm'=>'internal_link.preview',
			'internal_links_apply'=>'internal_link.execute', 'internal_links_rollback'=>'internal_link.rollback', 'dry_select'=>'site_audit.discover',
			'queue_run'=>'article.generate.execute', 'tick'=>'site_audit.discover', 'resume'=>'article.generate.execute', 'restart_text'=>'article.generate.execute',
			'retry_cover'=>'article.generate.execute', 'restart_cover'=>'article.generate.execute', 'adopt'=>'article.review.existing', 'create_role'=>'article.generate.preview',
			'queue_new_article'=>'article.generate.execute', 'approve_new_article'=>'article.generate.execute', 'decline_new_article'=>'article.review.existing',
			'read_automatic_research_diagnostic'=>'article_artifact.read',
			'reevaluate_new_article'=>'article.generate.preview', 'discard_stopped_run'=>'run.recovery.discard', 'register_cover_font'=>'article.cover.configure',
			'migrate_cover_font'=>'article.cover.configure', 'replace_work_copy'=>'article.review.existing', 'revise_draft'=>'article.generate.execute',
			'discard_draft'=>'article.review.existing', 'prepare_workspace'=>'article.generate.preview', 'save_connections'=>'external_connection.manage',
			'save_external_ai'=>'external_connection.manage', 'save_rules'=>'editorial_understanding.manage', 'refresh_editorial_understanding'=>'editorial_understanding.manage',
			'affiliate_preview'=>'affiliate.preview', 'affiliate_approve'=>'affiliate.execute', 'affiliate_rollback'=>'affiliate.rollback',
			'social_prepare'=>'social.prepare', 'social_save'=>'social.prepare', 'youtube_evidence_add'=>'youtube.evidence.manage', 'refresh_article_health'=>'health.refresh',
		);
		$action = preg_replace( '/^marr_/', '', sanitize_key( (string) $action ) );
		if ( class_exists( '\\MARR\\Admin_Native_Boundary', false ) && $action === \MARR\Admin_Native_Boundary::ROUTE ) {
            return \MARR\Admin_Native_Boundary::CAPABILITY;
        }
        if ( class_exists( '\MARR\Admin_Commercial_Importer', false ) && isset( \MARR\Admin_Commercial_Importer::CAPS[ $action ] ) ) { return \MARR\Admin_Commercial_Importer::CAPS[ $action ]; }
        return isset( $map[ $action ] ) ? $map[ $action ] : '';
	}

	public static function admin_view_capability( $view ) {
		$map = array(
			'update'=>'site_audit.discover', 'prepare'=>'article.generate.preview', 'new'=>'site_audit.discover',
			'working'=>'article.review.existing', 'review'=>'article.review.existing', 'compare'=>'article.review.existing', 'published'=>'health.discover',
		);
		$view = sanitize_key( (string) $view );
		return isset( $map[ $view ] ) ? $map[ $view ] : 'site_audit.discover';
	}

	public static function ability_capability( $ability ) {
		$map = array(
			'marr/get-budget-status'=>'activity.read', 'marr/get-site-editorial-status'=>'site_audit.discover', 'marr/get-today'=>'site_audit.discover',
			'marr/get-review-queue'=>'activity.read', 'marr/list-rewrite-candidates'=>'site_audit.discover', 'marr/get-post-evidence'=>'site_audit.explain',
			'marr/get-google-signals'=>'external_connection.discover', 'marr/get-recent-activity'=>'activity.read', 'marr/get-site-health'=>'health.discover',
			'marr/explain-recommendation'=>'site_audit.explain',
		);
		$ability = (string) $ability;
		return isset( $map[ $ability ] ) ? $map[ $ability ] : '';
	}
}
