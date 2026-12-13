<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One editorial instruction per WordPress site-local day.
 *
 * The daily editor compares the strongest existing-article work, the strongest
 * new-article opportunity, and the option to leave the site unchanged. The
 * comparison uses saved deterministic Decision/Opportunity data; it does not
 * itself create a paid OpenAI request.
 */
final class Daily_Brief {
	const OPTION = 'marr_daily_brief';
	const POLICY_VERSION = '2026-10-30-optional-google-v8';

	public static function date_key() {
		$now = new \DateTimeImmutable( 'now', Settings::site_timezone() );
		return $now->format( 'Y-m-d' );
	}

	public static function get() {
		$value = get_option( self::OPTION, array() );
		return is_array( $value ) ? $value : array();
	}

	public static function for_today() {
		$brief = self::get();
		$today = isset( $brief['date_key'] ) && hash_equals( self::date_key(), (string) $brief['date_key'] );
		$current_policy = isset( $brief['policy_version'] ) && hash_equals( self::POLICY_VERSION, (string) $brief['policy_version'] );
		return $today && $current_policy ? self::normalize_display_copy( $brief ) : array();
	}

	/**
	 * Keep user-facing wording current even when today's saved recommendation was
	 * created by the immediately preceding release. This is a pure read transform:
	 * it does not recalculate the recommendation or write state.
	 */
	private static function normalize_display_copy( array $brief ) {
		if ( 'existing_review' === (string) ( $brief['action'] ?? '' ) ) {
			$decision_action = (string) ( $brief['decision_action'] ?? '' );
			$brief['summary'] = 'consolidate' === $decision_action
				? '今日はこの記事を含む記事統合の検討を最優先でおすすめします。'
				: '今日はこの記事の確認・改善を最優先でおすすめします。';
			if ( '' === trim( (string) ( $brief['action_label'] ?? '' ) ) && '' !== $decision_action ) {
				$brief['action_label'] = Decision::action_label( $decision_action );
			}
		}
		return $brief;
	}

	/**
	 * Build today's instruction.
	 *
	 * When $selected_record is supplied by Selector, a high-confidence rewrite
	 * keeps that exact record so the daily UI and the scheduled recommendation cannot disagree.
	 * If there is no straightforward rewrite recommendation, other meaningful existing-article
	 * actions (freshness review, consolidation, UX/revenue improvement, etc.) can
	 * still become today's recommendation without being auto-generated.
	 */
	public static function decide( $selected_record = null, $persist = true ) {
		if ( is_wp_error( $selected_record ) ) {
			$data = $selected_record->get_error_data();
			if ( is_array( $data ) && ( ! empty( $data['state_uncertain'] ) || ! empty( $data['do_not_retry'] ) ) ) { return $selected_record; }
		}
		$status = DB::read_option_fresh( 'marr_decision_status', array() );
		if ( is_array( $status ) && ( ! empty( $status['opportunity_intent_pending'] ) || ! empty( $status['opportunity_state_uncertain'] ) || ! empty( $status['opportunity_do_not_retry'] ) ) ) {
			return new \WP_Error(
				! empty( $status['opportunity_error_code'] ) ? (string) $status['opportunity_error_code'] : 'marr_opportunity_save_uncertain',
				! empty( $status['opportunity_warning'] ) ? (string) $status['opportunity_warning'] : '検索需要候補の保存結果を確認できません。同じ更新を繰り返さず、現在の候補と技術情報を確認してください。',
				array( 'state_uncertain' => ! empty( $status['opportunity_state_uncertain'] ), 'do_not_retry' => ! empty( $status['opportunity_do_not_retry'] ), 'opportunity_intent_pending' => ! empty( $status['opportunity_intent_pending'] ) )
			);
		}
		$date_key = self::date_key();
		$scope    = self::scope_snapshot();
		$existing = null;

		if ( ! Decision::enabled() || ! Decision::auto_selection_enabled() ) {
			$brief = array(
				'date_key'       => $date_key,
				'action'         => 'setup_required',
				'label'          => '判断材料の準備が必要',
				'summary'        => 'AI編集部が判断材料をまだ利用できる状態ではないため、今日のおすすめタスクを確定できません。',
				'reasons'        => array( 'Google検索・アクセスを接続するか、毎日の自動チェックを有効にすると、判断材料をAI編集部が更新できます。原稿作成は自動では始まりません。' ),
				'scope'          => $scope,
				'candidate_evidence' => self::candidate_evidence( 'none' ),
				'policy_version' => self::POLICY_VERSION,
				'created_at'     => DB::now_mysql(),
			);
			return $persist ? self::persist( $brief ) : $brief;
		}

		if ( null === $selected_record ) {
			$selected_record = Selector::select();
		}
		if ( is_wp_error( $selected_record ) ) {
			$data = $selected_record->get_error_data();
			if ( is_array( $data ) && ( ! empty( $data['state_uncertain'] ) || ! empty( $data['do_not_retry'] ) ) ) { return $selected_record; }
			if ( 'marr_no_eligible_post' !== $selected_record->get_error_code() ) {
				$brief = array(
					'date_key' => $date_key, 'action' => 'data_unavailable',
					'label' => 'おすすめの判断に必要な確認があります',
					'summary' => '現在の状態を確認できないため、今日のおすすめタスクを確定していません。',
					'reasons' => array( $selected_record->get_error_message() ),
					'error_code' => $selected_record->get_error_code(),
					'scope' => self::scope_snapshot(),
					'candidate_evidence' => self::candidate_evidence( 'none' ),
					'policy_version' => self::POLICY_VERSION, 'created_at' => DB::now_mysql(),
				);
				return $persist ? self::persist( $brief ) : $brief;
			}
		}
		$decision_rows = Decision::all_current( true );
		if ( is_wp_error( $decision_rows ) ) { return $decision_rows; }
		$new = self::best_new_article_candidate();
		$existing = self::candidate_from_selected_record( $selected_record );
		if ( ! $existing ) {
			$existing = self::best_existing_review_candidate( $decision_rows );
		}

		$choice = self::choose_action( $existing, $new );
		if ( 'new_article_proposal' === $choice ) {
			$brief = array(
				'date_key'       => $date_key,
				'action'         => 'new_article_proposal',
				'label'          => '新規記事を提案',
				'summary'        => '今日は新しい記事テーマを1件提案します。',
				'query_text'     => (string) $new['query_text'],
				'score'          => (float) $new['score'],
				'confidence'     => (float) $new['confidence'],
				'reasons'        => (array) $new['reasons'],
				'scope'          => $scope,
				'candidate_evidence' => self::candidate_evidence( 'new', $new ),
				'policy_version' => self::POLICY_VERSION,
				'created_at'     => DB::now_mysql(),
			);
			return $persist ? self::persist( $brief ) : $brief;
		}

		if ( 'rewrite' === $choice && $existing ) {
			$brief = array(
				'date_key'       => $date_key,
				'action'         => 'rewrite',
				'label'          => '既存記事をリライト',
				'summary'        => '今日はこの既存記事のリライトを最優先でおすすめします。',
				'post_id'        => (int) $existing['post_id'],
				'post_title'     => (string) $existing['title'],
				'score'          => (float) $existing['score'],
				'confidence'     => (float) $existing['confidence'],
				'decision_action'=> (string) $existing['decision_action'],
				'reasons'        => (array) $existing['reasons'],
				'scope'          => $scope,
				'candidate_evidence' => self::candidate_evidence( 'existing', $existing ),
				'policy_version' => self::POLICY_VERSION,
				'created_at'     => DB::now_mysql(),
			);
			return $persist ? self::persist( $brief ) : $brief;
		}

		if ( 'existing_review' === $choice && $existing ) {
			$action_label = Decision::action_label( (string) $existing['decision_action'] );
			$reasons = (array) $existing['reasons'];
			if ( ! empty( $existing['review_note'] ) ) {
				array_unshift( $reasons, (string) $existing['review_note'] );
			}
			$review_summary = 'consolidate' === (string) $existing['decision_action']
				? '今日はこの記事を含む記事統合の検討を最優先でおすすめします。'
				: '今日はこの記事の確認・改善を最優先でおすすめします。';
			$brief = array(
				'date_key'       => $date_key,
				'action'         => 'existing_review',
				'label'          => '既存記事を確認・改善',
				'summary'        => $review_summary,
				'post_id'        => (int) $existing['post_id'],
				'post_title'     => (string) $existing['title'],
				'score'          => (float) $existing['score'],
				'confidence'     => (float) $existing['confidence'],
				'decision_action'=> (string) $existing['decision_action'],
				'action_label'   => $action_label,
				'reasons'        => array_values( array_unique( array_map( 'strval', $reasons ) ) ),
				'scope'          => $scope,
				'candidate_evidence' => self::candidate_evidence( 'existing', $existing ),
				'policy_version' => self::POLICY_VERSION,
				'created_at'     => DB::now_mysql(),
			);
			return $persist ? self::persist( $brief ) : $brief;
		}

		$reasons = array();
		if ( ! Decision::google_sources_configured() ) {
			$reasons[] = 'Google検索・アクセスは未接続のため、公開記事とサイト内の情報で判断しています。';
		}
		if ( is_wp_error( $selected_record ) ) {
			$reasons[] = $selected_record->get_error_message();
		}
		$hold = self::best_hold_candidate( $decision_rows );
		if ( $hold ) {
			$reasons[] = sprintf(
				'既存記事で最も優先度が高かった候補も、現在の評価は優先度%s/100で、変更を急ぐ基準に届いていません。',
				number_format( (float) $hold['score'], 0 )
			);
		}
		if ( ! $new ) {
			$reasons[] = Decision::google_sources_configured()
				? '既存記事より優先して新しいURLを作るだけの検索テーマも確認できませんでした。'
				: 'Google検索は未接続のため、新しい記事テーマの需要は未評価です。';
		}
		if ( empty( $reasons ) ) {
			$reasons[] = '既存記事の改善候補と新規記事候補を比較しましたが、今日はサイトを変更する根拠が十分ではありません。';
		}
		$brief = array(
			'date_key'       => $date_key,
			'action'         => 'none',
			'label'          => '今日は何もしない',
			'summary'        => '今日はサイトを変更しないことをおすすめします。',
			'reasons'        => array_values( array_unique( array_map( 'strval', $reasons ) ) ),
			'scope'          => $scope,
			'candidate_evidence' => self::candidate_evidence( 'none' ),
			'policy_version' => self::POLICY_VERSION,
			'created_at'     => DB::now_mysql(),
		);
		return $persist ? self::persist( $brief ) : $brief;
	}

	/**
	 * Normalized evidence projection for the already-selected Today candidate.
	 * This never ranks or selects work; Decision/Daily_Brief remain the sole
	 * recommendation authority and this is only a stable explanation payload.
	 */
	public static function candidate_evidence( $kind, array $candidate = array() ) {
		$kind = preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $kind ) );
		$source = 'none';
		$subject_type = 'none';
		$subject_id = '';
		$action = '';
		if ( 'existing' === $kind ) {
			$source = 'decision';
			$subject_type = 'post';
			$subject_id = (string) max( 0, (int) ( $candidate['post_id'] ?? 0 ) );
			$action = preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) ( $candidate['decision_action'] ?? '' ) ) );
		} elseif ( 'new' === $kind ) {
			$source = 'opportunity';
			$subject_type = 'query';
			$query = trim( (string) ( $candidate['query_text'] ?? '' ) );
			$subject_id = '' !== $query ? hash( 'sha256', $query ) : '';
			$action = 'new_article_proposal';
		}
		$health_evidence = array();
		$import_evidence = array();
		if ( 'existing' === $kind && (int) $subject_id > 0 ) {
			$health = class_exists( __NAMESPACE__ . '\\Published_Article_Health', false ) ? Published_Article_Health::latest( (int) $subject_id ) : array();
			if ( is_array( $health ) ) {
				$attention = 0;
				foreach ( (array) ( $health['checks'] ?? array() ) as $check ) { if ( is_array( $check ) && 'attention' === (string) ( $check['status'] ?? '' ) ) { ++$attention; } }
				$health_evidence = array( 'observed_at'=>(string)($health['observed_at']??''), 'check_count'=>count((array)($health['checks']??array())), 'attention_count'=>$attention, 'priority_engine'=>false );
			}
			$import_evidence = class_exists( __NAMESPACE__ . '\\Importer_Record_Store', false ) ? Importer_Record_Store::summary_for_post( (int) $subject_id ) : array();
		}
		return array(
			'evidence_version' => 'today-candidate-evidence-v2',
			'source' => $source,
			'subject_type' => $subject_type,
			'subject_id' => $subject_id,
			'action' => $action,
			'score' => round( (float) ( $candidate['score'] ?? 0 ), 4 ),
			'confidence' => round( (float) ( $candidate['confidence'] ?? 0 ), 4 ),
			'reason_count' => count( (array) ( $candidate['reasons'] ?? array() ) ),
			'published_health' => $health_evidence,
			'import_evidence' => $import_evidence,
			'recommendation_authority' => 'daily-brief',
		);
	}

	/** Pure branch chooser for regression tests. */
	public static function choose_action( $existing, $new ) {
		if ( is_array( $new ) && ( ! is_array( $existing ) || (float) ( $new['score'] ?? 0 ) >= (float) ( $existing['score'] ?? 0 ) + 5.0 ) ) {
			return 'new_article_proposal';
		}
		if ( is_array( $existing ) ) {
			return array_key_exists( 'auto_rewrite', $existing ) && empty( $existing['auto_rewrite'] ) ? 'existing_review' : 'rewrite';
		}
		return 'none';
	}

	public static function mark_rewrite_queued( $run_id ) {
		$brief = self::for_today();
		if ( empty( $brief ) || 'rewrite' !== (string) ( $brief['action'] ?? '' ) ) {
			return false;
		}
		$brief['run_id'] = (int) $run_id;
		$brief['run_state'] = 'queued';
		$brief['updated_at'] = DB::now_mysql();
		return self::persist( $brief );
	}

	public static function dismiss_today() {
		$brief = self::for_today();
		if ( empty( $brief ) ) {
			return false;
		}
		$brief['dismissed'] = true;
		$brief['dismissed_at'] = DB::now_mysql();
		return self::persist( $brief );
	}

	private static function candidate_from_selected_record( $selected_record ) {
		if ( ! is_array( $selected_record )
			|| 'integrated_rewrite_priority' !== (string) ( $selected_record['_selection_mode'] ?? '' )
			|| 'rewrite' !== (string) ( $selected_record['_decision_action'] ?? '' ) ) {
			return null;
		}
		$decision = Decision::latest_checked( (int) $selected_record['post_id'] );
		if ( ! is_array( $decision ) || (float) ( $decision['confidence'] ?? 0 ) < 0.55 ) {
			return null;
		}
		$reasons = json_decode( (string) ( $decision['reasons_json'] ?? '' ), true );
		return array(
			'post_id'         => (int) $selected_record['post_id'],
			'title'           => (string) get_the_title( (int) $selected_record['post_id'] ),
			'score'           => (float) ( $decision['priority_score'] ?? $selected_record['_score'] ?? 0 ),
			'confidence'      => (float) ( $decision['confidence'] ?? 0 ),
			'decision_action' => 'rewrite',
			'auto_rewrite'    => true,
			'reasons'         => is_array( $reasons ) ? array_values( array_slice( $reasons, 0, 4 ) ) : array(),
		);
	}

	private static function best_existing_review_candidate( array $rows ) {
		$allowed = array( 'rewrite', 'review_freshness', 'review_high_value', 'consolidate', 'improve_ux', 'improve_revenue' );
		foreach ( $rows as $row ) {
			$action = (string) ( $row['action'] ?? '' );
			if ( ! in_array( $action, $allowed, true ) ) {
				continue;
			}
			$score = (float) ( $row['priority_score'] ?? 0 );
			$confidence = (float) ( $row['confidence'] ?? 0 );
			if ( $score < 50.0 || $confidence < 0.35 ) {
				continue;
			}
			$post_id = (int) ( $row['post_id'] ?? 0 );
			if ( $post_id <= 0 || 'publish' !== (string) get_post_status( $post_id ) ) {
				continue;
			}
			if ( Decision::post_has_open_rewrite_work( $post_id ) ) {
				continue;
			}
			$reasons = json_decode( (string) ( $row['reasons_json'] ?? '' ), true );
			$review_note = '';
			if ( 'rewrite' === $action ) {
				$review_note = '改善シグナルはありますが、全文リライトを始める前に人の確認を優先した方がよい候補です。';
			} elseif ( 'review_freshness' === $action ) {
				$review_note = '法律・健康・料金など変更されやすい情報を含むため、原稿作成の前に最新情報の確認から始めます。';
			} elseif ( 'review_high_value' === $action ) {
				$review_note = '成果への影響が大きい記事のため、いきなり全文更新せず人の確認を優先します。';
			} elseif ( 'consolidate' === $action ) {
				$review_note = '他の記事との重なりがあるため、単純な全文リライトより記事同士の整理を先に確認します。';
			}
			return array(
				'post_id'         => $post_id,
				'title'           => (string) get_the_title( $post_id ),
				'score'           => $score,
				'confidence'      => $confidence,
				'decision_action' => $action,
				'auto_rewrite'    => false,
				'review_note'     => $review_note,
				'reasons'         => is_array( $reasons ) ? array_values( array_slice( $reasons, 0, 4 ) ) : array(),
			);
		}
		return null;
	}

	private static function best_hold_candidate( array $rows ) {
		foreach ( $rows as $row ) {
			if ( 'hold' !== (string) ( $row['action'] ?? '' ) ) {
				continue;
			}
			$post_id = (int) ( $row['post_id'] ?? 0 );
			return array(
				'post_id' => $post_id,
				'score'   => (float) ( $row['priority_score'] ?? 0 ),
			);
		}
		return null;
	}

	private static function scope_snapshot() {
		$status = Decision::status();
		return array(
			'gsc_configured' => trim( (string) Settings::get( 'gsc_site_url', '' ) ) !== '',
			'ga4_configured' => trim( (string) Settings::get( 'ga4_property_id', '' ) ) !== '',
			'post_count' => max( 0, (int) ( $status['post_count'] ?? 0 ) ),
			'opportunity_count' => max( 0, (int) ( $status['opportunity_count'] ?? 0 ) ),
			'analysis_created_at' => (string) ( $status['created_at'] ?? '' ),
		);
	}

	private static function best_new_article_candidate() {
		if ( ! Decision::google_sources_configured() ) { return null; }
		foreach ( Opportunity::recent( 30 ) as $row ) {
			$action = (string) ( $row['action'] ?? '' );
			if ( ! in_array( $action, array( 'new_article_review', 'new_article_sensitive_review' ), true ) ) {
				continue;
			}
			$score = (float) ( $row['priority_score'] ?? 0 );
			$confidence = (float) ( $row['confidence'] ?? 0 );
			if ( $score < 60.0 || $confidence < 0.60 ) {
				continue;
			}
			$reasons = json_decode( (string) ( $row['reasons_json'] ?? '' ), true );
			return array(
				'query_text' => (string) ( $row['query_text'] ?? '' ),
				'score'      => $score,
				'confidence' => $confidence,
				'reasons'    => is_array( $reasons ) ? array_values( array_slice( $reasons, 0, 4 ) ) : array(),
			);
		}
		return null;
	}

	private static function persist( array $brief ) {
		$brief['signature'] = hash( 'sha256', wp_json_encode( $brief, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		$ok = DB::write_state_option_verified( self::OPTION, $brief );
		if ( ! $ok ) {
			return new \WP_Error( 'marr_daily_brief_save_failed', '今日の編集判断を保存して読み戻し確認できませんでした。' );
		}
		return $brief;
	}
}
