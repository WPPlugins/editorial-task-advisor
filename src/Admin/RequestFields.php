<?php

namespace MARR\Rebuild\Admin;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Scalar field contracts retained from the reference administration protocol. */
final class RequestFields {
	/** Known fields consumed by this controller; unknown/Premium fields stay untouched. */
	public const REQUEST_RETURN_SCALARS = array( 'marr_back_draft_id', 'marr_back_post_id', 'marr_back_setup_step', 'marr_back_view', 'marr_return_anchor', 'marr_return_draft_id', 'marr_return_post_id', 'marr_return_settings_section', 'marr_return_setup_step', 'marr_return_view' );
	public const REQUEST_ACTION_SCALARS = array(
		'marr_usage_feedback' => array( 'feedback_op', 'feedback_revision', 'feedback_confirm' ),
		'marr_adopt' => array( 'post_id' ),
		'marr_add_draft_cover' => array( 'post_id', 'operation_uuid', 'quote_sha256', 'max_cost_microusd' ),
		'marr_arm_draft_cover' => array( 'post_id', 'job_id', 'operation_uuid', 'settings_sha256' ),
		'marr_attach_draft_cover' => array( 'post_id', 'job_id', 'operation_uuid', 'target_sha256' ),
		'marr_affiliate_approve' => array( 'approval_token' ),
		'marr_affiliate_preview' => array( 'advertiser', 'expiry', 'keyword', 'offer_url', 'post_id', 'provider_id' ),
		'marr_affiliate_rollback' => array( 'post_id', 'record_id' ),
		'marr_approve_new_article' => array( 'presentation_mode', 'internal_link_presentation', 'run_id', 'fixed_evidence_input_json', 'fixed_evidence_nonce', 'fixed_evidence_step', 'fixed_evidence_review_confirmed', 'fixed_evidence_max_cost_usd', 'fixed_evidence_input_mode', 'fixed_evidence_sources_json', 'fixed_evidence_source_1_url', 'fixed_evidence_source_1_title', 'fixed_evidence_source_1_text', 'fixed_evidence_source_1_retrieved_at', 'fixed_evidence_source_2_url', 'fixed_evidence_source_2_title', 'fixed_evidence_source_2_text', 'fixed_evidence_source_2_retrieved_at', 'fixed_evidence_source_3_url', 'fixed_evidence_source_3_title', 'fixed_evidence_source_3_text', 'fixed_evidence_source_3_retrieved_at', 'fixed_evidence_source_4_url', 'fixed_evidence_source_4_title', 'fixed_evidence_source_4_text', 'fixed_evidence_source_4_retrieved_at', 'fixed_evidence_source_5_url', 'fixed_evidence_source_5_title', 'fixed_evidence_source_5_text', 'fixed_evidence_source_5_retrieved_at', 'fixed_evidence_source_6_url', 'fixed_evidence_source_6_title', 'fixed_evidence_source_6_text', 'fixed_evidence_source_6_retrieved_at', 'fixed_evidence_source_7_url', 'fixed_evidence_source_7_title', 'fixed_evidence_source_7_text', 'fixed_evidence_source_7_retrieved_at', 'fixed_evidence_source_8_url', 'fixed_evidence_source_8_title', 'fixed_evidence_source_8_text', 'fixed_evidence_source_8_retrieved_at' ),
		'marr_read_automatic_research_diagnostic' => array( 'run_id', 'automatic_diagnostic_state_version', 'automatic_diagnostic_phase', 'automatic_diagnostic_binding_sha256', 'automatic_diagnostic_nonce' ),
		'marr_decline_new_article' => array( 'run_id' ),
		'marr_discard_draft' => array( 'draft_id', 'run_id' ),
		'marr_discard_stopped_run' => array( 'run_id', 'stopped_run_confirm', 'stopped_run_state_version', 'stopped_run_confirm_nonce' ),
		'marr_import_revenue' => array( 'coverage_end', 'coverage_start', 'revenue_source' ),
		'marr_internal_links_rollback' => array( 'proposal_id' ),
		'marr_queue_new_article' => array( '_wpnonce', 'article_title' ),
		'marr_queue_run' => array( 'presentation_mode', 'internal_link_presentation', 'post_id', 'rewrite_additional_preserve', 'rewrite_must_include', 'rewrite_source_hash', 'rewrite_source_identity' ),
		'marr_reevaluate_new_article' => array( 'run_id' ),
		'marr_refresh_article_health' => array( 'post_id' ),
		'marr_replace_work_copy' => array( 'draft_id' ),
		'marr_restart_cover' => array( 'run_id' ),
		'marr_restart_text' => array( 'run_id' ),
		'marr_resume' => array( 'run_id' ),
		'marr_retry_cover' => array( 'run_id' ),
		'marr_revise_draft' => array( 'draft_id', 'internal_link_presentation', 'review_feedback', 'run_id' ),
		'marr_save_connections' => array( 'ga4_property_id', 'gsc_site_url' ),
		'marr_save_external_ai' => array( 'mcp_external_ai_enabled' ),
		'marr_save_rules' => array( 'article_faq_mode', 'content_language_custom', 'content_language_mode', 'custom_cover_rules', 'custom_editorial_rules', 'editorial_audience', 'editorial_monetization_stance', 'editorial_never_do', 'editorial_operator_background', 'editorial_reader_outcome', 'editorial_seo_ai_search_stance', 'editorial_site_history', 'editorial_site_purpose', 'editorial_values_promises', 'faq_page_id', 'internal_link_presentation', 'reference_display_rules', 'reference_links_mode', 'research_source_rules' ),
		'marr_save_settings' => array( 'article_faq_mode', 'budget_display_currency', 'content_language_custom', 'content_language_mode', 'custom_cover_rules', 'custom_editorial_rules', 'decision_data_lag_days', 'decision_lookback_days', 'decision_max_age_days', 'editorial_audience', 'editorial_monetization_stance', 'editorial_never_do', 'editorial_operator_background', 'editorial_reader_outcome', 'editorial_seo_ai_search_stance', 'editorial_site_history', 'editorial_site_purpose', 'editorial_values_promises', 'emergency_paid_api_stop', 'enabled', 'faq_page_id', 'ga4_property_id', 'gsc_detail_days_per_tick', 'gsc_site_url', 'image_quality', 'internal_link_presentation', 'internal_links_daily_limit', 'internal_links_inspection_per_run', 'internal_links_min_confidence', 'internal_links_per_run_limit', 'internal_links_recent_days', 'market_data_external_enabled', 'marr_save_and_back', 'max_image_attempts', 'max_output_tokens', 'max_web_search_calls', 'mcp_external_ai_enabled', 'minimum_months', 'monthly_budget_primary', 'monthly_budget_usd', 'notification_email', 'opportunity_min_impressions', 'opportunity_query_cap', 'paid_generation_enabled', 'pending_cap', 'per_run_budget_usd', 'reasoning_effort', 'reference_display_rules', 'reference_links_mode', 'research_source_rules', 'run_hour_jst', 'run_time_local', 'source_server_link_check_enabled', 'template_source_post_id', 'text_model', 'trial_budget_active', 'trial_budget_primary', 'trial_budget_usd', 'worker_user_id' ),
		'marr_save_ui_language' => array( 'marr_ui_language', 'marr_return_view' ),
		'marr_send_support_diagnostics' => array( 'marr_support_note' ),
		'marr_social_prepare' => array( 'medium', 'post_id' ),
		'marr_social_save' => array( 'medium', 'post_id', 'social_text' ),
		'marr_youtube_evidence_add' => array( 'post_id', 'youtube_intent', 'youtube_notes', 'youtube_url' ),
	);

}
