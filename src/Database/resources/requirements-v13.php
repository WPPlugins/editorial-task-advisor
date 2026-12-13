<?php
/**
 * Required v13 columns and index signatures retained for in-place compatibility.
 * Source: reference/ai-editorial-desk-for-wp/includes/class-db.php::schema_requirements()
 * SHA-256: 27a09a28356e5c7c1a8b42f29a598b3733374c9bfc3076b0d451eded44516416
 */
return array(
	'runs' => array(
		'columns' => array( 'id','idempotency_key','execution_type','input_title','requested_by_user_id','date_key','source_post_id','cycle','status','stage','state_version','response_id','contract_hash','final_contract_hash','inflight_json','draft_post_id','cover_media_id','source_hash','output_hash','result_json','usage_json','estimated_cost_usd','attempts','next_attempt_at','last_error_code','last_error_message','created_at','updated_at','completed_at' ),
		'unique_indexes' => array( 'PRIMARY', 'idempotency_key' ),
		'unique_index_columns' => array( 'PRIMARY' => array( 'id' ), 'idempotency_key' => array( 'idempotency_key' ) ),
		'indexes' => array( 'status_stage', 'execution_status', 'source_post_id', 'date_key' ),
		'ordinary_index_columns' => array( 'status_stage' => array( 'status', 'stage' ), 'execution_status' => array( 'execution_type', 'status' ), 'source_post_id' => array( 'source_post_id' ), 'date_key' => array( 'date_key' ) ),
	),
	'ledger' => array(
		'columns' => array( 'id','source_post_id','cycle','run_id','live_title','live_slug','live_url','selected_at','completed_at','republished_at','pending_draft_id','source_hash','output_hash','cover_media_id','metadata_status','block_validation','versions_json','usage_json' ),
		'unique_indexes' => array( 'PRIMARY', 'source_cycle' ),
		'unique_index_columns' => array( 'PRIMARY' => array( 'id' ), 'source_cycle' => array( 'source_post_id', 'cycle' ) ),
	),
	'budget_entries' => array(
		'columns' => array( 'id','run_id','entry_key','amount_usd','reason','month_key','created_at' ),
		'unique_indexes' => array( 'PRIMARY', 'entry_key' ),
		'unique_index_columns' => array( 'PRIMARY' => array( 'id' ), 'entry_key' => array( 'entry_key' ) ),
		'indexes' => array( 'run_id', 'month_key' ),
		'ordinary_index_columns' => array( 'run_id' => array( 'run_id' ), 'month_key' => array( 'month_key' ) ),
	),
	'run_artifacts' => array(
		'columns' => array( 'id','run_id','artifact_type','content_hash','payload_json','schema_version','post_id','lifecycle_state','language_tag','market_code','currency','approval_state','source_hash','metadata_json','created_at','updated_at' ),
		'unique_indexes' => array( 'PRIMARY', 'run_artifact' ),
		'unique_index_columns' => array( 'PRIMARY' => array( 'id' ), 'run_artifact' => array( 'run_id', 'artifact_type' ) ),
		'indexes' => array( 'content_hash', 'post_lifecycle', 'market_language' ),
		'ordinary_index_columns' => array( 'content_hash' => array( 'content_hash' ), 'post_lifecycle' => array( 'post_id', 'lifecycle_state' ), 'market_language' => array( 'market_code', 'language_tag' ) ),
	),
	'new_articles' => array(
		'columns' => array( 'id','run_id','draft_post_id','requested_title','category_id','state','content_hash','metadata_hash','final_contract_hash','ready_fingerprint','ready_at','human_modified_at','human_published_at','created_at','updated_at' ),
		'unique_indexes' => array( 'PRIMARY', 'run_id' ),
		'unique_index_columns' => array( 'PRIMARY' => array( 'id' ), 'run_id' => array( 'run_id' ) ),
	),
	'corpus' => array(
		'columns' => array( 'post_id','post_type','status','url','canonical_url','slug','title','published_at','modified_at','content_hash','body_html','plain_text','summary','headings_json','categories_json','tags_json','outbound_links_json','external_links_json','featured_image_json','seo_json','last_sync' ),
		'unique_indexes' => array( 'PRIMARY' ),
		'unique_index_columns' => array( 'PRIMARY' => array( 'post_id' ) ),
	),
	'decisions' => array(
		'columns' => array( 'id','date_key','post_id','action','priority_score','search_score','ux_score','revenue_score','internal_score','confidence','quality_json','metrics_json','audit_json','reasons_json','created_at' ),
		'unique_indexes' => array( 'PRIMARY', 'date_post' ),
		'unique_index_columns' => array( 'PRIMARY' => array( 'id' ), 'date_post' => array( 'date_key', 'post_id' ) ),
	),
	'opportunities' => array(
		'columns' => array( 'id','date_key','cluster_key','query_text','action','priority_score','confidence','impressions','clicks','ctr','position','previous_impressions','page_count','top_post_id','best_match_post_id','best_match_score','evidence_json','reasons_json','created_at' ),
		'unique_indexes' => array( 'PRIMARY', 'date_cluster' ),
		'unique_index_columns' => array( 'PRIMARY' => array( 'id' ), 'date_cluster' => array( 'date_key', 'cluster_key' ) ),
	),
	'gsc_query_daily' => array(
		'columns' => array( 'date_key','query_hash','page_hash','query_text','page_url','page_key','clicks','impressions','position','fetched_at' ),
		'unique_indexes' => array( 'PRIMARY' ),
		'unique_index_columns' => array( 'PRIMARY' => array( 'date_key', 'query_hash', 'page_hash' ) ),
	),
	'gsc_query_days' => array(
		'columns' => array( 'date_key','complete','saturated','row_count','warning','fetched_at' ),
		'unique_indexes' => array( 'PRIMARY' ),
		'unique_index_columns' => array( 'PRIMARY' => array( 'date_key' ) ),
	),
	'revenue_external' => array(
		'columns' => array( 'id','source','external_id','revenue_date','post_id','canonical_url','status','amount','currency','clicks','conversions','raw_hash','imported_at' ),
		'unique_indexes' => array( 'PRIMARY', 'source_external' ),
		'unique_index_columns' => array( 'PRIMARY' => array( 'id' ), 'source_external' => array( 'source', 'external_id' ) ),
	),
	'revenue_imports' => array(
		'columns' => array( 'id','source','coverage_start','coverage_end','row_count','confirmed_rows','confirmed_amount','currency','file_hash','imported_at' ),
		'unique_indexes' => array( 'PRIMARY', 'source_file' ),
		'unique_index_columns' => array( 'PRIMARY' => array( 'id' ), 'source_file' => array( 'source', 'file_hash' ) ),
	),
	'internal_links' => array(
		'columns' => array( 'id','proposal_key','date_key','target_post_id','source_post_id','decision_id','status','anchor_text','target_url','source_url','confidence','auto_eligible','reason_json','before_json','after_json','adapter_version','ilm_version','schema_fingerprint','settings_fingerprint','plugin_db_version','ilm_rule_id','created_at','applied_at','rolled_back_at','rollback_json' ),
		'unique_indexes' => array( 'PRIMARY', 'proposal_key' ),
		'unique_index_columns' => array( 'PRIMARY' => array( 'id' ), 'proposal_key' => array( 'proposal_key' ) ),
	),
	'events' => array(
		'columns' => array( 'id','run_id','level','code','event_key','message','context_json','created_at' ),
		'unique_indexes' => array( 'PRIMARY' ),
		'unique_index_columns' => array( 'PRIMARY' => array( 'id' ) ),
		'indexes' => array( 'run_id', 'created_at', 'event_dedupe' ),
		'ordinary_index_columns' => array( 'run_id' => array( 'run_id' ), 'created_at' => array( 'created_at' ), 'event_dedupe' => array( 'event_key', 'created_at' ) ),
	),
	'import_batches' => array(
		'columns' => array( 'id','adapter_id','source_plugin','state','capability_contract','source_fingerprint','plan_json','diff_json','total_count','validated_count','executed_count','error_code','created_at','validated_at','approved_at','executed_at','rolled_back_at' ),
		'unique_indexes' => array( 'PRIMARY', 'adapter_source' ),
		'unique_index_columns' => array( 'PRIMARY' => array( 'id' ), 'adapter_source' => array( 'adapter_id', 'source_fingerprint' ) ),
		'indexes' => array( 'state_created' ),
		'ordinary_index_columns' => array( 'state_created' => array( 'state', 'created_at' ) ),
	),
	'import_items' => array(
		'columns' => array( 'id','batch_id','source_identity','target_identity','state','before_hash','after_hash','before_json','after_json','validation_json','created_at','updated_at' ),
		'unique_indexes' => array( 'PRIMARY', 'batch_source' ),
		'unique_index_columns' => array( 'PRIMARY' => array( 'id' ), 'batch_source' => array( 'batch_id', 'source_identity' ) ),
		'indexes' => array( 'batch_state' ),
		'ordinary_index_columns' => array( 'batch_state' => array( 'batch_id', 'state' ) ),
	),
	'article_health' => array(
		'columns' => array( 'id','post_id','provider_id','check_key','status','severity','snapshot_hash','snapshot_json','observed_at','resolved_at' ),
		'unique_indexes' => array( 'PRIMARY', 'post_provider_check' ),
		'unique_index_columns' => array( 'PRIMARY' => array( 'id' ), 'post_provider_check' => array( 'post_id', 'provider_id', 'check_key' ) ),
		'indexes' => array( 'status_severity', 'observed_at' ),
		'ordinary_index_columns' => array( 'status_severity' => array( 'status', 'severity' ), 'observed_at' => array( 'observed_at' ) ),
	),
);
