<?php
namespace MARR\Rebuild\Database;

use MARR\Article_Context;
use MARR\Article_Artifact_Metadata;

/**
 * Domain repository over the checked, uncached Connection boundary.
 * Proven state/SQL invariants adapted from the immutable v13 reference
 * includes/class-db.php; orchestration, transport and ownership are separated.
 * See resources/provenance.json and the database rebuild report for scope.
 */
final class ArtifactRepository extends Repository {
	public function backfill_artifact_metadata_v13( array $lease ) {
		$wpdb = $this->db;
		$migration = new MigrationLease( $this->services, $lease );
		if ( ! is_array( $migration->refresh() ) ) { return false; }
		$table = $this->services->table( 'run_artifacts' );
		$runs = $this->services->table( 'runs' );
		$limit = 100;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.*,r.source_post_id AS migration_source_post_id,r.draft_post_id AS migration_draft_post_id,r.source_hash AS migration_source_hash FROM %i a LEFT JOIN %i r ON r.id=a.run_id WHERE a.schema_version='' OR a.schema_version IS NULL OR a.metadata_json IS NULL ORDER BY a.id ASC LIMIT %d",
				$table,
				$runs,
				(int) $limit
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
			return false;
		}
		foreach ( $rows as $row ) {
			$post_id = max( 0, (int) ( $row['migration_draft_post_id'] ?? 0 ) );
			if ( $post_id < 1 ) { $post_id = max( 0, (int) ( $row['migration_source_post_id'] ?? 0 ) ); }
			$meta = Article_Artifact_Metadata::normalize(
				array(
					'run_id' => (int) $row['run_id'],
					'post_id' => $post_id,
					'artifact_type' => (string) $row['artifact_type'],
					'lifecycle_state' => 'unknown',
					'content_language' => 'und',
					'market_code' => '',
					'currency' => '',
					'source_hash' => (string) ( $row['migration_source_hash'] ?? '' ),
					'content_hash' => (string) ( $row['content_hash'] ?? '' ),
					'human_approval_state' => 'unknown',
					'created_at' => (string) ( $row['created_at'] ?? '' ),
					'artifact_context' => array(
						'context_version' => 'article-context-v1',
						'backfilled' => true,
						'unknown_fields' => array( 'lifecycle_state','content_language','market_code','currency','human_approval_state' ),
					),
				)
			);
			$metadata_json = wp_json_encode( $meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			if ( ! is_string( $metadata_json ) ) { return false; }
			$current_lease = $migration->refresh();
			if ( ! is_array( $current_lease ) ) { return false; }
			// The lease check and every selected identity/payload/metadata field are
			// part of the write itself. A paused worker must not overwrite a newer
			// artifact even if its former lease was valid at the earlier SELECT.
			$snapshot_args = $this->backfill_snapshot_arguments( $row );
			$args = array( $table, $runs, $wpdb->options, 'marr_db_migration_lock', Article_Artifact_Metadata::VERSION, $post_id, 'unknown', 'und', '', '', 'unknown', Article_Artifact_Metadata::safe_hash( (string) ( $row['migration_source_hash'] ?? '' ) ), $metadata_json, maybe_serialize( $current_lease ), (int) $current_lease['expires_at'], (int) $row['id'] );
			$ok = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i a LEFT JOIN %i r ON r.id=a.run_id INNER JOIN %i migration_lock ON migration_lock.option_name=%s
					SET a.schema_version=%s,a.post_id=%d,a.lifecycle_state=%s,a.language_tag=%s,a.market_code=%s,a.currency=%s,a.approval_state=%s,a.source_hash=%s,a.metadata_json=%s
					WHERE (a.schema_version='' OR a.schema_version IS NULL OR a.metadata_json IS NULL)
					AND BINARY migration_lock.option_value = BINARY %s AND %d >= UNIX_TIMESTAMP() AND a.id=%d
					AND BINARY a.id <=> BINARY IF(%d=1,NULL,%s)
					AND BINARY a.run_id <=> BINARY IF(%d=1,NULL,%s)
					AND BINARY a.artifact_type <=> BINARY IF(%d=1,NULL,%s)
					AND BINARY a.content_hash <=> BINARY IF(%d=1,NULL,%s)
					AND BINARY a.payload_json <=> BINARY IF(%d=1,NULL,%s)
					AND BINARY a.schema_version <=> BINARY IF(%d=1,NULL,%s)
					AND BINARY a.post_id <=> BINARY IF(%d=1,NULL,%s)
					AND BINARY a.lifecycle_state <=> BINARY IF(%d=1,NULL,%s)
					AND BINARY a.language_tag <=> BINARY IF(%d=1,NULL,%s)
					AND BINARY a.market_code <=> BINARY IF(%d=1,NULL,%s)
					AND BINARY a.currency <=> BINARY IF(%d=1,NULL,%s)
					AND BINARY a.approval_state <=> BINARY IF(%d=1,NULL,%s)
					AND BINARY a.source_hash <=> BINARY IF(%d=1,NULL,%s)
					AND BINARY a.metadata_json <=> BINARY IF(%d=1,NULL,%s)
					AND BINARY a.created_at <=> BINARY IF(%d=1,NULL,%s)
					AND BINARY a.updated_at <=> BINARY IF(%d=1,NULL,%s)
					AND BINARY r.source_post_id <=> BINARY IF(%d=1,NULL,%s)
					AND BINARY r.draft_post_id <=> BINARY IF(%d=1,NULL,%s)
					AND BINARY r.source_hash <=> BINARY IF(%d=1,NULL,%s)",
					...array_merge( $args, $snapshot_args )
				)
			);
			// Zero rows is a conflict or lost lease, never permission to retry using
			// the old snapshot. Leave the successor's metadata intact and stop.
			if ( 1 !== (int) $ok ) { return false; }
			$readback = $wpdb->get_row( $wpdb->prepare( 'SELECT schema_version,metadata_json FROM %i WHERE id=%d', $table, (int) $row['id'] ), ARRAY_A );
			if ( ! is_array( $readback ) || ! hash_equals( Article_Artifact_Metadata::VERSION, (string) $readback['schema_version'] ) || ! hash_equals( hash( 'sha256', $metadata_json ), hash( 'sha256', (string) $readback['metadata_json'] ) ) ) {
				return false;
			}
		}
		if ( ! is_array( $migration->refresh() ) ) { return false; }
		$remaining = $wpdb->get_count( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE schema_version='' OR schema_version IS NULL OR metadata_json IS NULL", $table ) );
		return null !== $remaining && 0 === (int) $remaining;
	}

	/** Fixed predicate order: each snapshot supplies its NULL flag and value only. */
	private function backfill_snapshot_arguments( array $row ) {
		$keys = array( 'id', 'run_id', 'artifact_type', 'content_hash', 'payload_json', 'schema_version', 'post_id', 'lifecycle_state', 'language_tag', 'market_code', 'currency', 'approval_state', 'source_hash', 'metadata_json', 'created_at', 'updated_at', 'migration_source_post_id', 'migration_draft_post_id', 'migration_source_hash' );
		$arguments = array();
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $row ) ) { throw new DatabaseException( 'artifact-backfill-snapshot' ); }
			$is_null = null === $row[ $key ];
			$arguments[] = $is_null ? 1 : 0;
			$arguments[] = $is_null ? '' : (string) $row[ $key ];
		}
		return $arguments;
	}

	public function store_article_artifact_metadata( $run_id, $artifact_type, array $payload, $content_hash, $created_at ) {
		$run = $this->services->get_run( (int) $run_id );
		if ( ! is_array( $run ) ) {
			return new \WP_Error( 'marr_artifact_metadata_run_missing', '実行成果物のメタデータ元Runを読み取れません。' );
		}
		return $this->article_metadata_for_run( $run, $artifact_type, $payload, $content_hash, $created_at );
	}

	private function article_metadata_for_run( array $run, $artifact_type, array $payload, $content_hash, $created_at ) {
		$run_id = (int) $run['id'];
		$context = Article_Context::snapshot( $run, (string) $artifact_type, $payload );
		if ( is_wp_error( $context ) ) { return $context; }
		$post_id = max( 0, (int) ( $run['draft_post_id'] ?? 0 ) );
		if ( $post_id < 1 ) { $post_id = max( 0, (int) ( $run['source_post_id'] ?? 0 ) ); }
		$lifecycle = $post_id > 0 ? ( (int) ( $run['draft_post_id'] ?? 0 ) > 0 ? 'draft' : 'existing' ) : 'candidate';
		$approval = 'unknown';
		if ( 'human_article_approval' === (string) $artifact_type ) {
			$decision = sanitize_key( (string) ( $payload['decision'] ?? $payload['state'] ?? '' ) );
			$approval = in_array( $decision, array( 'approved','rejected' ), true ) ? $decision : 'pending';
		}
		$market = isset( $context['market'] ) && is_array( $context['market'] ) ? $context['market'] : array();
		$language = isset( $context['language'] ) && is_array( $context['language'] ) ? $context['language'] : array();
		$provenance_refs = array( 'run:' . (int) $run_id );
		$source_hash = Article_Artifact_Metadata::safe_hash( (string) ( $run['source_hash'] ?? '' ) );
		if ( '' !== $source_hash ) { $provenance_refs[] = 'source:' . $source_hash; }
		return Article_Artifact_Metadata::normalize(
			array(
				'run_id' => (int) $run_id,
				'post_id' => $post_id,
				'artifact_type' => (string) $artifact_type,
				'lifecycle_state' => $lifecycle,
				'content_language' => (string) ( $language['output_locale'] ?? $language['content_language'] ?? 'und' ),
				'market_code' => (string) ( $market['market_code'] ?? '' ),
				'currency' => (string) ( $market['currency'] ?? '' ),
				'source_hash' => $source_hash,
				'content_hash' => (string) $content_hash,
				'provenance_refs' => $provenance_refs,
				'human_approval_state' => $approval,
				'created_at' => (string) $created_at,
				'artifact_context' => $context,
			)
		);
	}

	public function store_run_artifact( $run_id, $artifact_type, array $payload ) {
		$wpdb = $this->db;
		$run_id       = (int) $run_id;
		$artifact_type = sanitize_key( (string) $artifact_type );
		$run = $run_id > 0 ? $this->services->get_run( $run_id ) : null;
		if ( $run_id < 1 || '' === $artifact_type || ! is_array( $run ) ) {
			return new \WP_Error( 'marr_artifact_identity', '実行成果物の実行IDまたは種別を確認できません。' );
		}
		$authority = $this->services->artifact_write_context( $run );
		if ( ! is_array( $authority ) ) {
			return new \WP_Error( 'marr_artifact_write_conflict', '実行成果物の保存権限が失効したため、現在の成果物を上書きしません。' );
		}
		$payload = $this->canonicalize_value( $payload );
		$json    = wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) || '' === $json ) {
			return new \WP_Error( 'marr_artifact_encode', '実行成果物をJSON化できません。' );
		}
		$hash = hash( 'sha256', $json );
		$now  = $this->services->now_mysql();
		$metadata = $this->article_metadata_for_run( $run, $artifact_type, $payload, $hash, $now );
		if ( is_wp_error( $metadata ) ) { return $metadata; }
		$metadata_json = wp_json_encode( $metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $metadata_json ) || '' === $metadata_json ) {
			return new \WP_Error( 'marr_artifact_metadata_encode', '実行成果物メタデータをJSON化できません。' );
		}
		// Complete literal statements keep the atomic authority checks visible
		// at the prepare boundary. Every runtime field remains a placeholder.
		$values = array(
			$this->services->table( 'run_artifacts' ), $run_id, $artifact_type, $hash, $json,
			(string) $metadata['schema_version'], (int) $metadata['post_id'], (string) $metadata['lifecycle_state'],
			(string) $metadata['content_language'], (string) $metadata['market_code'], (string) $metadata['currency'],
			(string) $metadata['human_approval_state'], (string) $metadata['source_hash'], $metadata_json, $now, $now,
		);
		$run_values = array( $run_id, (int) $authority['state_version'], (int) $run['source_post_id'], (int) $run['draft_post_id'], (string) $run['source_hash'], (string) $run['execution_type'] );
		$lock_values = is_array( $authority['lease'] ) ? array( $wpdb->options, 'marr_run_lock', maybe_serialize( $authority['lease'] ), (int) $authority['lease']['expires_at'] ) : array();
		$immutable_trial = 'small_writer_trial' === (string) $run['execution_type']
			&& in_array( $artifact_type, array( 'small_writer_plan','human_article_approval','execution_contract' ), true );
		if ( 'draft_cover' === (string) $run['execution_type']
			&& ( in_array( $artifact_type, array( 'draft_cover_plan','draft_cover_intent','draft_cover_response','draft_cover_outcome','draft_cover_attach_intent','draft_cover_attach_outcome' ), true )
				|| 1 === preg_match( '/^draft_cover_control_[io]_[a-f0-9]{32}$/D', $artifact_type ) ) ) { $immutable_trial = true; }
		$observed_text_receipt = 'new_article' === (string) $run['execution_type'] && 1 === preg_match( '/^new_article_text_response_[a-f0-9]{32}$/D', $artifact_type );
		$fixed_contract_transition = null;
		// The bounded mode reuses the native new_article run. Its plan and the
		// following approval/contract use this same immutable fenced SQL branch;
		// The first observed text-response usage also stays immutable so a later
		// same-ID read cannot erase it. Other ordinary artifacts keep updates.
		if ( 'new_article' === (string) $run['execution_type'] ) {
			$automatic_row = $this->run_artifact( $run_id, 'automatic_generation_plan' );
			if ( is_wp_error( $automatic_row ) ) { return $automatic_row; }
			if ( 1 === preg_match( '/^native_control_(?:(?:intent|outcome)_(?:reevaluate|arm|approve)|(?:i|o)_(?:r|a|p|c|q)_[a-f0-9]{32})$/D', $artifact_type ) ) { $immutable_trial = true; }
			if ( in_array( $artifact_type, array( 'automatic_generation_plan','owned_writer_registration' ), true ) || 1 === preg_match( '/^auto_(?:budget_[0-9]{3}|intent_(?:r[1-3]|writer)|ack_(?:r[1-3]|writer)|grounding_r[1-3]|usage_[a-f0-9]{32}|urls_r[1-3]|fetch_[0-9]{3}|source_[0-9]{3}|source_packet|writer_plan|cover_start|candidate_[a-f0-9]{32}|candidate_review_[a-f0-9]{32})$/D', $artifact_type ) ) { $immutable_trial = true; }
			if ( is_array( $automatic_row ) && in_array( $artifact_type, array( 'human_article_approval','execution_contract' ), true ) ) { $immutable_trial = true; }
			if ( in_array( $artifact_type, array( 'fixed_evidence_generation_plan','fixed_evidence_provider_ack' ), true ) || $observed_text_receipt ) { $immutable_trial = true; }
			elseif ( in_array( $artifact_type, array( 'human_article_approval','execution_contract' ), true )
				&& is_array( $this->run_artifact( $run_id, 'fixed_evidence_generation_plan' ) ) ) { $immutable_trial = true; }
			if ( $immutable_trial && 'execution_contract' === $artifact_type && in_array( $payload['generation_mode'] ?? '', array( 'fixed_evidence_v1','automatic_evidence_v1' ), true )
				&& 'paused' === $run['status'] && 'AWAITING_NEW_ARTICLE_DECISION' === $run['stage'] ) {
				$old = $this->run_artifact( $run_id, $artifact_type );
				$old_payload = is_array( $old ) ? json_decode( $old['payload_json'], true ) : null;
				$fixed_row = 'automatic_evidence_v1' === $payload['generation_mode'] ? $automatic_row : $this->run_artifact( $run_id, 'fixed_evidence_generation_plan' );
				$fixed_payload = is_array( $fixed_row ) ? json_decode( $fixed_row['payload_json'], true ) : null;
				// Native evaluation already saved a contract before human approval.
				// Permit its exact one-time replacement; an approved/mode contract
				// can never take this branch, even through the generic artifact API.
				if ( is_array( $old_payload ) && is_array( $fixed_payload ) && ! isset( $old_payload['generation_mode'] )
					&& hash( 'sha256', $old['payload_json'] ) === $old['content_hash']
					&& hash( 'sha256', $fixed_row['payload_json'] ) === $fixed_row['content_hash']
					&& ( $fixed_payload['evaluation_contract_hash'] ?? null ) === $run['contract_hash']
					&& ( $fixed_payload['evaluation_artifact_sha256'] ?? null ) === $old['content_hash']
					&& (int) ( $old_payload['run_id'] ?? 0 ) === $run_id && ( $old_payload['execution_type'] ?? null ) === $run['execution_type']
					&& ( $old_payload['input_title'] ?? null ) === $run['input_title'] && ( $old_payload['source_hash'] ?? null ) === $run['source_hash']
					&& (int) ( $old_payload['requested_by_user_id'] ?? 0 ) === (int) $run['requested_by_user_id']
					&& '' === ( $old_payload['human_article_approval_sha256'] ?? null ) ) { $fixed_contract_transition = $old; }
			}
		}
		if ( $immutable_trial ) {
			if ( ! RunSession::isCurrent() || ! is_array( $authority['lease'] ) ) {
				if ( 'draft_cover' === (string) $run['execution_type'] ) { return new \WP_Error( 'marr_draft_cover_artifact_authority', '画像作成の記録には専用接続と現在の処理ロックが必要です。' ); }
				if ( $observed_text_receipt ) { return new \WP_Error( 'marr_new_article_response_receipt_authority', '文章使用量の記録には専用接続と現在の処理ロックが必要です。' ); }
				return new \WP_Error( 'marr_small_writer_artifact_authority', '試験契約の保存には専用接続と現在のロックが必要です。' );
			}
			if ( is_array( $fixed_contract_transition ) ) {
				$ok = $wpdb->query( $wpdb->prepare(
					'UPDATE %i artifact INNER JOIN %i artifact_run ON artifact_run.id=artifact.run_id INNER JOIN %i artifact_lock ON artifact_lock.option_name=%s AND BINARY artifact_lock.option_value=BINARY %s AND %d >= UNIX_TIMESTAMP() SET artifact.content_hash=%s,artifact.payload_json=%s,artifact.schema_version=%s,artifact.post_id=%d,artifact.lifecycle_state=%s,artifact.language_tag=%s,artifact.market_code=%s,artifact.currency=%s,artifact.approval_state=%s,artifact.source_hash=%s,artifact.metadata_json=%s,artifact.updated_at=%s WHERE artifact.run_id=%d AND artifact.artifact_type=%s AND BINARY artifact.content_hash=BINARY %s AND BINARY artifact.payload_json=BINARY %s AND artifact_run.id=%d AND artifact_run.state_version=%d AND artifact_run.source_post_id=%d AND artifact_run.draft_post_id=%d AND BINARY artifact_run.source_hash=BINARY %s AND BINARY artifact_run.execution_type=BINARY %s AND artifact_run.stage=%s AND artifact_run.status=%s AND BINARY artifact_run.contract_hash=BINARY %s',
					...array_merge( array( $this->services->table( 'run_artifacts' ), $this->services->table( 'runs' ) ), $lock_values, array(
					$hash, $json, (string) $metadata['schema_version'], (int) $metadata['post_id'], (string) $metadata['lifecycle_state'],
					(string) $metadata['content_language'], (string) $metadata['market_code'], (string) $metadata['currency'],
					(string) $metadata['human_approval_state'], (string) $metadata['source_hash'], $metadata_json, $now,
					$run_id, $artifact_type, $fixed_contract_transition['content_hash'], $fixed_contract_transition['payload_json']
					), $run_values, array( 'AWAITING_NEW_ARTICLE_DECISION', 'paused', $run['contract_hash'] ) )
				) );
			} else {
			// Unique(run_id,artifact_type) plus a no-op duplicate branch makes even
			// the generic API unable to overwrite a trial's plan/approval/contract.
			$ok = $wpdb->query( $wpdb->prepare(
				'INSERT INTO %i (run_id,artifact_type,content_hash,payload_json,schema_version,post_id,lifecycle_state,language_tag,market_code,currency,approval_state,source_hash,metadata_json,created_at,updated_at) SELECT %d,%s,%s,%s,%s,%d,%s,%s,%s,%s,%s,%s,%s,%s,%s FROM %i artifact_run INNER JOIN %i artifact_lock ON artifact_lock.option_name=%s AND BINARY artifact_lock.option_value=BINARY %s AND %d >= UNIX_TIMESTAMP() WHERE artifact_run.id=%d AND artifact_run.state_version=%d AND artifact_run.source_post_id=%d AND artifact_run.draft_post_id=%d AND BINARY artifact_run.source_hash=BINARY %s AND BINARY artifact_run.execution_type=BINARY %s FOR UPDATE ON DUPLICATE KEY UPDATE run_id=VALUES(run_id)',
				...array_merge( $values, array( $this->services->table( 'runs' ) ), $lock_values, $run_values )
			) );
			}
		} elseif ( is_array( $authority['lease'] ) ) {
			$ok = $wpdb->query( $wpdb->prepare(
				'INSERT INTO %i (run_id,artifact_type,content_hash,payload_json,schema_version,post_id,lifecycle_state,language_tag,market_code,currency,approval_state,source_hash,metadata_json,created_at,updated_at) SELECT %d,%s,%s,%s,%s,%d,%s,%s,%s,%s,%s,%s,%s,%s,%s FROM %i artifact_run INNER JOIN %i artifact_lock ON artifact_lock.option_name=%s AND BINARY artifact_lock.option_value=BINARY %s AND %d >= UNIX_TIMESTAMP() WHERE artifact_run.id=%d AND artifact_run.state_version=%d AND artifact_run.source_post_id=%d AND artifact_run.draft_post_id=%d AND BINARY artifact_run.source_hash=BINARY %s AND BINARY artifact_run.execution_type=BINARY %s FOR UPDATE ON DUPLICATE KEY UPDATE content_hash=VALUES(content_hash),payload_json=VALUES(payload_json),schema_version=VALUES(schema_version),post_id=VALUES(post_id),lifecycle_state=VALUES(lifecycle_state),language_tag=VALUES(language_tag),market_code=VALUES(market_code),currency=VALUES(currency),approval_state=VALUES(approval_state),source_hash=VALUES(source_hash),metadata_json=VALUES(metadata_json),updated_at=VALUES(updated_at)',
				...array_merge( $values, array( $this->services->table( 'runs' ) ), $lock_values, $run_values )
			) );
		} else {
			$ok = $wpdb->query( $wpdb->prepare(
				'INSERT INTO %i (run_id,artifact_type,content_hash,payload_json,schema_version,post_id,lifecycle_state,language_tag,market_code,currency,approval_state,source_hash,metadata_json,created_at,updated_at) SELECT %d,%s,%s,%s,%s,%d,%s,%s,%s,%s,%s,%s,%s,%s,%s FROM %i artifact_run WHERE artifact_run.id=%d AND artifact_run.state_version=%d AND artifact_run.source_post_id=%d AND artifact_run.draft_post_id=%d AND BINARY artifact_run.source_hash=BINARY %s AND BINARY artifact_run.execution_type=BINARY %s FOR UPDATE ON DUPLICATE KEY UPDATE content_hash=VALUES(content_hash),payload_json=VALUES(payload_json),schema_version=VALUES(schema_version),post_id=VALUES(post_id),lifecycle_state=VALUES(lifecycle_state),language_tag=VALUES(language_tag),market_code=VALUES(market_code),currency=VALUES(currency),approval_state=VALUES(approval_state),source_hash=VALUES(source_hash),metadata_json=VALUES(metadata_json),updated_at=VALUES(updated_at)',
				...array_merge( $values, array( $this->services->table( 'runs' ) ), $run_values )
			) );
		}
		// Matching old bytes do not establish authority after a zero-row write.
		if ( false !== $ok && 0 === (int) $ok ) {
			if ( is_array( $authority['lease'] ) ) {
				$eligible = $wpdb->get_var( $wpdb->prepare(
					'SELECT 1 FROM %i artifact_run INNER JOIN %i artifact_lock ON artifact_lock.option_name=%s AND BINARY artifact_lock.option_value=BINARY %s AND %d >= UNIX_TIMESTAMP() WHERE artifact_run.id=%d AND artifact_run.state_version=%d AND artifact_run.source_post_id=%d AND artifact_run.draft_post_id=%d AND BINARY artifact_run.source_hash=BINARY %s AND BINARY artifact_run.execution_type=BINARY %s FOR UPDATE',
					...array_merge( array( $this->services->table( 'runs' ) ), $lock_values, $run_values )
				) );
			} else {
				$eligible = $wpdb->get_var( $wpdb->prepare(
					'SELECT 1 FROM %i artifact_run WHERE artifact_run.id=%d AND artifact_run.state_version=%d AND artifact_run.source_post_id=%d AND artifact_run.draft_post_id=%d AND BINARY artifact_run.source_hash=BINARY %s AND BINARY artifact_run.execution_type=BINARY %s FOR UPDATE',
					...array_merge( array( $this->services->table( 'runs' ) ), $run_values )
				) );
			}
			if ( null === $eligible ) { return new \WP_Error( 'marr_artifact_write_conflict', '実行世代またはロックが変わったため、現在の成果物を上書きしません。' ); }
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE run_id = %d AND artifact_type = %s LIMIT 1 FOR UPDATE', $this->services->table( 'run_artifacts' ), $run_id, $artifact_type ), ARRAY_A );
		if ( false === $ok || ! is_array( $row ) || ! hash_equals( $hash, (string) $row['content_hash'] ) || ! hash_equals( hash( 'sha256', $json ), hash( 'sha256', (string) $row['payload_json'] ) ) || ! hash_equals( Article_Artifact_Metadata::VERSION, (string) ( $row['schema_version'] ?? '' ) ) || ! hash_equals( hash( 'sha256', $metadata_json ), hash( 'sha256', (string) ( $row['metadata_json'] ?? '' ) ) ) ) {
			return new \WP_Error( 'marr_artifact_write_readback', '実行成果物を保存して読み戻し確認できません。' );
		}
		foreach ( array( 'post_id'=>'post_id', 'lifecycle_state'=>'lifecycle_state', 'language_tag'=>'content_language', 'market_code'=>'market_code', 'currency'=>'currency', 'approval_state'=>'human_approval_state', 'source_hash'=>'source_hash' ) as $column => $field ) {
			if ( ! array_key_exists( $column, $row ) || (string) $row[ $column ] !== (string) $metadata[ $field ] ) {
				return new \WP_Error( 'marr_artifact_write_readback', '実行成果物の保存項目が読み戻し結果と一致しません。' );
			}
		}
		return $row;
	}

	public function run_artifact( $run_id, $artifact_type ) {
		$wpdb = $this->db;
		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE run_id = %d AND artifact_type = %s LIMIT 1',
				$this->services->table( 'run_artifacts' ),
				(int) $run_id,
				sanitize_key( (string) $artifact_type )
			),
			ARRAY_A
		);
	}

	public function run_artifact_payload( $run_id, $artifact_type ) {
		$row = $this->run_artifact( $run_id, $artifact_type );
		if ( ! is_array( $row ) ) {
			return new \WP_Error( 'marr_artifact_missing', '必要な実行成果物がありません: ' . sanitize_key( (string) $artifact_type ) );
		}
		$payload = json_decode( (string) $row['payload_json'], true );
		return is_array( $payload ) ? $payload : new \WP_Error( 'marr_artifact_invalid', '実行成果物のJSONを読み戻せません。' );
	}

	public function run_artifact_hashes( $run_id ) {
		$wpdb = $this->db;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT artifact_type,content_hash FROM %i WHERE run_id = %d ORDER BY artifact_type ASC',
				$this->services->table( 'run_artifacts' ),
				(int) $run_id
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
			return new \WP_Error( 'marr_artifact_hashes_unreadable', '実行artifact一覧を読み取れないため、不足なしと推測せず最終監査を停止します。' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$type = sanitize_key( (string) ( $row['artifact_type'] ?? '' ) );
			$hash = strtolower( trim( (string) ( $row['content_hash'] ?? '' ) ) );
			if ( '' === $type || ! preg_match( '/^[a-f0-9]{64}$/', $hash ) || isset( $out[ $type ] ) ) {
				return new \WP_Error( 'marr_artifact_hashes_invalid', '実行artifact一覧に空種別・不正ハッシュ・重複種別があるため最終監査を停止します。' );
			}
			$out[ $type ] = $hash;
		}
		return $out;
	}

	public function upsert_new_article( $run_id, array $data, ?array $expected = null ) {
		$wpdb = $this->db;
		$run_id = (int) $run_id;
		$run = $this->services->get_run( $run_id );
		if ( ! is_array( $run ) || 'new_article' !== (string) $run['execution_type'] ) {
			return new \WP_Error( 'marr_new_article_ledger_identity', '新規記事実行として確認できないため台帳を書きません。' );
		}
		$now = $this->services->now_mysql();
		$defaults = array(
			'draft_post_id' => 0,
			'requested_title' => (string) $run['input_title'],
			'category_id' => 0,
			'state' => 'building',
			'content_hash' => '',
			'metadata_hash' => '',
			'final_contract_hash' => '',
			'ready_fingerprint' => '',
			'ready_at' => null,
			'human_modified_at' => null,
			'human_published_at' => null,
		);
		$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE run_id = %d', $this->services->table( 'new_articles' ), $run_id ), ARRAY_A );
		if ( ! empty( $wpdb->last_error ) ) {
			return new \WP_Error( 'marr_new_article_ledger_read', '新規記事台帳の現在値を読み取れないため、空台帳と推測して上書きしません。' );
		}
		// Publication validates an earlier observation. Do not merge that
		// decision into a different ledger returned by this fresh read. The
		// exact SQL CAS below still fences changes after this comparison.
		if ( null !== $expected && $existing !== $expected ) {
			return new \WP_Error( 'marr_new_article_ledger_conflict', '確認後に新規記事台帳が変わったため、公開記録を別の状態へ適用しません。' );
		}
		$merged = array_merge( $defaults, is_array( $existing ) ? $existing : array(), $data );
		$write = array(
			'draft_post_id' => max( 0, (int) $merged['draft_post_id'] ),
			'requested_title' => trim( wp_strip_all_tags( (string) $merged['requested_title'] ) ),
			'category_id' => max( 0, (int) $merged['category_id'] ),
			'state' => sanitize_key( (string) $merged['state'] ),
			'content_hash' => strtolower( trim( (string) $merged['content_hash'] ) ),
			'metadata_hash' => strtolower( trim( (string) $merged['metadata_hash'] ) ),
			'final_contract_hash' => strtolower( trim( (string) $merged['final_contract_hash'] ) ),
			'ready_fingerprint' => strtolower( trim( (string) $merged['ready_fingerprint'] ) ),
			'ready_at' => $merged['ready_at'] ?: null,
			'human_modified_at' => $merged['human_modified_at'] ?: null,
			'human_published_at' => $merged['human_published_at'] ?: null,
			'updated_at' => $now,
		);
		if ( is_array( $existing ) ) {
			// A fresh snapshot can already contain a human's publication. CAS
			// protects concurrent changes; it must not authorize an intentional
			// regression of that recorded publication by revision or compensation.
			$published_at = (string) ( $existing['human_published_at'] ?? '' );
			if ( ( 'human_published' === (string) ( $existing['state'] ?? '' ) || '' !== $published_at )
				&& ( 'human_published' !== $write['state']
					|| ( '' !== $published_at && $published_at !== (string) $write['human_published_at'] )
					|| (int) ( $existing['draft_post_id'] ?? 0 ) !== $write['draft_post_id'] ) ) {
				return new \WP_Error( 'marr_new_article_publication_conflict', '人間による公開記録があるため、作成中への変更・公開日時の上書き・原稿IDの差し替えは行いません。投稿一覧で現在の記事を確認してください。' );
			}
			// wpdb's WHERE supports SQL NULL, but its default string equality may
			// be case insensitive. Every captured field is an exact CAS predicate.
			$arguments = array( $this->services->table( 'new_articles' ) );
			foreach ( $write as $value ) {
				array_push( $arguments, null === $value ? 1 : 0, null === $value ? '' : (string) $value );
			}
			foreach ( array_merge( array( 'id','run_id','created_at' ), array_keys( $write ) ) as $field ) {
				if ( ! array_key_exists( $field, $existing ) ) { return new \WP_Error( 'marr_new_article_ledger_read', '台帳の現在値が不完全なため上書きしません。' ); }
				$value = $existing[ $field ];
				array_push( $arguments, null === $value ? 1 : 0, null === $value ? '' : (string) $value );
			}
			$ok = $wpdb->query( $wpdb->prepare(
				'UPDATE %i SET `draft_post_id`=IF(%d=1,NULL,%s),`requested_title`=IF(%d=1,NULL,%s),`category_id`=IF(%d=1,NULL,%s),`state`=IF(%d=1,NULL,%s),`content_hash`=IF(%d=1,NULL,%s),`metadata_hash`=IF(%d=1,NULL,%s),`final_contract_hash`=IF(%d=1,NULL,%s),`ready_fingerprint`=IF(%d=1,NULL,%s),`ready_at`=IF(%d=1,NULL,%s),`human_modified_at`=IF(%d=1,NULL,%s),`human_published_at`=IF(%d=1,NULL,%s),`updated_at`=IF(%d=1,NULL,%s) WHERE BINARY `id` <=> BINARY IF(%d=1,NULL,%s) AND BINARY `run_id` <=> BINARY IF(%d=1,NULL,%s) AND BINARY `created_at` <=> BINARY IF(%d=1,NULL,%s) AND BINARY `draft_post_id` <=> BINARY IF(%d=1,NULL,%s) AND BINARY `requested_title` <=> BINARY IF(%d=1,NULL,%s) AND BINARY `category_id` <=> BINARY IF(%d=1,NULL,%s) AND BINARY `state` <=> BINARY IF(%d=1,NULL,%s) AND BINARY `content_hash` <=> BINARY IF(%d=1,NULL,%s) AND BINARY `metadata_hash` <=> BINARY IF(%d=1,NULL,%s) AND BINARY `final_contract_hash` <=> BINARY IF(%d=1,NULL,%s) AND BINARY `ready_fingerprint` <=> BINARY IF(%d=1,NULL,%s) AND BINARY `ready_at` <=> BINARY IF(%d=1,NULL,%s) AND BINARY `human_modified_at` <=> BINARY IF(%d=1,NULL,%s) AND BINARY `human_published_at` <=> BINARY IF(%d=1,NULL,%s) AND BINARY `updated_at` <=> BINARY IF(%d=1,NULL,%s)',
				...$arguments
			) );
		} else {
			$write['run_id'] = $run_id;
			$write['created_at'] = $now;
			$ok = $wpdb->insert( $this->services->table( 'new_articles' ), $write );
		}
		// A locking read also avoids an older REPEATABLE READ snapshot falsely
		// certifying an identical no-op after the CAS lost to another writer.
		if ( is_array( $existing ) && false !== $ok && 0 === (int) $ok ) {
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE run_id = %d FOR UPDATE', $this->services->table( 'new_articles' ), $run_id ), ARRAY_A );
		} else {
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE run_id = %d', $this->services->table( 'new_articles' ), $run_id ), ARRAY_A );
		}
		if ( false === $ok || ! is_array( $row ) || ! empty( $wpdb->last_error ) ) {
			return new \WP_Error( 'marr_new_article_ledger_write', '新規記事台帳を保存して読み戻し確認できません。' );
		}
		if ( is_array( $existing ) && false !== $ok && 0 === (int) $ok && $row !== $existing ) {
			return new \WP_Error( 'marr_new_article_ledger_conflict', '台帳が別の操作で更新されたため、現在の記録を上書きしません。' );
		}
		foreach ( $write as $field => $expected ) {
			if ( ! array_key_exists( $field, $row ) ) {
				return new \WP_Error( 'marr_new_article_ledger_readback', '新規記事台帳の保存項目が読み戻し結果にありません: ' . sanitize_key( (string) $field ) );
			}
			$actual = $row[ $field ];
			if ( null === $expected ) {
				if ( null !== $actual ) {
					return new \WP_Error( 'marr_new_article_ledger_readback', '新規記事台帳のNULL項目が保存結果と一致しません: ' . sanitize_key( (string) $field ) );
				}
				continue;
			}
			if ( in_array( $field, array( 'draft_post_id','category_id' ), true ) ) {
				if ( (int) $actual !== (int) $expected ) {
					return new \WP_Error( 'marr_new_article_ledger_readback', '新規記事台帳の数値項目が保存結果と一致しません: ' . sanitize_key( (string) $field ) );
				}
				continue;
			}
			if ( (string) $actual !== (string) $expected ) {
				return new \WP_Error( 'marr_new_article_ledger_readback', '新規記事台帳の保存項目が読み戻し結果と一致しません: ' . sanitize_key( (string) $field ) );
			}
		}
		return $row;
	}

	public function new_article_for_run( $run_id ) {
		$wpdb = $this->db;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE run_id = %d', $this->services->table( 'new_articles' ), (int) $run_id ), ARRAY_A );
	}

	private function canonicalize_value( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$is_list = empty( $value ) || array_keys( $value ) === range( 0, count( $value ) - 1 );
		if ( ! $is_list ) {
			ksort( $value, SORT_STRING );
		}
		foreach ( $value as $key => $item ) {
			$value[ $key ] = $this->canonicalize_value( $item );
		}
		return $value;
	}
}
