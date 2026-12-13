<?php

namespace MARR\Rebuild\Database;

/**
 * Current-state safety checks for runs and their durable accounting records.
 *
 * The v13 SQL invariants and public result shapes are adapted from
 * includes/class-db.php in the immutable reference plugin. These predicates
 * preserve existing terminal states and repair behavior; nullable titles are
 * also rejected explicitly when checking new-article identities.
 * Each check uses the checked Connection directly; none is cached.
 */
final class IntegrityRepository {
	private $services;
	private $db;

	public function __construct( Services $services ) {
		$this->services = $services;
		$this->db = $services->connection();
	}

	public function operational_guard() {
		if ( ! $this->services->version_ready() ) {
			return new \WP_Error(
				'marr_db_upgrade_incomplete',
				'AI編集部の保存データ更新が完全に確定していないため、この操作を開始しません。管理画面の「履歴・保守 → 技術情報」で保存データの状態を確認してください。'
			);
		}
		$integrity = $this->run_state_integrity();
		if ( empty( $integrity['ok'] ) ) {
			return new \WP_Error( 'marr_run_state_integrity', (string) $integrity['detail'], $integrity );
		}
		$budget_integrity = $this->budget_ledger_integrity();
		if ( empty( $budget_integrity['ok'] ) ) {
			return new \WP_Error( 'marr_budget_ledger_integrity', (string) $budget_integrity['detail'], $budget_integrity );
		}
		$relations = $this->relational_integrity();
		if ( empty( $relations['ok'] ) ) {
			return new \WP_Error( 'marr_relational_integrity', (string) $relations['detail'], $relations );
		}
		$engines = $this->services->transaction_engine_status( array( 'runs','budget_entries','ledger','run_artifacts','new_articles' ) );
		if ( empty( $engines['ok'] ) ) {
			return new \WP_Error( 'marr_critical_transaction_engine', 'AI編集部の重要な保存テーブルがすべてInnoDBであることを現在確認できないため、自動処理を開始しません。', $engines );
		}
		return true;
	}

	public function run_state_integrity() {

		$active_raw = $this->db->get_count(
			$this->db->prepare(
				"SELECT COUNT(*) FROM %i WHERE status IN ('queued','running','waiting','retry') AND completed_at IS NULL",
				$this->services->table( 'runs' )
			)
		);
		$blocked_raw = $this->db->get_count(
			$this->db->prepare(
				"SELECT COUNT(*) FROM %i WHERE status IN ('paused','failed') AND completed_at IS NULL AND NOT (execution_type = 'new_article' AND status = 'paused' AND stage = 'AWAITING_NEW_ARTICLE_DECISION')",
				$this->services->table( 'runs' )
			)
		);
		$unknown_status_raw = $this->db->get_count(
			$this->db->prepare(
				"SELECT COUNT(*) FROM %i WHERE status NOT IN ('queued','running','waiting','retry','paused','failed','completed','discarded','not_recommended','review_required','ready_for_human_publish')",
				$this->services->table( 'runs' )
			)
		);
		$unknown_execution_raw = $this->db->get_count(
			$this->db->prepare(
				"SELECT COUNT(*) FROM %i WHERE execution_type NOT IN ('remake','new_article','small_writer_trial','draft_cover')",
				$this->services->table( 'runs' )
			)
		);
		$terminal_mismatch_raw = $this->db->get_count(
			$this->db->prepare(
				"SELECT COUNT(*) FROM %i WHERE (status = 'completed' AND (stage <> 'complete' OR completed_at IS NULL)) OR (status = 'discarded' AND (stage NOT IN ('discarded_after_rejection','discarded_after_review') OR completed_at IS NULL)) OR (status = 'not_recommended' AND (stage <> 'NOT_RECOMMENDED_AS_NEW_ARTICLE' OR completed_at IS NULL)) OR (status = 'review_required' AND (stage <> 'CATEGORY_REVIEW_REQUIRED' OR completed_at IS NULL)) OR (status = 'ready_for_human_publish' AND (stage <> 'READY_FOR_HUMAN_PUBLISH' OR completed_at IS NULL)) OR (status IN ('queued','running','waiting','retry','paused','failed') AND completed_at IS NOT NULL)",
				$this->services->table( 'runs' )
			)
		);
		$identity_mismatch_raw = $this->db->get_count(
			$this->db->prepare(
				"SELECT COUNT(*) FROM %i WHERE (execution_type = 'remake' AND source_post_id <= 0) OR (execution_type IN ('new_article','small_writer_trial') AND (source_post_id <> 0 OR COALESCE(TRIM(input_title),'') = '')) OR (execution_type = 'draft_cover' AND (source_post_id <> 0 OR cycle <> 0 OR draft_post_id <= 0 OR requested_by_user_id <= 0 OR COALESCE(TRIM(input_title),'') = '' OR BINARY source_hash NOT REGEXP '^[a-f0-9]{64}$'))",
				$this->services->table( 'runs' )
			)
		);
		$stage_mismatch_raw = $this->db->get_count(
			$this->db->prepare(
				"SELECT COUNT(*) FROM %i WHERE (execution_type = 'remake' AND stage NOT IN ('preflight','start_text','launch_text','restart_text_cleanup','poll_text','generate_cover','verify_cover','write_draft','complete','discarded_after_rejection','discarded_after_review')) OR (execution_type = 'new_article' AND stage NOT IN ('new_article_preflight','new_article_contract','new_article_collect_corpus','new_article_collect_gsc','new_article_collect_ga4','new_article_analyze_existing','new_article_decide','new_article_create_article_brief','new_article_collect_external_sources','new_article_launch_research','new_article_poll_research','new_article_fetch_sources','new_article_prepare_writer','AUTOMATIC_EVIDENCE_REVIEW_REQUIRED','new_article_launch_text','new_article_poll_text','new_article_verify_sources','new_article_quality_review','new_article_seo_review','new_article_category','new_article_internal_links','generate_cover','verify_cover','write_draft','new_article_wordpress_readback','new_article_final_audit','new_article_finalize_contract','AWAITING_NEW_ARTICLE_DECISION','discarded_after_rejection','NOT_RECOMMENDED_AS_NEW_ARTICLE','CATEGORY_REVIEW_REQUIRED','READY_FOR_HUMAN_PUBLISH','discarded_after_review')) OR (execution_type = 'small_writer_trial' AND stage NOT IN ('small_writer_prepare','new_article_launch_text','new_article_poll_text','small_writer_review')) OR (execution_type = 'draft_cover' AND stage NOT IN ('draft_cover_generate','draft_cover_attach','draft_cover_review','complete'))",
				$this->services->table( 'runs' )
			)
		);
		if ( null === $active_raw || null === $blocked_raw || null === $unknown_status_raw || null === $unknown_execution_raw || null === $terminal_mismatch_raw || null === $identity_mismatch_raw || null === $stage_mismatch_raw ) {
			return array(
				'ok' => false,
				'active_count' => null,
				'blocked_count' => null,
				'unknown_status_count' => null,
				'unknown_execution_count' => null,
				'terminal_mismatch_count' => null,
				'identity_mismatch_count' => null,
				'stage_mismatch_count' => null,
				'detail' => 'Run状態整合性のSQL読取に失敗しました。件数を0と推測せず自動処理を停止します。',
			);
		}
		$active = (int) $active_raw;
		$blocked = (int) $blocked_raw;
		$unknown_status = (int) $unknown_status_raw;
		$unknown_execution = (int) $unknown_execution_raw;
		$terminal_mismatch = (int) $terminal_mismatch_raw;
		$identity_mismatch = (int) $identity_mismatch_raw;
		$stage_mismatch = (int) $stage_mismatch_raw;
		$ok = $active <= 1
			&& $blocked <= 1
			&& !( $active > 0 && $blocked > 0 )
			&& 0 === $unknown_status
			&& 0 === $unknown_execution
			&& 0 === $terminal_mismatch
			&& 0 === $identity_mismatch
			&& 0 === $stage_mismatch;
		$detail = $ok
			? sprintf( 'active %d件・未解決停止 %d件・未知status %d件・未知実行種別 %d件・終端不整合 %d件・実行ID不整合 %d件・stage不整合 %d件', $active, $blocked, $unknown_status, $unknown_execution, $terminal_mismatch, $identity_mismatch, $stage_mismatch )
			: sprintf( 'Run状態が競合または不整合です。active %d件・未解決停止 %d件・未知status %d件・未知実行種別 %d件・終端不整合 %d件・実行ID不整合 %d件・stage不整合 %d件。自動処理を停止し、DB状態を確認してください。', $active, $blocked, $unknown_status, $unknown_execution, $terminal_mismatch, $identity_mismatch, $stage_mismatch );
		return array(
			'ok' => $ok,
			'active_count' => $active,
			'blocked_count' => $blocked,
			'unknown_status_count' => $unknown_status,
			'unknown_execution_count' => $unknown_execution,
			'terminal_mismatch_count' => $terminal_mismatch,
			'identity_mismatch_count' => $identity_mismatch,
			'stage_mismatch_count' => $stage_mismatch,
			'detail' => $detail,
		);
	}

	public function run_attention_state() {

		$integrity = $this->run_state_integrity();
		if ( ! is_array( $integrity ) || empty( $integrity['ok'] ) ) {
			return array(
				'read_ok' => false,
				'needs_attention' => true,
				'blocked_count' => isset( $integrity['blocked_count'] ) ? $integrity['blocked_count'] : null,
				'run_ids' => array(),
				'detail' => is_array( $integrity ) ? (string) ( $integrity['detail'] ?? '' ) : 'Run状態を確認できません。',
			);
		}
		$blocked = max( 0, (int) ( $integrity['blocked_count'] ?? 0 ) );
		$ids = array();
		if ( $blocked > 0 ) {
			$rows = $this->db->get_col(
				$this->db->prepare(
					"SELECT id FROM %i WHERE status IN ('paused','failed') AND completed_at IS NULL AND NOT (execution_type = 'new_article' AND status = 'paused' AND stage = 'AWAITING_NEW_ARTICLE_DECISION') ORDER BY id ASC LIMIT 20",
					$this->services->table( 'runs' )
				)
			);
			if ( ! is_array( $rows ) || ! empty( $this->db->last_error ) ) {
				return array(
					'read_ok' => false,
					'needs_attention' => true,
					'blocked_count' => $blocked,
					'run_ids' => array(),
					'detail' => '未解決停止の処理IDを読み取れません。件数を0と推測しません。',
				);
			}
			$ids = array_values( array_filter( array_map( 'intval', $rows ), static function ( $id ) { return $id > 0; } ) );
		}
		return array(
			'read_ok' => true,
			'needs_attention' => $blocked > 0,
			'blocked_count' => $blocked,
			'run_ids' => $ids,
			'detail' => $blocked > 0
				? sprintf( '未解決の停止処理が%d件あります。新しい有料生成の前に、人間が再開・作り直し・破棄のいずれかを判断してください。', $blocked )
				: '未解決の停止処理はありません。',
		);
	}

	public function budget_ledger_integrity() {

		$invalid_raw = $this->db->get_count(
			$this->db->prepare(
				'SELECT COUNT(*) FROM %i WHERE amount_usd <= 0',
				$this->services->table( 'budget_entries' )
			)
		);
		$orphans_raw = $this->db->get_count(
			$this->db->prepare(
				'SELECT COUNT(*) FROM %i b LEFT JOIN %i r ON r.id = b.run_id WHERE r.id IS NULL',
				$this->services->table( 'budget_entries' ),
				$this->services->table( 'runs' )
			)
		);
		$under_raw = $this->db->get_count(
			$this->db->prepare(
				'SELECT COUNT(*) FROM ('
				. ' SELECT r.id, r.estimated_cost_usd, COALESCE(SUM(b.amount_usd),0) AS reserved'
				. ' FROM %i r LEFT JOIN %i b ON b.run_id = r.id'
				. ' WHERE r.estimated_cost_usd > 0 GROUP BY r.id, r.estimated_cost_usd'
				. ' HAVING reserved + 0.000001 < r.estimated_cost_usd'
				. ' ) marr_budget_gap',
				$this->services->table( 'runs' ),
				$this->services->table( 'budget_entries' )
			)
		);
		if ( null === $invalid_raw || null === $orphans_raw || null === $under_raw ) {
			return array(
				'ok' => false,
				'invalid_amounts' => null,
				'orphan_entries' => null,
				'under_reserved_runs' => null,
				'detail' => '予算台帳整合性のSQL読取に失敗しました。費用を0と推測せず有料処理を停止します。',
			);
		}
		$invalid_amounts = (int) $invalid_raw;
		$orphans = (int) $orphans_raw;
		$under_reserved = (int) $under_raw;
		$ok = 0 === $invalid_amounts && 0 === $orphans && 0 === $under_reserved;
		return array(
			'ok' => $ok,
			'invalid_amounts' => $invalid_amounts,
			'orphan_entries' => $orphans,
			'under_reserved_runs' => $under_reserved,
			'detail' => $ok
				? '追記型予算台帳とRun見積の整合性を確認済み'
				: sprintf( '予算台帳異常: 0以下%d件・孤児%d件・予約不足Run%d件', $invalid_amounts, $orphans, $under_reserved ),
		);
	}

	public function relational_integrity() {

		$counts = array();

		$raw = $this->db->get_count(
			$this->db->prepare(
				'SELECT COUNT(*) FROM %i a LEFT JOIN %i r ON r.id = a.run_id WHERE r.id IS NULL',
				$this->services->table( 'run_artifacts' ),
				$this->services->table( 'runs' )
			)
		);
		if ( null === $raw ) {
			return array( 'ok' => false, 'counts' => $counts, 'detail' => 'AI編集部の処理記録どうしの参照整合性をSQLで確認できないため、自動処理を停止します。' );
		}
		$counts['run_artifact_orphans'] = (int) $raw;

		$raw = $this->db->get_count(
			$this->db->prepare(
				'SELECT COUNT(*) FROM %i n LEFT JOIN %i r ON r.id = n.run_id WHERE r.id IS NULL',
				$this->services->table( 'new_articles' ),
				$this->services->table( 'runs' )
			)
		);
		if ( null === $raw ) {
			return array( 'ok' => false, 'counts' => $counts, 'detail' => 'AI編集部の処理記録どうしの参照整合性をSQLで確認できないため、自動処理を停止します。' );
		}
		$counts['new_article_orphans'] = (int) $raw;

		$raw = $this->db->get_count(
			$this->db->prepare(
				"SELECT COUNT(*) FROM %i n INNER JOIN %i r ON r.id = n.run_id WHERE r.execution_type <> 'new_article'",
				$this->services->table( 'new_articles' ),
				$this->services->table( 'runs' )
			)
		);
		if ( null === $raw ) {
			return array( 'ok' => false, 'counts' => $counts, 'detail' => 'AI編集部の処理記録どうしの参照整合性をSQLで確認できないため、自動処理を停止します。' );
		}
		$counts['new_article_type_mismatch'] = (int) $raw;

		$raw = $this->db->get_count(
			$this->db->prepare(
				"SELECT COUNT(*) FROM %i WHERE state NOT IN ('building','discarded','not_recommended','category_review_required','ready_for_human_publish','human_published')",
				$this->services->table( 'new_articles' )
			)
		);
		if ( null === $raw ) {
			return array( 'ok' => false, 'counts' => $counts, 'detail' => 'AI編集部の処理記録どうしの参照整合性をSQLで確認できないため、自動処理を停止します。' );
		}
		$counts['new_article_unknown_state'] = (int) $raw;

		$raw = $this->db->get_count(
			$this->db->prepare(
				// A retained, completed draft may be human-published while a later
				// revision is unfinished or explicitly closed. That is a historical
				// publication fact, not completion of the later revision. All other
				// terminal mismatches and the READY Run binding below remain errors.
				"SELECT COUNT(*) FROM %i n INNER JOIN %i r ON r.id = n.run_id WHERE ((r.status = 'discarded' AND n.state <> 'discarded') OR (r.status = 'not_recommended' AND n.state <> 'not_recommended') OR (r.status = 'review_required' AND n.state <> 'category_review_required') OR (r.status = 'ready_for_human_publish' AND n.state NOT IN ('ready_for_human_publish','human_published')) OR (r.status NOT IN ('discarded','not_recommended','review_required','ready_for_human_publish') AND n.state IN ('discarded','not_recommended','category_review_required','ready_for_human_publish','human_published'))) AND NOT COALESCE((r.execution_type = 'new_article' AND ((r.status IN ('queued','running','waiting','retry','paused','failed','discarded') AND n.state = 'human_published' AND n.human_published_at IS NOT NULL AND n.human_published_at <> '') OR (r.status = 'discarded' AND n.state = 'building' AND n.human_published_at IS NULL)) AND r.draft_post_id > 0 AND n.draft_post_id = r.draft_post_id AND n.ready_at IS NOT NULL AND n.ready_at <> '' AND n.final_contract_hash REGEXP '^[a-f0-9]{64}$' AND BINARY n.final_contract_hash = BINARY LOWER(n.final_contract_hash) AND n.ready_fingerprint REGEXP '^[a-f0-9]{64}$' AND BINARY n.ready_fingerprint = BINARY LOWER(n.ready_fingerprint)),0)",
				$this->services->table( 'new_articles' ),
				$this->services->table( 'runs' )
			)
		);
		if ( null === $raw ) {
			return array( 'ok' => false, 'counts' => $counts, 'detail' => 'AI編集部の処理記録どうしの参照整合性をSQLで確認できないため、自動処理を停止します。' );
		}
		$counts['new_article_terminal_state_mismatch'] = (int) $raw;

		$raw = $this->db->get_count(
			$this->db->prepare(
				"SELECT COUNT(*) FROM %i n INNER JOIN %i r ON r.id = n.run_id WHERE r.status = 'ready_for_human_publish' AND (r.draft_post_id <= 0 OR n.draft_post_id <> r.draft_post_id OR r.final_contract_hash = '' OR n.final_contract_hash <> r.final_contract_hash)",
				$this->services->table( 'new_articles' ),
				$this->services->table( 'runs' )
			)
		);
		if ( null === $raw ) {
			return array( 'ok' => false, 'counts' => $counts, 'detail' => 'AI編集部の処理記録どうしの参照整合性をSQLで確認できないため、自動処理を停止します。' );
		}
		$counts['new_article_ready_binding_mismatch'] = (int) $raw;

		$raw = $this->db->get_count(
			$this->db->prepare(
				// Republishing clears the pending pointer but retains the Run's
				// historical draft identity. Every other completed binding still applies.
				"SELECT COUNT(*) FROM %i r LEFT JOIN %i l ON l.run_id = r.id AND l.source_post_id = r.source_post_id AND l.cycle = r.cycle WHERE r.execution_type = 'remake' AND r.status = 'completed' AND NOT COALESCE((l.id IS NOT NULL AND l.completed_at IS NOT NULL AND (l.pending_draft_id = r.draft_post_id OR (l.pending_draft_id = 0 AND r.draft_post_id > 0 AND l.republished_at IS NOT NULL AND l.republished_at <> '')) AND l.cover_media_id = r.cover_media_id AND l.source_hash = r.source_hash AND l.output_hash = r.output_hash),0)",
				$this->services->table( 'runs' ),
				$this->services->table( 'ledger' )
			)
		);
		if ( null === $raw ) {
			return array( 'ok' => false, 'counts' => $counts, 'detail' => 'AI編集部の処理記録どうしの参照整合性をSQLで確認できないため、自動処理を停止します。' );
		}
		$counts['completed_remake_ledger_mismatch'] = (int) $raw;

		$raw = $this->db->get_count(
			$this->db->prepare(
				'SELECT COUNT(*) FROM %i l LEFT JOIN %i r ON r.id = l.run_id WHERE r.id IS NULL',
				$this->services->table( 'ledger' ),
				$this->services->table( 'runs' )
			)
		);
		if ( null === $raw ) {
			return array( 'ok' => false, 'counts' => $counts, 'detail' => 'AI編集部の処理記録どうしの参照整合性をSQLで確認できないため、自動処理を停止します。' );
		}
		$counts['ledger_run_orphans'] = (int) $raw;

		$raw = $this->db->get_count(
			$this->db->prepare(
				"SELECT COUNT(*) FROM %i l INNER JOIN %i r ON r.id = l.run_id WHERE r.execution_type <> 'remake' OR r.source_post_id <> l.source_post_id OR r.cycle <> l.cycle",
				$this->services->table( 'ledger' ),
				$this->services->table( 'runs' )
			)
		);
		if ( null === $raw ) {
			return array( 'ok' => false, 'counts' => $counts, 'detail' => 'AI編集部の処理記録どうしの参照整合性をSQLで確認できないため、自動処理を停止します。' );
		}
		$counts['ledger_identity_mismatch'] = (int) $raw;

		$raw = $this->db->get_count(
			$this->db->prepare(
				'SELECT COUNT(*) FROM %i i LEFT JOIN %i b ON b.id = i.batch_id WHERE b.id IS NULL',
				$this->services->table( 'import_items' ),
				$this->services->table( 'import_batches' )
			)
		);
		if ( null === $raw ) {
			return array( 'ok' => false, 'counts' => $counts, 'detail' => 'AI編集部の処理記録どうしの参照整合性をSQLで確認できないため、自動処理を停止します。' );
		}
		$counts['import_item_orphans'] = (int) $raw;
		$total = array_sum( $counts );
		return array(
			'ok' => 0 === $total,
			'counts' => $counts,
			'detail' => 0 === $total
				? 'Run・成果物・完成台帳・新規記事台帳の参照整合性を確認済み'
				: sprintf(
					'台帳間の参照不整合を検出しました。成果物孤児%d・新規記事孤児%d・新規記事種別不一致%d・新規記事未知state%d・新規記事終端不一致%d・READY結合不一致%d・完成Run台帳不一致%d・完成台帳孤児%d・完成台帳ID不一致%d・Import項目孤児%d',
					(int) $counts['run_artifact_orphans'],
					(int) $counts['new_article_orphans'],
					(int) $counts['new_article_type_mismatch'],
					(int) $counts['new_article_unknown_state'],
					(int) $counts['new_article_terminal_state_mismatch'],
					(int) $counts['new_article_ready_binding_mismatch'],
					(int) $counts['completed_remake_ledger_mismatch'],
					(int) $counts['ledger_run_orphans'],
					(int) $counts['ledger_identity_mismatch'],
					(int) $counts['import_item_orphans']
				),
		);
	}

	public function completed_remake_integrity( $run_id ) {

		$run_id = (int) $run_id;
		if ( $run_id < 1 ) {
			return new \WP_Error( 'marr_completed_run_identity', '完成Run IDを確認できません。' );
		}
		$raw = $this->db->get_count(
			$this->db->prepare(
				"SELECT COUNT(*) FROM %i r INNER JOIN %i l ON l.run_id = r.id AND l.source_post_id = r.source_post_id AND l.cycle = r.cycle WHERE r.id = %d AND r.execution_type = 'remake' AND r.stage = 'complete' AND r.completed_at IS NOT NULL AND l.completed_at IS NOT NULL AND l.pending_draft_id = r.draft_post_id AND l.cover_media_id = r.cover_media_id AND l.source_hash = r.source_hash AND l.output_hash = r.output_hash",
				$this->services->table( 'runs' ),
				$this->services->table( 'ledger' ),
				$run_id
			)
		);
		if ( null === $raw ) {
			return new \WP_Error( 'marr_completed_run_integrity_unreadable', '完成Runと完成台帳の結合状態を読み取れないため、完成済みと推測しません。' );
		}
		return 1 === (int) $raw
			? true
			: new \WP_Error( 'marr_completed_run_integrity_mismatch', '完成Runと完成台帳のID・hash・draft・coverが一致しないため、完成復旧を停止します。' );
	}
}
