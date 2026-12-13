<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Yoast {
	private static $copy_writer_state = null;

	public static function duplicate_post_version() {
		return defined( 'DUPLICATE_POST_CURRENT_VERSION' ) ? (string) DUPLICATE_POST_CURRENT_VERSION : (string) get_option( 'duplicate_post_version', '' );
	}

	public static function rewrite_api_class() {
		return '\\Yoast\\WP\\Duplicate_Post\\Post_Duplicator';
	}

	public static function rewrite_api_available() {
		$class = self::rewrite_api_class();
		return class_exists( $class ) && method_exists( $class, 'create_duplicate_for_rewrite_and_republish' );
	}

	public static function is_rewrite_copy( $draft_id, $source_id = 0 ) {
		$draft = get_post( (int) $draft_id );
		if ( ! $draft || 'draft' !== (string) $draft->post_status ) {
			return false;
		}
		// 0.4.7+: MARR owns its work-copy format. Legacy Yoast Rewrite & Republish
		// copies remain readable for upgrade compatibility, but are no longer required.
		if ( 1 === (int) get_post_meta( $draft->ID, '_marr_native_work_copy', true ) ) {
			$original = (int) get_post_meta( $draft->ID, '_marr_source_post_id', true );
			return $source_id > 0 ? $original === (int) $source_id : $original > 0;
		}
		if ( 1 !== (int) get_post_meta( $draft->ID, '_dp_is_rewrite_republish_copy', true ) ) {
			return false;
		}
		$original = (int) get_post_meta( $draft->ID, '_dp_original', true );
		return $source_id > 0 ? $original === (int) $source_id : $original > 0;
	}

	public static function is_owned_copy( $draft_id, $source_id ) {
		return self::is_rewrite_copy( $draft_id, $source_id )
			&& (int) get_post_meta( (int) $draft_id, '_marr_owned', true ) === 1
			&& (int) get_post_meta( (int) $draft_id, '_marr_source_post_id', true ) === (int) $source_id;
	}

	public static function is_owned_copy_for_run( $draft_id, $source_id, $run_id ) {
		return (int) $run_id > 0
			&& self::is_owned_copy( $draft_id, $source_id )
			&& (int) get_post_meta( (int) $draft_id, '_marr_run_id', true ) === (int) $run_id;
	}

	public static function active_copy_id( $source_id ) {
		$source_id = (int) $source_id;
		if ( $source_id < 1 ) { return 0; }
		$native = (int) get_post_meta( $source_id, '_marr_active_work_copy', true );
		if ( $native > 0 ) {
			$draft = get_post( $native );
			if ( $draft && 'draft' === (string) $draft->post_status && self::is_owned_copy( $native, $source_id ) ) {
				return $native;
			}
		}
		$legacy = (int) get_post_meta( $source_id, '_dp_has_rewrite_republish_copy', true );
		if ( $legacy > 0 ) {
			$draft = get_post( $legacy );
			if ( $draft && 'draft' === (string) $draft->post_status ) { return $legacy; }
		}
		return 0;
	}

	public static function source_has_active_copy( $source_id ) {
		return self::active_copy_id( $source_id ) > 0;
	}

	public static function source_points_to_copy( $source_id, $draft_id ) {
		$source_id = (int) $source_id;
		$draft_id  = (int) $draft_id;
		if ( $source_id < 1 || $draft_id < 1 ) {
			return false;
		}
		if ( (int) get_post_meta( $source_id, '_marr_active_work_copy', true ) === $draft_id ) {
			return true;
		}
		return (int) get_post_meta( $source_id, '_dp_has_rewrite_republish_copy', true ) === $draft_id;
	}

	public static function internal_meta_keys() {
		return array(
			'_marr_native_work_copy',
			'_marr_owned',
			'_marr_source_post_id',
			'_marr_run_id',
			'_marr_created_at_gmt',
			'_marr_adopted_at_gmt',
			'_marr_baseline_draft_hash',
			'_marr_last_generated_hash',
			'_marr_source_hash',
			'_marr_output_hash',
			'_marr_meta_description',
			'_marr_block_validation',
			'_marr_replace_attempt',
		);
	}

	public static function adopt_existing( $source_id ) {
		$source = get_post( (int) $source_id );
		if ( ! $source || $source->post_status !== 'publish' ) {
			return new \WP_Error( 'marr_adopt_source', '公開中の元記事を確認できません。' );
		}
		if ( ! current_user_can( 'edit_post', (int) $source->ID ) ) {
			return new \WP_Error( 'marr_adopt_edit_permission', __( '元記事と作業コピーの両方を編集する権限が必要です。記事の編集権限を持つ管理者に確認してください。', 'editorial-task-advisor' ) );
		}
		$draft_id = (int) get_post_meta( $source->ID, '_dp_has_rewrite_republish_copy', true );
		$draft    = get_post( $draft_id );
		if ( ! $draft || $draft->post_status !== 'draft' || ! self::is_rewrite_copy( $draft_id, $source->ID ) ) {
			return new \WP_Error( 'marr_adopt_copy', '有効な「書き換え＆再公開」下書きがありません。' );
		}
		if ( ! current_user_can( 'edit_post', $draft_id ) ) {
			return new \WP_Error( 'marr_adopt_edit_permission', __( '元記事と作業コピーの両方を編集する権限が必要です。記事の編集権限を持つ管理者に確認してください。', 'editorial-task-advisor' ) );
		}
		$existing_run = (int) get_post_meta( $draft_id, '_marr_run_id', true );
		if ( $existing_run > 0 ) {
			return new \WP_Error( 'marr_adopt_active_run', 'この作業コピーはすでにAIリライト実行IDに紐づいているため、引き継ぎ操作で実行IDを解除しません。進行中・停止中の実行を先に解決してください。' );
		}
		$existing_owned  = (int) get_post_meta( $draft_id, '_marr_owned', true );
		$existing_source = (int) get_post_meta( $draft_id, '_marr_source_post_id', true );
		if ( ( $existing_owned !== 0 || $existing_source !== 0 )
			&& ( $existing_owned !== 1 || $existing_source !== (int) $source->ID ) ) {
			return new \WP_Error( 'marr_adopt_partial_ownership', '作業コピーに不整合なAI編集部の作業コピー所有情報が残っているため、自動修復や上書きをせず停止します。' );
		}

		$author_synced = self::sync_source_author( $draft_id, $source );
		if ( is_wp_error( $author_synced ) ) {
			return $author_synced;
		}
		$baseline_hash = hash( 'sha256', $draft->post_content );
		$adopted_at = (string) get_post_meta( $draft_id, '_marr_adopted_at_gmt', true );
		if ( $adopted_at === '' ) {
			$adopted_at = DB::now_mysql();
		}
		update_post_meta( $draft_id, '_marr_owned', 1 );
		update_post_meta( $draft_id, '_marr_source_post_id', $source->ID );
		delete_post_meta( $draft_id, '_marr_run_id' );
		update_post_meta( $draft_id, '_marr_adopted_at_gmt', $adopted_at );
		update_post_meta( $draft_id, '_marr_baseline_draft_hash', $baseline_hash );

		if ( ! self::is_owned_copy( $draft_id, $source->ID )
			|| metadata_exists( 'post', $draft_id, '_marr_run_id' )
			|| (string) get_post_meta( $draft_id, '_marr_adopted_at_gmt', true ) !== $adopted_at
			|| ! hash_equals( $baseline_hash, (string) get_post_meta( $draft_id, '_marr_baseline_draft_hash', true ) ) ) {
			return new \WP_Error( 'marr_adopt_meta_readback', '作業コピーの所有情報・実行ID解除・基準ハッシュを保存して読み戻し確認できないため、引き継ぎ完了とは扱いません。' );
		}
		DB::event( 0, 'info', 'copy_adopted', '既存の作業コピーを引き継ぎました。', array( 'source_id' => $source->ID, 'draft_id' => $draft_id ) );
		return $draft_id;
	}

	/** Read-only selection shared with the writer: native draft, eligible legacy copy, or creation. */
	public static function copy_write_target_id( $source_id ) {
		$targets = self::copy_write_targets( (int) $source_id );
		return is_wp_error( $targets ) ? $targets : (int) $targets['candidate_id'];
	}

	private static function copy_write_targets( $source_id ) {
		global $wpdb;
		$db = new \MARR\Rebuild\Database\Connection( $wpdb );
		$meta = self::copy_metadata_checked( (int) $source_id, $db );
		if ( is_wp_error( $meta ) ) { return $meta; }
		$native = (int) ( $meta['_marr_active_work_copy'] ?? 0 );
		$legacy = (int) ( $meta['_dp_has_rewrite_republish_copy'] ?? 0 );
		$targets = array( 'native_id' => $native, 'native_is_draft' => false, 'legacy_id' => $legacy, 'legacy_eligible' => false, 'candidate_id' => 0 );
		if ( $native > 0 ) {
			$post = $db->get_row( $db->prepare( 'SELECT ID,post_status FROM %i WHERE ID=%d', $wpdb->posts, $native ), ARRAY_A );
			if ( is_array( $post ) && 'draft' === (string) $post['post_status'] ) {
				$targets['native_is_draft'] = true;
				$targets['candidate_id'] = $native;
				return $targets;
			}
		}
		if ( $legacy > 0 ) {
			$post = $db->get_row( $db->prepare( 'SELECT ID,post_status FROM %i WHERE ID=%d', $wpdb->posts, $legacy ), ARRAY_A );
			if ( is_array( $post ) && 'draft' === (string) $post['post_status'] ) {
				$copy = self::copy_metadata_checked( $legacy, $db );
				if ( is_wp_error( $copy ) ) { return $copy; }
				$matches = 1 === (int) ( $copy['_marr_native_work_copy'] ?? 0 )
					? (int) ( $copy['_marr_source_post_id'] ?? 0 ) === (int) $source_id
					: 1 === (int) ( $copy['_dp_is_rewrite_republish_copy'] ?? 0 ) && (int) ( $copy['_dp_original'] ?? 0 ) === (int) $source_id;
				$targets['legacy_eligible'] = $matches && 1 === (int) ( $copy['_marr_owned'] ?? 0 ) && (int) ( $copy['_marr_source_post_id'] ?? 0 ) === (int) $source_id;
				if ( $targets['legacy_eligible'] ) { $targets['candidate_id'] = $legacy; }
			}
		}
		return $targets;
	}

	/** Read failures propagate; absent keys are distinct from malformed stored pointers. */
	private static function copy_metadata_checked( $post_id, \MARR\Rebuild\Database\Connection $db ) {
		global $wpdb;
		$rows = $db->get_results( $db->prepare( 'SELECT meta_key,meta_value FROM %i WHERE post_id=%d AND meta_key IN (%s,%s,%s,%s,%s,%s,%s) ORDER BY meta_id ASC', $wpdb->postmeta, (int) $post_id, '_marr_active_work_copy', '_dp_has_rewrite_republish_copy', '_marr_native_work_copy', '_marr_source_post_id', '_dp_is_rewrite_republish_copy', '_dp_original', '_marr_owned' ), ARRAY_A );
		$meta = array();
		foreach ( $rows as $row ) {
			$key = (string) $row['meta_key'];
			if ( array_key_exists( $key, $meta ) ) { continue; }
			$raw = (string) $row['meta_value'];
			$value = maybe_unserialize( $raw );
			$invalid_serialized = is_serialized( $raw ) && false === $value && 'b:0;' !== trim( $raw );
			$numeric = is_scalar( $value ) && ( '' === (string) $value || preg_match( '/\A[0-9]+\z/D', (string) $value ) );
			$digits = $numeric ? ltrim( (string) $value, '0' ) : '';
			$maximum = (string) PHP_INT_MAX;
			if ( $invalid_serialized || ! $numeric || strlen( $digits ) > strlen( $maximum ) || ( strlen( $digits ) === strlen( $maximum ) && strcmp( $digits, $maximum ) > 0 ) ) {
				return new \WP_Error( 'marr_copy_target_unreadable', __( '作業コピーの参照情報を安全に確認できません。新しい処理を開始せず、記事と履歴の保存状態を確認してください。', 'editorial-task-advisor' ) );
			}
			$meta[ $key ] = $value;
		}
		return $meta;
	}

	/** Only this method's newly inserted copy may establish a fresh baseline. */
	private static function created_copy_baseline_hash( $draft_id, $source ) {
		$draft = get_post( (int) $draft_id );
		if ( ! $source instanceof \WP_Post || ! $draft instanceof \WP_Post
			|| (int) $draft_id < 1 || (int) $draft_id === (int) $source->ID || (int) $draft->ID !== (int) $draft_id
			|| 'publish' !== (string) $source->post_status || 'draft' !== (string) $draft->post_status
			|| (string) $draft->post_type !== (string) $source->post_type
			|| (string) $draft->post_title !== (string) $source->post_title
			|| (int) $draft->post_author !== (int) $source->post_author ) {
			return new \WP_Error( 'marr_copy_initial_readback', '初回作業コピーの保存結果を確認できないため、処理を停止しました。', array( 'created_draft_id'=>(int) $draft_id, 'do_not_retry'=>true ) );
		}
		$before = (string) $source->post_content;
		$after = (string) $draft->post_content;
		$equivalent = hash_equals( $before, $after );
		if ( ! $equivalent && is_callable( array( Article_Presentation::class, 'style_equivalence_key' ) ) ) {
			$equivalent = hash_equals( hash( 'sha256', Article_Presentation::style_equivalence_key( $before ) ), hash( 'sha256', Article_Presentation::style_equivalence_key( $after ) ) );
		}
		if ( ! $equivalent ) {
			return new \WP_Error( 'marr_copy_initial_content_changed', '初回作業コピーの保存後の本文が、許可した表記正規化の範囲を超えて変わっているため、処理を停止しました。', array( 'created_draft_id'=>(int) $draft_id, 'do_not_retry'=>true ) );
		}
		return hash( 'sha256', $after );
	}

	public static function create_or_get_copy( $source_id, $run_id ) {
		$source = get_post( (int) $source_id );
		$run_id = (int) $run_id;
		if ( ! $source || 'publish' !== (string) $source->post_status || $run_id <= 0 ) {
			return new \WP_Error( 'marr_copy_source', '元記事または実行IDを確認できません。' );
		}

		// MARR owns the normal work-copy path. Yoast Duplicate Post remains optional
		// upgrade compatibility only, not a requirement for creating a safe draft.
		$targets = self::copy_write_targets( $source->ID );
		if ( is_wp_error( $targets ) ) { return $targets; }
		$existing = (int) $targets['native_id'];
		if ( $existing > 0 ) {
			if ( $targets['native_is_draft'] ) {
				return self::claim_copy_for_run( $existing, $source, $run_id );
			}
			delete_post_meta( $source->ID, '_marr_active_work_copy' );
		}
		if ( $targets['legacy_eligible'] ) {
			$claimed = self::claim_copy_for_run( (int) $targets['legacy_id'], $source, $run_id );
			if ( ! is_wp_error( $claimed ) ) { return $claimed; }
		}

		$worker = Preflight::safe_worker();
		if ( is_wp_error( $worker ) ) {
			return $worker;
		}
		$draft_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'      => (string) $source->post_type,
					'post_status'    => 'draft',
					'post_title'     => (string) $source->post_title,
					'post_content'   => (string) $source->post_content,
					'post_excerpt'   => (string) $source->post_excerpt,
					'post_author'    => (int) $source->post_author,
					'post_parent'    => (int) $source->post_parent,
					'menu_order'     => (int) $source->menu_order,
					'comment_status' => (string) $source->comment_status,
					'ping_status'    => (string) $source->ping_status,
				)
			),
			true
		);
		if ( is_wp_error( $draft_id ) || (int) $draft_id < 1 ) {
			return is_wp_error( $draft_id ) ? $draft_id : new \WP_Error( 'marr_copy_create_failed', 'AI編集部の確認用作業コピーを作成できません。' );
		}
		$draft_id = (int) $draft_id;
		// Core save filters can normalize a clone. Capture its actual persisted
		// bytes before ownership metadata or the source's active-copy pointer exists.
		$initial_baseline_hash = self::created_copy_baseline_hash( $draft_id, $source );
		if ( is_wp_error( $initial_baseline_hash ) ) { return $initial_baseline_hash; }
		update_post_meta( $draft_id, '_marr_baseline_draft_hash', $initial_baseline_hash );
		if ( ! hash_equals( $initial_baseline_hash, (string) get_post_meta( $draft_id, '_marr_baseline_draft_hash', true ) ) ) {
			return new \WP_Error( 'marr_copy_baseline_readback', '作業コピーの基準ハッシュを保存・読み戻し確認できないため、処理を停止しました。', array( 'created_draft_id'=>$draft_id, 'do_not_retry'=>true ) );
		}

		$taxonomies = get_object_taxonomies( (string) $source->post_type, 'names' );
		foreach ( (array) $taxonomies as $taxonomy ) {
			$term_ids = wp_get_object_terms( $source->ID, $taxonomy, array( 'fields' => 'ids' ) );
			if ( is_wp_error( $term_ids ) ) {
				wp_delete_post( $draft_id, true );
				return new \WP_Error( 'marr_copy_taxonomy_read', '元記事の分類情報を読み取れないため、作業コピーを採用しません。' );
			}
			$set = wp_set_object_terms( $draft_id, array_map( 'intval', (array) $term_ids ), $taxonomy, false );
			if ( is_wp_error( $set ) ) {
				wp_delete_post( $draft_id, true );
				return new \WP_Error( 'marr_copy_taxonomy_write', '元記事の分類情報を作業コピーへ反映できません。' );
			}
		}
		$meta_copied = self::copy_source_meta_to_work_copy( $source->ID, $draft_id );
		if ( is_wp_error( $meta_copied ) ) {
			wp_delete_post( $draft_id, true );
			return $meta_copied;
		}
		$thumb = (int) get_post_thumbnail_id( $source->ID );
		if ( $thumb > 0 ) {
			set_post_thumbnail( $draft_id, $thumb );
		}
		$description = SEO::read_description( $source->ID );
		if ( ! is_wp_error( $description ) ) {
			$desc_saved = SEO::save_description( $draft_id, (string) $description );
			if ( is_wp_error( $desc_saved ) ) {
				wp_delete_post( $draft_id, true );
				return $desc_saved;
			}
		}

		// Never absorb a later hook/user change into the just-established baseline.
		$ready_baseline_hash = self::created_copy_baseline_hash( $draft_id, $source );
		if ( is_wp_error( $ready_baseline_hash ) ) { return $ready_baseline_hash; }
		if ( ! hash_equals( $initial_baseline_hash, $ready_baseline_hash )
			|| ! hash_equals( $initial_baseline_hash, (string) get_post_meta( $draft_id, '_marr_baseline_draft_hash', true ) ) ) {
			return new \WP_Error( 'marr_copy_initial_state_changed', '作業コピーの本文が作成時から変わっているため、上書きを停止しました。', array( 'created_draft_id'=>$draft_id, 'do_not_retry'=>true ) );
		}
		update_post_meta( $draft_id, '_marr_native_work_copy', 1 );
		update_post_meta( $draft_id, '_marr_owned', 1 );
		update_post_meta( $draft_id, '_marr_source_post_id', (int) $source->ID );
		update_post_meta( $draft_id, '_marr_run_id', $run_id );
		update_post_meta( $draft_id, '_marr_created_at_gmt', DB::now_mysql() );
		update_post_meta( $source->ID, '_marr_active_work_copy', $draft_id );

		if ( ! self::is_owned_copy_for_run( $draft_id, $source->ID, $run_id )
			|| (int) get_post_meta( $source->ID, '_marr_active_work_copy', true ) !== $draft_id ) {
			wp_delete_post( $draft_id, true );
			delete_post_meta( $source->ID, '_marr_active_work_copy' );
			return new \WP_Error( 'marr_copy_claim_readback', 'AI編集部の作業コピーの所有情報を保存・読み戻し確認できません。' );
		}
		DB::event( $run_id, 'info', 'native_work_copy_created', 'AI編集部の確認用作業コピーを作成しました。公開中の記事は変更していません。', array( 'source_id' => (int) $source->ID, 'draft_id' => $draft_id ) );
		return $draft_id;
	}


	private static function copy_source_meta_to_work_copy( $source_id, $draft_id ) {
		$source_id = (int) $source_id;
		$draft_id  = (int) $draft_id;
		$all = get_post_meta( $source_id );
		if ( ! is_array( $all ) ) {
			return new \WP_Error( 'marr_copy_meta_read', '元記事の表示設定を読み取れないため、作業コピーを採用しません。' );
		}
		$skip = array_merge(
			self::internal_meta_keys(),
			array(
				'_edit_lock',
				'_edit_last',
				'_thumbnail_id',
				'_wp_old_slug',
				'_dp_is_rewrite_republish_copy',
				'_dp_original',
				'_dp_has_rewrite_republish_copy',
			)
		);
		foreach ( $all as $key => $values ) {
			$key = (string) $key;
			if ( in_array( $key, $skip, true ) || 0 === strpos( $key, '_marr_' ) || 0 === strpos( $key, '_dp_' ) ) {
				continue;
			}
			delete_post_meta( $draft_id, $key );
			foreach ( (array) $values as $value ) {
				$value = maybe_unserialize( $value );
				if ( false === add_post_meta( $draft_id, $key, $value, false ) ) {
					return new \WP_Error( 'marr_copy_meta_write', '元記事の表示設定を作業コピーへ反映できません。' );
				}
			}
		}
		return true;
	}

	private static function claim_copy_for_run( $draft_id, $source, $run_id ) {
		$draft_id = (int) $draft_id;
		$run_id   = (int) $run_id;
		$draft    = get_post( $draft_id );
		if ( ! $draft || ! ( $source instanceof \WP_Post ) || $draft->post_status !== 'draft' || ! self::is_rewrite_copy( $draft_id, $source->ID ) ) {
			return new \WP_Error( 'marr_copy_unowned', '元記事の有効な確認用作業コピーを確認できません。' );
		}

		$owned        = self::is_owned_copy( $draft_id, $source->ID );
		$existing_run = (int) get_post_meta( $draft_id, '_marr_run_id', true );
		if ( $existing_run > 0 && $existing_run !== $run_id ) {
			return new \WP_Error( 'marr_copy_other_run', 'この作業コピーは別のAIリライト実行に紐づいています。自動で再利用しません。' );
		}
		if ( ! $owned && $existing_run !== $run_id ) {
			return new \WP_Error( 'marr_copy_unowned', '元記事に別の確認用作業コピーがあります。先に既存の作業を完了・破棄してください。' );
		}

		$author_synced = self::sync_source_author( $draft_id, $source );
		if ( is_wp_error( $author_synced ) ) {
			return $author_synced;
		}
		$draft = get_post( $draft_id );
		if ( ! $draft ) {
			return new \WP_Error( 'marr_copy_readback', '作業コピーを読み戻せません。' );
		}

		update_post_meta( $draft_id, '_marr_owned', 1 );
		update_post_meta( $draft_id, '_marr_source_post_id', (int) $source->ID );
		update_post_meta( $draft_id, '_marr_run_id', $run_id );
		if ( (string) get_post_meta( $draft_id, '_marr_created_at_gmt', true ) === '' ) {
			update_post_meta( $draft_id, '_marr_created_at_gmt', DB::now_mysql() );
		}
		if ( (string) get_post_meta( $draft_id, '_marr_baseline_draft_hash', true ) === '' ) {
			update_post_meta( $draft_id, '_marr_baseline_draft_hash', hash( 'sha256', $draft->post_content ) );
		}

		if ( ! self::is_owned_copy_for_run( $draft_id, $source->ID, $run_id )
			|| (string) get_post_meta( $draft_id, '_marr_baseline_draft_hash', true ) === '' ) {
			return new \WP_Error( 'marr_copy_claim_readback', '作業コピーの所有情報と実行IDを保存・読み戻し確認できません。' );
		}
		return $draft_id;
	}

	private static function writer_uncertain() {
		return new \WP_Error( 'marr_copy_write_uncertain', '作業コピーの保存結果を確定できません。同じ操作を繰り返さず、投稿と履歴・保守で状態を確認してください。', array( 'state_uncertain' => true, 'do_not_retry' => true, 'do_not_mutate_run' => true ) );
	}

	/** Core hooks must not commit/reset our session before more product writes. */
	private static function writer_marker( array &$state ) {
		if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() ) { $state['uncertain'] = true; return false; }
		$db = $state['db'];
		if ( false === $db->query( $db->prepare( 'RELEASE SAVEPOINT %i', $state['marker'] ) ) || '' !== $db->last_error ) { $state['uncertain'] = true; return false; }
		$state['marker_open'] = false;
		if ( false === $db->query( $db->prepare( 'SAVEPOINT %i', $state['marker'] ) ) || '' !== $db->last_error ) { $state['uncertain'] = true; return false; }
		$state['marker_open'] = true;
		return true;
	}

	/**
	 * Short transaction on the tick-owned session, never the caller's connection.
	 * The lease row stays locked through commit. Normal Core saves/publication
	 * take the same posts row lock; standalone metadata writers and external hook
	 * effects are outside that guarantee. Prepared media stays recoverable.
	 */
	public static function with_locked_copy( array $run, callable $write ) {
		global $wpdb;
		if ( null !== self::$copy_writer_state || wp_defer_term_counting() ) { return new \WP_Error( 'marr_copy_write_nested', '別の保存処理または遅延更新中のため作業コピーを保存しません。' ); }
		$draft_id = (int) ( $run['draft_post_id'] ?? 0 );
		$source_id = (int) ( $run['source_post_id'] ?? 0 );
		if ( $draft_id < 1 || $source_id < 1 || $draft_id === $source_id ) { return new \WP_Error( 'marr_copy_write_identity', '元記事と作業コピーの識別情報を確認できません。' ); }
		if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() ) { return self::writer_uncertain(); }
		$services = \MARR\Rebuild\Database\Services::wordpress();
		$state = array( 'db' => $wpdb, 'blog' => (int) get_current_blog_id(), 'marker' => 'marr_copy_' . str_replace( '-', '', wp_generate_uuid4() ), 'marker_open' => false, 'open' => false, 'uncertain' => false, 'committed' => false, 'locked_run' => null, 'cache_keys' => array() );
		$result = null;
		$revision_hook = static function ( $revision_id, $parent_id ) use ( $draft_id, &$state ) {
			if ( (int) $parent_id === (int) $draft_id ) { self::writer_post_cache_keys( (int) $revision_id, $state ); }
		};
		try {
			$result = ( static function () use ( $run, $draft_id, $source_id, $write, $services, &$state, $revision_hook ) {
				$wpdb = $state['db'];
				// Fail before Core writes on engines where SQL rollback cannot restore
				// the affected post, taxonomy, metadata and product state together.
				$tables = array( $wpdb->posts, $wpdb->postmeta, $wpdb->comments, $wpdb->commentmeta, $wpdb->terms, $wpdb->termmeta, $wpdb->term_taxonomy, $wpdb->term_relationships, $wpdb->options, DB::table( 'runs' ), DB::table( 'ledger' ) );
				foreach ( array_unique( $tables ) as $table ) {
					$row = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $table ) ), ARRAY_A );
					if ( '' !== $wpdb->last_error || ! is_array( $row ) || $table !== (string) $row['Name'] || 'innodb' !== strtolower( (string) ( $row['Engine'] ?? '' ) ) ) {
						return new \WP_Error( 'marr_copy_write_engine', '作業コピーと台帳を一緒に復元できるDB形式を確認できないため、保存を停止します。' );
					}
				}
				if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() ) { return self::writer_uncertain(); }
				if ( false === $wpdb->query( 'START TRANSACTION' ) || '' !== $wpdb->last_error ) { return self::writer_uncertain(); }
				$state['open'] = true;
				if ( false === $wpdb->query( $wpdb->prepare( 'SAVEPOINT %i', $state['marker'] ) ) || '' !== $wpdb->last_error ) { throw new \RuntimeException( 'Draft transaction marker missing.' ); }
				$state['marker_open'] = true;
				return self::write_locked_copy( $run, $write, $services, $state, $revision_hook );
			} )();
		} catch ( \Throwable $failure ) {
			// A post-commit identity/hook exception must retain the uncertain result.
			if ( $state['committed'] ) { $state['uncertain'] = true; }
			$result = new \WP_Error( 'marr_copy_write_failed', '作業コピーの保存中にエラーが発生したため、今回の保存を停止します。' );
		} finally {
			try {
				if ( $state['open'] && ! $state['uncertain'] ) {
					try {
						if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() || ! $state['marker_open'] ) { $state['uncertain'] = true; }
						// Capture IDs before SQL rollback removes newly created revisions.
						if ( ! $state['uncertain'] ) { self::writer_collect_cache_keys( (int) $draft_id, $state ); }
						if ( ! $state['uncertain'] && ( false === $state['db']->query( $state['db']->prepare( 'ROLLBACK TO SAVEPOINT %i', $state['marker'] ) ) || '' !== $state['db']->last_error ) ) { $state['uncertain'] = true; }
						if ( ! $state['uncertain'] && ( false === $state['db']->query( 'ROLLBACK' ) || '' !== $state['db']->last_error ) ) { $state['uncertain'] = true; }
						if ( ! $state['uncertain'] && ! \MARR\Rebuild\Database\RunSession::isCurrent() ) { $state['uncertain'] = true; }
						// RunRepository advances its in-memory generation on UPDATE.
						// A confirmed rollback must restore the locked durable binding.
						if ( ! $state['uncertain'] && is_array( $state['locked_run'] ) && ! $services->bind_run_state( $state['locked_run'] ) ) { $state['uncertain'] = true; }
					} catch ( \Throwable $rollback_failure ) { $state['uncertain'] = true; }
				}
			} finally {
				self::$copy_writer_state = null;
				remove_action( '_wp_put_post_revision', $revision_hook, PHP_INT_MAX );
				self::writer_post_cache_keys( $source_id, $state );
				self::writer_post_cache_keys( (int) $draft_id, $state );
				$state['cache_keys'][] = array( 'last_changed', 'posts' );
				$state['cache_keys'][] = array( 'last_changed', 'terms' );
				$state['cache_keys'][] = array( 'last_changed', 'comment' );
				$state['cache_keys'][] = array( 'wp_get_archives', 'general' );
				foreach ( array( 'marr_run_lock', 'notoptions', 'alloptions' ) as $key ) { $state['cache_keys'][] = array( $key, 'options' ); }
				// Delete-only cleanup: never refill from the caller's older RR view.
				foreach ( $state['cache_keys'] as $key ) {
					if ( (int) get_current_blog_id() !== $state['blog'] ) { $state['uncertain'] = true; break; }
					try { wp_cache_delete( $key[0], $key[1] ); } catch ( \Throwable $cache_failure ) { $state['uncertain'] = true; }
				}
			}
		}
		return $state['uncertain'] ? self::writer_uncertain() : $result;
	}


	/** Authority and current Core rows are locked before any visible write. */
	private static function write_locked_copy( array $run, callable $write, $services, array &$state, $revision_hook ) {
		$db = $state['db'];
		$lease_row = $db->get_row( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s FOR UPDATE', $db->options, 'marr_run_lock' ), ARRAY_A );
		if ( '' !== $db->last_error || ! is_array( $lease_row ) ) { return new \WP_Error( 'marr_copy_write_lease', '現在の実行ロックを固定できません。' ); }
		$current = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', DB::table( 'runs' ), (int) $run['id'] ), ARRAY_A );
		if ( '' !== $db->last_error || ! is_array( $current ) ) { return new \WP_Error( 'marr_copy_write_run', '現在の実行状態を固定できません。' ); }
		$context = $services->artifact_write_context( $current );
		$lease = maybe_unserialize( $lease_row['option_value'] );
		if ( ! is_array( $context ) || ! is_array( $context['lease'] ) || ! is_array( $lease ) || $context['lease'] !== $lease || (int) $lease['expires_at'] < time()
			|| (int) $context['state_version'] !== (int) $current['state_version']
			|| 'remake' !== (string) $current['execution_type'] || 'write_draft' !== (string) $current['stage']
			|| ! in_array( (string) $current['status'], array( 'queued', 'running', 'waiting', 'retry' ), true ) ) {
			return new \WP_Error( 'marr_copy_write_authority', '実行状態・世代・ロックが変化したため作業コピーを保存しません。' );
		}
		// Require the caller to refresh the complete Run after draft/media preparation.
		foreach ( $current as $key => $value ) {
			if ( ! array_key_exists( $key, $run ) || $value !== $run[ $key ] ) { return new \WP_Error( 'marr_copy_write_stale_run', '保存準備後の実行状態が変化したため、最新状態の確認まで停止します。' ); }
		}
		if ( null !== $current['inflight_json'] && '' !== $current['inflight_json'] ) {
			return new \WP_Error( 'marr_copy_write_unsettled', '未確定のAPIリクエスト記録があるため作業コピーを保存しません。料金・送信記録は保持します。', array( 'do_not_retry' => true ) );
		}
		$state['locked_run'] = $current;
		$source_id = (int) $current['source_post_id'];
		$draft_id = (int) $current['draft_post_id'];
		if ( $source_id < 1 || $draft_id < 1 || $source_id === $draft_id ) { return new \WP_Error( 'marr_copy_write_identity', '元記事と作業コピーの識別情報が一致しません。' ); }
		$ids = array( $source_id, $draft_id );
		sort( $ids, SORT_NUMERIC );
		$posts = array();
		foreach ( $ids as $id ) {
			$post = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE ID = %d FOR UPDATE', $db->posts, $id ), ARRAY_A );
			if ( '' !== $db->last_error || ! is_array( $post ) || ! in_array( (string) $post['post_type'], array( 'post', 'page' ), true ) ) { return new \WP_Error( 'marr_copy_write_posts', '現在の元記事と作業コピーを固定できません。' ); }
			$posts[ $id ] = $post;
		}
		$state['post_type'] = (string) $posts[ $source_id ]['post_type'];
		if ( $posts[ $source_id ]['post_type'] !== $posts[ $draft_id ]['post_type'] || 'publish' !== (string) $posts[ $source_id ]['post_status'] || 'draft' !== (string) $posts[ $draft_id ]['post_status']
			|| ! hash_equals( (string) $current['source_hash'], hash( 'sha256', (string) $posts[ $source_id ]['post_content'] ) ) ) {
			return new \WP_Error( 'marr_copy_write_changed', '元記事または作業コピーが変更・公開されたため保存しません。' );
		}
		$ledger = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE source_post_id = %d AND cycle = %d FOR UPDATE', DB::table( 'ledger' ), $source_id, (int) $current['cycle'] ), ARRAY_A );
		if ( '' !== $db->last_error || ( is_array( $ledger ) && ( (int) $ledger['run_id'] !== (int) $current['id'] || ! empty( $ledger['republished_at'] ) ) ) ) {
			return new \WP_Error( 'marr_copy_write_ledger', '同じ巡回の台帳が変更・再公開済みのため保存しません。' );
		}
		foreach ( $ids as $id ) {
			wp_cache_delete( $id, 'posts' );
			wp_cache_delete( $id, 'post_meta' );
			$cached = get_post( $id );
			foreach ( $posts[ $id ] as $key => $value ) {
				if ( ! $cached instanceof \WP_Post || ! property_exists( $cached, $key ) || (string) $value !== (string) $cached->$key ) { return new \WP_Error( 'marr_copy_write_cache', '現在の記事とキャッシュの一致を確認できません。' ); }
			}
		}
		if ( ! self::is_owned_copy_for_run( $draft_id, $source_id, (int) $current['id'] ) || ! self::source_points_to_copy( $source_id, $draft_id ) ) {
			return new \WP_Error( 'marr_copy_write_ownership', '元記事と作業コピーの現在の所有関係を確認できません。' );
		}
		self::writer_collect_cache_keys( $draft_id, $state );
		add_action( '_wp_put_post_revision', $revision_hook, PHP_INT_MAX, 2 );
		self::$copy_writer_state = array( 'run_id' => (int) $current['id'], 'source_id' => $source_id, 'draft_id' => $draft_id, 'state' => &$state );
		$result = call_user_func( $write, $current );
		if ( is_wp_error( $result ) ) { return $result; }
		self::writer_collect_cache_keys( $draft_id, $state );
		if ( ! self::writer_marker( $state ) ) { return self::writer_uncertain(); }
		$after = DB::get_run( (int) $current['id'] );
		$authority = is_array( $after ) ? $services->artifact_write_context( $after ) : false;
		if ( ! is_array( $authority ) || ! is_array( $authority['lease'] ) || (string) $authority['lease']['owner'] !== (string) $lease['owner'] || (int) $authority['lease']['fence'] !== (int) $lease['fence'] || (int) $authority['lease']['expires_at'] < time()
			|| (int) $authority['state_version'] !== (int) $after['state_version'] || 'complete' !== (string) $after['stage'] || 'completed' !== (string) $after['status'] || (int) $after['draft_post_id'] !== $draft_id ) {
			return new \WP_Error( 'marr_copy_write_authority', '保存中に実行ロックまたは完成状態を確認できないため今回の保存を戻します。' );
		}
		// Only nonfinancial completion fields may change. Preserve request/cost,
		// reservation, response and usage records byte-for-byte, including nulls.
		$completion_fields = array( 'status', 'stage', 'completed_at', 'attempts', 'next_attempt_at', 'last_error_code', 'last_error_message', 'result_json', 'updated_at', 'state_version' );
		foreach ( $current as $key => $value ) {
			if ( ! in_array( $key, $completion_fields, true ) && ( ! array_key_exists( $key, $after ) || $value !== $after[ $key ] ) ) { return new \WP_Error( 'marr_copy_write_preservation', '保存中に料金・送信記録または実行条件が変化したため今回の保存を戻します。' ); }
		}
		if ( false === $db->query( $db->prepare( 'RELEASE SAVEPOINT %i', $state['marker'] ) ) || '' !== $db->last_error ) { $state['uncertain'] = true; return self::writer_uncertain(); }
		$state['marker_open'] = false;
		if ( false === $db->query( 'COMMIT' ) || '' !== $db->last_error ) { $state['uncertain'] = true; return self::writer_uncertain(); }
		$state['open'] = false;
		$state['committed'] = true;
		if ( ! \MARR\Rebuild\Database\RunSession::isCurrent() ) { $state['uncertain'] = true; return self::writer_uncertain(); }
		return $result;
	}

	private static function copy_write_checkpoint( $draft_id, $source_id, $run_id ) {
		$active = self::$copy_writer_state;
		if ( ! is_array( $active ) || (int) $draft_id !== $active['draft_id'] || (int) $source_id !== $active['source_id'] || (int) $run_id !== $active['run_id'] ) {
			return new \WP_Error( 'marr_copy_write_unlocked', '現在の実行専用ロックがないため作業コピーを書き込みません。' );
		}
		return self::writer_marker( self::$copy_writer_state['state'] ) ? true : self::writer_uncertain();
	}

	private static function writer_post_cache_keys( $post_id, array &$state ) {
		$state['cache_keys'][] = array( $post_id, 'posts' );
		$state['cache_keys'][] = array( 'post_parent:' . $post_id, 'posts' );
		$state['cache_keys'][] = array( $post_id, 'post_meta' );
	}

	private static function writer_collect_cache_keys( $draft_id, array &$state ) {
		$db = $state['db'];
		$revisions = $db->get_col( $db->prepare( 'SELECT ID FROM %i WHERE post_parent = %d AND post_type = %s', $db->posts, $draft_id, 'revision' ) );
		if ( '' !== $db->last_error || ! is_array( $revisions ) ) { throw new \RuntimeException( 'Draft revision cache scope unreadable.' ); }
		foreach ( $revisions as $id ) { self::writer_post_cache_keys( (int) $id, $state ); }
		$terms = $db->get_results( $db->prepare( 'SELECT t.term_id, t.taxonomy FROM %i r INNER JOIN %i t ON t.term_taxonomy_id = r.term_taxonomy_id WHERE r.object_id = %d', $db->term_relationships, $db->term_taxonomy, $draft_id ), ARRAY_A );
		if ( '' !== $db->last_error || ! is_array( $terms ) ) { throw new \RuntimeException( 'Draft taxonomy cache scope unreadable.' ); }
		foreach ( $terms as $term ) { $state['cache_keys'][] = array( (int) $term['term_id'], 'terms' ); $state['cache_keys'][] = array( (int) $term['term_id'], 'term_meta' ); }
		foreach ( get_object_taxonomies( $state['post_type'] ?? 'post' ) as $taxonomy ) { $state['cache_keys'][] = array( $draft_id, $taxonomy . '_relationships' ); }
		$comments = $db->get_col( $db->prepare( 'SELECT comment_ID FROM %i WHERE comment_post_ID = %d', $db->comments, $draft_id ) );
		if ( '' !== $db->last_error || ! is_array( $comments ) ) { throw new \RuntimeException( 'Draft comment cache scope unreadable.' ); }
		foreach ( $comments as $id ) { $state['cache_keys'][] = array( (int) $id, 'comment' ); $state['cache_keys'][] = array( (int) $id, 'comment_meta' ); }
	}

	/**
	 * Replace only the featured cover of an already completed MARR-owned draft.
	 * No title/content/author/SEO/generated-hash metadata is written here.
	 */
	public static function save_cover_only( $draft_id, $source_id, $run_id, $media_id, $source_hash, $output_hash, $expected_previous_media_id ) {
		$checkpoint = self::copy_write_checkpoint( $draft_id, $source_id, $run_id );
		if ( is_wp_error( $checkpoint ) ) { return $checkpoint; }
		if ( ! class_exists( __NAMESPACE__ . '\\Cover', false ) ) {
			return new \WP_Error( 'marr_pro_cover_unavailable', 'この版にはProのカバー画像処理が含まれていないため、カバーだけの反映は行いません。既存記事・既存原稿は変更しません。' );
		}
		$draft_id   = (int) $draft_id;
		$source_id  = (int) $source_id;
		$run_id     = (int) $run_id;
		$media_id   = (int) $media_id;
		$source_hash = strtolower( trim( (string) $source_hash ) );
		$output_hash = strtolower( trim( (string) $output_hash ) );
		$source = get_post( $source_id );
		$draft  = get_post( $draft_id );
		if ( ! $source instanceof \WP_Post || 'publish' !== $source->post_status
			|| ! $draft instanceof \WP_Post || 'draft' !== $draft->post_status
			|| ! self::is_owned_copy_for_run( $draft_id, $source_id, $run_id ) ) {
			return new \WP_Error( 'marr_cover_only_write_boundary', 'カバーだけを反映する元記事・作業コピー・実行所有権を確認できません。' );
		}
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $source_hash ) || ! preg_match( '/^[a-f0-9]{64}$/', $output_hash ) ) {
			return new \WP_Error( 'marr_cover_only_hash_missing', 'カバーだけの反映に必要な元記事・生成本文ハッシュを確認できません。' );
		}
		if ( ! hash_equals( $source_hash, strtolower( (string) Corpus::content_hash_for_post( $source_id ) ) ) ) {
			return new \WP_Error( 'marr_cover_only_source_changed', '元記事が完成時から変わっているため、カバーだけの反映を行いません。' );
		}
		if ( ! hash_equals( $output_hash, hash( 'sha256', (string) $draft->post_content ) ) ) {
			return new \WP_Error( 'marr_cover_only_draft_changed', '作業コピー本文が完成時から変わっているため、カバーだけの反映を行いません。' );
		}
		if ( $draft->post_title !== $source->post_title || (int) $draft->post_author !== (int) $source->post_author ) {
			return new \WP_Error( 'marr_cover_only_draft_fields_changed', '作業コピーのタイトルまたは投稿者が変わっているため、カバーだけの反映を行いません。' );
		}
		foreach ( array( '_marr_last_generated_hash', '_marr_output_hash' ) as $key ) {
			$stored = strtolower( trim( (string) get_post_meta( $draft_id, $key, true ) ) );
			if ( '' !== $stored && ( ! preg_match( '/^[a-f0-9]{64}$/', $stored ) || ! hash_equals( $output_hash, $stored ) ) ) {
				return new \WP_Error( 'marr_cover_only_generated_hash_changed', '作業コピーの生成本文ハッシュが一致しないため、カバーだけの反映を行いません。' );
			}
		}
		$stored_source = strtolower( trim( (string) get_post_meta( $draft_id, '_marr_source_hash', true ) ) );
		if ( '' !== $stored_source && ( ! preg_match( '/^[a-f0-9]{64}$/', $stored_source ) || ! hash_equals( $source_hash, $stored_source ) ) ) {
			return new \WP_Error( 'marr_cover_only_source_hash_changed', '作業コピーの元記事ハッシュが一致しないため、カバーだけの反映を行いません。' );
		}
		if ( $media_id < 1 || ! Cover::attachment_is_usable( $media_id, $draft_id, $source_id, $run_id ) ) {
			return new \WP_Error( 'marr_cover_only_media_invalid', '新しいカバー添付をこの実行専用として確認できません。' );
		}
		$expected_previous_media_id = (int) $expected_previous_media_id;
		if ( $expected_previous_media_id < 1 || (int) get_post_thumbnail_id( $draft_id ) !== $expected_previous_media_id ) {
			return new \WP_Error( 'marr_cover_only_thumbnail_changed', '旧カバー確認後に作業コピーのアイキャッチが変更されたため、人手変更の可能性を安全側で扱い上書きしません。' );
		}
		if ( $expected_previous_media_id === $media_id ) {
			return new \WP_Error( 'marr_cover_only_media_not_replaced', '新しいカバーが旧カバーと同じ添付IDのため、再生成完了として扱いません。' );
		}
		if ( ! set_post_thumbnail( $draft_id, $media_id ) ) {
			return new \WP_Error( 'marr_cover_only_thumbnail_set', '新しいカバー画像を作業コピーへ設定できません。' );
		}
		$checkpoint = self::copy_write_checkpoint( $draft_id, $source_id, $run_id );
		if ( is_wp_error( $checkpoint ) ) { return $checkpoint; }
		$readback = get_post( $draft_id );
		if ( ! $readback instanceof \WP_Post || 'draft' !== $readback->post_status
			|| ! hash_equals( $output_hash, hash( 'sha256', (string) $readback->post_content ) )
			|| (int) get_post_thumbnail_id( $draft_id ) !== $media_id
			|| ! Cover::attachment_is_usable( $media_id, $draft_id, $source_id, $run_id ) ) {
			return new \WP_Error( 'marr_cover_only_readback', 'カバー反映後に本文不変・アイキャッチ・添付所有権を読み戻し確認できません。' );
		}
		return array(
			'draft_id'     => $draft_id,
			'edit_url'     => get_edit_post_link( $draft_id, 'raw' ),
			'preview_url'  => get_preview_post_link( $readback ),
			'media_id'     => $media_id,
			'media_url'    => wp_get_attachment_image_url( $media_id, 'large' ),
			'content_hash' => $output_hash,
			'cover_ok'     => true,
			'content_unchanged' => true,
		);
	}

	public static function save_package( $draft_id, $source_id, $run_id, array $record, array $assembled, array $package, $media_id, $source_hash ) {
		$checkpoint = self::copy_write_checkpoint( $draft_id, $source_id, $run_id );
		if ( is_wp_error( $checkpoint ) ) { return $checkpoint; }
		$source = get_post( (int) $source_id );
		$draft  = get_post( (int) $draft_id );
		if ( ! $source || $source->post_status !== 'publish' || ! $draft || $draft->post_status !== 'draft' || ! self::is_owned_copy_for_run( $draft_id, $source_id, $run_id ) ) {
			return new \WP_Error( 'marr_draft_write_boundary', '元記事またはこの実行専用の作業コピーが安全な書込条件を満たしていません。' );
		}
		if ( $source->post_title !== $record['title'] || $source->post_name !== $record['slug'] || get_permalink( $source ) !== $record['url'] ) {
			return new \WP_Error( 'marr_source_identity_changed', '元記事のタイトル、スラッグ、URLのいずれかが選定後に変わりました。' );
		}
		if ( ! hash_equals( (string) $source_hash, (string) Corpus::content_hash_for_post( $source_id ) ) ) {
			return new \WP_Error( 'marr_source_stale', '元記事が選定後に更新されています。作業コピーへ書き込まず停止しました。' );
		}

		$target_hash            = hash( 'sha256', $assembled['content'] );
		$current_generated_hash = (string) get_post_meta( $draft_id, '_marr_last_generated_hash', true );
		$current_draft_hash     = hash( 'sha256', $draft->post_content );
		$baseline_draft_hash    = (string) get_post_meta( $draft_id, '_marr_baseline_draft_hash', true );
		$already_written        = hash_equals( $target_hash, $current_draft_hash );
		if ( $draft->post_title !== $source->post_title ) {
			return new \WP_Error( 'marr_draft_title_changed', '作業コピーのタイトルが人の手で変更されています。上書きせず停止しました。' );
		}
		if ( ! $already_written ) {
			if ( $current_generated_hash !== '' && ! hash_equals( $current_generated_hash, $current_draft_hash ) ) {
				return new \WP_Error( 'marr_draft_concurrent_edit', '作業コピーが人の手で更新されています。上書きせず停止しました。' );
			}
			if ( $current_generated_hash === '' && ( $baseline_draft_hash === '' || ! hash_equals( $baseline_draft_hash, $current_draft_hash ) ) ) {
				return new \WP_Error( 'marr_draft_changed_before_first_write', '作業コピーの本文が作成時から変わっているため、上書きを停止しました。' );
			}

			$updated = wp_update_post(
				wp_slash(
					array(
						'ID'           => (int) $draft_id,
						'post_title'   => $source->post_title,
						'post_content' => $assembled['content'],
						'post_author'  => (int) $source->post_author,
					)
				),
				true
			);
			$checkpoint = self::copy_write_checkpoint( $draft_id, $source_id, $run_id );
			if ( is_wp_error( $checkpoint ) ) { return $checkpoint; }
			if ( is_wp_error( $updated ) ) {
				return $updated;
			}
			$draft_after_write = get_post( (int) $draft_id );
			if ( ! $draft_after_write || ! hash_equals( $target_hash, hash( 'sha256', $draft_after_write->post_content ) ) ) {
				return new \WP_Error( 'marr_draft_content_write_readback', '作業コピー本文の保存結果を読み戻し確認できません。' );
			}
		}

		$validation_json = wp_json_encode( $assembled['validation'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		update_post_meta( $draft_id, '_marr_last_generated_hash', $target_hash );
		$meta_saved = SEO::save_description( $draft_id, $package['meta_description'] );
		if ( is_wp_error( $meta_saved ) ) {
			return $meta_saved;
		}
		update_post_meta( $draft_id, '_marr_run_id', (int) $run_id );
		update_post_meta( $draft_id, '_marr_source_hash', $source_hash );
		update_post_meta( $draft_id, '_marr_output_hash', $target_hash );
		update_post_meta( $draft_id, '_marr_meta_description', $package['meta_description'] );
		update_post_meta( $draft_id, '_marr_block_validation', $validation_json );
		if ( (int) get_post_thumbnail_id( $draft_id ) !== (int) $media_id && ! set_post_thumbnail( $draft_id, (int) $media_id ) ) {
			return new \WP_Error( 'marr_thumbnail_set', '新しいカバー画像を作業コピーへ設定できません。' );
		}

		return self::verify_saved( $draft_id, $source_id, $run_id, $record, $assembled, $package, $media_id, $source_hash, $validation_json );
	}

	private static function verify_saved( $draft_id, $source_id, $run_id, array $record, array $assembled, array $package, $media_id, $source_hash, $validation_json ) {
		$draft  = get_post( (int) $draft_id );
		$source = get_post( (int) $source_id );
		$target_hash = hash( 'sha256', $assembled['content'] );
		if ( ! $draft || $draft->post_status !== 'draft' || ! self::is_owned_copy_for_run( $draft_id, $source_id, $run_id ) ) {
			return new \WP_Error( 'marr_readback_draft', '保存後の実行専用作業コピーを確認できません。' );
		}
		if ( ! $source || $source->post_title !== $record['title'] || $source->post_name !== $record['slug'] || get_permalink( $source ) !== $record['url'] ) {
			return new \WP_Error( 'marr_readback_live_identity', '保存後の元記事識別情報が一致しません。' );
		}
		if ( (int) $draft->post_author !== (int) $source->post_author ) {
			return new \WP_Error( 'marr_readback_author', '作業コピーの投稿者が元記事と一致しません。' );
		}
		if ( ! hash_equals( $target_hash, hash( 'sha256', $draft->post_content ) ) ) {
			return new \WP_Error( 'marr_readback_content', '保存した本文の読戻しハッシュが一致しません。' );
		}
		if ( ! hash_equals( $target_hash, (string) get_post_meta( $draft_id, '_marr_last_generated_hash', true ) )
			|| ! hash_equals( $target_hash, (string) get_post_meta( $draft_id, '_marr_output_hash', true ) )
			|| ! hash_equals( (string) $source_hash, (string) get_post_meta( $draft_id, '_marr_source_hash', true ) )
			|| (int) get_post_meta( $draft_id, '_marr_run_id', true ) !== (int) $run_id ) {
			return new \WP_Error( 'marr_readback_internal_meta', '本文の実行ID・入出力ハッシュを読み戻し確認できません。' );
		}
		$description = SEO::read_description( $draft_id );
		if ( is_wp_error( $description ) || $description !== $package['meta_description'] || (string) get_post_meta( $draft_id, '_marr_meta_description', true ) !== $package['meta_description'] ) {
			return new \WP_Error( 'marr_readback_meta', 'SEOメタディスクリプションを読み戻せません。' );
		}
		if ( (string) get_post_meta( $draft_id, '_marr_block_validation', true ) !== (string) $validation_json ) {
			return new \WP_Error( 'marr_readback_block_validation', 'ブロック検証記録を読み戻せません。' );
		}
		if ( (int) get_post_thumbnail_id( $draft_id ) !== (int) $media_id || (int) get_post_meta( $media_id, '_marr_generated_cover', true ) !== 1 ) {
			return new \WP_Error( 'marr_readback_cover', '新規カバー画像の設定を読み戻せません。' );
		}

		$image_size = wp_getimagesize( get_attached_file( $media_id ) );
		if ( ! is_array( $image_size ) || 1200 !== (int) $image_size[0] || 675 !== (int) $image_size[1] || 'image/webp' !== $image_size['mime'] ) {
			return new \WP_Error( 'marr_readback_cover_dimensions', '設定後のカバー画像が1200×675pxのWebPではありません。' );
		}
		return array(
			'draft_id'     => (int) $draft_id,
			'edit_url'     => get_edit_post_link( $draft_id, 'raw' ),
			'preview_url'  => get_preview_post_link( $draft ),
			'media_id'     => (int) $media_id,
			'media_url'    => wp_get_attachment_image_url( $media_id, 'large' ),
			'content_hash' => $target_hash,
			'meta_ok'      => true,
			'cover_ok'     => true,
			'blocks_ok'    => true,
			'social_image' => SEO::social_image_mode( $draft_id ),
		);
	}

	/**
	 * Human-approved replacement using one native connection and verified locks.
	 * No snapshot is ever written back. Unsupported storage/driver conditions hold.
	 */
	public static function replace_source_from_copy( $draft_id ) {
		global $wpdb;
		$draft_id = self::replacement_positive_id( $draft_id );
		$source_id = $draft_id > 0 ? self::replacement_positive_id( get_post_meta( $draft_id, '_marr_source_post_id', true ) ) : 0;
		$run_id = $draft_id > 0 ? self::replacement_positive_id( get_post_meta( $draft_id, '_marr_run_id', true ) ) : 0;
		if ( $draft_id < 1 || $source_id < 1 || $source_id === $draft_id || $run_id < 1 ) {
			return new \WP_Error( 'marr_replace_posts', '差し替える公開記事またはリライト原稿を確認できません。' );
		}
		// A product/admin capability cannot substitute for either object's edit right.
		if ( ! current_user_can( 'edit_post', $draft_id ) || ! current_user_can( 'edit_post', $source_id ) ) {
			return new \WP_Error( 'marr_replace_edit_permission', '公開記事と作業コピーの両方を編集する権限を確認できないため、差し替えません。' );
		}
		$source = get_post( $source_id );
		$draft = get_post( $draft_id );
		if ( ! $source instanceof \WP_Post || ! $draft instanceof \WP_Post
			|| self::replacement_positive_id( $source->ID ) !== $source_id || self::replacement_positive_id( $draft->ID ) !== $draft_id ) {
			return new \WP_Error( 'marr_replace_posts', '差し替える公開記事またはリライト原稿を確認できません。' );
		}

		// Custom database drop-ins and suspended cache invalidation are not assumed
		// to obey core wpdb's connection and cache contracts.
		if ( ! is_object( $wpdb ) || 'wpdb' !== get_class( $wpdb )
			|| true !== $wpdb->ready || ! extension_loaded( 'mysqli' ) || ! $wpdb->dbh instanceof \mysqli
			|| ! empty( $GLOBALS['_wp_suspend_cache_invalidation'] )
			|| ! function_exists( 'wp_cache_delete' ) || ! function_exists( 'wp_suspend_cache_addition' ) || ! function_exists( 'get_current_blog_id' ) ) {
			return new \WP_Error( 'marr_replace_storage_unsupported', '現在の保存環境では同時編集を保護する差し替え条件を確認できないため、公開記事を変更しません。' );
		}
		$seo_status = SEO::preflight_status();
		$description_key = (string) ( $seo_status['description_key'] ?? '' );
		if ( empty( $seo_status['ok'] )
			|| ! in_array( $description_key, array( SEO::SSP_DESCRIPTION_KEY, SEO::YOAST_DESCRIPTION_KEY ), true ) ) {
			return new \WP_Error( 'marr_replace_seo', '検索向け説明文の保存先を確認できないため、公開記事を変更しません。' );
		}

		// Known core lifecycle compatibility is established before a durable
		// attempt exists. Unknown scheduled/revision profiles are not widened.
		if ( ! in_array( $source->post_type, array( 'post','page' ), true )
			|| ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'has_filter' )
			|| ! function_exists( 'wp_revisions_enabled' ) || ! function_exists( 'wp_revisions_to_keep' ) || ! function_exists( 'wp_post_revision_meta_keys' ) ) {
			return new \WP_Error( 'marr_replace_storage_unsupported', '通常の投稿更新処理を安全に保つ条件を確認できないため、公開記事を変更しません。' );
		}
		foreach ( array( 'pre_get_scheduled_event','wp_next_scheduled','pre_clear_scheduled_hook','pre_option_cron','option_cron','default_option_cron','pre_option' ) as $hook ) {
			if ( false !== has_filter( $hook ) ) {
				return new \WP_Error( 'marr_replace_storage_unsupported', '現在の投稿更新連携を安全に保つ条件を確認できないため、公開記事を変更しません。' );
			}
		}
		// WordPress core registers exactly one footnotes display field and one
		// revisioned metadata key. It does not add a posts-table field. Unknown
		// callbacks, key filters and changed registrations remain unsupported.
		$revision_profile = array();
		$revision_meta_registration = null;
		$known_hook = static function ( $hook, $callback, $priority, $accepted_args ) {
			$object = $GLOBALS['wp_filter'][ $hook ] ?? null;
			$expected = array( $priority => array( $callback => array( 'function' => $callback, 'accepted_args' => $accepted_args ) ) );
			return $object instanceof \WP_Hook && 'WP_Hook' === get_class( $object ) && $object->callbacks === $expected;
		};
		if ( false !== has_filter( 'wp_post_revision_meta_keys' ) ) {
			return new \WP_Error( 'marr_replace_storage_unsupported', 'リビジョンの保存キーを安全に確認できないため、公開記事を変更しません。' );
		}
		$revision_meta_keys = wp_post_revision_meta_keys( $source->post_type );
		if ( false !== has_filter( '_wp_post_revision_fields' ) ) {
			if ( ! $known_hook( '_wp_post_revision_fields', 'wp_add_footnotes_to_revision', 10, 1 )
				|| array( 'footnotes' ) !== $revision_meta_keys || ! function_exists( 'get_registered_meta_keys' )
				|| ! $known_hook( '_wp_put_post_revision', 'wp_save_revisioned_meta_fields', 10, 2 )
				|| ! defined( 'ABSPATH' ) || ! defined( 'WPINC' ) ) {
				return new \WP_Error( 'marr_replace_storage_unsupported', '標準リビジョンの登録を安全に確認できないため、公開記事を変更しません。' );
			}
			foreach ( array( 'wp_add_footnotes_to_revision' => '/blocks/footnotes.php', 'wp_save_revisioned_meta_fields' => '/revision.php', '_wp_copy_post_meta' => '/revision.php', 'wp_post_revision_meta_keys' => '/revision.php' ) as $function => $file ) {
				if ( ! function_exists( $function ) || realpath( ABSPATH . WPINC . $file ) !== ( new \ReflectionFunction( $function ) )->getFileName() ) {
					return new \WP_Error( 'marr_replace_storage_unsupported', '標準リビジョンの実装を確認できないため、公開記事を変更しません。' );
				}
			}
			$registered = get_registered_meta_keys( 'post', $source->post_type );
			$global_registered = get_registered_meta_keys( 'post' );
			$revision_meta_registration = $registered['footnotes'] ?? null;
			$expected_registration = array( 'type' => 'string', 'label' => '', 'description' => '', 'single' => true,
				'sanitize_callback' => null, 'auth_callback' => '__return_true', 'show_in_rest' => true, 'revisions_enabled' => true );
			if ( ! is_array( $revision_meta_registration ) || isset( $global_registered['footnotes'] ) ) {
				return new \WP_Error( 'marr_replace_storage_unsupported', '標準脚注の登録を確認できないため、公開記事を変更しません。' );
			}
			ksort( $revision_meta_registration ); ksort( $expected_registration );
			if ( $revision_meta_registration !== $expected_registration ) {
				return new \WP_Error( 'marr_replace_storage_unsupported', '標準脚注の保存範囲を確認できないため、公開記事を変更しません。' );
			}
		} elseif ( array() !== $revision_meta_keys ) {
			return new \WP_Error( 'marr_replace_storage_unsupported', 'リビジョンの保存範囲を確認できないため、公開記事を変更しません。' );
		}
		foreach ( array( '_wp_post_revision_fields', 'wp_post_revision_meta_keys', '_wp_put_post_revision' ) as $hook ) {
			$object = $GLOBALS['wp_filter'][ $hook ] ?? null;
			$revision_profile[ $hook ] = array( 'object' => $object, 'callbacks' => $object instanceof \WP_Hook ? $object->callbacks : null );
		}
		$revision_profile_matches = static function () use ( $revision_profile, $revision_meta_registration, $revision_meta_keys, $source ) {
			foreach ( $revision_profile as $hook => $expected ) {
				$object = $GLOBALS['wp_filter'][ $hook ] ?? null;
				if ( $object !== $expected['object'] || ( $object instanceof \WP_Hook ? $object->callbacks : null ) !== $expected['callbacks'] ) { return false; }
			}
			if ( wp_post_revision_meta_keys( $source->post_type ) !== $revision_meta_keys ) { return false; }
			if ( null !== $revision_meta_registration ) {
				$registered = get_registered_meta_keys( 'post', $source->post_type );
				$actual = $registered['footnotes'] ?? null;
				if ( ! is_array( $actual ) ) { return false; }
				ksort( $actual );
				$global_registered = get_registered_meta_keys( 'post' );
				if ( $actual !== $revision_meta_registration || isset( $global_registered['footnotes'] ) ) { return false; }
				$revisioned = array();
				foreach ( array_merge( $global_registered, $registered ) as $key => $args ) {
					if ( ! empty( $args['revisions_enabled'] ) ) { $revisioned[] = $key; }
				}
				if ( array( 'footnotes' ) !== $revisioned ) { return false; }
			}
			return true;
		};
		if ( false !== wp_next_scheduled( 'publish_future_post', array( $source_id ) )
			|| ( wp_revisions_enabled( $source ) && -1 !== wp_revisions_to_keep( $source ) ) ) {
			return new \WP_Error( 'marr_replace_storage_unsupported', '予約またはリビジョン処理の保存範囲を確認できないため、公開記事を変更しません。' );
		}
		$publish_hook_object = null;
		$publish_core_entry = null;
		$publish_wrapper = null;
		$publish_deferred = false;
		$publish_entry_owned = false;
		$publish_entry_restored = false;
		if ( 'post' === $source->post_type ) {
			$publish_hook_object = $GLOBALS['wp_filter']['publish_post'] ?? null;
			if ( ! function_exists( '_publish_post_hook' ) || ! $publish_hook_object instanceof \WP_Hook || 'WP_Hook' !== get_class( $publish_hook_object )
				|| ! isset( $publish_hook_object->callbacks[5]['_publish_post_hook'] ) ) {
				return new \WP_Error( 'marr_replace_storage_unsupported', '標準の公開後処理の登録を確認できないため、公開記事を変更しません。' );
			}
			$publish_core_entry = $publish_hook_object->callbacks[5]['_publish_post_hook'];
			$count = 0;
			foreach ( $publish_hook_object->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $entry ) { if ( '_publish_post_hook' === ( $entry['function'] ?? null ) ) { ++$count; } }
			}
			if ( 1 !== $count || '_publish_post_hook' !== ( $publish_core_entry['function'] ?? null ) || 1 !== ( $publish_core_entry['accepted_args'] ?? null ) ) {
				return new \WP_Error( 'marr_replace_storage_unsupported', '標準の公開後処理の範囲を確認できないため、公開記事を変更しません。' );
			}
		}


		// WordPress HTTP/mail helpers cannot be part of a reversible DB unit.
		// Refuse before their transport, even when an addon catches the exception.
		// Direct PHP/cURL and arbitrary addon effects are not covered by this gate.
		$transport_profile = array();
		$transport_installed = array();
		$transport_callback_keys = array();
		$transport_blocked = false;
		$transport_blocked_phase = '';
		$transport_phase = 'atomic';
		$transport_restored = true;
		if ( function_exists( 'wp_remote_request' ) || function_exists( 'wp_mail' ) ) {
			if ( ! function_exists( 'add_filter' ) || ! function_exists( 'remove_filter' ) || ! defined( 'ABSPATH' ) || ! defined( 'WPINC' ) ) {
				return new \WP_Error( 'marr_replace_storage_unsupported', '外部送信の停止条件を確認できないため、公開記事を変更しません。' );
			}
			foreach ( array( 'wp_remote_request' => '/http.php', 'wp_mail' => '/pluggable.php' ) as $function => $file ) {
				if ( ! function_exists( $function ) || realpath( ABSPATH . WPINC . $file ) !== ( new \ReflectionFunction( $function ) )->getFileName() ) {
					return new \WP_Error( 'marr_replace_storage_unsupported', '標準の外部送信経路を確認できないため、公開記事を変更しません。' );
				}
			}
			foreach ( array( 'pre_http_request' => 3, 'pre_wp_mail' => 2 ) as $hook => $accepted_args ) {
				$object = $GLOBALS['wp_filter'][ $hook ] ?? null;
				if ( null !== $object && ( ! $object instanceof \WP_Hook || 'WP_Hook' !== get_class( $object ) )
					|| ( $object instanceof \WP_Hook && ! empty( $object->callbacks[ PHP_INT_MIN ] ) ) ) {
					return new \WP_Error( 'marr_replace_storage_unsupported', '外部送信を先に停止する登録を確認できないため、公開記事を変更しません。' );
				}
				$transport_profile[ $hook ] = array( 'object' => $object, 'callbacks' => $object instanceof \WP_Hook ? $object->callbacks : array(), 'accepted_args' => $accepted_args );
			}
		}
		$transport_guard = static function ( $pre ) use ( &$transport_blocked, &$transport_blocked_phase, &$transport_phase ) {
			$transport_blocked = true;
			if ( '' === $transport_blocked_phase ) { $transport_blocked_phase = $transport_phase; }
			throw new \RuntimeException( 'marr_replace_external_effect_unsupported' );
		};
		$transport_check = static function () use ( &$transport_installed, &$transport_callback_keys, &$transport_blocked, $transport_profile, $transport_guard ) {
			if ( $transport_blocked ) { throw new \RuntimeException( 'marr_replace_external_effect_unsupported' ); }
			foreach ( $transport_profile as $hook => $profile ) {
				$object = $GLOBALS['wp_filter'][ $hook ] ?? null;
				if ( ! array_key_exists( $hook, $transport_callback_keys ) ) { throw new \RuntimeException( 'marr_replace_external_effect_unsupported' ); }
				$expected = array( $transport_callback_keys[ $hook ] => array( 'function' => $transport_guard, 'accepted_args' => $profile['accepted_args'] ) );
				if ( ! isset( $transport_installed[ $hook ] ) || $object !== $transport_installed[ $hook ]
					|| ! $object instanceof \WP_Hook || ( $object->callbacks[ PHP_INT_MIN ] ?? null ) !== $expected ) {
					throw new \RuntimeException( 'marr_replace_external_effect_unsupported' );
				}
			}
		};
		$transport_restore = static function () use ( &$transport_installed, &$transport_callback_keys, &$transport_restored, $transport_profile, $transport_guard ) {
			foreach ( $transport_installed as $hook => $owned_object ) {
				$object = $GLOBALS['wp_filter'][ $hook ] ?? null;
				$profile = $transport_profile[ $hook ];
				$key = $transport_callback_keys[ $hook ] ?? null;
				$entry = $object instanceof \WP_Hook && null !== $key ? ( $object->callbacks[ PHP_INT_MIN ][ $key ] ?? null ) : null;
				if ( $object === $owned_object && $entry === array( 'function' => $transport_guard, 'accepted_args' => $profile['accepted_args'] ) ) {
					remove_filter( $hook, $transport_guard, PHP_INT_MIN );
					if ( null === $profile['object'] && empty( $object->callbacks ) ) { unset( $GLOBALS['wp_filter'][ $hook ] ); }
				}
				$restored = $GLOBALS['wp_filter'][ $hook ] ?? null;
				if ( $restored !== $profile['object'] || ( $restored instanceof \WP_Hook ? $restored->callbacks : array() ) !== $profile['callbacks'] ) { $transport_restored = false; }
			}
			$transport_installed = array();
			$transport_callback_keys = array();
		};

		// Native WordPress caches WP_User::allcaps and the role registry in memory.
		// A cached permission must not outlive a committed role revocation.
		$native_authority = class_exists( 'WP_User', false );
		$authority_user = null;
		$authority_user_id = 0;
		$authority_baseline = null;
		$authority_profile = array();
		if ( $native_authority ) {
			if ( ! function_exists( 'wp_get_current_user' ) || ! function_exists( 'user_can' ) || ! function_exists( 'wp_roles' )
				|| ! function_exists( 'is_multisite' ) || is_multisite() || ! empty( $GLOBALS['wp_user_roles'] ) ) {
				return new \WP_Error( 'marr_replace_storage_unsupported', '権限の保存範囲を確認できないため、公開記事を変更しません。' );
			}
			$authority_user = wp_get_current_user();
			$authority_roles = wp_roles();
			$authority_user_id = self::replacement_positive_id( $authority_user->ID ?? 0 );
			if ( ! $authority_user instanceof \WP_User || 'WP_User' !== get_class( $authority_user ) || $authority_user_id < 1
				|| ! $authority_roles instanceof \WP_Roles || 'WP_Roles' !== get_class( $authority_roles ) || true !== $authority_roles->use_db
				|| $authority_user->get_site_id() !== (int) get_current_blog_id() || $authority_roles->get_site_id() !== (int) get_current_blog_id()
				|| $authority_user->cap_key !== $wpdb->prefix . 'capabilities' || $authority_roles->role_key !== $wpdb->prefix . 'user_roles' ) {
				return new \WP_Error( 'marr_replace_storage_unsupported', '標準の権限保存先を確認できないため、公開記事を変更しません。' );
			}
			foreach ( array( 'WP_User' => '/class-wp-user.php', 'WP_Roles' => '/class-wp-roles.php' ) as $class => $file ) {
				if ( realpath( ABSPATH . WPINC . $file ) !== ( new \ReflectionClass( $class ) )->getFileName() ) {
					return new \WP_Error( 'marr_replace_storage_unsupported', '標準の権限実装を確認できないため、公開記事を変更しません。' );
				}
			}
			foreach ( array( 'map_meta_cap', 'user_has_cap' ) as $hook ) {
				$object = $GLOBALS['wp_filter'][ $hook ] ?? null;
				$authority_profile[ $hook ] = array( 'object' => $object, 'callbacks' => $object instanceof \WP_Hook ? $object->callbacks : null );
			}
		}
		$original_db = $wpdb;
		$handle = $original_db->dbh;
		$original_ready = $original_db->ready;
		$original_ready_restored = false;
		$write_context = array();
		$write_budget = array();
		$revision_ids = array();
		$revision_meta_rows = array();
		$resource_lineage = array();
		foreach ( array( 'prefix','base_prefix','blogid','siteid','posts','postmeta','terms','term_taxonomy','term_relationships','termmeta' ) as $property ) {
			$resource_lineage[ $property ] = $original_db->$property;
		}
		if ( $native_authority ) {
			foreach ( array( 'users','usermeta','options' ) as $property ) { $resource_lineage[ $property ] = $original_db->$property; }
		}
		$resource_lineage['current_blog_id'] = (int) get_current_blog_id();
		$connection_id = 0;
		$database_name = '';
		$sql_mode = '';
		$state = 'PREFLIGHT';
		$guard_busy = false;
		$transaction_db = null;
		$baseline = null;
		$media = null;
		$attempt_value = '';
		$attempt_meta_id = 0;
		$attempt_committed = false;
		try {
			$nonce = bin2hex( random_bytes( 16 ) );
		} catch ( \Throwable $error ) {
			return new \WP_Error( 'marr_replace_storage_unsupported', '差し替え処理を安全に識別できないため、公開記事を変更しません。' );
		}
		$savepoint = 'marr_replace_' . $nonce;
		$quote_table = static function ( $table ) {
			if ( ! is_string( $table ) || ! preg_match( '/^[A-Za-z0-9_$]+$/D', $table ) ) {
				throw new \RuntimeException( 'marr_replace_storage_unsupported' );
			}
			return chr( 96 ) . $table . chr( 96 );
		};
		// Control/readback queries never use wpdb's reconnect-and-repeat behavior,
		// query filters, post-object filters, or WordPress object caches.
		$raw = static function ( $sql ) use ( &$transaction_db ) {
			if ( ! $transaction_db instanceof \wpdb ) {
				throw new \RuntimeException( 'marr_replace_database_error' );
			}
			return $transaction_db->replacement_raw_query( $sql );
		};
		$engine = static function ( $table ) use ( $raw, $quote_table, $original_db ) {
			// Access inside the transaction obtains a metadata lock before rechecking
			// the engine, so a concurrent ALTER cannot change it before our write.
			$raw( 'SELECT 1 FROM ' . $quote_table( $table ) . ' LIMIT 0' );
			$pattern = $original_db->esc_like( $table );
			$rows = $raw( $original_db->prepare( 'SHOW TABLE STATUS LIKE %s', $pattern ) );
			if ( 1 !== count( $rows ) || (string) ( $rows[0]['Name'] ?? '' ) !== $table
				|| 'innodb' !== strtolower( (string) ( $rows[0]['Engine'] ?? '' ) ) ) {
				throw new \RuntimeException( 'marr_replace_storage_unsupported' );
			}
		};
		$authority_snapshot = static function ( $lock ) use ( $native_authority, $authority_user_id, $raw, $quote_table, $original_db, $resource_lineage ) {
			if ( ! $native_authority ) { return null; }
			$suffix = $lock ? ' FOR UPDATE' : '';
			$users = $raw( $original_db->prepare( 'SELECT ID,user_login,user_nicename,user_email,user_url,user_registered,user_status,display_name FROM ' . $quote_table( $resource_lineage['users'] ) . ' WHERE ID = %d' . $suffix, $authority_user_id ) );
			$capabilities = $raw( $original_db->prepare( 'SELECT umeta_id,user_id,meta_key,meta_value FROM ' . $quote_table( $resource_lineage['usermeta'] ) . ' WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id' . $suffix, $authority_user_id, $resource_lineage['prefix'] . 'capabilities' ) );
			$roles = $raw( $original_db->prepare( 'SELECT option_id,option_name,option_value FROM ' . $quote_table( $resource_lineage['options'] ) . ' WHERE option_name = %s ORDER BY option_id' . $suffix, $resource_lineage['prefix'] . 'user_roles' ) );
			if ( 1 !== count( $users ) || self::replacement_positive_id( $users[0]['ID'] ?? null ) !== $authority_user_id
				|| 1 !== count( $capabilities ) || self::replacement_positive_id( $capabilities[0]['umeta_id'] ?? null ) < 1
				|| self::replacement_positive_id( $capabilities[0]['user_id'] ?? null ) !== $authority_user_id
				|| ( $capabilities[0]['meta_key'] ?? null ) !== $resource_lineage['prefix'] . 'capabilities'
				|| 1 !== count( $roles ) || self::replacement_positive_id( $roles[0]['option_id'] ?? null ) < 1
				|| ( $roles[0]['option_name'] ?? null ) !== $resource_lineage['prefix'] . 'user_roles' ) {
				throw new \RuntimeException( 'marr_replace_edit_permission' );
			}
			return array( 'users' => $users, 'capabilities' => $capabilities, 'roles' => $roles );
		};
		$authorize = static function ( $establish ) use ( $native_authority, $authority_user, $authority_user_id, &$authority_baseline,
			$authority_profile, $authority_snapshot, $source_id, $draft_id, $resource_lineage ) {
			if ( ! $native_authority ) { return current_user_can( 'edit_post', $source_id ) && current_user_can( 'edit_post', $draft_id ); }
			if ( self::replacement_positive_id( get_current_user_id() ) !== $authority_user_id ) { return false; }
			foreach ( $authority_profile as $hook => $profile ) {
				$object = $GLOBALS['wp_filter'][ $hook ] ?? null;
				if ( $object !== $profile['object'] || ( $object instanceof \WP_Hook ? $object->callbacks : null ) !== $profile['callbacks'] ) { return false; }
			}
			$actual = $authority_snapshot( $establish );
			if ( $establish ) { $authority_baseline = $actual; }
			elseif ( $actual !== $authority_baseline ) { return false; }
			// Reject malformed/object-bearing authority data without invoking wakeup.
			$caps = @unserialize( $actual['capabilities'][0]['meta_value'], array( 'allowed_classes' => false ) );
			$roles = @unserialize( $actual['roles'][0]['option_value'], array( 'allowed_classes' => false ) );
			if ( ! is_array( $caps ) || ! is_array( $roles ) || empty( $roles ) ) { return false; }
			foreach ( $caps as $cap => $grant ) { if ( ! is_string( $cap ) || '' === $cap || ! is_bool( $grant ) ) { return false; } }
			foreach ( $roles as $role => $definition ) {
				if ( ! is_string( $role ) || '' === $role || ! is_array( $definition ) || ! is_string( $definition['name'] ?? null ) || ! is_array( $definition['capabilities'] ?? null ) ) { return false; }
				foreach ( $definition['capabilities'] as $cap => $grant ) { if ( ! is_string( $cap ) || '' === $cap || ! is_bool( $grant ) ) { return false; } }
			}
			$fresh = clone $authority_user;
			$fresh->data = (object) $actual['users'][0];
			$fresh->ID = $authority_user_id;
			$fresh->cap_key = $resource_lineage['prefix'] . 'capabilities';
			$fresh->caps = $caps;
			$fresh->roles = array();
			$fresh->allcaps = array();
			// Match core get_role_caps merging, using only the locked role map.
			foreach ( $caps as $cap => $grant ) {
				if ( isset( $roles[ $cap ] ) ) {
					$fresh->roles[] = $cap;
					$fresh->allcaps = array_merge( $fresh->allcaps, $roles[ $cap ]['capabilities'] );
				}
			}
			$fresh->allcaps = array_merge( $fresh->allcaps, $caps );
			$allowed = user_can( $fresh, 'edit_post', $source_id ) && user_can( $fresh, 'edit_post', $draft_id );
			// Capability callbacks execute native PHP too. Recheck their profile
			// and the locked authority after they return, not just before them.
			foreach ( $authority_profile as $hook => $profile ) {
				$object = $GLOBALS['wp_filter'][ $hook ] ?? null;
				if ( $object !== $profile['object'] || ( $object instanceof \WP_Hook ? $object->callbacks : null ) !== $profile['callbacks'] ) { return false; }
			}
			return $allowed && self::replacement_positive_id( get_current_user_id() ) === $authority_user_id
				&& $authority_snapshot( false ) === $authority_baseline;
		};
		$lineage_matches = static function () use ( &$transaction_db, $original_db, $resource_lineage ) {
			if ( $GLOBALS['wpdb'] !== $transaction_db || (int) get_current_blog_id() !== $resource_lineage['current_blog_id'] ) { return false; }
			foreach ( $resource_lineage as $property => $expected ) {
				if ( 'current_blog_id' !== $property
					&& ( $original_db->$property !== $expected || $transaction_db->$property !== $expected ) ) { return false; }
			}
			return true;
		};
		$owned = static function () use ( &$state, &$transaction_db, $original_db, $handle, &$connection_id, &$database_name, &$sql_mode, $savepoint, $raw, $lineage_matches ) {
			if ( ! in_array( $state, array( 'OWNED_LOCKED', 'MUTATED', 'VERIFIED' ), true )
				|| ! $lineage_matches() || false !== $original_db->ready || $transaction_db->dbh !== $handle || $original_db->dbh !== $handle ) {
				$state = 'OUTCOME_UNKNOWN';
				throw new \RuntimeException( 'marr_replace_reconcile_required' );
			}
			$rows = $raw( 'SELECT CONNECTION_ID() AS cid, DATABASE() AS db_name, @@SESSION.sql_mode AS mode' );
			if ( 1 !== count( $rows ) || (int) $rows[0]['cid'] !== $connection_id || (string) $rows[0]['db_name'] !== $database_name || (string) $rows[0]['mode'] !== $sql_mode ) {
				$state = 'OUTCOME_UNKNOWN';
				throw new \RuntimeException( 'marr_replace_reconcile_required' );
			}
			// Releasing and recreating the private savepoint proves the original
			// transaction still exists without undoing any preceding write.
			try {
				$raw( 'RELEASE SAVEPOINT ' . $savepoint );
				$raw( 'SAVEPOINT ' . $savepoint );
			} catch ( \Throwable $error ) {
				$state = 'OUTCOME_UNKNOWN';
				throw new \RuntimeException( 'marr_replace_reconcile_required' );
			}
		};

		// Only these structured, locked resources may produce a DML permit.
		// Every permit is value/predicate-bound and has a one-use budget.
		$normalize = static function ( array $values ) {
			$result = array();
			foreach ( $values as $key => $value ) {
				if ( ! is_string( $key ) || ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/D', $key ) || ( ! is_int( $value ) && ! is_string( $value ) && null !== $value ) ) {
					throw new \RuntimeException( 'marr_replace_query_unsupported' );
				}
				if ( in_array( $key, array( 'ID','id','meta_id','post_id','source_post_id','draft_post_id','run_id','cycle','cover_media_id','post_author','post_parent','pending_draft_id' ), true ) ) {
					$zero_allowed = in_array( $key, array( 'post_parent','pending_draft_id' ), true ) && ( 0 === $value || '0' === $value );
					if ( ! $zero_allowed ) {
						$id = self::replacement_positive_id( $value );
						if ( $id < 1 ) { throw new \RuntimeException( 'marr_replace_query_unsupported' ); }
						$value = $id;
					}
				}
				$result[ $key ] = null === $value ? null : (string) $value;
			}
			ksort( $result );
			return $result;
		};
		$admit = static function ( $operation, $table, array $data, array $where ) use ( &$write_context, &$write_budget, &$revision_ids, $normalize, $owned, $resource_lineage, $source_id, $draft_id, $run_id, $description_key, $revision_meta_keys, $revision_profile_matches, $transport_check ) {
			$data = $normalize( $data ); $where = $normalize( $where );
			$owned();
			if ( ! $revision_profile_matches() ) { throw new \RuntimeException( 'marr_replace_storage_unsupported' ); }
			$transport_check();
			$context = $write_context;
			if ( empty( $context['bound'] ) ) { throw new \RuntimeException( 'marr_replace_query_unsupported' ); }
			$bound = $context['bound']; $budget = ''; $limit = 1;
			if ( $table === $resource_lineage['posts'] && 'main' === $context['phase'] ) {
				if ( 'update' === $operation && $where === array( 'ID' => (string) $source_id ) && isset( $data['post_content'] ) ) {
					foreach ( $data as $field => $value ) {
						if ( 'post_content' === $field ) { $expected = (string) $bound['draft']['post_content']; }
						elseif ( in_array( $field, array( 'post_modified','post_modified_gmt' ), true ) ) {
							if ( ! isset( $context['modified'][ $field ] ) || ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', (string) $value )
								|| strcmp( $value, $context['modified'][ $field ] ) < 0 || strcmp( $value, current_time( 'mysql', 'post_modified_gmt' === $field ) ) > 0 ) { throw new \RuntimeException( 'marr_replace_query_unsupported' ); }
							continue;
						} else {
							if ( ! array_key_exists( $field, $bound['source'] ) ) { throw new \RuntimeException( 'marr_replace_query_unsupported' ); }
							$expected = (string) $bound['source'][ $field ];
						}
						if ( $value !== $expected ) { throw new \RuntimeException( 'marr_replace_query_unsupported' ); }
					}
					$budget = 'source_body';
				} elseif ( 'insert' === $operation && 'revision' === ( $data['post_type'] ?? '' ) && 'inherit' === ( $data['post_status'] ?? '' )
					&& (string) $source_id === ( $data['post_parent'] ?? '' ) && (string) $source_id . '-revision-v1' === ( $data['post_name'] ?? '' )
					&& (string) $bound['source']['post_title'] === ( $data['post_title'] ?? '' )
					&& in_array( $data['post_content'] ?? null, array( (string) $bound['source']['post_content'], (string) $bound['draft']['post_content'] ), true )
					&& (string) ( $bound['source']['post_excerpt'] ?? '' ) === ( $data['post_excerpt'] ?? '' )
					&& function_exists( 'get_current_user_id' ) && (int) get_current_user_id() > 0 && (string) (int) get_current_user_id() === ( $data['post_author'] ?? '' ) ) {
					foreach ( $data as $field => $value ) {
						if ( in_array( $field, array( 'post_type','post_status','post_parent','post_name','post_title','post_content','post_excerpt','post_author' ), true ) ) { continue; }
						if ( in_array( $field, array( 'post_date','post_date_gmt','post_modified','post_modified_gmt' ), true ) && preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', (string) $value ) ) { continue; }
						if ( in_array( $field, array( 'comment_status','ping_status' ), true ) && in_array( $value, array( 'open','closed' ), true ) ) { continue; }
						if ( in_array( $field, array( 'post_password','to_ping','pinged','post_mime_type','guid','post_content_filtered' ), true ) && '' === $value ) { continue; }
						if ( 'menu_order' === $field && '0' === $value ) { continue; }
						throw new \RuntimeException( 'marr_replace_query_unsupported' );
					}
					$budget = 'new_source_revision'; $limit = 2;
				} elseif ( 'update' === $operation && 1 === count( $where ) && isset( $where['ID'] ) && isset( $revision_ids[ (int) $where['ID'] ] )
					&& 1 === count( $data ) && isset( $data['guid'] ) && $data['guid'] === (string) get_permalink( (int) $where['ID'] ) ) {
					$budget = 'revision_guid_' . $where['ID'];
				}
			} elseif ( $table === $resource_lineage['postmeta'] ) {
				$targets = $context['meta_targets'] ?? array();
				if ( 'insert' === $operation && 'main' === $context['phase'] && empty( $where ) && 3 === count( $data )
					&& isset( $data['post_id'], $data['meta_key'], $data['meta_value'] ) && 'footnotes' === $data['meta_key']
					&& array( 'footnotes' ) === $revision_meta_keys && isset( $revision_ids[ (int) $data['post_id'] ] )
					&& ( $bound['meta'][ $source_id ]['footnotes'] ?? array() ) === array( $data['meta_value'] ) ) {
					// One exact raw value, once, only for a revision inserted by this
					// owned attempt. Empty string and '0' are values, not absence.
					$budget = 'revision_meta_' . $data['post_id'] . '_footnotes';
				} elseif ( 'insert' === $operation && 3 === count( $data ) && isset( $data['post_id'], $data['meta_key'], $data['meta_value'] )
					&& isset( $targets[ (int) $data['post_id'] ][ $data['meta_key'] ] ) && $data['meta_value'] === $targets[ (int) $data['post_id'] ][ $data['meta_key'] ]
					&& empty( $bound['meta'][ (int) $data['post_id'] ][ $data['meta_key'] ] ) ) {
					$budget = 'meta_' . $data['post_id'] . '_' . $data['meta_key'];
				} elseif ( 'update' === $operation && 1 === count( $data ) && array_key_exists( 'meta_value', $data ) ) {
					foreach ( $context['baseline']['meta'] as $row ) {
						$id = (int) $row['post_id']; $key = (string) $row['meta_key'];
						if ( ! isset( $targets[ $id ][ $key ] ) || $data['meta_value'] !== $targets[ $id ][ $key ] ) { continue; }
						$basic = array( 'post_id' => (string) $id, 'meta_key' => $key );
						$exact = $normalize( array( 'meta_id' => $row['meta_id'], 'post_id' => $id, 'meta_key' => $key, 'meta_value' => $row['meta_value'] ) );
						if ( $where === $normalize( $basic ) || $where === $normalize( $basic + array( 'meta_value' => $row['meta_value'] ) )
							|| $where === array( 'meta_id' => (string) $row['meta_id'] ) || $where === $exact ) {
							$budget = 'meta_' . $id . '_' . $key; break;
						}
					}
				} elseif ( 'delete' === $operation && 'main' === $context['phase'] && empty( $data )
					&& $where === $normalize( array( 'post_id' => $source_id, 'meta_key' => '_marr_active_work_copy', 'meta_value' => $draft_id ) )
					&& ( $bound['meta'][ $source_id ]['_marr_active_work_copy'] ?? array() ) === array( (string) $draft_id ) ) {
					$budget = 'clear_source_pointer';
				}
			} elseif ( $table === DB::table( 'ledger' ) && 'main' === $context['phase'] && 'update' === $operation ) {
				$ledger = $bound['ledger'];
				if ( isset( $context['completed_at'] )
					&& $data === $normalize( array( 'republished_at' => $context['completed_at'], 'pending_draft_id' => 0 ) )
					&& $where === $normalize( array( 'id' => $ledger['id'], 'source_post_id' => $source_id, 'run_id' => $run_id, 'cycle' => $ledger['cycle'], 'pending_draft_id' => $draft_id, 'republished_at' => $ledger['republished_at'] ) ) ) { $budget = 'success_ledger'; }
			}
			if ( '' === $budget || ( $write_budget[ $budget ] ?? 0 ) >= $limit ) { throw new \RuntimeException( 'marr_replace_query_unsupported' ); }
			$write_budget[ $budget ] = ( $write_budget[ $budget ] ?? 0 ) + 1;
			return array( 'budget' => $budget, 'data' => $data, 'where' => $where );
		};
		$record_insert = static function ( $table, $data, $id ) use ( &$revision_ids, &$revision_meta_rows, $resource_lineage, $source_id, $draft_id ) {
			if ( $table === $resource_lineage['posts'] && 'revision' === ( $data['post_type'] ?? '' ) ) {
				if ( $id < 1 || in_array( $id, array( $source_id, $draft_id ), true ) ) { throw new \RuntimeException( 'marr_replace_query_unsupported' ); }
				$revision_ids[ $id ] = $data;
			} elseif ( $table === $resource_lineage['posts'] && isset( $revision_ids[ $id ] ) && 1 === count( $data ) && isset( $data['guid'] ) ) {
				$revision_ids[ $id ]['guid'] = $data['guid'];
			} elseif ( $table === $resource_lineage['postmeta'] && isset( $data['post_id'], $data['meta_key'], $data['meta_value'] )
				&& isset( $revision_ids[ (int) $data['post_id'] ] ) ) {
				if ( self::replacement_positive_id( $id ) < 1 || 'footnotes' !== $data['meta_key'] ) { throw new \RuntimeException( 'marr_replace_query_unsupported' ); }
				$revision_meta_rows[ (int) $data['post_id'] ][] = array( 'meta_id' => (string) $id, 'post_id' => $data['post_id'], 'meta_key' => $data['meta_key'], 'meta_value' => $data['meta_value'] );
			}
		};
		$guard = static function ( $sql, $admitted_dml = false ) use ( &$guard_busy, $owned, $revision_profile_matches, $transport_check ) {
			if ( $guard_busy || ! is_string( $sql ) ) {
				throw new \RuntimeException( 'marr_replace_query_unsupported' );
			}
			$guard_busy = true;
			try {
				$owned();
				if ( ! $revision_profile_matches() ) { throw new \RuntimeException( 'marr_replace_storage_unsupported' ); }
				$transport_check();
				if ( preg_match( '/^\s*(?:EXPLAIN\b|SHOW\s+EXPLAIN\b)/i', $sql ) ) { throw new \RuntimeException( 'marr_replace_query_unsupported' ); }
				if ( $admitted_dml ) { return $sql; }
				// Ignore quoted DATA when classifying SQL. This lexer requires the
				// captured non-ANSI, backslash-escaping core session mode.
				$skeleton = '';
				$quote = '';
				for ( $index = 0, $length = strlen( $sql ); $index < $length; ++$index ) {
					$character = $sql[ $index ];
					if ( '' !== $quote ) {
						if ( chr( 92 ) === $character ) { ++$index; continue; }
						if ( $character === $quote ) {
							if ( $index + 1 < $length && $sql[ $index + 1 ] === $quote ) { ++$index; }
							else { $quote = ''; }
						}
						$skeleton .= ' ';
					} elseif ( chr( 39 ) === $character || chr( 34 ) === $character ) {
						$quote = $character; $skeleton .= ' ';
					} else { $skeleton .= $character; }
				}
				$statement = preg_replace( '/;\\s*$/', '', $skeleton );
				if ( '' !== $quote || preg_match( '/;|\\/\\*|--(?:\\s|$)|#/', $statement )
					|| ( preg_match( '/^\\s*(SELECT|SHOW)\\b/i', $statement ) && preg_match( '/\\bINTO\\b/i', $statement ) ) ) {
					throw new \RuntimeException( 'marr_replace_query_unsupported' );
				}
				// Unknown stored functions/procedures are not assumed read-only.
				$known_functions = array( 'COUNT','MAX','MIN','SUM','AVG','CAST','CONVERT','COALESCE','IFNULL','NULLIF','IF',
					'CONCAT','CONCAT_WS','LOWER','UPPER','LENGTH','CHAR_LENGTH','SUBSTRING','SUBSTR','LEFT','RIGHT','REPLACE','TRIM',
					'LTRIM','RTRIM','FIELD','FIND_IN_SET','ABS','ROUND','FLOOR','CEIL','GREATEST','LEAST','DATE','DATE_FORMAT',
					'YEAR','MONTH','DAY','CURRENT_TIMESTAMP','NOW','UTC_TIMESTAMP','UNIX_TIMESTAMP',
					'IN','NOT','EXISTS','VALUES','VALUE','AND','OR','WHERE','ON','SET','SELECT','FROM','JOIN','HAVING','AS','BINARY' );
				$function_statement = $statement;
				// Qualified/quoted calls can resolve to stored functions even when
				// their name resembles a builtin; no such function is accepted.
				if ( preg_match( '/' . chr( 96 ) . '(?:' . chr( 96 ) . chr( 96 ) . '|[^' . chr( 96 ) . '])+' . chr( 96 ) . '\s*\(|\.\s*[A-Za-z0-9_$\x80-\xff]+\s*\(/', $function_statement ) ) {
					throw new \RuntimeException( 'marr_replace_query_unsupported' );
				}
				preg_match_all( '/([A-Za-z_$\x80-\xff][A-Za-z0-9_$\x80-\xff]*)\s*\(/', $function_statement, $functions );
				foreach ( $functions[1] as $function ) {
					if ( ! in_array( strtoupper( $function ), $known_functions, true ) ) {
						throw new \RuntimeException( 'marr_replace_query_unsupported' );
					}
				}
				// DDL, transaction control, SET/USE, CALL/DO, executable leading
				// comments, and unrecognized statements cannot bypass our boundary.
				if ( preg_match( '/^\s*(SELECT|SHOW)\b/i', $sql ) ) {
					return $sql;
				}
				throw new \RuntimeException( 'marr_replace_query_unsupported' );
			} finally {
				$guard_busy = false;
			}
		};

		// A narrow core-wpdb adapter shares the already-open native handle. It
		// applies query filters once, guards their FINAL SQL, and executes once.
		// No credentials are copied; reconnect, query replay and database switching
		// are disabled throughout the replacement scope.
		$transaction_db = new class( $original_db, $handle, $guard, $admit, $record_insert ) extends \wpdb {
			private $replacement_guard;
			private $replacement_admit;
			private $replacement_record_insert;
			private $pending_sql = null;
			private $filter_running = false;
			public function __construct( $original, $handle, $guard, $admit, $record_insert ) {
				$this->dbh = $handle;
				$this->replacement_guard = $guard;
				$this->replacement_admit = $admit;
				$this->replacement_record_insert = $record_insert;
				foreach ( array( 'prefix','base_prefix','blogid','siteid','charset','collate','field_types','is_mysql' ) as $property ) {
					$this->$property = $original->$property;
				}
				foreach ( $original->tables( 'all', true ) as $property => $table ) { $this->$property = $table; }
				$this->ready = true;
				$this->show_errors = false;
				$this->suppress_errors = true;
			}
			private function replacement_parent_query_without_filters( $query ) {
				$had_query_filter = isset( $GLOBALS['wp_filter'] ) && is_array( $GLOBALS['wp_filter'] ) && array_key_exists( 'query', $GLOBALS['wp_filter'] );
				$saved_query_filter = $had_query_filter ? $GLOBALS['wp_filter']['query'] : null;
				if ( $had_query_filter ) { unset( $GLOBALS['wp_filter']['query'] ); }
				try {
					return parent::query( $query );
				} finally {
					if ( $had_query_filter ) { $GLOBALS['wp_filter']['query'] = $saved_query_filter; }
				}
			}
			public function replacement_raw_query( $query ) {
				if ( ! is_string( $query ) || '' === trim( $query ) ) { throw new \RuntimeException( 'marr_replace_database_error' ); }
				$result = $this->replacement_parent_query_without_filters( $query );
				if ( false === $result ) { throw new \RuntimeException( 'marr_replace_database_error' ); }
				if ( preg_match( '/^\s*(SELECT|SHOW)\b/i', $query ) ) {
					return array_map( static function ( $row ) { return is_object( $row ) ? get_object_vars( $row ) : (array) $row; }, (array) $this->last_result );
				}
				return true;
			}
			public function db_connect( $allow_bail = true ) { return false; }
			public function check_connection( $allow_bail = true ) { return false; }
			public function select( $db, $dbh = null ) { throw new \RuntimeException( 'marr_replace_query_unsupported' ); }
			public function insert( $table, $data, $format = null ) { return $this->replacement_dml( 'insert', $table, $data, array() ); }
			public function update( $table, $data, $where, $format = null, $where_format = null ) { return $this->replacement_dml( 'update', $table, $data, $where ); }
			public function delete( $table, $where, $where_format = null ) { return $this->replacement_dml( 'delete', $table, array(), $where ); }
			public function replace( $table, $data, $format = null ) { throw new \RuntimeException( 'marr_replace_query_unsupported' ); }
			public function _insert_replace_helper( $table, $data, $format = null, $type = 'INSERT' ) { throw new \RuntimeException( 'marr_replace_query_unsupported' ); }
			private function replacement_dml( $operation, $table, $data, $where ) {
				if ( $this->filter_running || null !== $this->pending_sql || ! is_array( $data ) || ! is_array( $where ) ) { throw new \RuntimeException( 'marr_replace_query_unsupported' ); }
				$admit = $this->replacement_admit; $authorization = $admit( $operation, $table, $data, $where );
				$data = $authorization['data']; $where = $authorization['where'];
				// Caller-supplied formats cannot change admitted values. Exact raw
				// strings (and SQL NULL) are compiled with fixed placeholders.
				$values = array(); $assignments = array(); $fields = array(); $placeholders = array();
				foreach ( $data as $field => $value ) {
					$fields[] = chr( 96 ) . $field . chr( 96 );
					$placeholder = null === $value ? 'NULL' : '%s';
					$placeholders[] = $placeholder; $assignments[] = chr( 96 ) . $field . chr( 96 ) . ' = ' . $placeholder;
					if ( null !== $value ) { $values[] = (string) $value; }
				}
				$conditions = array();
				foreach ( $where as $field => $value ) {
					$conditions[] = chr( 96 ) . $field . chr( 96 ) . ( null === $value ? ' IS NULL' : ' = %s' );
					if ( null !== $value ) { $values[] = (string) $value; }
				}
				$quoted_table = chr( 96 ) . $table . chr( 96 );
				if ( 'insert' === $operation ) { $sql = 'INSERT INTO ' . $quoted_table . ' (' . implode( ', ', $fields ) . ') VALUES (' . implode( ', ', $placeholders ) . ')'; }
				elseif ( 'update' === $operation ) { $sql = 'UPDATE ' . $quoted_table . ' SET ' . implode( ', ', $assignments ) . ' WHERE ' . implode( ' AND ', $conditions ); }
				else { $sql = 'DELETE FROM ' . $quoted_table . ' WHERE ' . implode( ' AND ', $conditions ); }
				$this->pending_sql = $this->prepare( $sql, $values );
				try { $result = $this->query( $this->pending_sql ); }
				finally { $this->pending_sql = null; }
				if ( 'insert' === $operation && 1 === $result ) { $record = $this->replacement_record_insert; $record( $table, $data, (int) $this->insert_id ); }
				elseif ( 'update' === $operation && isset( $where['ID'], $data['guid'] ) && 1 === count( $data ) ) {
					if ( false === $result ) { throw new \RuntimeException( 'marr_replace_query_unsupported' ); }
					$record = $this->replacement_record_insert; $record( $table, $data, (int) $where['ID'] );
				}
				return $result;
			}

			public function query( $query ) {
				if ( ! $this->ready ) { return false; }
				$expected_sql = $this->pending_sql;
				$this->pending_sql = null; // Consume before any reentrant query filter.
				if ( null !== $expected_sql && $query !== $expected_sql ) { throw new \RuntimeException( 'marr_replace_query_unsupported' ); }
				if ( preg_match( '/^\s*(?:EXPLAIN\b|SHOW\s+EXPLAIN\b)/i', $query ) ) { throw new \RuntimeException( 'marr_replace_query_unsupported' ); }
				if ( null === $expected_sql && ! preg_match( '/^\s*(SELECT|SHOW)\b/i', $query ) ) { throw new \RuntimeException( 'marr_replace_query_unsupported' ); }
				$canonical_sql = null === $expected_sql ? null : $this->remove_placeholder_escape( $expected_sql );
				$was_filter_running = $this->filter_running; $this->filter_running = true;
				try { $query = apply_filters( 'query', $query ); }
				finally { $this->filter_running = $was_filter_running; }
				if ( null !== $expected_sql && $query !== $canonical_sql ) { throw new \RuntimeException( 'marr_replace_query_unsupported' ); }
				if ( ! is_string( $query ) || '' === trim( $query ) ) { return false; }
				$guard = $this->replacement_guard;
				$guard( $query, null !== $expected_sql );
				return $this->replacement_parent_query_without_filters( $query );
			}
		};
		$start = static function () use ( &$state, &$connection_id, &$database_name, &$sql_mode, $raw, $savepoint, $engine, $original_db, $lineage_matches, $revision_profile_matches, $transport_check, $native_authority ) {
			if ( ! $revision_profile_matches() ) { throw new \RuntimeException( 'marr_replace_storage_unsupported' ); }
			$transport_check();
			if ( ! $lineage_matches() ) { throw new \RuntimeException( 'marr_replace_storage_unsupported' ); }
			$rows = $raw( 'SELECT CONNECTION_ID() AS cid, DATABASE() AS db_name, @@SESSION.autocommit AS ac, @@SESSION.sql_mode AS mode' );
			if ( 1 !== count( $rows ) || 1 !== (int) $rows[0]['ac'] || '' === (string) $rows[0]['db_name']
				|| ( $connection_id > 0 && (int) $rows[0]['cid'] !== $connection_id )
				|| ( '' !== $database_name && (string) $rows[0]['db_name'] !== $database_name )
				|| preg_match( '/(?:^|,)(?:NO_BACKSLASH_ESCAPES|ANSI_QUOTES)(?:,|$)/i', (string) $rows[0]['mode'] )
				|| ( '' !== $sql_mode && (string) $rows[0]['mode'] !== $sql_mode ) ) {
				throw new \RuntimeException( 'marr_replace_storage_unsupported' );
			}
			$connection_id = (int) $rows[0]['cid'];
			$database_name = (string) $rows[0]['db_name'];
			$sql_mode = (string) $rows[0]['mode'];
			// Non-SESSION SET TRANSACTION is refused by MySQL/MariaDB if a
			// transaction is already active. Never START (implicit COMMIT) then.
			try { $raw( 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE' ); }
			catch ( \Throwable $error ) { throw new \RuntimeException( 'marr_replace_storage_unsupported' ); }
			$raw( 'START TRANSACTION' );
			$state = 'OWNED_LOCKED';
			$raw( 'SAVEPOINT ' . $savepoint );
			foreach ( array( $original_db->posts, $original_db->postmeta, DB::table( 'runs' ), DB::table( 'ledger' ), $original_db->terms,
				$original_db->term_taxonomy, $original_db->term_relationships, $original_db->termmeta ) as $table ) { $engine( $table ); }
			if ( $native_authority ) { foreach ( array( $original_db->users, $original_db->usermeta, $original_db->options ) as $table ) { $engine( $table ); } }
		};
		$commit = static function () use ( &$state, $owned, $raw, $revision_profile_matches, $transport_check, $authorize ) {
			$owned();
			if ( ! $revision_profile_matches() ) { throw new \RuntimeException( 'marr_replace_storage_unsupported' ); }
			$transport_check();
			if ( ! $authorize( false ) ) { throw new \RuntimeException( 'marr_replace_edit_permission' ); }
			if ( ! $revision_profile_matches() ) { throw new \RuntimeException( 'marr_replace_storage_unsupported' ); }
			$transport_check();
			// Native capability callbacks may break the captured transaction.
			// Prove physical ownership after those callbacks, immediately at commit.
			$owned();
			// Setting this BEFORE sending COMMIT prevents finally from treating a
			// lost acknowledgement as an owned transaction that can be restored.
			$state = 'COMMIT_PENDING';
			try {
				$raw( 'COMMIT AND NO CHAIN NO RELEASE' );
			} catch ( \Throwable $error ) {
				$state = 'OUTCOME_UNKNOWN';
				throw new \RuntimeException( 'marr_replace_reconcile_required' );
			}
			$state = 'COMMITTED';
		};
		$snapshot = static function ( $lock ) use ( $raw, $quote_table, $original_db, $resource_lineage, $source_id, $draft_id, $run_id ) {
			$suffix = $lock ? ' FOR UPDATE' : '';
			$post_rows = $raw( $original_db->prepare( 'SELECT * FROM ' . $quote_table( $resource_lineage['posts'] ) . ' WHERE ID IN (%d,%d) ORDER BY ID' . $suffix, min( $source_id, $draft_id ), max( $source_id, $draft_id ) ) );
			$posts = array();
			foreach ( $post_rows as $row ) { $id = self::replacement_positive_id( $row['ID'] ); if ( $id < 1 ) { throw new \RuntimeException( 'marr_replace_posts' ); } $posts[ $id ] = $row; }
			// SERIALIZABLE range locks include metadata insert gaps, not just the
			// current thumbnail/SEO rows. All cycles are locked to prevent a new
			// ledger cycle from racing a previously approved copy.
			$meta = $raw( $original_db->prepare( 'SELECT meta_id,post_id,meta_key,meta_value FROM ' . $quote_table( $resource_lineage['postmeta'] ) . ' WHERE post_id IN (%d,%d) ORDER BY post_id,meta_id' . $suffix, min( $source_id, $draft_id ), max( $source_id, $draft_id ) ) );
			$run_rows = $raw( $original_db->prepare( 'SELECT * FROM ' . $quote_table( DB::table( 'runs' ) ) . ' WHERE id = %d' . $suffix, $run_id ) );
			$ledger = $raw( $original_db->prepare( 'SELECT * FROM ' . $quote_table( DB::table( 'ledger' ) ) . ' WHERE source_post_id = %d ORDER BY cycle,id' . $suffix, $source_id ) );
			$relationships = $raw( $original_db->prepare( 'SELECT * FROM ' . $quote_table( $resource_lineage['term_relationships'] ) . ' WHERE object_id IN (%d,%d) ORDER BY object_id,term_taxonomy_id' . $suffix, min( $source_id, $draft_id ), max( $source_id, $draft_id ) ) );
			$taxonomy_ids = array_values( array_unique( array_map( static function ( $row ) { return (int) $row['term_taxonomy_id']; }, $relationships ) ) );
			sort( $taxonomy_ids );
			$taxonomy = empty( $taxonomy_ids ) ? array() : $raw( 'SELECT * FROM ' . $quote_table( $resource_lineage['term_taxonomy'] ) . ' WHERE term_taxonomy_id IN (' . implode( ',', $taxonomy_ids ) . ') ORDER BY term_taxonomy_id' . $suffix );
			$term_ids = array_values( array_unique( array_map( static function ( $row ) { return (int) $row['term_id']; }, $taxonomy ) ) );
			sort( $term_ids );
			$terms = empty( $term_ids ) ? array() : $raw( 'SELECT * FROM ' . $quote_table( $resource_lineage['terms'] ) . ' WHERE term_id IN (' . implode( ',', $term_ids ) . ') ORDER BY term_id' . $suffix );
			$term_meta = empty( $term_ids ) ? array() : $raw( 'SELECT * FROM ' . $quote_table( $resource_lineage['termmeta'] ) . ' WHERE term_id IN (' . implode( ',', $term_ids ) . ') ORDER BY term_id,meta_id' . $suffix );
			return array( 'posts' => $posts, 'meta' => $meta, 'run' => $run_rows, 'ledger' => $ledger,
				'taxonomy' => array( 'relationships' => $relationships, 'taxonomy' => $taxonomy, 'terms' => $terms, 'meta' => $term_meta ) );
		};
		$media_snapshot = static function ( $media_id, $lock ) use ( $raw, $quote_table, $original_db, $resource_lineage, $draft_id, $source_id, $run_id ) {
			$suffix = $lock ? ' FOR UPDATE' : '';
			$posts = $raw( $original_db->prepare( 'SELECT * FROM ' . $quote_table( $resource_lineage['posts'] ) . ' WHERE ID = %d' . $suffix, $media_id ) );
			$meta = $raw( $original_db->prepare( 'SELECT meta_id,post_id,meta_key,meta_value FROM ' . $quote_table( $resource_lineage['postmeta'] ) . ' WHERE post_id = %d ORDER BY meta_id' . $suffix, $media_id ) );
			$values = array();
			foreach ( $meta as $row ) { $values[ (string) $row['meta_key'] ][] = (string) $row['meta_value']; }
			if ( 1 !== count( $posts ) || 'attachment' !== (string) $posts[0]['post_type'] || 'image/webp' !== (string) $posts[0]['post_mime_type']
				|| (int) $posts[0]['post_parent'] !== $draft_id
				|| ( $values['_marr_generated_cover'] ?? array() ) !== array( '1' )
				|| ( $values['_marr_source_post_id'] ?? array() ) !== array( (string) $source_id )
				|| ( $values['_marr_run_id'] ?? array() ) !== array( (string) $run_id ) ) {
				throw new \RuntimeException( 'marr_replace_thumbnail' );
			}
			wp_cache_delete( (int) $media_id, 'posts' );
			wp_cache_delete( (int) $media_id, 'post_meta' );
			return array( 'posts' => $posts, 'meta' => $meta );
		};
		$meta_map = static function ( array $rows ) {
			$map = array();
			foreach ( $rows as $row ) { $id = self::replacement_positive_id( $row['post_id'] ); if ( $id < 1 || self::replacement_positive_id( $row['meta_id'] ) < 1 ) { throw new \RuntimeException( 'marr_replace_meta_ambiguous' ); } $map[ $id ][ (string) $row['meta_key'] ][] = (string) $row['meta_value']; }
			foreach ( $map as &$values ) { ksort( $values ); }
			unset( $values );
			ksort( $map );
			return $map;
		};
		$one_meta = static function ( array $map, $id, $key ) {
			$values = $map[ $id ][ $key ] ?? array();
			if ( count( $values ) > 1 ) { throw new \RuntimeException( 'marr_replace_meta_ambiguous' ); }
			return count( $values ) ? (string) $values[0] : '';
		};
		$validate = static function ( array $data, $expected_attempt ) use ( $source_id, $draft_id, $run_id, $meta_map, $one_meta, $description_key, $revision_meta_keys ) {
			$source_row = $data['posts'][ $source_id ] ?? null;
			$draft_row = $data['posts'][ $draft_id ] ?? null;
			if ( 2 !== count( $data['posts'] ) || ! is_array( $source_row ) || ! is_array( $draft_row )
				|| 'publish' !== (string) $source_row['post_status'] || 'draft' !== (string) $draft_row['post_status']
				|| ! in_array( (string) $source_row['post_type'], array( 'post','page' ), true )
				|| (string) $draft_row['post_type'] !== (string) $source_row['post_type']
				|| (string) $draft_row['post_title'] !== (string) $source_row['post_title']
				|| self::replacement_positive_id( $source_row['post_author'] ) < 1 || self::replacement_positive_id( $draft_row['post_author'] ) !== self::replacement_positive_id( $source_row['post_author'] ) ) {
				throw new \RuntimeException( 'marr_replace_posts' );
			}
			$map = $meta_map( $data['meta'] );
			$source_footnotes = $map[ $source_id ]['footnotes'] ?? array();
			if ( count( $source_footnotes ) > 1 ) { throw new \RuntimeException( 'marr_replace_meta_ambiguous' ); }
			if ( count( $source_footnotes ) && array( 'footnotes' ) !== $revision_meta_keys ) {
				throw new \RuntimeException( 'marr_replace_storage_unsupported' );
			}
			$run = 1 === count( $data['run'] ) ? $data['run'][0] : null;
			if ( ! is_array( $run ) || self::replacement_positive_id( $run['id'] ) !== $run_id || self::replacement_positive_id( $run['source_post_id'] ) !== $source_id
				|| self::replacement_positive_id( $run['draft_post_id'] ) !== $draft_id || 'remake' !== (string) $run['execution_type']
				|| 'completed' !== (string) $run['status'] || 'complete' !== (string) $run['stage']
				|| '' === (string) $run['completed_at'] || self::replacement_positive_id( $run['cycle'] ) < 1 ) {
				throw new \RuntimeException( 'marr_replace_run' );
			}
			$matching = array_values( array_filter( $data['ledger'], static function ( $row ) use ( $run, $run_id ) {
				return self::replacement_positive_id( $row['cycle'] ) === self::replacement_positive_id( $run['cycle'] ) && self::replacement_positive_id( $row['run_id'] ) === $run_id;
			} ) );
			$last = empty( $data['ledger'] ) ? null : $data['ledger'][ count( $data['ledger'] ) - 1 ];
			if ( 1 !== count( $matching ) || ! is_array( $last ) || self::replacement_positive_id( $last['id'] ) < 1 || self::replacement_positive_id( $last['id'] ) !== self::replacement_positive_id( $matching[0]['id'] ) ) {
				throw new \RuntimeException( 'marr_replace_ledger_missing' );
			}
			$ledger = $matching[0];
			// A committed ledger is checked BEFORE marker, hash, or repeat writes.
			if ( '' !== (string) $ledger['republished_at'] && in_array( $ledger['pending_draft_id'], array( 0, '0' ), true ) ) {
				throw new \RuntimeException( 'marr_replace_already_done' );
			}
			if ( '' !== (string) $ledger['republished_at'] || self::replacement_positive_id( $ledger['pending_draft_id'] ) !== $draft_id
				|| '' !== $one_meta( $map, $draft_id, '_marr_replaced_at_gmt' )
				|| self::replacement_positive_id( $one_meta( $map, $source_id, '_marr_last_replaced_run_id' ) ) === $run_id
				|| $one_meta( $map, $draft_id, '_marr_replace_attempt' ) !== $expected_attempt ) {
				throw new \RuntimeException( 'marr_replace_reconcile_required' );
			}
			$native = 1 === (int) $one_meta( $map, $draft_id, '_marr_native_work_copy' );
			$legacy = 1 === (int) $one_meta( $map, $draft_id, '_dp_is_rewrite_republish_copy' )
				&& self::replacement_positive_id( $one_meta( $map, $draft_id, '_dp_original' ) ) === $source_id;
			if ( ( ! $native && ! $legacy ) || 1 !== (int) $one_meta( $map, $draft_id, '_marr_owned' )
				|| self::replacement_positive_id( $one_meta( $map, $draft_id, '_marr_source_post_id' ) ) !== $source_id
				|| self::replacement_positive_id( $one_meta( $map, $draft_id, '_marr_run_id' ) ) !== $run_id
				|| ( self::replacement_positive_id( $one_meta( $map, $source_id, '_marr_active_work_copy' ) ) !== $draft_id
					&& self::replacement_positive_id( $one_meta( $map, $source_id, '_dp_has_rewrite_republish_copy' ) ) !== $draft_id ) ) {
				throw new \RuntimeException( 'marr_replace_ownership' );
			}
			$source_hash = strtolower( $one_meta( $map, $draft_id, '_marr_source_hash' ) );
			$output_hash = strtolower( $one_meta( $map, $draft_id, '_marr_output_hash' ) );
			if ( ! preg_match( '/^[a-f0-9]{64}$/D', $source_hash ) || ! preg_match( '/^[a-f0-9]{64}$/D', $output_hash )
				|| ! hash_equals( $source_hash, hash( 'sha256', (string) $source_row['post_content'] ) )
				|| ! hash_equals( $source_hash, (string) $run['source_hash'] ) || ! hash_equals( $source_hash, (string) $ledger['source_hash'] )
				|| (string) $ledger['live_title'] !== (string) $source_row['post_title']
				|| (string) $ledger['live_slug'] !== (string) $source_row['post_name']
				|| (string) $ledger['live_url'] !== (string) get_permalink( new \WP_Post( (object) $source_row ) ) ) {
				throw new \RuntimeException( 'marr_replace_source_changed' );
			}
			if ( ! hash_equals( $output_hash, hash( 'sha256', (string) $draft_row['post_content'] ) )
				|| ! hash_equals( $output_hash, (string) $run['output_hash'] ) || ! hash_equals( $output_hash, (string) $ledger['output_hash'] )
				|| ! hash_equals( $output_hash, $one_meta( $map, $draft_id, '_marr_last_generated_hash' ) )
				|| '' === (string) $ledger['completed_at'] ) {
				throw new \RuntimeException( 'marr_replace_draft_changed' );
			}
			$thumb = self::replacement_positive_id( $one_meta( $map, $draft_id, '_thumbnail_id' ) );
			if ( $thumb < 1 || $thumb !== self::replacement_positive_id( $run['cover_media_id'] ) || $thumb !== self::replacement_positive_id( $ledger['cover_media_id'] ) ) {
				throw new \RuntimeException( 'marr_replace_thumbnail' );
			}
			return array( 'source' => $source_row, 'draft' => $draft_row, 'run' => $run, 'ledger' => $ledger, 'meta' => $map,
				'source_hash' => $source_hash, 'output_hash' => $output_hash, 'thumb' => $thumb,
				'description' => trim( $one_meta( $map, $draft_id, $description_key ) ) );
		};


		if ( $publish_hook_object ) {
			$publish_wrapper = static function ( $post_id ) use ( $source_id, &$publish_deferred, &$write_context ) {
				if ( self::replacement_positive_id( $post_id ) !== $source_id || 'main' !== ( $write_context['phase'] ?? '' ) || $publish_deferred ) {
					throw new \RuntimeException( 'marr_replace_query_unsupported' );
				}
				$publish_deferred = true;
			};
		}
		$previous_cache_addition = wp_suspend_cache_addition();
		wp_suspend_cache_addition( true );
		$error_code = '';
		$rollback_verified = false;
		$result = null;
		try {
			foreach ( $transport_profile as $hook => $profile ) {
				if ( ( $GLOBALS['wp_filter'][ $hook ] ?? null ) !== $profile['object']
					|| ( $profile['object'] instanceof \WP_Hook ? $profile['object']->callbacks : array() ) !== $profile['callbacks'] ) { throw new \RuntimeException( 'marr_replace_storage_unsupported' ); }
				add_filter( $hook, $transport_guard, PHP_INT_MIN, $profile['accepted_args'] );
				$transport_installed[ $hook ] = $GLOBALS['wp_filter'][ $hook ] ?? null;
				// Callback IDs are opaque core-generated keys. WordPress 7.1.1+
				// changed closure IDs; bind the exact installed singleton instead.
				$object = $transport_installed[ $hook ];
				$entries = $object instanceof \WP_Hook ? ( $object->callbacks[ PHP_INT_MIN ] ?? array() ) : array();
				if ( 1 !== count( $entries ) || reset( $entries ) !== array( 'function' => $transport_guard, 'accepted_args' => $profile['accepted_args'] ) ) {
					throw new \RuntimeException( 'marr_replace_storage_unsupported' );
				}
				$transport_callback_keys[ $hook ] = array_key_first( $entries );
			}
			$transport_check();
			if ( $publish_hook_object ) {
				if ( ( $GLOBALS['wp_filter']['publish_post'] ?? null ) !== $publish_hook_object
					|| ( $publish_hook_object->callbacks[5]['_publish_post_hook'] ?? null ) !== $publish_core_entry ) { throw new \RuntimeException( 'marr_replace_storage_unsupported' ); }
				$publish_hook_object->callbacks[5]['_publish_post_hook']['function'] = $publish_wrapper;
				$publish_entry_owned = true;
			}
			$original_db->flush();
			$original_db->ready = false;
			$wpdb = $transaction_db;
			$start();
			$baseline = $snapshot( true );
			$bound = $validate( $baseline, '' );
			if ( $bound['source']['post_type'] !== $source->post_type ) { throw new \RuntimeException( 'marr_replace_storage_unsupported' ); }
			$media = $media_snapshot( $bound['thumb'], true );
			self::replacement_evict_post_cache( $source_id, $draft_id );
			if ( ! $authorize( true ) ) {
				throw new \RuntimeException( 'marr_replace_edit_permission' );
			}
			if ( ! Cover::attachment_is_usable( $bound['thumb'], $draft_id, $source_id, $run_id ) ) {
				throw new \RuntimeException( 'marr_replace_thumbnail' );
			}
			$attempt = array( 'schema' => 'marr-replacement-attempt/1', 'state' => 'started', 'nonce' => $nonce,
				'source_id' => $source_id, 'draft_id' => $draft_id, 'run_id' => $run_id,
				'ledger_id' => (int) $bound['ledger']['id'], 'source_hash' => $bound['source_hash'],
				'output_hash' => $bound['output_hash'], 'cover_media_id' => $bound['thumb'],
				'description_hash' => hash( 'sha256', $bound['description'] ), 'started_at_gmt' => DB::now_mysql() );
			$attempt_value = wp_json_encode( $attempt, JSON_UNESCAPED_SLASHES );
			$write_context = array( 'phase' => 'receipt', 'bound' => $bound, 'baseline' => $baseline, 'meta_targets' => array( $draft_id => array( '_marr_replace_attempt' => $attempt_value ) ) );
			if ( ! is_string( $attempt_value ) || '' === $attempt_value
				|| 1 !== $transaction_db->insert( $transaction_db->postmeta, array( 'post_id' => $draft_id, 'meta_key' => '_marr_replace_attempt', 'meta_value' => $attempt_value ), array( '%d','%s','%s' ) ) ) {
				throw new \RuntimeException( 'marr_replace_attempt_write' );
			}
			$attempt_meta_id = (int) $transaction_db->insert_id;
			$check_attempt = $snapshot( true );
			if ( $one_meta( $meta_map( $check_attempt['meta'] ), $draft_id, '_marr_replace_attempt' ) !== $attempt_value ) {
				throw new \RuntimeException( 'marr_replace_attempt_write' );
			}
			$commit();
			$attempt_committed = true;
			$state = 'ATTEMPT_COMMITTED';
			// The durable private attempt receipt is committed before public effects.
			// A lost main COMMIT acknowledgement cannot turn a later click into replay.
			$start();
			$baseline = $snapshot( true );
			$bound = $validate( $baseline, $attempt_value );
			$media = $media_snapshot( $bound['thumb'], true );
			self::replacement_evict_post_cache( $source_id, $draft_id );
			if ( ! $authorize( true )
				|| ! Cover::attachment_is_usable( $bound['thumb'], $draft_id, $source_id, $run_id ) ) {
				throw new \RuntimeException( 'marr_replace_edit_permission' );
			}
			$write_budget = array();
			$write_context = array( 'phase' => 'main', 'bound' => $bound, 'baseline' => $baseline, 'meta_targets' => array(
				$source_id => array( '_thumbnail_id' => (string) $bound['thumb'], $description_key => $bound['description'], '_marr_last_replaced_run_id' => (string) $run_id ) ) );
			$owned();
			if ( ! $revision_profile_matches() ) { throw new \RuntimeException( 'marr_replace_storage_unsupported' ); }
			$transport_check();
			if ( function_exists( 'wp_save_post_revision' ) ) { wp_save_post_revision( $source_id ); }
			$owned();
			$state = 'MUTATED';
			if ( ! function_exists( 'current_time' ) ) { throw new \RuntimeException( 'marr_replace_storage_unsupported' ); }
			$write_context['modified'] = array( 'post_modified' => current_time( 'mysql' ), 'post_modified_gmt' => current_time( 'mysql', true ) );
			$updated = wp_update_post( wp_slash( array( 'ID' => $source_id, 'post_content' => (string) $bound['draft']['post_content'] ) ), true );
			if ( is_wp_error( $updated ) || self::replacement_positive_id( $updated ) !== $source_id || ( $publish_hook_object && ! $publish_deferred ) ) { throw new \RuntimeException( 'marr_replace_content_write' ); }
			$owned();
			if ( (int) $one_meta( $bound['meta'], $source_id, '_thumbnail_id' ) !== $bound['thumb'] && ! set_post_thumbnail( $source_id, $bound['thumb'] ) ) {
				throw new \RuntimeException( 'marr_replace_thumbnail' );
			}
			$owned();
			if ( is_wp_error( SEO::save_description( $source_id, $bound['description'] ) ) ) { throw new \RuntimeException( 'marr_replace_seo' ); }
			$owned();
			$now = DB::now_mysql();
			$write_context['completed_at'] = $now;
			$write_context['meta_targets'][ $draft_id ]['_marr_replaced_at_gmt'] = $now;
			$ledger = $bound['ledger'];
			$written = $transaction_db->update( DB::table( 'ledger' ), array( 'republished_at' => $now, 'pending_draft_id' => 0 ),
				array( 'id' => (int) $ledger['id'], 'source_post_id' => $source_id, 'run_id' => $run_id, 'cycle' => (int) $ledger['cycle'],
					'pending_draft_id' => $draft_id, 'republished_at' => $ledger['republished_at'] ) );
			if ( 1 !== $written ) { throw new \RuntimeException( 'marr_replace_ledger_write' ); }
			update_post_meta( $draft_id, '_marr_replaced_at_gmt', $now );
			update_post_meta( $source_id, '_marr_last_replaced_run_id', $run_id );
			if ( (int) $one_meta( $bound['meta'], $source_id, '_marr_active_work_copy' ) === $draft_id ) {
				$transaction_db->delete( $transaction_db->postmeta, array( 'post_id' => $source_id, 'meta_key' => '_marr_active_work_copy', 'meta_value' => $draft_id ) );
			}
			$attempt['state'] = 'completed';
			$attempt['completed_at_gmt'] = $now;
			$completed_attempt = wp_json_encode( $attempt, JSON_UNESCAPED_SLASHES );
			$write_context['meta_targets'][ $draft_id ]['_marr_replace_attempt'] = $completed_attempt;
			if ( ! is_string( $completed_attempt )
				|| 1 !== $transaction_db->update( $transaction_db->postmeta, array( 'meta_value' => $completed_attempt ),
					array( 'meta_id' => $attempt_meta_id, 'post_id' => $draft_id, 'meta_key' => '_marr_replace_attempt', 'meta_value' => $attempt_value ) ) ) {
				throw new \RuntimeException( 'marr_replace_state_readback' );
			}
			$owned();
			$after = $snapshot( true );
			$expected_source = $bound['source'];
			$actual_source = $after['posts'][ $source_id ] ?? array();
			$expected_source['post_content'] = (string) $bound['draft']['post_content'];
			// Only core's modified timestamps may change besides approved content.
			unset( $expected_source['post_modified'], $expected_source['post_modified_gmt'], $actual_source['post_modified'], $actual_source['post_modified_gmt'] );
			$expected_meta = $bound['meta'];
			$expected_meta[ $source_id ]['_thumbnail_id'] = array( (string) $bound['thumb'] );
			$expected_meta[ $source_id ][ $description_key ] = array( $bound['description'] );
			$expected_meta[ $source_id ]['_marr_last_replaced_run_id'] = array( (string) $run_id );
			if ( (int) $one_meta( $bound['meta'], $source_id, '_marr_active_work_copy' ) === $draft_id ) { unset( $expected_meta[ $source_id ]['_marr_active_work_copy'] ); }
			$expected_meta[ $draft_id ]['_marr_replaced_at_gmt'] = array( $now );
			$expected_meta[ $draft_id ]['_marr_replace_attempt'] = array( $completed_attempt );
			foreach ( $expected_meta as &$values ) { ksort( $values ); }
			unset( $values );
			ksort( $expected_meta );
			$expected_ledger = $baseline['ledger'];
			foreach ( $expected_ledger as &$row ) {
				if ( (int) $row['id'] === (int) $ledger['id'] ) { $row['republished_at'] = $now; $row['pending_draft_id'] = '0'; }
			}
			unset( $row );
			if ( $actual_source !== $expected_source || ( $after['posts'][ $draft_id ] ?? null ) !== $bound['draft']
				|| $meta_map( $after['meta'] ) !== $expected_meta || $after['run'] !== $baseline['run'] || $after['ledger'] !== $expected_ledger
				|| $after['taxonomy'] !== $baseline['taxonomy']
				|| $media_snapshot( $bound['thumb'], true ) !== $media || ! Cover::attachment_is_usable( $bound['thumb'], $draft_id, $source_id, $run_id ) ) {
				throw new \RuntimeException( 'marr_replace_readback' );
			}
			foreach ( $revision_ids as $revision_id => $revision_data ) {
				$revision_rows = $raw( $original_db->prepare( 'SELECT * FROM ' . $quote_table( $resource_lineage['posts'] ) . ' WHERE ID = %d FOR UPDATE', $revision_id ) );
				if ( 1 !== count( $revision_rows ) ) { throw new \RuntimeException( 'marr_replace_readback' ); }
				foreach ( $revision_data as $field => $value ) {
					if ( (string) ( $revision_rows[0][ $field ] ?? '' ) !== (string) $value ) { throw new \RuntimeException( 'marr_replace_readback' ); }
				}
				$actual_revision_meta = $raw( $original_db->prepare( 'SELECT meta_id,post_id,meta_key,meta_value FROM ' . $quote_table( $resource_lineage['postmeta'] ) . ' WHERE post_id = %d ORDER BY meta_id FOR UPDATE', $revision_id ) );
				$expected_revision_meta = $revision_meta_rows[ $revision_id ] ?? array();
				$expected_footnotes = array( 'footnotes' ) === $revision_meta_keys ? ( $bound['meta'][ $source_id ]['footnotes'] ?? array() ) : array();
				if ( count( $expected_revision_meta ) !== count( $expected_footnotes ) || $actual_revision_meta !== $expected_revision_meta ) {
					throw new \RuntimeException( 'marr_replace_readback' );
				}
			}
			$state = 'VERIFIED';
			$commit();
			$result = array( 'source_id' => $source_id, 'draft_id' => $draft_id );
		} catch ( \Throwable $error ) {
			$allowed_codes = array( 'marr_replace_posts','marr_replace_edit_permission','marr_replace_storage_unsupported','marr_replace_query_unsupported',
				'marr_replace_run','marr_replace_ledger_missing','marr_replace_already_done','marr_replace_reconcile_required','marr_replace_meta_ambiguous',
				'marr_replace_ownership','marr_replace_source_changed','marr_replace_draft_changed','marr_replace_thumbnail','marr_replace_seo',
				'marr_replace_external_effect_unsupported','marr_replace_attempt_write','marr_replace_content_write','marr_replace_ledger_write','marr_replace_state_readback','marr_replace_readback' );
			$error_code = in_array( $error->getMessage(), $allowed_codes, true ) ? $error->getMessage() : 'marr_replace_reconcile_required';
			if ( in_array( $state, array( 'OWNED_LOCKED','MUTATED','VERIFIED' ), true ) ) {
				try {
					$owned();
					$state = 'ROLLBACK_PENDING';
					$raw( 'ROLLBACK AND NO CHAIN NO RELEASE' );
					$state = 'ROLLED_BACK';
					$rollback_verified = is_array( $baseline ) && $snapshot( false ) === $baseline
						&& ( ! is_array( $media ) || $media_snapshot( $bound['thumb'], false ) === $media );
				} catch ( \Throwable $rollback_error ) {
					$state = 'OUTCOME_UNKNOWN';
				}
			}
		} finally {
			if ( ! is_array( $result ) ) { $transport_restore(); }
			if ( $publish_entry_owned && ( $GLOBALS['wp_filter']['publish_post'] ?? null ) === $publish_hook_object
				&& ( $publish_hook_object->callbacks[5]['_publish_post_hook']['function'] ?? null ) === $publish_wrapper
				&& ( $publish_hook_object->callbacks[5]['_publish_post_hook']['accepted_args'] ?? null ) === $publish_core_entry['accepted_args'] ) {
				$publish_hook_object->callbacks[5]['_publish_post_hook'] = $publish_core_entry;
				$publish_entry_restored = true;
			}
			if ( in_array( $state, array( 'COMMITTED','ROLLED_BACK' ), true ) ) {
				try {
					$identity = $raw( 'SELECT CONNECTION_ID() AS cid, DATABASE() AS db_name, @@SESSION.sql_mode AS mode' );
					if ( $lineage_matches() && $original_db->dbh === $handle && false === $original_db->ready && 1 === count( $identity )
						&& (int) $identity[0]['cid'] === $connection_id && (string) $identity[0]['db_name'] === $database_name && (string) $identity[0]['mode'] === $sql_mode ) {
						$original_db->flush(); $original_db->ready = $original_ready; $original_ready_restored = true;
					}
				} catch ( \Throwable $readiness_error ) {}
			}
			$wpdb = $original_db;
			try {
				self::replacement_evict_post_cache( $source_id, $draft_id );
				foreach ( array_keys( $revision_ids ) as $revision_id ) { wp_cache_delete( (int) $revision_id, 'posts' ); wp_cache_delete( (int) $revision_id, 'post_meta' ); }
				if ( is_array( $baseline ) ) {
					foreach ( $baseline['taxonomy']['terms'] as $term ) {
						wp_cache_delete( (int) $term['term_id'], 'terms' );
						wp_cache_delete( (int) $term['term_id'], 'term_meta' );
					}
				}
				if ( is_array( $media ) && isset( $bound['thumb'] ) ) {
					wp_cache_delete( (int) $bound['thumb'], 'posts' );
					wp_cache_delete( (int) $bound['thumb'], 'post_meta' );
				}
			} catch ( \Throwable $cache_error ) {
				// Cache failure cannot reverse a committed transaction or justify replay.
				if ( is_array( $result ) ) { $result['followup_state'] = 'pending'; }
			} finally {
				wp_suspend_cache_addition( $previous_cache_addition );
			}
		}
		if ( ! is_array( $result ) ) {
			if ( in_array( $state, array( 'OUTCOME_UNKNOWN','COMMIT_PENDING','ROLLBACK_PENDING' ), true ) ) { $error_code = 'marr_replace_reconcile_required'; }
			$message = '差し替え処理を停止しました。最新の内容を守るため、古い内容を書き戻す処理や自動再試行は行いません。';
			if ( 'marr_replace_already_done' === $error_code ) { $message = 'このリライト原稿はすでに差し替え済みです。再度の差し替えは行いません。'; }
			elseif ( 'marr_replace_edit_permission' === $error_code ) { $message = '公開記事と作業コピーの両方を編集する権限を確認できないため、差し替えません。'; }
			elseif ( 'marr_replace_source_changed' === $error_code ) { $message = 'リライト原稿を作った後に公開記事が変更されています。新しい内容を上書きしないため差し替えを停止しました。'; }
			elseif ( 'marr_replace_reconcile_required' === $error_code || $attempt_committed ) { $message = '差し替え処理の結果を安全に確定できないため停止しました。現在の公開記事を保持し、重複する差し替えや古い内容の書き戻しは行いません。'; }
			return new \WP_Error( $error_code ?: 'marr_replace_reconcile_required', $message,
				array( 'replacement_state' => $state, 'rollback_verified' => $rollback_verified, 'attempt_receipt_commit_acknowledged' => $attempt_committed, 'original_database_ready_restored' => $original_ready_restored, 'deferred_core_publish_captured' => $publish_deferred, 'core_publish_entry_restored' => $publish_entry_restored, 'automatic_retry' => false, 'wordpress_transport_attempt_blocked' => $transport_blocked, 'wordpress_transport_blocked_phase' => $transport_blocked_phase, 'wordpress_transport_filters_restored' => $transport_restored ) );
		}
		try {
		$transport_phase = 'postcommit';
		if ( $publish_hook_object ) {
			$result['core_publish_followup'] = 'pending';
			if ( 'COMMITTED' === $state && $original_ready_restored && $publish_entry_restored && $publish_deferred ) {
				try {
					$transport_check();
					_publish_post_hook( $source_id );
					$result['core_publish_followup'] = 'invoked_once';
				} catch ( \Throwable $publish_error ) { $result['followup_state'] = 'pending'; }
			} else { $result['followup_state'] = 'pending'; }
		}
		// The business transaction is already committed. Subsequent cache/UI/event
		// failures can never trigger compensation or repeat the replacement.
		try {
			$transport_check();
			Decision::invalidate( 'リライト原稿を公開記事へ差し替えたため、次回のAI編集部判断で全記事とGoogleデータを再評価します。' );
			DB::event( $run_id, 'info', 'human_replaced_source', '管理者がリライト原稿を確認し、公開記事へ差し替えました。', array( 'source_id' => $source_id, 'draft_id' => $draft_id ) );
		} catch ( \Throwable $error ) {
			$result['followup_state'] = 'pending';
		}
		$result['view_url'] = (string) $bound['ledger']['live_url'];
		try { $result['edit_url'] = get_edit_post_link( $source_id, 'raw' ); }
		catch ( \Throwable $error ) { $result['edit_url'] = ''; $result['followup_state'] = 'pending'; }
		} finally {
			$transport_restore();
		}
		if ( $transport_blocked || ! $transport_restored ) {
			$result['followup_state'] = 'pending';
			$result['wordpress_transport_attempt_blocked'] = $transport_blocked;
			$result['wordpress_transport_blocked_phase'] = $transport_blocked_phase;
			$result['wordpress_transport_filters_restored'] = $transport_restored;
		}
		return $result;
	}

	private static function replacement_positive_id( $value ) {
		if ( is_int( $value ) ) { return $value > 0 ? $value : 0; }
		if ( ! is_string( $value ) || ! preg_match( '/^[1-9][0-9]*$/D', $value ) ) { return 0; }
		$id = (int) $value;
		return $id > 0 && (string) $id === $value ? $id : 0;
	}

	private static function replacement_evict_post_cache( $source_id, $draft_id ) {
		foreach ( array_unique( array( (int) $source_id, (int) $draft_id ) ) as $post_id ) {
			wp_cache_delete( $post_id, 'posts' );
			wp_cache_delete( $post_id, 'post_meta' );
			foreach ( get_taxonomies( array(), 'names' ) as $taxonomy ) { wp_cache_delete( $post_id, $taxonomy . '_relationships' ); }
		}
		if ( function_exists( 'wp_cache_set_terms_last_changed' ) ) { wp_cache_set_terms_last_changed(); }
		if ( function_exists( 'wp_cache_set_posts_last_changed' ) ) { wp_cache_set_posts_last_changed(); }
	}

	private static function sync_source_author( $draft_id, $source ) {
		$draft = get_post( (int) $draft_id );
		if ( ! $draft || ! ( $source instanceof \WP_Post ) ) {
			return new \WP_Error( 'marr_author_posts', '投稿者を同期する記事を確認できません。' );
		}
		if ( (int) $draft->post_author === (int) $source->post_author ) {
			return true;
		}

		$updated = wp_update_post(
			array(
				'ID'          => (int) $draft->ID,
				'post_author' => (int) $source->post_author,
			),
			true
		);
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		$readback = get_post( $draft->ID );
		if ( ! $readback || (int) $readback->post_author !== (int) $source->post_author ) {
			return new \WP_Error( 'marr_author_readback', '元記事の投稿者を作業コピーへ反映できません。' );
		}
		return true;
	}
}
