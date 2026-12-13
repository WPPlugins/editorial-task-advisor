<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only site-wide editorial report assembled from already stored state.
 *
 * This class must never perform network requests, start paid work, mutate posts,
 * settings, Runs, budgets, or create a second editorial priority engine. It only
 * summarizes the current authoritative Decision / Corpus / Opportunity / Daily
 * Brief snapshots for human inspection.
 */
final class Site_Editorial_Report {
	const POLICY_VERSION = '2026-08-18.1';

	public static function snapshot( array $context = array() ) {
		$decision_status = isset( $context['decision_status'] ) && is_array( $context['decision_status'] ) ? $context['decision_status'] : Decision::status();
		$decision_freshness = isset( $context['decision_freshness'] ) && is_array( $context['decision_freshness'] ) ? $context['decision_freshness'] : Decision::freshness();
		$corpus_status = Corpus::status();
		$rows = Decision::all_current();
		$rows = is_array( $rows ) ? $rows : array();
		$posts = Corpus::active_records( 'post' );
		$pages = Corpus::active_records( 'page' );
		$posts = is_array( $posts ) ? $posts : array();
		$pages = is_array( $pages ) ? $pages : array();
		$corpus_complete = ! empty( $corpus_status['complete'] );
		$local_observations = self::local_observations( $posts, $pages );

		$groups = array(
			'rewrite'                => 0,
			'review_high_value'      => 0,
			'review_freshness'       => 0,
			'consolidate'            => 0,
			'improve_ux'             => 0,
			'improve_revenue'        => 0,
			'improve_internal_links' => 0,
			'hold'                   => 0,
		);
		$search = array(
			'current'  => array( 'clicks'=>0.0, 'impressions'=>0.0, 'ctr'=>0.0, 'position'=>0.0, '_position_weight'=>0.0, '_position_impressions'=>0.0 ),
			'previous' => array( 'clicks'=>0.0, 'impressions'=>0.0, 'ctr'=>0.0, 'position'=>0.0, '_position_weight'=>0.0, '_position_impressions'=>0.0 ),
		);
		$analytics = array(
			'current'  => array( 'views'=>0.0, 'active_articles'=>0 ),
			'previous' => array( 'views'=>0.0, 'active_articles'=>0 ),
		);
		$invalid_rows = 0;

		foreach ( $rows as $row ) {
			$action = sanitize_key( (string) ( $row['action'] ?? 'hold' ) );
			if ( isset( $groups[ $action ] ) ) {
				++$groups[ $action ];
			} else {
				++$groups['hold'];
			}
			$metrics = self::decode_array( $row['metrics_json'] ?? '' );
			if ( empty( $metrics ) ) {
				++$invalid_rows;
				continue;
			}
			foreach ( array( 'current', 'previous' ) as $period ) {
				$gsc = isset( $metrics['gsc'][ $period ] ) && is_array( $metrics['gsc'][ $period ] ) ? $metrics['gsc'][ $period ] : array();
				$ga4 = isset( $metrics['ga4'][ $period ] ) && is_array( $metrics['ga4'][ $period ] ) ? $metrics['ga4'][ $period ] : array();
				$gsc_impressions = max( 0.0, (float) ( $gsc['impressions'] ?? 0 ) );
				$gsc_position = max( 0.0, (float) ( $gsc['position'] ?? 0 ) );
				$search[ $period ]['clicks'] += max( 0.0, (float) ( $gsc['clicks'] ?? 0 ) );
				$search[ $period ]['impressions'] += $gsc_impressions;
				if ( $gsc_impressions > 0 && $gsc_position > 0 ) {
					$search[ $period ]['_position_weight'] += $gsc_position * $gsc_impressions;
					$search[ $period ]['_position_impressions'] += $gsc_impressions;
				}
				$analytics[ $period ]['views'] += max( 0.0, (float) ( $ga4['views'] ?? 0 ) );
				if ( (float) ( $ga4['sessions'] ?? 0 ) > 0 || (float) ( $ga4['views'] ?? 0 ) > 0 ) {
					++$analytics[ $period ]['active_articles'];
				}
			}
		}
		foreach ( array( 'current', 'previous' ) as $period ) {
			$search[ $period ]['ctr'] = $search[ $period ]['impressions'] > 0
				? min( 1.0, $search[ $period ]['clicks'] / $search[ $period ]['impressions'] )
				: 0.0;
			$search[ $period ]['position'] = $search[ $period ]['_position_impressions'] > 0
				? $search[ $period ]['_position_weight'] / $search[ $period ]['_position_impressions']
				: 0.0;
			unset( $search[ $period ]['_position_weight'], $search[ $period ]['_position_impressions'] );
		}

		$analyzed_count = max( 0, (int) ( $decision_status['post_count'] ?? 0 ) );
		$available_count = count( $rows );
		$open_work_excluded = max( 0, $analyzed_count - $available_count );
		$existing_attention = $groups['rewrite'] + $groups['review_high_value'] + $groups['review_freshness'] + $groups['consolidate'] + $groups['improve_ux'] + $groups['improve_revenue'] + $groups['improve_internal_links'];
		$gsc_configured = '' !== trim( (string) Settings::get( 'gsc_site_url', '' ) );
		$ga4_configured = '' !== preg_replace( '/\D+/', '', (string) Settings::get( 'ga4_property_id', '' ) );
		$quality = isset( $decision_status['quality'] ) && is_array( $decision_status['quality'] ) ? $decision_status['quality'] : array();
		$warnings = self::quality_warnings( $quality, $invalid_rows );
		$period = self::period_snapshot( isset( $decision_status['ranges'] ) && is_array( $decision_status['ranges'] ) ? $decision_status['ranges'] : array() );
		$today = self::today_snapshot();
		$opportunity_count = max( 0, (int) ( $decision_status['opportunity_count'] ?? 0 ) );
		$new_article_count = max( 0, (int) ( $decision_status['new_article_candidate_count'] ?? 0 ) );

		$data_quality = array(
			'wordpress' => array(
				'state' => ! empty( $corpus_status['complete'] ) ? 'ready' : 'not_ready',
				'label' => ! empty( $corpus_status['complete'] ) ? __( '利用可能', 'editorial-task-advisor' ) : __( '準備中', 'editorial-task-advisor' ),
			),
			'search' => array(
				'state' => ! $gsc_configured ? 'not_connected' : ( ! empty( $decision_status['complete'] ) ? ( empty( $warnings['search'] ) ? 'ready' : 'partial' ) : 'not_ready' ),
				'label' => ! $gsc_configured ? __( '未接続（任意）', 'editorial-task-advisor' ) : ( ! empty( $decision_status['complete'] ) ? ( empty( $warnings['search'] ) ? __( '利用可能', 'editorial-task-advisor' ) : __( '一部注意あり', 'editorial-task-advisor' ) ) : __( '準備中', 'editorial-task-advisor' ) ),
			),
			'analytics' => array(
				'state' => ! $ga4_configured ? 'not_connected' : ( ! empty( $decision_status['complete'] ) ? ( empty( $warnings['analytics'] ) ? 'ready' : 'partial' ) : 'not_ready' ),
				'label' => ! $ga4_configured ? __( '未接続（任意）', 'editorial-task-advisor' ) : ( ! empty( $decision_status['complete'] ) ? ( empty( $warnings['analytics'] ) ? __( '利用可能', 'editorial-task-advisor' ) : __( '一部注意あり', 'editorial-task-advisor' ) ) : __( '準備中', 'editorial-task-advisor' ) ),
			),
			'decision' => array(
				'state' => ! empty( $decision_freshness['fresh'] ) ? 'ready' : ( ! empty( $decision_status['complete'] ) ? 'stale' : 'not_ready' ),
				'label' => ! empty( $decision_freshness['fresh'] ) ? __( '最新', 'editorial-task-advisor' ) : ( ! empty( $decision_status['complete'] ) ? __( '更新が必要', 'editorial-task-advisor' ) : __( '準備中', 'editorial-task-advisor' ) ),
			),
			'warnings' => array_values( array_unique( array_merge( $warnings['search'], $warnings['analytics'], $warnings['general'] ) ) ),
		);

		$available = ! empty( $decision_status['complete'] ) && $analyzed_count > 0;
		return array(
			'available' => $available,
			'policy_version' => self::POLICY_VERSION,
			'date_key' => self::clean_text( (string) ( $decision_status['date_key'] ?? '' ), 10 ),
			'created_at' => self::clean_text( (string) ( $decision_status['created_at'] ?? '' ), 32 ),
			'fresh' => ! empty( $decision_freshness['fresh'] ),
			'period' => $period,
			'summary' => self::summary_text( $available, ! empty( $decision_freshness['fresh'] ), $existing_attention, $groups, $new_article_count, $open_work_excluded, $local_observations, $corpus_complete, $gsc_configured, $ga4_configured ),
			'content' => array(
				'published_posts' => count( $posts ),
				'corpus_complete' => $corpus_complete,
				'published_pages' => count( $pages ),
				'analyzed_posts' => $analyzed_count,
				'available_decisions' => $available_count,
				'open_work_excluded' => $open_work_excluded,
				'existing_attention' => $existing_attention,
				'hold' => $groups['hold'],
				'local_observations' => $local_observations,
			),
			'groups' => $groups,
			'search' => array(
				'configured' => $gsc_configured,
				'label' => __( '分析対象記事のGoogle検索データ合計', 'editorial-task-advisor' ),
				'current' => $search['current'],
				'previous' => $search['previous'],
			),
			'analytics' => array(
				'configured' => $ga4_configured,
				'label' => __( '分析対象記事の閲覧状況', 'editorial-task-advisor' ),
				'current' => $analytics['current'],
				'previous' => $analytics['previous'],
				'note' => __( 'ページ別セッション数はサイト全体セッションとして単純合計せず、閲覧数とアクセスが観測された記事数を表示します。', 'editorial-task-advisor' ),
			),
			'opportunities' => array(
				'candidate_count' => $opportunity_count,
				'new_article_count' => $new_article_count,
			),
			'data_quality' => $data_quality,
			'today' => $today,
		);
	}

	private static function today_snapshot() {
		$brief = Daily_Brief::for_today();
		if ( ! is_array( $brief ) || empty( $brief ) ) {
			return array( 'available'=>false, 'action'=>'', 'label'=>'', 'summary'=>'', 'post_id'=>0, 'post_title'=>'', 'query_text'=>'' );
		}
		return array(
			'available' => true,
			'action' => self::clean_text( (string) ( $brief['action'] ?? '' ), 64 ),
			'label' => self::clean_text( (string) ( $brief['label'] ?? '' ), 200 ),
			'summary' => self::clean_text( (string) ( $brief['summary'] ?? '' ), 800 ),
			'post_id' => max( 0, (int) ( $brief['post_id'] ?? 0 ) ),
			'post_title' => self::clean_text( (string) ( $brief['post_title'] ?? '' ), 500 ),
			'query_text' => self::clean_text( (string) ( $brief['query_text'] ?? '' ), 500 ),
		);
	}

	private static function period_snapshot( array $ranges ) {
		$gsc = isset( $ranges['gsc'] ) && is_array( $ranges['gsc'] ) ? $ranges['gsc'] : array();
		$current = isset( $gsc['current'] ) && is_array( $gsc['current'] ) ? $gsc['current'] : array();
		$previous = isset( $gsc['previous'] ) && is_array( $gsc['previous'] ) ? $gsc['previous'] : array();
		return array(
			'current_start' => self::clean_text( (string) ( $current['start'] ?? '' ), 10 ),
			'current_end' => self::clean_text( (string) ( $current['end'] ?? '' ), 10 ),
			'previous_start' => self::clean_text( (string) ( $previous['start'] ?? '' ), 10 ),
			'previous_end' => self::clean_text( (string) ( $previous['end'] ?? '' ), 10 ),
			'lookback_days' => max( 7, min( 90, (int) Settings::get( 'decision_lookback_days', 28 ) ) ),
			'data_lag_days' => max( 2, min( 7, (int) Settings::get( 'decision_data_lag_days', 3 ) ) ),
		);
	}

	private static function quality_warnings( array $quality, $invalid_rows ) {
		$search = array();
		$analytics = array();
		$general = array();
		if ( ! empty( $quality['gsc_page_row_limit_saturated'] ) ) { $search[] = __( 'Google検索の記事別データが取得上限に達しています。', 'editorial-task-advisor' ); }
		if ( ! empty( $quality['gsc_query_truncated'] ) || ! empty( $quality['gsc_query_previous_truncated'] ) ) { $search[] = __( 'Google検索の検索語詳細に取得上限があります。', 'editorial-task-advisor' ); }
		if ( ! empty( $quality['gsc_query_daily_warning_days'] ) ) { $search[] = __( 'Google検索の日次詳細データに品質警告があります。', 'editorial-task-advisor' ); }
		if ( ! empty( $quality['ga4_subject_to_thresholding'] ) ) { $analytics[] = __( 'アクセス解析でプライバシー保護のしきい値処理があります。', 'editorial-task-advisor' ); }
		if ( ! empty( $quality['ga4_sampled'] ) ) { $analytics[] = __( 'アクセス解析データにサンプリングがあります。', 'editorial-task-advisor' ); }
		if ( ! empty( $quality['ga4_data_loss_from_other_row'] ) || ! empty( $quality['ga4_rows_truncated'] ) ) { $analytics[] = __( 'アクセス解析のページ別データに一部制限があります。', 'editorial-task-advisor' ); }
		if ( $invalid_rows > 0 ) { $general[] = __( '保存済み判断の一部で詳細データを読み取れません。', 'editorial-task-advisor' ); }
		return array( 'search'=>$search, 'analytics'=>$analytics, 'general'=>$general );
	}

	private static function summary_text( $available, $fresh, $existing_attention, array $groups, $new_article_count, $open_work_excluded, array $local_observations, $corpus_complete, $gsc_configured, $ga4_configured ) {
		if ( ! $available ) {
			$parts = array( $corpus_complete ? __( '公開記事の内部情報は利用できます。', 'editorial-task-advisor' ) : __( '公開記事の読み取りがまだ完了していません。現在読み取れている内部情報だけを表示します。', 'editorial-task-advisor' ) );
			/* translators: %d: number of articles not updated for at least 180 days. */
			if ( (int) ( $local_observations['older_than_180_days'] ?? 0 ) > 0 ) { $parts[] = sprintf( __( '最終更新から180日以上経過した記事が%d件あります。', 'editorial-task-advisor' ), (int) $local_observations['older_than_180_days'] ); }
			/* translators: %d: number of articles with no inbound links from published pages. */
			if ( (int) ( $local_observations['zero_inbound'] ?? 0 ) > 0 ) { $parts[] = sprintf( __( '他の公開ページからリンクされていない記事が%d件あります。', 'editorial-task-advisor' ), (int) $local_observations['zero_inbound'] ); }
			if ( ! $gsc_configured && ! $ga4_configured ) {
				$parts[] = __( 'Search Console / Analyticsを接続すると、検索・アクセス実績も同じ画面の判断材料に加わります。', 'editorial-task-advisor' );
			} elseif ( ! $gsc_configured ) {
				$parts[] = __( 'Search Consoleは未接続です。接続すると検索表示・クリックも判断材料に加わります。', 'editorial-task-advisor' );
			} elseif ( ! $ga4_configured ) {
				$parts[] = __( 'Analyticsは未接続です。接続すると公開後の閲覧状況も判断材料に加わります。', 'editorial-task-advisor' );
			} else {
				$parts[] = __( 'Google接続はありますが、サイト全体の比較分析はまだ準備できていません。分析を更新すると表示します。', 'editorial-task-advisor' );
			}
			return implode( ' ', $parts );
		}
		if ( ! $fresh ) {
			return __( '保存済みのサイト分析はありますが、現在の公開記事や設定と一致する最新状態としては扱えません。更新後の結果を確認してください。', 'editorial-task-advisor' );
		}
		$parts = array();
		if ( $existing_attention > 0 ) {
			/* translators: %d: number of existing-article review or improvement candidates. */
			$parts[] = sprintf( __( '既存記事側に確認・改善候補が%d件あります。', 'editorial-task-advisor' ), (int) $existing_attention );
		} else {
			$parts[] = __( '既存記事側に急いで対応したい候補は多くありません。', 'editorial-task-advisor' );
		}
		if ( (int) ( $groups['review_freshness'] ?? 0 ) > 0 ) {
			/* translators: %d: number of freshness review items. */
			$parts[] = sprintf( __( '時間とともに変わる情報の鮮度確認が%d件あります。', 'editorial-task-advisor' ), (int) $groups['review_freshness'] );
		}
		if ( $new_article_count > 0 ) {
			/* translators: %d: number of new-article search-theme candidates. */
			$parts[] = sprintf( __( '新しい記事として確認できる検索テーマ候補も%d件あります。', 'editorial-task-advisor' ), (int) $new_article_count );
		}
		if ( $open_work_excluded > 0 ) {
			/* translators: %d: number of articles excluded because work is already open. */
			$parts[] = sprintf( __( 'すでに作業中・確認待ちの記事%d件は、新しい作業候補から除外しています。', 'editorial-task-advisor' ), (int) $open_work_excluded );
		}
		return implode( ' ', $parts );
	}


	private static function local_observations( array $posts, array $pages ) {
		$all = array_merge( $posts, $pages );
		$url_to_id = array();
		foreach ( $all as $row ) {
			$key = self::url_key( (string) ( $row['canonical_url'] ?? $row['url'] ?? '' ) );
			if ( '' !== $key ) { $url_to_id[ $key ] = (int) ( $row['post_id'] ?? 0 ); }
		}
		$inbound_sources = array();
		$outbound_counts = array();
		foreach ( $all as $row ) {
			$source_id = (int) ( $row['post_id'] ?? 0 );
			$links = self::decode_array( $row['outbound_links_json'] ?? '' );
			$targets = array();
			foreach ( $links as $link ) {
				$key = self::url_key( (string) $link );
				if ( '' === $key || ! isset( $url_to_id[ $key ] ) ) { continue; }
				$target_id = (int) $url_to_id[ $key ];
				if ( $target_id < 1 || $target_id === $source_id ) { continue; }
				$targets[ $target_id ] = true;
				if ( ! isset( $inbound_sources[ $target_id ] ) ) { $inbound_sources[ $target_id ] = array(); }
				$inbound_sources[ $target_id ][ $source_id ] = true;
			}
			$outbound_counts[ $source_id ] = count( $targets );
		}
		$older = 0;
		$zero_inbound = 0;
		$one_inbound = 0;
		$zero_outbound = 0;
		foreach ( $posts as $row ) {
			$post_id = (int) ( $row['post_id'] ?? 0 );
			$modified = strtotime( (string) ( $row['modified_at'] ?? '' ) . ' UTC' );
			if ( $modified > 0 && ( time() - $modified ) >= 180 * DAY_IN_SECONDS ) { ++$older; }
			$inbound = isset( $inbound_sources[ $post_id ] ) ? count( $inbound_sources[ $post_id ] ) : 0;
			if ( 0 === $inbound ) { ++$zero_inbound; }
			elseif ( 1 === $inbound ) { ++$one_inbound; }
			if ( empty( $outbound_counts[ $post_id ] ) ) { ++$zero_outbound; }
		}
		return array(
			'older_than_180_days' => $older,
			'zero_inbound' => $zero_inbound,
			'one_inbound' => $one_inbound,
			'zero_outbound' => $zero_outbound,
		);
	}

	private static function url_key( $url ) {
		$path = function_exists( 'wp_parse_url' ) ? (string) wp_parse_url( (string) $url, PHP_URL_PATH ) : (string) wp_parse_url( (string) $url, PHP_URL_PATH );
		$path = preg_replace( '/[?#].*$/', '', trim( $path ) );
		if ( ! is_string( $path ) || '' === $path ) { return '/'; }
		if ( '/' !== $path[0] ) { $path = '/' . $path; }
		return '/' . trim( preg_replace( '#/+#', '/', $path ), '/' ) . '/';
	}

	private static function decode_array( $json ) {
		$value = json_decode( (string) $json, true );
		return is_array( $value ) ? $value : array();
	}

	private static function clean_text( $text, $max_length ) {
		$text = wp_check_invalid_utf8( (string) $text, true );
		$text = wp_strip_all_tags( $text );
		$text = is_string( $text ) ? trim( $text ) : '';
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $text, 0, max( 1, (int) $max_length ), 'UTF-8' );
		}
		return substr( $text, 0, max( 1, (int) $max_length ) );
	}
}
