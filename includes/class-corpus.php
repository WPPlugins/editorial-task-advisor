<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Corpus {
	public static function sync() {
		$owner = wp_generate_uuid4();
		if ( ! DB::acquire_named_lock( 'marr_corpus_lock', $owner, 900 ) ) {
			$now = DB::now_mysql();
			return array(
				'expected'      => 0,
				'retrieved'     => 0,
				'failures'      => array( array( 'post_id' => 0, 'reason' => 'corpus_locked' ) ),
				'complete'      => false,
				'in_progress'   => true,
				'synchronized'  => '',
				'started_at'    => $now,
				'version'       => hash( 'sha256', 'locked|' . $now ),
				'error_code'    => 'marr_corpus_locked',
				'error_message' => '別の「サイト全体の記事情報を更新する処理」が進行中です。',
			);
		}
		try {
			return self::sync_locked();
		} finally {
			if ( ! DB::release_named_lock( 'marr_corpus_lock', $owner ) ) {
				DB::event( 0, 'warning', 'corpus_lock_release_failed', 'サイト全体の記事情報を更新する処理の重複防止をすぐ解除できませんでした。一定時間が過ぎるまでは同じ更新を重ねて開始しません。' );
			}
		}
	}

	private static function sync_locked() {
		global $wpdb;

		$guard = DB::operational_guard();
		if ( is_wp_error( $guard ) ) {
			$now = gmdate( 'Y-m-d H:i:s' );
			return array(
				'expected'     => 0,
				'retrieved'    => 0,
				'failures'     => array( array( 'post_id' => 0, 'reason' => 'db_upgrade_incomplete' ) ),
				'complete'     => false,
				'in_progress'  => false,
				'synchronized' => '',
				'started_at'   => $now,
				'version'      => hash( 'sha256', 'db-incomplete|' . $now ),
				'error_code'   => $guard->get_error_code(),
				'error_message'=> $guard->get_error_message(),
			);
		}

		$types     = array( 'post', 'page' );
		$expected  = 0;
		$retrieved = 0;
		$count_failed = false;
		$failures      = array();
		$seen          = array();
		$signature_rows = array();
		$now       = DB::now_mysql();

		// Publish an incomplete marker before touching corpus rows. If PHP dies in
		// the middle of a sync, freshness() must fail closed instead of inheriting
		// the previous successful sync flag while rows are only partially refreshed.
		$start_status = array(
			'expected'     => 0,
			'retrieved'    => 0,
			'failures'     => array(),
			'complete'     => false,
			'in_progress'  => true,
			'synchronized' => '',
			'started_at'   => $now,
			'version'      => hash( 'sha256', 'started|' . $now ),
		);
		if ( ! DB::write_state_option_verified( 'marr_corpus_status', $start_status ) ) {
			$failure = array(
				'expected'     => 0,
				'retrieved'    => 0,
				'failures'     => array( array( 'post_id' => 0, 'reason' => 'status_marker_database' ) ),
				'complete'     => false,
				'in_progress'  => false,
				'synchronized' => '',
				'started_at'   => $now,
				'version'      => hash( 'sha256', 'status-marker-failed|' . $now ),
			);
			DB::event( 0, 'warning', 'corpus_status_marker_failed', 'サイト全体の記事情報を更新する準備状態を保存できないため、記事データへ触る前に停止しました。', $failure );
			return $failure;
		}

		foreach ( $types as $type ) {
			$count_read = self::checked_sync_read( static function () use ( $type ) { return wp_count_posts( $type ); } );
			if ( $count_read['failed'] ) {
				wp_cache_delete( _count_posts_cache_key( $type ), 'counts' );
				$failures[] = array( 'post_id' => 0, 'reason' => 'source_count_database' );
				$count_failed = true;
				break;
			}
			$count     = $count_read['value'];
			$expected += isset( $count->publish ) ? (int) $count->publish : 0;
		}

		foreach ( $types as $type ) {
			if ( $count_failed ) {
				break;
			}
			$paged = 1;
			do {
				$query_read = self::checked_sync_read(
					static function () use ( $type, $paged ) {
						return new \WP_Query(
							array(
								'post_type'              => $type,
								'post_status'            => 'publish',
								'posts_per_page'         => 100,
								'paged'                  => $paged,
								'orderby'                => 'ID',
								'order'                  => 'ASC',
								'no_found_rows'          => false,
								'cache_results'         => false,
								'update_post_meta_cache' => false,
								'update_post_term_cache' => true,
							)
						);
					}
				);
				if ( $query_read['failed'] ) {
					$failures[] = array( 'post_id' => 0, 'reason' => 'source_query_database' );
					break 2;
				}
				$query = $query_read['value'];

				foreach ( $query->posts as $post ) {
					$url = get_permalink( $post );
					if ( ! is_string( $url ) || $url === '' ) {
						$failures[] = array( 'post_id' => (int) $post->ID, 'reason' => 'permalink' );
						continue;
					}

					$plain      = self::normalize_text( $post->post_content );
					$categories = wp_get_post_terms( $post->ID, array( 'category' ), array( 'fields' => 'names' ) );
					if ( is_wp_error( $categories ) ) {
						$categories = array();
					}
					$categories = array_values( array_map( 'strval', $categories ) );
					sort( $categories, SORT_STRING );
					$tags = wp_get_post_terms( $post->ID, array( 'post_tag' ), array( 'fields' => 'names' ) );
					if ( is_wp_error( $tags ) ) {
						$tags = array();
					}
					$tags = array_values( array_map( 'strval', $tags ) );
					sort( $tags, SORT_STRING );
					$seo_snapshot = class_exists( __NAMESPACE__ . '\\SEO' ) ? SEO::read_public_snapshot( (int) $post->ID ) : array();
					if ( is_wp_error( $seo_snapshot ) ) {
						$seo_snapshot = array( 'provider' => SEO::provider(), 'error' => $seo_snapshot->get_error_code() );
					}
					$canonical = isset( $seo_snapshot['canonical'] ) && is_string( $seo_snapshot['canonical'] ) && '' !== trim( $seo_snapshot['canonical'] ) ? (string) $seo_snapshot['canonical'] : $url;
					$json_values = array(
						'headings_json'       => wp_json_encode( self::extract_headings( $post->post_content ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
						'categories_json'     => wp_json_encode( array_values( $categories ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
						'tags_json'           => wp_json_encode( array_values( $tags ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
						'outbound_links_json' => wp_json_encode( self::extract_internal_links( $post->post_content ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
						'external_links_json' => wp_json_encode( self::extract_external_links( $post->post_content ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
						'featured_image_json' => wp_json_encode( self::featured_image_snapshot( (int) $post->ID ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
						'seo_json'            => wp_json_encode( $seo_snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					);
					if ( count( array_filter( $json_values, 'is_string' ) ) !== count( $json_values ) ) {
						$failures[] = array( 'post_id' => (int) $post->ID, 'reason' => 'json_encode' );
						continue;
					}

					$data = array(
						'post_id'             => (int) $post->ID,
						'post_type'           => $post->post_type,
						'status'              => 'publish',
						'url'                 => $url,
						'canonical_url'       => $canonical,
						'slug'                => $post->post_name,
							'title'               => (string) $post->post_title,
						'published_at'        => $post->post_date_gmt !== '0000-00-00 00:00:00' ? $post->post_date_gmt : null,
						'modified_at'         => $post->post_modified_gmt !== '0000-00-00 00:00:00' ? $post->post_modified_gmt : null,
							'content_hash'        => hash( 'sha256', (string) $post->post_content ),
						'body_html'           => (string) $post->post_content,
						'plain_text'          => $plain,
						'summary'             => self::mb_substr( $plain, 0, 700 ),
						'headings_json'       => $json_values['headings_json'],
						'categories_json'     => $json_values['categories_json'],
						'tags_json'           => $json_values['tags_json'],
						'outbound_links_json' => $json_values['outbound_links_json'],
						'external_links_json' => $json_values['external_links_json'],
						'featured_image_json' => $json_values['featured_image_json'],
						'seo_json'            => $json_values['seo_json'],
						'last_sync'           => $now,
					);

						if ( ! self::upsert( $data ) ) {
							$failures[] = array( 'post_id' => (int) $post->ID, 'reason' => 'database' );
							continue;
						}
					$seen[] = (int) $post->ID;
					$signature_rows[ (int) $post->ID ] = self::signature_row_from_data( $data );
					++$retrieved;
				}

				++$paged;
			} while ( $paged <= (int) $query->max_num_pages );
		}

		$complete = ( $retrieved === $expected && empty( $failures ) );
		if ( $complete ) {
			$sweep = true;
			if ( ! empty( $seen ) ) {
				$sweep = $wpdb->query(
					$wpdb->prepare(
						"UPDATE %i SET status = 'removed', last_sync = %s WHERE post_id NOT IN (" . implode( ',', array_fill( 0, count( $seen ), '%d' ) ) . ')',
						array_merge( array( DB::table( 'corpus' ), $now ), $seen )
					)
				);
			} elseif ( 0 === $expected ) {
				$sweep = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'removed', last_sync = %s", DB::table( 'corpus' ), $now ) );
			}
			if ( false === $sweep ) {
				$failures[] = array( 'post_id' => 0, 'reason' => 'removed_sweep_database' );
				$complete   = false;
			}
		}

		$source_signature = '';
		if ( $complete ) {
			$source_signature = self::signature_hash( $signature_rows );
			if ( '' === $source_signature ) {
				$failures[] = array( 'post_id' => 0, 'reason' => 'source_signature' );
				$complete   = false;
			} else {
				$stored_signature = self::storage_signature();
				if ( '' === $stored_signature || ! hash_equals( $source_signature, $stored_signature ) ) {
					$failures[] = array( 'post_id' => 0, 'reason' => 'storage_signature_mismatch' );
					$complete = false;
				}
			}
		}

		$status = array(
			'expected'         => $expected,
			'retrieved'        => $retrieved,
			'failures'         => $failures,
			'complete'         => $complete,
			'in_progress'      => false,
			'synchronized'     => $now,
			'started_at'       => $now,
			'source_signature' => $complete ? $source_signature : '',
			'version'          => hash( 'sha256', $now . '|' . $retrieved . '|' . count( $failures ) . '|' . ( $complete ? '1' : '0' ) . '|' . $source_signature ),
		);
		if ( ! DB::write_state_option_verified( 'marr_corpus_status', $status ) ) {
			$status['failures'][] = array( 'post_id' => 0, 'reason' => 'status_finalize_database' );
			$status['complete'] = false;
			$status['in_progress'] = true;
			DB::event( 0, 'warning', 'corpus_status_finalize_failed', 'サイト全体の記事情報を更新した後に完了状態を保存できませんでした。次回の更新が正常に終わるまでは「最新ではない」として扱います。', $status );
			return $status;
		}
		DB::event( 0, $status['complete'] ? 'info' : 'warning', 'corpus_sync', sprintf( 'サイト全体の記事情報を更新: %d/%d件', $retrieved, $expected ), $status );

		return $status;
	}

	/** Keep source-read errors visible even if a later core/filter query succeeds. */
	private static function checked_sync_read( callable $reader ) {
		global $wpdb;
		$failed = false;
		$wpdb->last_error = '';
		$observe = static function ( $sql ) use ( $wpdb, &$failed ) {
			if ( '' !== $wpdb->last_error ) {
				$failed = true;
			}
			return $sql;
		};
		add_filter( 'query', $observe, PHP_INT_MIN );
		try {
			$value = $reader();
			$failed = $failed || '' !== $wpdb->last_error;
		} finally {
			remove_filter( 'query', $observe, PHP_INT_MIN );
		}
		return array( 'value' => $value, 'failed' => $failed );
	}

	private static function upsert( array $data ) {
		global $wpdb;
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i
			(post_id,post_type,status,url,canonical_url,slug,title,published_at,modified_at,content_hash,body_html,plain_text,summary,headings_json,categories_json,tags_json,outbound_links_json,external_links_json,featured_image_json,seo_json,last_sync)
			VALUES (%d,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)
			ON DUPLICATE KEY UPDATE
			post_type=VALUES(post_type),status=VALUES(status),url=VALUES(url),canonical_url=VALUES(canonical_url),slug=VALUES(slug),title=VALUES(title),published_at=VALUES(published_at),modified_at=VALUES(modified_at),content_hash=VALUES(content_hash),body_html=VALUES(body_html),plain_text=VALUES(plain_text),summary=VALUES(summary),headings_json=VALUES(headings_json),categories_json=VALUES(categories_json),tags_json=VALUES(tags_json),outbound_links_json=VALUES(outbound_links_json),external_links_json=VALUES(external_links_json),featured_image_json=VALUES(featured_image_json),seo_json=VALUES(seo_json),last_sync=VALUES(last_sync)",
				DB::table( 'corpus' ),
				$data['post_id'],
				$data['post_type'],
				$data['status'],
				$data['url'],
				$data['canonical_url'],
				$data['slug'],
				$data['title'],
				$data['published_at'],
				$data['modified_at'],
				$data['content_hash'],
				$data['body_html'],
				$data['plain_text'],
				$data['summary'],
				$data['headings_json'],
				$data['categories_json'],
				$data['tags_json'],
				$data['outbound_links_json'],
				$data['external_links_json'],
				$data['featured_image_json'],
				$data['seo_json'],
				$data['last_sync']
			)
		);
		return false !== $result;
	}

	public static function status() {
		$value = get_option( 'marr_corpus_status', array() );
		return is_array( $value ) ? $value : array();
	}

	public static function freshness() {
		global $wpdb;
		$status = self::status();
		$current_count = 0;
		$read_failed = false;
		foreach ( array( 'post', 'page' ) as $type ) {
			$count_read = self::checked_sync_read( static function () use ( $type ) {
				return wp_count_posts( $type );
			} );
			$count = $count_read['value'];
			if ( $count_read['failed'] || ! is_object( $count ) || ! isset( $count->publish ) || ! is_numeric( $count->publish ) || (int) $count->publish < 0 ) {
				wp_cache_delete( _count_posts_cache_key( $type ), 'counts' );
				$read_failed = true;
				break;
			}
			$current_count += (int) $count->publish;
		}
		$latest = '';
		if ( ! $read_failed ) {
			$latest_read = self::checked_sync_read( static function () use ( $wpdb ) {
				return $wpdb->get_var(
					"SELECT MAX(post_modified_gmt) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('post','page')"
				);
			} );
			$read_failed = $latest_read['failed'];
			if ( ! $read_failed ) {
				$latest = (string) $latest_read['value'];
			}
		}
		$synchronized = isset( $status['synchronized'] ) ? (string) $status['synchronized'] : '';
		$stored_signature = isset( $status['source_signature'] ) ? (string) $status['source_signature'] : '';
		$current_signature = $read_failed ? '' : self::source_signature();
		$db_signature = $current_signature !== '' ? self::storage_signature() : '';
		$signature_ok = $stored_signature !== ''
			&& $current_signature !== ''
			&& $db_signature !== ''
			&& hash_equals( $stored_signature, $current_signature )
			&& hash_equals( $stored_signature, $db_signature );
		$fresh = ! $read_failed
			&& empty( $status['in_progress'] )
			&& ! empty( $status['complete'] )
			&& isset( $status['expected'] )
			&& (int) $status['expected'] === $current_count
			&& $synchronized !== ''
			&& $signature_ok
			&& ( $latest === '' || $latest === '0000-00-00 00:00:00' || strtotime( $synchronized . ' UTC' ) >= strtotime( $latest . ' UTC' ) );
		return array(
			'fresh'               => $fresh,
			'current_count'       => $current_count,
			'latest_modified'     => $latest,
			'synchronized'        => $synchronized,
			'source_signature_ok' => $signature_ok,
			'storage_signature'   => $db_signature,
		);
	}

	/**
	 * Hash the corpus rows actually persisted in MARR. This must match both the
	 * live WordPress snapshot and the stored completion fingerprint; otherwise a
	 * partial/truncated database write must never be treated as fresh input.
	 */
	public static function storage_signature() {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT post_id,post_type,url,slug,title,published_at,modified_at,content_hash,categories_json,tags_json,featured_image_json,seo_json FROM %i WHERE status = 'publish' ORDER BY post_id ASC", DB::table( 'corpus' ) ),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
			return '';
		}
		$signature_rows = array();
		foreach ( $rows as $row ) {
			$post_id = (int) ( $row['post_id'] ?? 0 );
			if ( $post_id < 1 || isset( $signature_rows[ $post_id ] ) ) {
				return '';
			}
			$signature_rows[ $post_id ] = self::signature_row_from_data( $row );
		}
		return self::signature_hash( $signature_rows );
	}

	/**
	 * Hash the live public content inputs that feed the corpus. This deliberately
	 * includes terms and permalinks because those can change without advancing a
	 * post's modified timestamp. An empty string means the live snapshot could not
	 * be read completely and callers must fail closed.
	 */
	public static function source_signature() {
		$query_read = self::checked_sync_read(
			static function () {
				return new \WP_Query(
					array(
						'post_type'              => array( 'post', 'page' ),
						'post_status'            => 'publish',
						'posts_per_page'         => -1,
						'orderby'                => 'ID',
						'order'                  => 'ASC',
						'no_found_rows'          => true,
						'cache_results'          => false,
						'update_post_meta_cache' => false,
						'update_post_term_cache' => true,
					)
				);
			}
		);
		if ( $query_read['failed'] || ! ( $query_read['value'] instanceof \WP_Query ) ) {
			return '';
		}
		$query = $query_read['value'];
		$rows = array();
		foreach ( $query->posts as $post ) {
			$url = get_permalink( $post );
			if ( ! is_string( $url ) || '' === $url ) {
				return '';
			}
			$categories = wp_get_post_terms( $post->ID, array( 'category' ), array( 'fields' => 'names' ) );
			if ( is_wp_error( $categories ) ) {
				return '';
			}
			$categories = array_values( array_map( 'strval', $categories ) );
			sort( $categories, SORT_STRING );
			$tags = wp_get_post_terms( $post->ID, array( 'post_tag' ), array( 'fields' => 'names' ) );
			if ( is_wp_error( $tags ) ) {
				return '';
			}
			$tags = array_values( array_map( 'strval', $tags ) );
			sort( $tags, SORT_STRING );
			$seo_snapshot = class_exists( __NAMESPACE__ . '\\SEO' ) ? SEO::read_public_snapshot( (int) $post->ID ) : array();
			if ( is_wp_error( $seo_snapshot ) ) {
				if ( 'marr_seo_provider' !== $seo_snapshot->get_error_code() || 'none' !== SEO::provider() ) {
					return '';
				}
				foreach ( SEO::inventory() as $seo_provider ) {
					if ( ! empty( $seo_provider['active'] ) ) {
						return '';
					}
				}
				$seo_snapshot = array( 'provider' => 'none', 'error' => 'marr_seo_provider' );
			}
			$featured_snapshot = self::featured_image_snapshot( (int) $post->ID );
			$categories_json = wp_json_encode( $categories, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			$tags_json = wp_json_encode( $tags, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			$featured_image_json = wp_json_encode( $featured_snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			$seo_json = wp_json_encode( $seo_snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			if ( ! is_string( $categories_json ) || ! is_string( $tags_json ) || ! is_string( $featured_image_json ) || ! is_string( $seo_json ) ) {
				return '';
			}
			$rows[ (int) $post->ID ] = self::signature_row_from_data(
				array(
					'post_id'         => (int) $post->ID,
					'post_type'       => (string) $post->post_type,
					'url'             => $url,
					'slug'            => (string) $post->post_name,
					'title'           => (string) $post->post_title,
					'published_at'    => $post->post_date_gmt !== '0000-00-00 00:00:00' ? $post->post_date_gmt : null,
					'modified_at'     => $post->post_modified_gmt !== '0000-00-00 00:00:00' ? $post->post_modified_gmt : null,
					'content_hash'    => hash( 'sha256', (string) $post->post_content ),
					'categories_json' => $categories_json,
					'tags_json'       => $tags_json,
					'featured_image_json' => $featured_image_json,
					'seo_json'        => $seo_json,
				)
			);
		}
		return self::signature_hash( $rows );
	}

	private static function signature_row_from_data( array $data ) {
		return array(
			'post_id'         => (int) ( $data['post_id'] ?? 0 ),
			'post_type'       => (string) ( $data['post_type'] ?? '' ),
			'url'             => (string) ( $data['url'] ?? '' ),
			'slug'            => (string) ( $data['slug'] ?? '' ),
			'title'           => (string) ( $data['title'] ?? '' ),
			'published_at'    => (string) ( $data['published_at'] ?? '' ),
			'modified_at'     => (string) ( $data['modified_at'] ?? '' ),
			'content_hash'    => (string) ( $data['content_hash'] ?? '' ),
			'categories_json' => (string) ( $data['categories_json'] ?? '' ),
			'tags_json'       => (string) ( $data['tags_json'] ?? '' ),
			'featured_image_json' => (string) ( $data['featured_image_json'] ?? '' ),
			'seo_json'        => (string) ( $data['seo_json'] ?? '' ),
		);
	}

	private static function signature_hash( array $rows ) {
		ksort( $rows, SORT_NUMERIC );
		$encoded = wp_json_encode( array_values( $rows ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return is_string( $encoded ) && '' !== $encoded ? hash( 'sha256', $encoded ) : '';
	}

	public static function record( $post_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE post_id = %d', DB::table( 'corpus' ), (int) $post_id ), ARRAY_A );
	}

	public static function active_records( $post_type = null ) {
		global $wpdb;

		if ( $post_type ) {
			return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status = 'publish' AND post_type = %s ORDER BY post_id ASC", DB::table( 'corpus' ), $post_type ), ARRAY_A );
		}

		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status = 'publish' ORDER BY post_id ASC", DB::table( 'corpus' ) ), ARRAY_A );
	}

	public static function compact_map_checked() {
		$records = self::active_records();
		if ( ! is_array( $records ) || empty( $records ) ) {
			return new \WP_Error( 'marr_corpus_map_unreadable', '公開中の記事情報を読み取れないため、情報が空の状態では原稿作成へ進みません。' );
		}
		$map = array();
		foreach ( $records as $row ) {
			$map[] = array(
				'id'         => (int) $row['post_id'],
				'type'       => $row['post_type'],
				'title'      => $row['title'],
				'url'        => $row['url'],
				'categories' => json_decode( (string) $row['categories_json'], true ),
				'summary'    => self::mb_substr( (string) $row['summary'], 0, 80 ),
			);
		}
		return $map;
	}

	public static function compact_map() {
		$checked = self::compact_map_checked();
		return is_wp_error( $checked ) ? array() : $checked;
	}


	public static function overlap_records( $target_id, $limit = 6 ) {
		$target = self::record( $target_id );
		if ( ! $target ) {
			return array();
		}

		$needle = self::ngrams( $target['title'] . ' ' . self::mb_substr( $target['plain_text'], 0, 2500 ) );
		$scored = array();
		foreach ( self::active_records() as $row ) {
			if ( (int) $row['post_id'] === (int) $target_id ) {
				continue;
			}
			$grams = self::ngrams( $row['title'] . ' ' . self::mb_substr( $row['plain_text'], 0, 1200 ) );
			$both  = count( array_intersect_key( $needle, $grams ) );
			$all   = max( 1, count( $needle + $grams ) );
			$score = $both / $all;
			if ( $score > 0 ) {
				$row['_overlap_score'] = round( $score, 5 );
				$scored[]              = $row;
			}
		}

		usort(
			$scored,
			static function ( $a, $b ) {
				return $a['_overlap_score'] < $b['_overlap_score'] ? 1 : -1;
			}
		);
		return array_slice( $scored, 0, (int) $limit );
	}

	/**
	 * Structured corpus snapshot for a human-supplied new-article title. Every
	 * public item is represented in the manifest; only the most relevant bodies
	 * are copied into the LLM context because the full bodies remain in marr_corpus.
	 */
	public static function snapshot_for_new_title( $title, $body_limit = 12 ) {
		$title = trim( wp_strip_all_tags( (string) $title ) );
		$records = self::active_records();
		$ranked = array();
		$manifest = array();
		foreach ( is_array( $records ) ? $records : array() as $row ) {
			// Rank every public item locally against a wider body window before only
			// the top bodies enter the model context. This preserves whole-site
			// duplicate/cannibalization recall without sending every full article.
			$chunks = self::evidence_chunks( $title, (string) $row['plain_text'], 256, 3 );
			if ( is_wp_error( $chunks ) ) { return $chunks; }
			$score = max( self::new_title_similarity( $title, (string) $row['title'], '' ), empty( $chunks ) ? 0.0 : (float) $chunks[0]['relevance'] * 0.5 );
			$item = array(
				'post_id' => (int) $row['post_id'],
				'post_type' => (string) $row['post_type'],
				'title' => (string) $row['title'],
				'url' => (string) $row['url'],
				'canonical_url' => (string) $row['canonical_url'],
				'slug' => (string) $row['slug'],
				'published_at' => (string) $row['published_at'],
				'modified_at' => (string) $row['modified_at'],
				'content_hash' => (string) $row['content_hash'],
				'plain_text_sha256' => hash( 'sha256', (string) $row['plain_text'] ),
				'plain_text_bytes' => strlen( (string) $row['plain_text'] ),
				'headings' => json_decode( (string) $row['headings_json'], true ),
				'categories' => json_decode( (string) $row['categories_json'], true ),
				'tags' => json_decode( (string) $row['tags_json'], true ),
				'internal_links' => json_decode( (string) $row['outbound_links_json'], true ),
				'external_links' => json_decode( (string) $row['external_links_json'], true ),
				'featured_image' => json_decode( (string) $row['featured_image_json'], true ),
				'seo' => json_decode( (string) $row['seo_json'], true ),
				'summary' => (string) $row['summary'],
				'relevance' => round( $score, 5 ),
			);
			$manifest[] = $item;
			$ranked[] = array( 'row' => $row, 'item' => $item, 'score' => $score, 'evidence_chunks' => $chunks );
		}
		usort(
			$ranked,
			static function ( $a, $b ) {
				if ( abs( (float) $a['score'] - (float) $b['score'] ) < 0.000001 ) {
					return (int) $a['row']['post_id'] <=> (int) $b['row']['post_id'];
				}
				return (float) $a['score'] < (float) $b['score'] ? 1 : -1;
			}
		);
		$relevant = array();
		foreach ( array_slice( $ranked, 0, max( 1, min( 20, (int) $body_limit ) ) ) as $entry ) {
			$item = $entry['item'];
			$item['body'] = self::mb_substr( (string) $entry['row']['plain_text'], 0, 7000 );
			$item['evidence_chunks'] = $entry['evidence_chunks'];
			$relevant[] = $item;
		}
		$editorial_profile = Site_Editorial_Profile::build( 0, 8 );
		if ( is_wp_error( $editorial_profile ) ) {
			return $editorial_profile;
		}
		$editorial_understanding = class_exists( __NAMESPACE__ . '\\Editorial_Understanding' ) ? Editorial_Understanding::build_from_profile( $editorial_profile ) : array();
		$status = self::status();
		return array(
			'input_title' => $title,
			'captured_at' => DB::now_mysql(),
			'corpus_version' => (string) ( $status['version'] ?? '' ),
			'source_signature' => (string) ( $status['source_signature'] ?? '' ),
			'public_count' => count( $manifest ),
			'manifest' => $manifest,
			'relevant_full_texts' => $relevant,
			'evidence_selection' => array( 'policy'=>'full-body-lexical-windows-v1', 'full_body_scanned_count'=>count($manifest), 'query_sha256'=>hash('sha256',$title) ),
			'editorial_profile' => $editorial_profile,
			'editorial_understanding' => $editorial_understanding,
		);
	}

	/** Exact bounded excerpts selected by scanning every character of the saved full text.
	 * This is lexical evidence selection, not a semantic completeness assertion.
	 * Full text remains in the corpus/source artifact; offsets are UTF-8 bytes.
	 */
	public static function evidence_chunks( $query, $text, $span = 256, $limit = 3 ) {
		if ( ! is_string( $text ) || 1 !== preg_match( '//u', $text ) || ! is_int( $span ) || $span < 96 || $span > 512 || ! is_int( $limit ) || $limit < 1 || $limit > 8 ) { return new \WP_Error( 'marr_evidence_chunk_input', '資料全文のUTF-8形式と選択範囲を確認できません。' ); }
		$terms = array(); $normalized_query = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $query, 'UTF-8' ) : strtolower( (string) $query );
		preg_match_all( '/[\p{L}\p{N}]+/u', $normalized_query, $matches );
		foreach ( array_slice( $matches[0], 0, 64 ) as $word ) {
			if ( preg_match( '/^[a-z0-9]+$/iD', $word ) ) { if ( strlen( $word ) > 2 ) { $terms[ $word ] = true; } }
			else { $letters = preg_split( '//u', $word, -1, PREG_SPLIT_NO_EMPTY ); for ( $j=0; $j<count($letters)-1 && count($terms)<96; ++$j ) { $terms[ $letters[$j].$letters[$j+1] ] = true; } }
		}
		$characters = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY ); $length = count( $characters ); $step = $span - 32; $offset = 0; $candidates = array(); $full_hash = hash( 'sha256', $text );
		for ( $i=0; $i<$length; $i+=$step ) {
			$part = implode( '', array_slice( $characters, $i, $span ) ); $lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( $part, 'UTF-8' ) : strtolower( $part ); $hits = 0;
			foreach ( $terms as $term=>$unused ) { if ( false !== strpos( $lower, (string) $term ) ) { ++$hits; } }
			if ( $hits > 0 ) {
				$first=null;foreach($terms as$term=>$unused){if(1===preg_match('/'.preg_quote((string)$term,'/').'/iu',$part,$match,PREG_OFFSET_CAPTURE)){$at=$match[0][1];if(null===$first||$at<$first){$first=$at;}}}
				$prefix_characters=count(preg_split('//u',substr($part,0,(int)$first),-1,PREG_SPLIT_NO_EMPTY));$anchor=max(0,$i+$prefix_characters-(int)floor($span/4));$selected=implode('',array_slice($characters,$anchor,$span));$begin=strlen(implode('',array_slice($characters,0,$anchor)));$selected_lower=function_exists('mb_strtolower')?mb_strtolower($selected,'UTF-8'):strtolower($selected);$selected_hits=0;foreach($terms as$term=>$unused){if(false!==strpos($selected_lower,(string)$term)){++$selected_hits;}}
				$candidates[] = array( 'text'=>$selected, 'start_byte'=>$begin, 'end_byte'=>$begin+strlen($selected), 'text_sha256'=>hash('sha256',$selected), 'full_text_sha256'=>$full_hash, 'source_text_bytes'=>strlen($text), 'relevance'=>$selected_hits/max(1,count($terms)), 'selection_basis'=>'lexical_query_terms_in_full_text_anchor_window' );
			}
			$offset += strlen( implode( '', array_slice( $characters, $i, $step ) ) );
			if ( $i+$span >= $length ) { break; }
		}
		if ( empty( $candidates ) && $length > 0 ) {
			// A source may use different language/terminology. Preserve transparent samples,
			// rather than treating no lexical match as no evidence or dropping the source.
			foreach ( array_unique( array( 0, max(0,(int)floor(($length-$span)/2)), max(0,$length-$span) ) ) as $start ) {
				$part = implode('',array_slice($characters,$start,$span)); $begin = strlen(implode('',array_slice($characters,0,$start)));
				$candidates[] = array( 'text'=>$part,'start_byte'=>$begin,'end_byte'=>$begin+strlen($part),'text_sha256'=>hash('sha256',$part),'full_text_sha256'=>$full_hash,'source_text_bytes'=>strlen($text),'relevance'=>0.0,'selection_basis'=>'begin_middle_end_sample_no_literal_match' );
			}
		}
		usort( $candidates, static function($a,$b){ return $a['relevance']===$b['relevance'] ? $a['start_byte']<=>$b['start_byte'] : ($a['relevance']>$b['relevance']?-1:1); } );
		$chosen = array(); foreach($candidates as$candidate){$overlap=false;foreach($chosen as$existing){if(max($candidate['start_byte'],$existing['start_byte'])<min($candidate['end_byte'],$existing['end_byte'])){$overlap=true;break;}}if(!$overlap){$chosen[]=$candidate;if(count($chosen)>=$limit){break;}}}
		return $chosen;
	}

	/**
	 * Conservative score for search intents that should normally be absorbed by
	 * a comprehensive existing article instead of split into a new URL.
	 *
	 * Only low-risk editorial intents (how-to/definition/psychology) qualify.
	 * Price, reputation, comparison and legal intent deliberately remain eligible
	 * for independent-URL review even when the core topic is shared.
	 */
	public static function existing_intent_absorption_score( $needle, $title, $summary = '' ) {
		$needle = trim( wp_strip_all_tags( (string) $needle ) );
		$title  = trim( wp_strip_all_tags( (string) $title ) );
		if ( '' === $needle || '' === $title ) {
			return 0.0;
		}

		$intent_groups = self::similarity_intent_groups();
		$intents = self::similarity_intent_signature( $needle );
		if ( empty( $intents ) ) {
			return 0.0;
		}
		$absorbable = array( 'howto', 'definition', 'psychology' );
		foreach ( $intents as $intent ) {
			if ( ! in_array( $intent, $absorbable, true ) ) {
				return 0.0;
			}
		}

		$topic = self::similarity_topic_core( $needle, $intent_groups );
		$topic_norm = self::normalize_for_similarity( self::canonicalize_similarity_concepts( $topic ) );
		if ( '' === $topic_norm || self::similarity_topic_is_too_broad( $topic_norm ) ) {
			return 0.0;
		}

		$title_norm = self::normalize_for_similarity( self::canonicalize_similarity_concepts( $title ) );
		if ( '' === $title_norm || false === strpos( $title_norm, $topic_norm ) ) {
			return 0.0;
		}

		$surface_intents = self::similarity_intent_signature( $title . ' ' . (string) $summary );
		$surface_covers = empty( array_diff( $intents, $surface_intents ) );
		return $surface_covers ? 0.82 : 0.74;
	}

	public static function new_title_similarity( $needle, $title, $summary = '' ) {
		$needle_norm = self::normalize_for_similarity( $needle );
		$title_norm  = self::normalize_for_similarity( $title );
		if ( '' === $needle_norm || '' === $title_norm ) {
			return 0.0;
		}
		if ( hash_equals( $needle_norm, $title_norm ) ) {
			return 1.0;
		}
		$needle_grams = self::ngrams( $needle_norm );
		$title_grams  = self::ngrams( $title_norm );
		$intersection = count( array_intersect_key( $needle_grams, $title_grams ) );
		$union        = max( 1, count( $needle_grams + $title_grams ) );
		$title_score  = $intersection / $union;
		$summary_norm = self::normalize_for_similarity( self::mb_substr( (string) $summary, 0, 700 ) );
		$summary_grams = self::ngrams( $summary_norm );
		$summary_hit  = count( array_intersect_key( $needle_grams, $summary_grams ) ) / max( 1, count( $needle_grams ) );
		$contains = false !== strpos( $title_norm, $needle_norm ) || false !== strpos( $needle_norm, $title_norm );
		$base = min( 1.0, ( $title_score * 0.78 ) + ( $summary_hit * 0.17 ) + ( $contains ? 0.05 : 0.0 ) );
		return max( $base, self::existing_intent_absorption_score( $needle, $title, $summary ) );
	}

	public static function normalize_text( $content ) {
		$content = preg_replace( '/<!--.*?-->/s', ' ', (string) $content );
		$content = strip_shortcodes( $content );
		$content = html_entity_decode( wp_strip_all_tags( $content, true ), ENT_QUOTES, 'UTF-8' );
		$content = preg_replace( '/[\p{Z}\s]+/u', ' ', $content );
		return trim( (string) $content );
	}

	public static function content_hash_for_post( $post_id ) {
		$post = get_post( (int) $post_id );
		return $post ? hash( 'sha256', (string) $post->post_content ) : '';
	}

	private static function extract_internal_links( $content ) {
		$links = array();
		$html  = (string) $content;

		// Keep absolute internal URLs even when legacy content stores them outside
		// href attributes. The current WordPress host remains authoritative; do not
		// hard-code the site that originally produced this plugin.
		if ( preg_match_all( '~https?://[^\s"\'<>\)]+~iu', $html, $matches ) ) {
			foreach ( $matches[0] as $url ) {
				$normalized = self::normalize_internal_url( html_entity_decode( $url, ENT_QUOTES, 'UTF-8' ) );
				if ( $normalized !== '' ) {
					$links[] = $normalized;
				}
			}
		}

		// WordPress content may also contain relative or protocol-relative hrefs.
		if ( preg_match_all( '/\bhref\s*=\s*(["\'])(.*?)\1/isu', $html, $hrefs, PREG_SET_ORDER ) ) {
			foreach ( $hrefs as $match ) {
				$normalized = self::normalize_internal_url( html_entity_decode( (string) $match[2], ENT_QUOTES, 'UTF-8' ) );
				if ( $normalized !== '' ) {
					$links[] = $normalized;
				}
			}
		}

		return array_values( array_unique( array_filter( $links ) ) );
	}

	private static function extract_external_links( $content ) {
		$links = array();
		if ( preg_match_all( '/\bhref\s*=\s*(["\'])(.*?)\1/isu', (string) $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$url = esc_url_raw( html_entity_decode( (string) $match[2], ENT_QUOTES, 'UTF-8' ) );
				$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
				if ( $url !== '' && $host !== '' && ! Settings::host_matches_site( $host, true ) ) {
					$links[] = $url;
				}
			}
		}
		return array_values( array_unique( $links ) );
	}

	private static function extract_headings( $content ) {
		$headings = array();
		if ( preg_match_all( '~<h([2-4])\b[^>]*>(.*?)</h\1>~isu', (string) $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$text = trim( html_entity_decode( wp_strip_all_tags( (string) $match[2] ), ENT_QUOTES, 'UTF-8' ) );
				if ( '' !== $text ) {
					$headings[] = array( 'level' => (int) $match[1], 'text' => $text );
				}
			}
		}
		return $headings;
	}

	private static function featured_image_snapshot( $post_id ) {
		$media_id = (int) get_post_thumbnail_id( (int) $post_id );
		if ( $media_id < 1 ) {
			return array( 'id' => 0, 'url' => '', 'alt' => '' );
		}
		$url = wp_get_attachment_image_url( $media_id, 'full' );
		return array(
			'id' => $media_id,
			'url' => is_string( $url ) ? $url : '',
			'alt' => (string) get_post_meta( $media_id, '_wp_attachment_image_alt', true ),
		);
	}

	private static function similarity_intent_groups() {
		return array(
			'howto'      => array( '対処法', '対処', '対策', '対応', '方法', 'やり方', '手順', '断り方', '伝え方', '切り返し', '辞め方', 'やめ方', '解決' ),
			'psychology' => array( '心理学', '心理', '理由', 'なぜ', '原因', '特徴', '心境' ),
			'legal'      => array( '違法', '法律', '民法', '労働基準法', '弁護士', '法的' ),
			'price'      => array( '料金', '価格', '費用', '値段', 'いくら' ),
			'reputation' => array( '口コミ', '評判', 'レビュー', '体験談' ),
			'definition' => array( 'とは', '意味', '定義' ),
			'comparison' => array( '比較', '違い', 'どっち', 'おすすめ' ),
		);
	}

	private static function similarity_intent_signature( $text ) {
		$text = (string) $text;
		$text = str_ireplace( array( 'システマティックレビュー', 'systematic review', '研究レビュー', '文献レビュー', 'レビュー論文', 'こちらもおすすめ', 'あわせて読みたい' ), '', $text );
		$hits = array();
		foreach ( self::similarity_intent_groups() as $group => $words ) {
			foreach ( $words as $word ) {
				if ( false !== ( function_exists( 'mb_stripos' ) ? mb_stripos( $text, $word, 0, 'UTF-8' ) : stripos( $text, $word ) ) ) {
					$hits[] = $group;
					break;
				}
			}
		}
		return array_values( array_unique( $hits ) );
	}

	private static function similarity_topic_core( $text, array $groups ) {
		$words = array();
		foreach ( $groups as $items ) {
			foreach ( $items as $word ) {
				$words[] = (string) $word;
			}
		}
		usort( $words, static function ( $a, $b ) { $bl = function_exists( 'mb_strlen' ) ? mb_strlen( $b, 'UTF-8' ) : strlen( $b ); $al = function_exists( 'mb_strlen' ) ? mb_strlen( $a, 'UTF-8' ) : strlen( $a ); return $bl <=> $al; } );
		return trim( str_ireplace( array_values( array_unique( $words ) ), ' ', (string) $text ) );
	}

	private static function canonicalize_similarity_concepts( $text ) {
		$aliases = function_exists( 'apply_filters' ) ? apply_filters( 'marr_similarity_concept_aliases', array() ) : array();
		if ( ! is_array( $aliases ) || empty( $aliases ) ) {
			return (string) $text;
		}
		return str_ireplace( array_keys( $aliases ), array_values( $aliases ), (string) $text );
	}

	private static function similarity_topic_is_too_broad( $topic_norm ) {
		$topic_norm = (string) $topic_norm;
		if ( '' === $topic_norm ) {
			return true;
		}
		$broad_default = array( '人','方法','理由','特徴','意味','仕事','健康','生活','person','people','method','reason','guide','health','life','work' );
		$broad = function_exists( 'apply_filters' ) ? apply_filters( 'marr_similarity_broad_terms', $broad_default ) : $broad_default;
		$broad = array_map( array( __CLASS__, 'normalize_for_similarity' ), is_array( $broad ) ? $broad : array() );
		if ( in_array( $topic_norm, $broad, true ) ) {
			return true;
		}
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $topic_norm, 'UTF-8' ) : strlen( $topic_norm );
		return $length < 3;
	}

	private static function normalize_for_similarity( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );
		$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
		return preg_replace( '/[^\p{L}\p{N}]+/u', '', $text );
	}

	private static function normalize_internal_url( $url ) {
		$url = trim( (string) $url );
		if ( $url === '' || $url[0] === '#' || preg_match( '~^(?:mailto|tel|javascript|data):~i', $url ) ) {
			return '';
		}
		if ( 0 === strpos( $url, '//' ) ) {
			$url = 'https:' . $url;
		} elseif ( 0 === strpos( $url, '/' ) ) {
			$url = home_url( $url );
		}
		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		$host = preg_replace( '/^www\./i', '', $host );
		if ( ! Settings::host_matches_site( $host, true ) ) {
			return '';
		}
		$path = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
		$path = '/' . ltrim( $path, '/' );
		return esc_url_raw( home_url( $path ) );
	}

	private static function ngrams( $text ) {
		$text  = preg_replace( '/[\p{P}\p{Z}\s]+/u', '', mb_strtolower( (string) $text, 'UTF-8' ) );
		$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$out   = array();
		$count = min( count( $chars ), 3500 );
		for ( $i = 0; $i < $count - 1; ++$i ) {
			$out[ $chars[ $i ] . $chars[ $i + 1 ] ] = 1;
		}
		return $out;
	}

	private static function mb_substr( $text, $start, $length ) {
		return function_exists( 'mb_substr' ) ? mb_substr( (string) $text, $start, $length, 'UTF-8' ) : substr( (string) $text, $start, $length );
	}
}
