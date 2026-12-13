<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Observation-only search-demand / new-article opportunity layer.
 *
 * This class never creates, edits, publishes, schedules, trashes or deletes a post.
 * It converts Search Console query x page rows plus the local corpus into an
 * explainable recommendation that must be reviewed by a human.
 */
final class Opportunity {
	const MAX_RECENT = 100;

	public static function recent( $limit = 30 ) {
		global $wpdb;
		// Core option loading may perform several queries; retain any failed read.
		$failed = false;
		$wpdb->last_error = '';
		$observe = static function ( $sql ) use ( $wpdb, &$failed ) {
			if ( '' !== $wpdb->last_error ) { $failed = true; }
			return $sql;
		};
		add_filter( 'query', $observe, PHP_INT_MIN );
		try {
			$status = get_option( 'marr_decision_status', array() );
			$failed = $failed || '' !== $wpdb->last_error;
		} finally {
			remove_filter( 'query', $observe, PHP_INT_MIN );
		}
		if ( $failed ) { throw new \MARR\Rebuild\Database\DatabaseException( 'read' ); }
		$date_key = is_array( $status ) && ! empty( $status['date_key'] ) ? (string) $status['date_key'] : '';
		if ( $date_key === '' ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE date_key = %s ORDER BY priority_score DESC, impressions DESC, id ASC LIMIT %d',
				DB::table( 'opportunities' ),
				$date_key,
				max( 1, min( self::MAX_RECENT, (int) $limit ) )
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) { throw new \MARR\Rebuild\Database\DatabaseException( 'read' ); }
		return $rows;
	}

	public static function refresh( array $current_query_rows, array $previous_query_rows, array $quality, $date_key ) {
		global $wpdb;
		$records = self::prepare_records( Corpus::active_records( 'post' ) );
		if ( empty( $records ) ) {
			return new \WP_Error( 'marr_opportunity_no_corpus', '新しい記事テーマを評価するための公開記事データがありません。' );
		}

		$cap = max( 50, min( 2000, (int) Settings::get( 'opportunity_query_cap', 500 ) ) );
		$current  = self::aggregate_queries( $current_query_rows );
		$previous = self::aggregate_queries( $previous_query_rows );
		uasort(
			$current,
			static function ( $a, $b ) {
				if ( (float) $a['impressions'] === (float) $b['impressions'] ) {
					return strcmp( (string) $a['query'], (string) $b['query'] );
				}
				return (float) $a['impressions'] < (float) $b['impressions'] ? 1 : -1;
			}
		);
		$current = array_slice( $current, 0, $cap, true );

		$url_to_post = array();
		foreach ( $records as $record ) {
			$key = self::url_key( isset( $record['canonical_url'] ) ? $record['canonical_url'] : '' );
			if ( $key !== '' ) {
				$url_to_post[ $key ] = (int) $record['post_id'];
			}
		}

		$rows = array();
		foreach ( $current as $normalized => $group ) {
			$prev = isset( $previous[ $normalized ] ) ? $previous[ $normalized ] : self::empty_group( $group['query'] );
			$rows[] = self::evaluate( $normalized, $group, $prev, $records, $url_to_post, $quality );
		}

		// Query variants must not become one URL each. Before persisting the
		// opportunity list, cluster near-duplicate demand and estimate whether the
		// existing corpus can actually support a new URL with contextual links.
		// This remains observation-only and never feeds a post-creation path.
		$rows = self::apply_independent_url_guard( $rows, $records );

		usort(
			$rows,
			static function ( $a, $b ) {
				if ( (float) $a['priority_score'] === (float) $b['priority_score'] ) {
					return (float) $a['impressions'] < (float) $b['impressions'] ? 1 : -1;
				}
				return (float) $a['priority_score'] < (float) $b['priority_score'] ? 1 : -1;
			}
		);

		foreach ( $rows as $index => $row ) {
			$evidence_json = wp_json_encode( $row['evidence'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			$reasons_json = wp_json_encode( $row['reasons'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			if ( ! is_string( $evidence_json ) || ! is_string( $reasons_json ) ) {
				return new \WP_Error( 'marr_opportunity_json_encode', '検索需要候補の根拠を安全にJSON化できないため、候補テーブルを更新しません。' );
			}
			$rows[ $index ]['_evidence_json'] = $evidence_json;
			$rows[ $index ]['_reasons_json'] = $reasons_json;
		}

		$saved = self::persist_rows( $date_key, $rows );
		if ( is_wp_error( $saved ) ) { return $saved; }

		$counts = array();
		$candidate_count = 0;
		$new_article_count = 0;
		foreach ( $rows as $row ) {
			$action = (string) $row['action'];
			$counts[ $action ] = isset( $counts[ $action ] ) ? $counts[ $action ] + 1 : 1;
			if ( ! in_array( $action, array( 'hold', 'watch' ), true ) ) {
				++$candidate_count;
			}
			if ( in_array( $action, array( 'new_article_review', 'new_article_sensitive_review' ), true ) ) {
				++$new_article_count;
			}
		}
		return array(
			'complete'       => true,
			'date_key'       => (string) $date_key,
			'query_count'    => count( $rows ),
			'saved_count'    => $saved,
			'candidate_count'=> $candidate_count,
			'new_article_count' => $new_article_count,
			'action_counts'  => $counts,
			'analysis_cap'   => $cap,
			'min_impressions'=> max( 10, min( 10000, (int) Settings::get( 'opportunity_min_impressions', 50 ) ) ),
		);
	}

	/** Persist only the prepared snapshot on a proven, non-reconnecting session. */
	private static function persist_rows( $date_key, array $rows ) {
		if ( \MARR\Rebuild\Database\RunSession::isCurrent() ) {
			return self::persist_rows_on_owned_session( $date_key, $rows );
		}
		return \MARR\Rebuild\Database\RunSession::execute( static function () use ( $date_key, $rows ) {
			return self::persist_rows_on_owned_session( $date_key, $rows );
		} );
	}

	private static function persist_rows_on_owned_session( $date_key, array $rows ) {
		global $wpdb;
		$engine_status = DB::transaction_engine_status( array( 'opportunities' ) );
		if ( empty( $engine_status['ok'] ) ) {
			return new \WP_Error( 'marr_opportunity_transaction_engine', '検索需要候補テーブルがInnoDBではないため、安全な置換を開始しません。' );
		}
		// As in the replacement writer, non-SESSION SET TRANSACTION refuses an
		// already active transaction before START could implicitly commit it.
		$idle = $wpdb->get_row( 'SELECT @@SESSION.autocommit AS autocommit', ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $idle ) || '1' !== (string) ( $idle['autocommit'] ?? '' )
			|| false === $wpdb->query( 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' ) || '' !== $wpdb->last_error ) {
			return new \WP_Error( 'marr_opportunity_transaction_context', '検索需要候補の置換に使うDBの待機状態を確認できないため、置換を開始しません。技術情報でDBの状態を確認してください。' );
		}
		$transaction_started = false;
		$uncertain = false;
		try {
			if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() || false === $wpdb->query( 'START TRANSACTION' ) || '' !== $wpdb->last_error ) {
				$uncertain = true;
				throw new \RuntimeException( '検索需要候補のトランザクションを開始できません。' );
			}
			$transaction_started = true;
			if ( false === $wpdb->query( 'SAVEPOINT marr_opportunity_tx' ) || '' !== $wpdb->last_error ) { $uncertain = true; throw new \RuntimeException( '検索需要候補のトランザクション状態を固定できません。' ); }
			$deleted = $wpdb->delete( DB::table( 'opportunities' ), array( 'date_key' => (string) $date_key ), array( '%s' ) );
			if ( false === $deleted || '' !== $wpdb->last_error ) {
				throw new \RuntimeException( '古い候補行を置換できません。' );
			}
			$saved = 0;
			foreach ( $rows as $row ) {
				$ok = $wpdb->insert(
					DB::table( 'opportunities' ),
					array(
						'date_key'              => (string) $date_key,
						'cluster_key'           => (string) $row['cluster_key'],
						'query_text'            => (string) $row['query_text'],
						'action'                => (string) $row['action'],
						'priority_score'        => (float) $row['priority_score'],
						'confidence'            => (float) $row['confidence'],
						'impressions'           => (float) $row['impressions'],
						'clicks'                => (float) $row['clicks'],
						'ctr'                   => (float) $row['ctr'],
						'position'              => (float) $row['position'],
						'previous_impressions'  => (float) $row['previous_impressions'],
						'page_count'            => (int) $row['page_count'],
						'top_post_id'           => (int) $row['top_post_id'],
						'best_match_post_id'    => (int) $row['best_match_post_id'],
						'best_match_score'      => (float) $row['best_match_score'],
						'evidence_json'         => (string) $row['_evidence_json'],
						'reasons_json'          => (string) $row['_reasons_json'],
						'created_at'            => DB::now_mysql(),
					),
					array( '%s', '%s', '%s', '%s', '%f', '%f', '%f', '%f', '%f', '%f', '%f', '%d', '%d', '%d', '%f', '%s', '%s', '%s' )
				);
				if ( false === $ok || '' !== $wpdb->last_error ) {
					throw new \RuntimeException( '候補行を保存できません。' );
				}
				++$saved;
			}
			if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() ) { throw new \RuntimeException( '検索需要候補のトランザクション状態を確認できません。' ); }
			if ( false === $wpdb->query( 'RELEASE SAVEPOINT marr_opportunity_tx' ) || '' !== $wpdb->last_error ) { $uncertain = true; throw new \RuntimeException( '検索需要候補のトランザクション状態を確認できません。' ); }
			$uncertain = true;
			if ( false === $wpdb->query( 'COMMIT' ) || '' !== $wpdb->last_error ) {
				throw new \RuntimeException( '検索需要候補のトランザクションを確定できません。' );
			}
			$transaction_started = false;
			$uncertain = false;
			return $saved;
		} catch ( \Throwable $e ) {
			if ( $transaction_started && ! $uncertain ) {
				try {
					if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() || false === $wpdb->query( 'ROLLBACK TO SAVEPOINT marr_opportunity_tx' ) || '' !== $wpdb->last_error || false === $wpdb->query( 'ROLLBACK' ) || '' !== $wpdb->last_error ) { $uncertain = true; }
				} catch ( \Throwable $rollback_error ) { $uncertain = true; }
			}
			if ( $uncertain ) { return new \WP_Error( 'marr_opportunity_save_uncertain', '検索需要候補の保存結果を確認できません。同じ更新を繰り返さず、現在の候補と技術情報を確認してください。', array( 'state_uncertain'=>true, 'do_not_retry'=>true ) ); }
			return new \WP_Error( 'marr_opportunity_save_failed', $e->getMessage() );
		}
	}

	public static function action_label( $action ) {
		$labels = array(
			'new_article_review'           => '新規記事候補・人間確認',
			'new_article_sensitive_review' => '新規記事候補・要慎重確認',
			'improve_existing'             => '既存記事をリライト',
			'clarify_cannibalization'      => '競合整理・統合を検討',
			'watch'                        => '需要を継続観測',
			'hold'                         => '何もしない',
		);
		return isset( $labels[ $action ] ) ? $labels[ $action ] : (string) $action;
	}

	/**
	 * Public only so deterministic scoring can be regression-tested without API calls.
	 */
	public static function evaluate( $normalized, array $group, array $previous, array $records, array $url_to_post, array $quality ) {
		$impressions = max( 0.0, (float) ( $group['impressions'] ?? 0 ) );
		$clicks      = max( 0.0, (float) ( $group['clicks'] ?? 0 ) );
		$ctr         = $impressions > 0 ? min( 1.0, $clicks / $impressions ) : 0.0;
		$position    = $impressions > 0 ? (float) ( $group['position_weighted'] ?? 0 ) / $impressions : 0.0;
		$prev_imp    = max( 0.0, (float) ( $previous['impressions'] ?? 0 ) );
		$pages       = isset( $group['pages'] ) && is_array( $group['pages'] ) ? $group['pages'] : array();
		$page_count  = count( $pages );
		$top_page    = self::top_page( $pages );
		$dominance   = $impressions > 0 && ! empty( $top_page ) ? min( 1.0, (float) $top_page['impressions'] / $impressions ) : 0.0;
		$top_post_id = ! empty( $top_page['page_key'] ) && isset( $url_to_post[ $top_page['page_key'] ] ) ? (int) $url_to_post[ $top_page['page_key'] ] : 0;

		$matches     = self::content_matches( (string) $group['query'], $records, 3 );
		$best        = isset( $matches[0] ) ? $matches[0] : array( 'post_id' => 0, 'score' => 0.0, 'title' => '', 'url' => '', 'absorption_score' => 0.0 );
		$best_score  = (float) $best['score'];
		$best_absorption_score = (float) ( $best['absorption_score'] ?? 0.0 );
		$best_post   = (int) $best['post_id'];
		$min_imp     = max( 10, min( 10000, (int) Settings::get( 'opportunity_min_impressions', 50 ) ) );
		$risk_hits   = self::risk_hits( (string) $group['query'] );
		$brand_query = self::is_brand_query( (string) $group['query'] );
		$reasons     = array();
		$action      = 'hold';

		if ( $brand_query ) {
			$reasons[] = 'サイト名・管理人名に近いブランド検索のため、新規記事需要とは扱いません。';
		} elseif ( $best_score >= 0.60 ) {
			if ( $position > 5.0 || $ctr < 0.03 ) {
				$action = 'improve_existing';
				if ( $best_absorption_score >= 0.72 ) {
					$reasons[] = '同じ中心概念を扱う既存記事で検索意図を吸収できるため、新規URLを増やさず全面リライトを優先します。';
				} else {
					$reasons[] = '既存記事との内容一致度が高いため、新規記事ではなく既存記事の改善を優先します。';
				}
			} else {
				$reasons[] = '既存記事との一致度が高く、検索順位も上位のため新規記事を増やしません。';
			}
		} elseif ( $page_count >= 2 && $dominance < 0.62 && $impressions >= $min_imp ) {
			$action = 'clarify_cannibalization';
			$reasons[] = '同じ検索需要が複数ページへ分散しており、専用記事追加より先に競合整理が必要です。';
		} elseif ( $impressions >= $min_imp && $best_score < 0.32 && $position >= 6.0 && $position <= 40.0 ) {
			$action = empty( $risk_hits ) ? 'new_article_review' : 'new_article_sensitive_review';
			$reasons[] = '検索需要がある一方、既存記事との内容一致度が低く、専用記事で検索意図を分離する余地があります。';
		} elseif ( $impressions >= $min_imp && $best_score >= 0.32 ) {
			$action = 'improve_existing';
			$reasons[] = '需要はありますが既存記事で扱える範囲と判断し、新規記事より追記・構成改善を優先します。';
		} elseif ( $impressions >= max( 10, (int) floor( $min_imp / 2 ) ) && $best_score < 0.32 ) {
			$action = 'watch';
			$reasons[] = '既存記事との一致度は低いものの、現期間だけでは新規記事を増やす根拠が弱いため継続観測します。';
		} else {
			$reasons[] = '現時点では新規記事・大幅改修を正当化する検索需要を確認できません。';
		}

		if ( $top_post_id > 0 && $best_post > 0 && $top_post_id !== $best_post && $best_score >= 0.35 ) {
			$reasons[] = '現在Googleが表示している主ページと、内容上もっとも近い既存記事が異なります。内部リンクと検索意図の整理候補です。';
			if ( $action === 'new_article_review' ) {
				$action = 'improve_existing';
				$reasons[] = '既存記事側へ検索意図を寄せられる可能性があるため、新規記事候補から既存改善へ安全側に変更しました。';
			}
		}
		if ( ! empty( $risk_hits ) ) {
			$reasons[] = '法律・健康・料金など時間依存性の高い語を含むため、一次情報の再確認が必要です。';
		}
		if ( $prev_imp > 0 ) {
			$ratio = $impressions / max( 1.0, $prev_imp );
			if ( $ratio >= 1.5 ) {
				$reasons[] = '前期間より検索表示が増えており、需要拡大シグナルがあります。';
			} elseif ( $ratio <= 0.55 ) {
				$reasons[] = '前期間より検索表示が大きく減っており、一時的需要の可能性があります。';
			}
		} else {
			$reasons[] = '前期間に同一正規化クエリを確認できないため、新規・一時的需要の可能性を残します。';
		}

		$demand_score = min( 100.0, max( 0.0, log( max( 1.0, $impressions ), 10 ) * 24.0 ) );
		$gap_score    = min( 100.0, max( 0.0, ( 1.0 - $best_score ) * 100.0 ) );
		$position_score = 0.0;
		if ( $position >= 6.0 && $position <= 20.0 ) {
			$position_score = 90.0;
		} elseif ( $position > 20.0 && $position <= 40.0 ) {
			$position_score = 70.0;
		} elseif ( $position > 40.0 && $position <= 80.0 ) {
			$position_score = 45.0;
		} elseif ( $position > 0.0 && $position < 6.0 ) {
			$position_score = 20.0;
		}
		$priority = round( $demand_score * 0.50 + $gap_score * 0.30 + $position_score * 0.20, 2 );
		$floors = array(
			'new_article_review'           => 60.0,
			'new_article_sensitive_review' => 60.0,
			'clarify_cannibalization'      => 55.0,
			'improve_existing'             => 50.0,
			'watch'                        => 35.0,
		);
		if ( isset( $floors[ $action ] ) ) {
			$priority = max( $floors[ $action ], $priority );
		}
		if ( $action === 'hold' ) {
			$priority = min( 34.0, $priority );
		}

		$confidence = 0.86;
		if ( ! empty( $quality['gsc_query_truncated'] ) || ! empty( $quality['gsc_query_previous_truncated'] ) ) {
			$confidence -= 0.16;
			$reasons[] = 'Google検索語の取得が上限に達したため、この候補の確かさを低めに見積もっています。';
		}
		if ( ! empty( $quality['gsc_query_warning'] ) || ! empty( $quality['gsc_query_previous_warning'] ) ) {
			$confidence -= 0.10;
		}
		if ( $impressions < $min_imp ) {
			$confidence -= 0.10;
		}
		if ( $prev_imp <= 0 ) {
			$confidence -= 0.08;
		} else {
			$ratio = $impressions / max( 1.0, $prev_imp );
			if ( $ratio >= 0.60 && $ratio <= 1.67 ) {
				$confidence += 0.04;
			} elseif ( $ratio <= 0.35 || $ratio >= 3.0 ) {
				$confidence -= 0.07;
			}
		}
		if ( $page_count >= 2 && $dominance < 0.50 ) {
			$confidence -= 0.08;
		}
		$daily_detail_complete = ! empty( $quality['gsc_query_daily_complete'] );
		$daily_saturated_days = (int) ( $quality['gsc_query_daily_saturated_days'] ?? 0 );
		if ( $daily_detail_complete ) {
			// Daily query x page extraction is closer to Google's maximum-detail pattern,
			// but anonymized queries and daily caps still prevent treating it as exhaustive.
			$confidence -= 0.02;
			if ( $daily_saturated_days > 0 ) {
				$confidence -= 0.10;
				$reasons[] = 'Google検索の詳細データが取得上限に達した日があるため、新しい記事テーマの判断を慎重にしています。';
			}
		} else {
			$confidence -= 0.08;
			$reasons[] = 'Google検索の詳しい日別データがまだ揃っていないため、新しい記事テーマの判断は暫定です。';
		}
		$confidence = max( 0.25, min( 0.95, $confidence ) );

		if ( in_array( $action, array( 'new_article_review', 'new_article_sensitive_review' ), true ) && ! $daily_detail_complete ) {
			$action = 'watch';
			$priority = max( 35.0, min( 59.0, $priority ) );
			$reasons[] = '新しい記事テーマは、Google検索の日別データが現在期間・比較期間とも揃うまで確定候補にしません。';
		}

		if ( in_array( $action, array( 'new_article_review', 'new_article_sensitive_review' ), true ) && $confidence < 0.60 ) {
			$action = 'watch';
			$priority = max( 35.0, min( 59.0, $priority ) );
			$reasons[] = '新規記事化の信頼度が0.60未満のため、自動的に継続観測へ下げました。';
		}

		$evidence = array(
			'previous_impressions' => $prev_imp,
			'page_dominance'       => round( $dominance, 4 ),
			'top_page'             => $top_page,
			'content_matches'       => $matches,
			'existing_absorption_score' => round( $best_absorption_score, 4 ),
			'risk_hits'             => $risk_hits,
			'brand_query'           => $brand_query,
			'gsc_query_source'       => (string) ( $quality['gsc_query_source'] ?? 'range-fallback' ),
			'gsc_daily_detail_complete' => $daily_detail_complete,
			'gsc_daily_saturated_days' => $daily_saturated_days,
			'analysis_note'         => 'Google検索で多く表示される検索語と、サイト内の記事内容を照合した候補です。新しい記事は自動作成しません。',
		);

		return array(
			'cluster_key'          => hash( 'sha256', (string) $normalized ),
			'query_text'           => (string) $group['query'],
			'action'               => $action,
			'priority_score'       => $priority,
			'confidence'           => round( $confidence, 3 ),
			'impressions'          => $impressions,
			'clicks'               => $clicks,
			'ctr'                  => round( $ctr, 6 ),
			'position'             => round( $position, 2 ),
			'previous_impressions' => $prev_imp,
			'page_count'           => $page_count,
			'top_post_id'          => $top_post_id,
			'best_match_post_id'   => $best_post,
			'best_match_score'     => round( $best_score, 3 ),
			'evidence'             => $evidence,
			'reasons'              => array_values( array_unique( array_filter( $reasons ) ) ),
		);
	}

	/**
	 * Public so the deterministic independent-URL guard can be regression-tested
	 * without WordPress HTTP/API calls. It only mutates in-memory opportunity rows.
	 */
	public static function apply_independent_url_guard( array $rows, array $records ) {
		if ( empty( $rows ) ) {
			return $rows;
		}

		$records = self::prepare_records( $records );
		$eligible = array();
		foreach ( $rows as $index => $row ) {
			$action = (string) ( $row['action'] ?? 'hold' );
			$best   = (float) ( $row['best_match_score'] ?? 0 );
			if ( in_array( $action, array( 'new_article_review', 'new_article_sensitive_review', 'watch' ), true ) && $best < 0.32 ) {
				$eligible[] = $index;
			}
		}
		if ( empty( $eligible ) ) {
			return $rows;
		}

		usort(
			$eligible,
			static function ( $a, $b ) use ( $rows ) {
				$ai = (float) ( $rows[ $a ]['impressions'] ?? 0 );
				$bi = (float) ( $rows[ $b ]['impressions'] ?? 0 );
				if ( $ai === $bi ) {
					return strcmp( (string) ( $rows[ $a ]['query_text'] ?? '' ), (string) ( $rows[ $b ]['query_text'] ?? '' ) );
				}
				return $ai < $bi ? 1 : -1;
			}
		);

		$assigned = array();
		$clusters = array();
		foreach ( $eligible as $seed ) {
			if ( isset( $assigned[ $seed ] ) ) {
				continue;
			}
			$members = array( $seed );
			$assigned[ $seed ] = true;
			$seed_query = (string) ( $rows[ $seed ]['query_text'] ?? '' );
			foreach ( $eligible as $candidate ) {
				if ( isset( $assigned[ $candidate ] ) ) {
					continue;
				}
				$candidate_query = (string) ( $rows[ $candidate ]['query_text'] ?? '' );
				$similarity = self::query_similarity( $seed_query, $candidate_query );
				if ( $similarity >= 0.72 && self::intent_compatible( $seed_query, $candidate_query ) ) {
					$members[] = $candidate;
					$assigned[ $candidate ] = true;
				}
			}
			$clusters[] = $members;
		}

		$min_imp = max( 10, min( 10000, (int) Settings::get( 'opportunity_min_impressions', 50 ) ) );
		foreach ( $clusters as $members ) {
			$representative = $members[0];
			$total_impressions = 0.0;
			$sibling_queries = array();
			foreach ( $members as $member ) {
				$total_impressions += max( 0.0, (float) ( $rows[ $member ]['impressions'] ?? 0 ) );
				if ( $member !== $representative ) {
					$sibling_queries[] = (string) ( $rows[ $member ]['query_text'] ?? '' );
				}
			}

			$query = (string) ( $rows[ $representative ]['query_text'] ?? '' );
			$support_context = self::support_context( $query, $records, 8 );
			$support = $support_context['articles'];
			$support_count = (int) $support_context['lexical_count'];
			$axis_support_count = (int) $support_context['axis_count'];
			$site_axes = $support_context['site_axes'];
			$strong_support = 0;
			foreach ( $support as $item ) {
				if ( (string) ( $item['support_type'] ?? 'lexical' ) === 'lexical' && (float) $item['score'] >= 0.24 ) {
					++$strong_support;
				}
			}

			$current_imp = max( 0.0, (float) ( $rows[ $representative ]['impressions'] ?? 0 ) );
			$previous_imp = max( 0.0, (float) ( $rows[ $representative ]['previous_impressions'] ?? 0 ) );
			$best_score = max( 0.0, min( 1.0, (float) ( $rows[ $representative ]['best_match_score'] ?? 0 ) ) );
			$demand_component = min( 100.0, max( 0.0, log( max( 1.0, $total_impressions ), 10 ) * 24.0 ) );
			$gap_component = ( 1.0 - $best_score ) * 100.0;
			$support_component = min( 100.0, $support_count * 25.0 + $strong_support * 12.5 + min( 3, $axis_support_count ) * 10.0 );
			$stability_component = 35.0;
			if ( $previous_imp > 0 ) {
				$ratio = $current_imp / max( 1.0, $previous_imp );
				if ( $ratio >= 0.60 && $ratio <= 1.67 ) {
					$stability_component = 100.0;
				} elseif ( $ratio >= 0.40 && $ratio <= 2.50 ) {
					$stability_component = 70.0;
				} else {
					$stability_component = 30.0;
				}
			}
			$independent_score = round( $demand_component * 0.35 + $gap_component * 0.30 + $support_component * 0.20 + $stability_component * 0.15, 2 );

			$evidence = isset( $rows[ $representative ]['evidence'] ) && is_array( $rows[ $representative ]['evidence'] ) ? $rows[ $representative ]['evidence'] : array();
			$evidence['query_cluster'] = array(
				'member_count'      => count( $members ),
				'total_impressions' => round( $total_impressions, 2 ),
				'sibling_queries'    => array_slice( array_values( array_filter( $sibling_queries ) ), 0, 6 ),
			);
			$evidence['independent_url'] = array(
				'score'                => $independent_score,
				'support_count'        => $support_count,
				'strong_support_count' => $strong_support,
				'axis_support_count'   => $axis_support_count,
				'site_axes'            => $site_axes,
				'supporting_articles'  => array_slice( $support, 0, 5 ),
				'note'                 => '独立URL価値は検索需要・既存記事との距離・内部リンク供給候補・前期間安定性を合成した観測値。新規記事の自動作成には使用しない。',
			);
			$rows[ $representative ]['evidence'] = $evidence;

			if ( in_array( (string) $rows[ $representative ]['action'], array( 'new_article_review', 'new_article_sensitive_review' ), true ) ) {
				$effective_support = $support_count + min( 3, $axis_support_count );
				if ( $effective_support >= 2 ) {
					$rows[ $representative ]['reasons'][] = '既存記事クラスターから複数の内部リンク供給候補を確認でき、孤立URLになりにくい構造です。';
				} elseif ( $effective_support === 1 ) {
					$rows[ $representative ]['confidence'] = max( 0.25, round( (float) $rows[ $representative ]['confidence'] - 0.03, 3 ) );
					$rows[ $representative ]['reasons'][] = '内部リンク供給候補が1記事のみのため、独立URLとしての価値を慎重に確認します。';
				} else {
					$rows[ $representative ]['confidence'] = max( 0.25, round( (float) $rows[ $representative ]['confidence'] - 0.12, 3 ) );
					$rows[ $representative ]['reasons'][] = '既存記事から自然に内部リンクできる供給元を確認できず、サイト内で孤立する可能性があります。';
				}

				if ( empty( $site_axes ) ) {
					$rows[ $representative ]['action'] = 'watch';
					$rows[ $representative ]['priority_score'] = max( 35.0, min( 59.0, (float) $rows[ $representative ]['priority_score'] ) );
					$rows[ $representative ]['confidence'] = max( 0.25, round( (float) $rows[ $representative ]['confidence'] - 0.08, 3 ) );
					$rows[ $representative ]['reasons'][] = 'サイトの主要テーマ軸との接続を確認できないため、新規URL化せず継続観測します。';
				} elseif ( $independent_score < 60.0 || ( $effective_support === 0 && $total_impressions < $min_imp * 3 ) ) {
					$rows[ $representative ]['action'] = 'watch';
					$rows[ $representative ]['priority_score'] = max( 35.0, min( 59.0, (float) $rows[ $representative ]['priority_score'] ) );
					$rows[ $representative ]['reasons'][] = '独立URL価値が十分でないため、新規記事候補から継続観測へ下げました。';
				}
			}

			foreach ( array_slice( $members, 1 ) as $member ) {
				$member_evidence = isset( $rows[ $member ]['evidence'] ) && is_array( $rows[ $member ]['evidence'] ) ? $rows[ $member ]['evidence'] : array();
				$member_evidence['query_cluster'] = array(
					'representative_query' => $query,
					'member_count'         => count( $members ),
					'total_impressions'    => round( $total_impressions, 2 ),
				);
				$rows[ $member ]['evidence'] = $member_evidence;
				if ( in_array( (string) $rows[ $member ]['action'], array( 'new_article_review', 'new_article_sensitive_review' ), true ) ) {
					$rows[ $member ]['action'] = 'watch';
					$rows[ $member ]['priority_score'] = max( 35.0, min( 59.0, (float) $rows[ $member ]['priority_score'] ) );
					$rows[ $member ]['reasons'][] = '近似検索語を別URLへ分割せず、代表クエリの1候補へ集約します。';
				}
			}
		}

		foreach ( $rows as &$row ) {
			$row['reasons'] = array_values( array_unique( array_filter( isset( $row['reasons'] ) && is_array( $row['reasons'] ) ? $row['reasons'] : array() ) ) );
		}
		unset( $row );

		return $rows;
	}

	private static function support_context( $query, array $records, $limit = 8 ) {
		$site_axes = self::site_axes( $query );
		$lexical = array();
		$axis = array();
		foreach ( $records as $record ) {
			$score = self::content_match_score(
				$query,
				(string) ( $record['title'] ?? '' ),
				(string) ( $record['summary'] ?? '' ),
				(string) ( $record['plain_text'] ?? '' ),
				isset( $record['_intent_word_counts'] ) && is_array( $record['_intent_word_counts'] ) ? $record['_intent_word_counts'] : array()
			);
			$item = array(
				'post_id' => (int) ( $record['post_id'] ?? 0 ),
				'title'   => (string) ( $record['title'] ?? '' ),
				'url'     => (string) ( $record['canonical_url'] ?? '' ),
				'score'   => round( $score, 4 ),
			);
			if ( $score >= 0.16 && $score < 0.60 ) {
				$item['support_type'] = 'lexical';
				$lexical[] = $item;
				continue;
			}
			$record_axes = self::record_axes( $record );
			if ( ! empty( $site_axes ) && ! empty( array_intersect( $site_axes, $record_axes ) ) ) {
				$item['support_type'] = 'site_axis';
				$axis[] = $item;
			}
		}
		$sort = static function ( $a, $b ) {
			if ( (float) $a['score'] === (float) $b['score'] ) {
				return (int) $a['post_id'] <=> (int) $b['post_id'];
			}
			return (float) $a['score'] < (float) $b['score'] ? 1 : -1;
		};
		usort( $lexical, $sort );
		usort( $axis, $sort );
		$articles = array_slice( array_merge( $lexical, $axis ), 0, max( 1, (int) $limit ) );
		return array(
			'articles'      => $articles,
			'lexical_count' => count( $lexical ),
			'axis_count'    => count( $axis ),
			'site_axes'     => $site_axes,
		);
	}

	private static function site_axes( $query ) {
		$query_norm = self::normalize_query( (string) $query );
		$axes = array();
		foreach ( Site_Profile::topic_terms() as $term ) {
			$term_norm = self::normalize_query( (string) $term );
			if ( '' !== $term_norm && self::contains( $query_norm, $term_norm ) ) {
				$axes[] = $term_norm;
			}
		}
		return array_values( array_unique( $axes ) );
	}

	private static function record_axes( array $record ) {
		$axes = array();
		foreach ( Site_Profile::record_topic_terms( $record ) as $term ) {
			$axis = self::normalize_query( (string) $term );
			if ( '' !== $axis ) {
				$axes[] = $axis;
			}
		}
		return array_values( array_unique( $axes ) );
	}

	private static function intent_compatible( $a, $b ) {
		$left  = self::intent_signature( $a );
		$right = self::intent_signature( $b );
		if ( empty( $left ) || empty( $right ) ) {
			return true;
		}
		// If both query variants explicitly declare intent, only cluster them
		// when the intent sets are the same. Sharing one facet is not enough:
		// e.g. "料金 比較" and "料金 口コミ" may deserve separate URLs.
		sort( $left );
		sort( $right );
		return $left === $right;
	}

	private static function intent_groups() {
		return array(
			'howto'      => array( '対処', '対策', '対応', '方法', 'やり方', '手順', '断り方', '伝え方', '切り返し', '辞め方', 'やめ方', '解決' ),
			'psychology' => array( '心理', '理由', 'なぜ', '原因', '特徴', '心境' ),
			'legal'      => array( '違法', '法律', '民法', '労働基準法', '弁護士', '法的' ),
			'price'      => array( '料金', '価格', '費用', '値段', 'いくら' ),
			'reputation' => array( '口コミ', '評判', 'レビュー', '体験談' ),
			'definition' => array( 'とは', '意味', '定義' ),
			'comparison' => array( '比較', '違い', 'どっち', 'おすすめ' ),
		);
	}

	private static function intent_signature( $query ) {
		static $cache = array();
		$cache_key = (string) $query;
		if ( isset( $cache[ $cache_key ] ) ) {
			return $cache[ $cache_key ];
		}
		$query = self::intent_text( $query );
		$hits = array();
		foreach ( self::intent_groups() as $group => $words ) {
			foreach ( $words as $word ) {
				if ( self::contains( $query, $word ) ) {
					$hits[] = $group;
					break;
				}
			}
		}
		$cache[ $cache_key ] = array_values( array_unique( $hits ) );
		return $cache[ $cache_key ];
	}

	private static function intent_text( $text ) {
		$text = (string) $text;
		// Scientific/editorial uses of "review" are not reputation intent.
		// The site cites systematic reviews frequently, so strip only these
		// unambiguous academic phrases before intent detection.
		$text = str_ireplace(
			array( 'システマティックレビュー', 'systematic review', '研究レビュー', '文献レビュー', 'レビュー論文' ),
			'',
			$text
		);
		// Common WordPress/editorial navigation labels must not manufacture
		// comparison intent inside otherwise unrelated article summaries.
		$text = str_ireplace( array( 'こちらもおすすめ', 'あわせて読みたい' ), '', $text );
		return $text;
	}

	private static function intent_word_counts( $text ) {
		$text = self::intent_text( $text );
		$counts = array();
		$seen = array();
		foreach ( self::intent_groups() as $words ) {
			foreach ( $words as $word ) {
				$word = (string) $word;
				if ( $word === '' || isset( $seen[ $word ] ) ) {
					continue;
				}
				$seen[ $word ] = true;
				$count = substr_count( (string) $text, $word );
				if ( $count > 0 ) {
					$counts[ $word ] = min( 255, $count );
				}
			}
		}
		return $counts;
	}

	private static function counts_cover_query_intent( $query, array $counts, $minimum_occurrences = 1 ) {
		$required = self::intent_signature( $query );
		if ( empty( $required ) || empty( $counts ) ) {
			return false;
		}
		$groups = self::intent_groups();
		foreach ( $required as $group ) {
			if ( empty( $groups[ $group ] ) ) {
				return false;
			}
			$words = $groups[ $group ];
			if ( $group === 'reputation' && ! self::contains( (string) $query, '体験談' ) ) {
				$words = array_values( array_diff( $words, array( '体験談' ) ) );
			}
			$occurrences = 0;
			$unique_hits = 0;
			foreach ( $words as $word ) {
				$count = isset( $counts[ $word ] ) ? max( 0, (int) $counts[ $word ] ) : 0;
				if ( $count > 0 ) {
					++$unique_hits;
					$occurrences += min( 3, $count );
				}
			}
			$minimum = max( 1, (int) $minimum_occurrences );
			if ( $occurrences < $minimum && $unique_hits < $minimum ) {
				return false;
			}
		}
		return true;
	}

	private static function text_covers_query_intent( $query, $text, $minimum_occurrences = 1 ) {
		return self::counts_cover_query_intent( $query, self::intent_word_counts( $text ), $minimum_occurrences );
	}

	private static function body_covers_query_intent( $query, $body, array $prepared_counts = array() ) {
		// One incidental mention is not enough to suppress a new URL.
		$counts = ! empty( $prepared_counts ) ? $prepared_counts : self::intent_word_counts( $body );
		return self::counts_cover_query_intent( $query, $counts, 2 );
	}

	private static function prepare_records( array $records ) {
		foreach ( $records as &$record ) {
			if ( ! isset( $record['_intent_word_counts'] ) || ! is_array( $record['_intent_word_counts'] ) ) {
				$record['_intent_word_counts'] = self::intent_word_counts( (string) ( $record['plain_text'] ?? '' ) );
			}
		}
		unset( $record );
		return $records;
	}

	private static function query_similarity( $a, $b ) {
		$a = self::normalize_query( $a );
		$b = self::normalize_query( $b );
		if ( $a === '' || $b === '' ) {
			return 0.0;
		}
		if ( $a === $b ) {
			return 1.0;
		}
		$score = self::dice_bigrams( $a, $b );
		$short = self::mb_strlen( $a ) <= self::mb_strlen( $b ) ? $a : $b;
		$long  = $short === $a ? $b : $a;
		$ratio = self::mb_strlen( $long ) > 0 ? self::mb_strlen( $short ) / self::mb_strlen( $long ) : 0.0;
		if ( $ratio >= 0.55 && self::contains( $long, $short ) ) {
			$score = max( $score, 0.82 * $ratio + 0.12 );
		}
		return max( 0.0, min( 1.0, $score ) );
	}

	private static function aggregate_queries( array $rows ) {
		$out = array();
		foreach ( $rows as $row ) {
			$query = trim( (string) ( $row['query'] ?? '' ) );
			$key   = self::normalize_query( $query );
			$impressions = max( 0.0, (float) ( $row['impressions'] ?? 0 ) );
			if ( $key === '' || $impressions <= 0 ) {
				continue;
			}
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = self::empty_group( $query );
			}
			if ( $impressions > (float) $out[ $key ]['representative_impressions'] ) {
				$out[ $key ]['query'] = $query;
				$out[ $key ]['representative_impressions'] = $impressions;
			}
			$out[ $key ]['impressions'] += $impressions;
			$out[ $key ]['clicks'] += max( 0.0, (float) ( $row['clicks'] ?? 0 ) );
			$out[ $key ]['position_weighted'] += max( 0.0, (float) ( $row['position'] ?? 0 ) ) * $impressions;
			$page_key = self::url_key( (string) ( $row['page_key'] ?? '' ) );
			if ( $page_key !== '' ) {
				if ( ! isset( $out[ $key ]['pages'][ $page_key ] ) ) {
					$out[ $key ]['pages'][ $page_key ] = array( 'page_key' => $page_key, 'impressions' => 0.0, 'clicks' => 0.0, 'position_weighted' => 0.0 );
				}
				$out[ $key ]['pages'][ $page_key ]['impressions'] += $impressions;
				$out[ $key ]['pages'][ $page_key ]['clicks'] += max( 0.0, (float) ( $row['clicks'] ?? 0 ) );
				$out[ $key ]['pages'][ $page_key ]['position_weighted'] += max( 0.0, (float) ( $row['position'] ?? 0 ) ) * $impressions;
			}
		}
		return $out;
	}

	private static function empty_group( $query = '' ) {
		return array(
			'query'                      => (string) $query,
			'representative_impressions' => 0.0,
			'impressions'                => 0.0,
			'clicks'                     => 0.0,
			'position_weighted'          => 0.0,
			'pages'                      => array(),
		);
	}

	private static function top_page( array $pages ) {
		if ( empty( $pages ) ) {
			return array();
		}
		$items = array_values( $pages );
		usort(
			$items,
			static function ( $a, $b ) {
				return (float) $a['impressions'] < (float) $b['impressions'] ? 1 : -1;
			}
		);
		$top = $items[0];
		$top['position'] = (float) $top['impressions'] > 0 ? round( (float) $top['position_weighted'] / (float) $top['impressions'], 2 ) : 0.0;
		unset( $top['position_weighted'] );
		return $top;
	}

	private static function content_matches( $query, array $records, $limit ) {
		$scored = array();
		foreach ( $records as $record ) {
			$record_title = (string) ( $record['title'] ?? '' );
			$record_summary = (string) ( $record['summary'] ?? '' );
			$absorption_score = Corpus::existing_intent_absorption_score( $query, $record_title, $record_summary );
			$score = self::content_match_score(
				$query,
				$record_title,
				$record_summary,
				(string) ( $record['plain_text'] ?? '' ),
				isset( $record['_intent_word_counts'] ) && is_array( $record['_intent_word_counts'] ) ? $record['_intent_word_counts'] : array()
			);
			$score = max( $score, $absorption_score );
			$scored[] = array(
				'post_id' => (int) ( $record['post_id'] ?? 0 ),
				'title'   => $record_title,
				'url'     => (string) ( $record['canonical_url'] ?? '' ),
				'score'   => round( $score, 4 ),
				'absorption_score' => round( $absorption_score, 4 ),
			);
		}
		usort(
			$scored,
			static function ( $a, $b ) {
				if ( (float) $a['score'] === (float) $b['score'] ) {
					return (int) $a['post_id'] <=> (int) $b['post_id'];
				}
				return (float) $a['score'] < (float) $b['score'] ? 1 : -1;
			}
		);
		return array_slice( $scored, 0, max( 1, (int) $limit ) );
	}

	private static function content_match_score( $query, $title, $summary, $body = '', array $body_intent_counts = array() ) {
		static $query_cache = array();
		static $surface_cache = array();

		$query_key = (string) $query;
		if ( ! isset( $query_cache[ $query_key ] ) ) {
			$q_norm = self::normalize_query( self::canonicalize_concepts( $query ) );
			$q_terms = preg_split( '/[\p{Z}\s]+/u', trim( (string) $query ), -1, PREG_SPLIT_NO_EMPTY );
			$q_terms = array_values(
				array_filter(
					array_unique( array_map( array( __CLASS__, 'normalize_query_term' ), is_array( $q_terms ) ? $q_terms : array() ) ),
					static function ( $term ) { return self::mb_strlen( $term ) >= 2; }
				)
			);
			$query_cache[ $query_key ] = array(
				'q'                 => $q_norm,
				'terms'             => $q_terms,
				'distinctive_terms' => array_values( array_filter( $q_terms, static function ( $term ) { return ! self::is_generic_query_term( $term ); } ) ),
				'intents'           => self::intent_signature( $query ),
			);
		}
		$q_meta = $query_cache[ $query_key ];
		$q = (string) $q_meta['q'];

		$surface_key = (string) $title . "\0" . (string) $summary;
		if ( ! isset( $surface_cache[ $surface_key ] ) ) {
			$surface_cache[ $surface_key ] = array(
				't' => self::normalize_query( self::canonicalize_concepts( $title ) ),
				's' => self::normalize_query( self::canonicalize_concepts( $summary ) ),
			);
		}
		$t = (string) $surface_cache[ $surface_key ]['t'];
		$s = (string) $surface_cache[ $surface_key ]['s'];
		if ( $q === '' ) {
			return 0.0;
		}
		$score = 0.0;
		if ( $t !== '' && self::contains( $t, $q ) ) {
			$score = 0.95;
		} elseif ( $s !== '' && self::contains( $s, $q ) ) {
			$score = 0.82;
		}
		$score = max( $score, self::dice_bigrams( $q, $t ) );
		$score = max( $score, self::dice_bigrams( $q, self::mb_substr( $s, 0, 400 ) ) * 0.78 );

		$terms = $q_meta['terms'];
		if ( count( $terms ) >= 2 ) {
			$hits = 0;
			$distinctive_hits = 0;
			$distinctive_terms = $q_meta['distinctive_terms'];
			$title_distinctive_hits = 0;
			$summary_distinctive_hits = 0;
			foreach ( $terms as $term ) {
				$title_hit = $t !== '' && self::contains( $t, $term );
				$summary_hit = $s !== '' && self::contains( $s, $term );
				$hit = $title_hit || $summary_hit;
				if ( $hit ) {
					++$hits;
					if ( ! self::is_generic_query_term( $term ) ) {
						++$distinctive_hits;
						if ( $title_hit ) { ++$title_distinctive_hits; }
						if ( $summary_hit ) { ++$summary_distinctive_hits; }
					}
				}
			}
			// Do not let a single broad site word (e.g. 職場) or two generic
			// intent words (e.g. 職場 + 対処法) turn an unrelated article into
			// a semantic match. At least two terms and one topic-bearing term
			// must match before the normal token-coverage boost applies.
			if ( $hits >= 2 && $distinctive_hits >= 1 ) {
				$coverage_score = ( $hits / count( $terms ) ) * 0.78;
				// A topic mentioned only in the summary may come from a related-link
				// card or a passing example. Do not let that outrank an article whose
				// title actually names the requested concept.
				if ( $title_distinctive_hits < 1 && $summary_distinctive_hits >= 1 ) {
					$coverage_score = min( 0.30, $coverage_score );
				}
				$score = max( $score, $coverage_score );
			}
			// If the query has exactly one topic-bearing concept plus generic
			// modifiers, concept identity alone must not erase a distinct intent.
			// A title-level topic match is high evidence only when the requested
			// intent is visible in title/summary. If it is covered repeatedly in
			// the body, keep a moderate "improve existing" signal instead.
			if ( count( $distinctive_terms ) === 1 && $distinctive_hits === 1 ) {
				$topic = (string) $distinctive_terms[0];
				$topic_len = self::mb_strlen( $topic );
				$is_acronym = (bool) preg_match( '/^[a-z0-9]{3,}$/i', $topic );
				if ( $topic_len >= 4 || $is_acronym ) {
					$query_intents  = $q_meta['intents'];
					$surface_covers = self::text_covers_query_intent( $query, (string) $title . ' ' . (string) $summary, 1 );
					$body_covers    = self::body_covers_query_intent( $query, $body, $body_intent_counts );
					if ( empty( $query_intents ) ) {
						if ( $title_distinctive_hits >= 1 ) {
							$score = max( $score, 0.68 );
						} elseif ( $summary_distinctive_hits >= 1 ) {
							$score = max( $score, 0.56 );
						}
					} elseif ( $title_distinctive_hits >= 1 && $surface_covers ) {
						$score = max( $score, 0.68 );
					} elseif ( $title_distinctive_hits >= 1 && $body_covers ) {
						$score = max( $score, 0.46 );
					}
				}
			}
		}
		$query_intents = $q_meta['intents'];
		if ( ! empty( $query_intents ) ) {
			$surface_covers = self::text_covers_query_intent( $query, (string) $title . ' ' . (string) $summary, 1 );
			$body_covers    = self::body_covers_query_intent( $query, $body, $body_intent_counts );
			if ( ! $surface_covers && ! $body_covers ) {
				// Topic similarity without evidence for the requested intent must not
				// cross the existing-article threshold by Dice similarity alone.
				$score = min( 0.31, $score );
			}
		}
		if ( self::mb_strlen( $q ) <= 3 && $score < 0.82 ) {
			$score = min( 0.35, $score );
		}
		// The site now rebuilds existing articles from the locked title rather than
		// preserving the old body. If a specific existing title already owns the
		// same core topic, low-risk how-to/definition/psychology intent can be added
		// during that rebuild instead of creating a competing URL.
		$score = max( $score, Corpus::existing_intent_absorption_score( $query, $title, $summary ) );
		return max( 0.0, min( 1.0, $score ) );
	}

	private static function dice_bigrams( $a, $b ) {
		$a = (string) $a;
		$b = (string) $b;
		if ( self::mb_strlen( $a ) < 2 || self::mb_strlen( $b ) < 2 ) {
			return $a !== '' && $a === $b ? 1.0 : 0.0;
		}
		$ag = self::bigrams( $a );
		$bg = self::bigrams( $b );
		$intersection = count( array_intersect_key( $ag, $bg ) );
		$denominator = count( $ag ) + count( $bg );
		return $denominator > 0 ? min( 1.0, 2.0 * $intersection / $denominator ) : 0.0;
	}

	private static function bigrams( $text ) {
		$chars = preg_split( '//u', (string) $text, -1, PREG_SPLIT_NO_EMPTY );
		$out = array();
		if ( ! is_array( $chars ) ) {
			return $out;
		}
		$count = min( count( $chars ), 800 );
		for ( $i = 0; $i < $count - 1; ++$i ) {
			$out[ $chars[ $i ] . $chars[ $i + 1 ] ] = 1;
		}
		return $out;
	}

	private static function normalize_query( $query ) {
		$query = trim( (string) $query );
		if ( $query === '' ) {
			return '';
		}
		if ( class_exists( '\\Normalizer' ) ) {
			$normalized = \Normalizer::normalize( $query, \Normalizer::FORM_KC );
			if ( is_string( $normalized ) && $normalized !== '' ) {
				$query = $normalized;
			}
		}
		$query = function_exists( 'mb_strtolower' ) ? mb_strtolower( $query, 'UTF-8' ) : strtolower( $query );
		$query = preg_replace( '/[\p{P}\p{Z}\s]+/u', '', $query );
		return trim( (string) $query );
	}

	private static function normalize_query_term( $term ) {
		return self::normalize_query( self::canonicalize_concepts( $term ) );
	}

	private static function canonicalize_concepts( $text ) {
		$aliases = function_exists( 'apply_filters' ) ? apply_filters( 'marr_opportunity_concept_aliases', array() ) : array();
		if ( ! is_array( $aliases ) || empty( $aliases ) ) {
			return (string) $text;
		}
		return str_ireplace( array_keys( $aliases ), array_values( $aliases ), (string) $text );
	}

	private static function is_generic_query_term( $term ) {
		$term = self::normalize_query( $term );
		$generic = array(
			'職場', '会社', '仕事', '上司', '部下', '人', '社会人',
			'心理', '理由', '特徴', '心境', '原因', 'なぜ',
			'対処', '対処法', '対策', '対応', '方法', 'やり方', '解決', '末路',
			'とは', '意味', '定義', '料金', '価格', '費用', '値段',
			'口コミ', '評判', 'レビュー', 'おすすめ', '比較', '違い'
		);
		return in_array( $term, array_map( array( __CLASS__, 'normalize_query' ), $generic ), true );
	}

	private static function risk_hits( $query ) {
		return class_exists( __NAMESPACE__ . '\\Site_Profile' ) ? Site_Profile::risk_flags( (string) $query ) : array();
	}

	private static function is_brand_query( $query ) {
		return class_exists( __NAMESPACE__ . '\\Site_Profile' ) ? Site_Profile::is_brand_query( (string) $query ) : false;
	}

	private static function url_key( $url ) {
		// Opportunity page ownership is joined against GSC daily page_key values.
		// GSC is already restricted to the canonical HTTPS site origin, so use the
		// same path-only identity as Decision/GSC_Detail instead of mixing a full
		// corpus URL with a path-only Search Console key.
		$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
		$path = preg_replace( '/[?#].*$/', '', trim( $path ) );
		if ( $path === '' || $path === '(not set)' ) {
			return '';
		}
		if ( $path[0] !== '/' ) {
			$path = '/' . $path;
		}
		return strtolower( untrailingslashit( $path ) ?: '/' );
	}

	private static function contains( $haystack, $needle ) {
		$haystack = (string) $haystack;
		$needle   = (string) $needle;
		if ( $needle === '' ) {
			return true;
		}
		return function_exists( 'mb_strpos' ) ? false !== mb_strpos( $haystack, $needle, 0, 'UTF-8' ) : false !== strpos( $haystack, $needle );
	}

	private static function mb_strlen( $text ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $text, 'UTF-8' ) : strlen( (string) $text );
	}

	private static function mb_substr( $text, $start, $length ) {
		return function_exists( 'mb_substr' ) ? mb_substr( (string) $text, $start, $length, 'UTF-8' ) : substr( (string) $text, $start, $length );
	}
}
