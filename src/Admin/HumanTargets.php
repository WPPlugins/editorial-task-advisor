<?php
namespace MARR\Rebuild\Admin;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Read-only target checks for an explicit human approval, never a background tick. */
final class HumanTargets {
	const RUN_ACTIONS = array( 'marr_resume', 'marr_restart_text', 'marr_retry_cover', 'marr_restart_cover' );

	public static function authorize_action( $action, array $input ) {
		if ( 'marr_queue_run' === $action ) {
			$source = get_post( absint( $input['post_id'] ?? 0 ) );
			if ( get_current_user_id() < 1 || ! current_user_can( 'manage_options' ) || ! $source instanceof \WP_Post || 'post' !== $source->post_type || 'publish' !== $source->post_status || ! current_user_can( 'edit_post', $source->ID ) ) { return self::permission_error(); }
			// Selector rejects existing copies: every valid manual queue creates a new one.
			return self::require_create( 'post' );
		}
		if ( ! in_array( $action, self::RUN_ACTIONS, true ) && 'marr_approve_new_article' !== $action ) { return true; }
		$run = \MARR\DB::get_run( absint( $input['run_id'] ?? 0 ) );
		return is_array( $run ) ? self::authorize_run( $action, $run ) : self::state_error();
	}

	/** Bound to the human actor, then rechecked against the fresh row under the existing run lock. */
	public static function callback( $action ) {
		$actor = get_current_user_id();
		return static function ( array $run ) use ( $action, $actor ) {
			if ( $actor < 1 || get_current_user_id() !== $actor ) { return self::permission_error(); }
			return self::authorize_run( $action, $run );
		};
	}

	public static function authorize_run( $action, array $run ) {
		if ( 'marr_queue_run' === $action ) { return self::authorize_action( $action, array( 'post_id' => (int) ( $run['source_post_id'] ?? 0 ) ) ); }
		if ( get_current_user_id() < 1 || ! current_user_can( 'manage_options' ) ) { return self::permission_error(); }
		$type = (string) ( $run['execution_type'] ?? '' );
		if ( 'marr_approve_new_article' === $action ) {
			return 'new_article' === $type ? self::authorize_new_article( $action, $run ) : self::state_error();
		}
		if ( 'new_article' === $type ) { return self::authorize_new_article( $action, $run ); }
		if ( 'remake' !== $type ) { return self::state_error(); }
		$source = get_post( (int) ( $run['source_post_id'] ?? 0 ) );
		if ( ! $source instanceof \WP_Post || ! current_user_can( 'edit_post', $source->ID ) ) { return self::permission_error(); }
		$draft_id = (int) ( $run['draft_post_id'] ?? 0 );
		if ( $draft_id > 0 ) {
			return get_post( $draft_id ) instanceof \WP_Post && current_user_can( 'edit_post', $draft_id ) ? true : self::permission_error();
		}
		// This read-only domain resolver follows native -> eligible legacy -> creation,
		// and propagates failed reads instead of treating them as absent pointers.
		$target = \MARR\Yoast::copy_write_target_id( $source->ID );
		if ( is_wp_error( $target ) ) { return $target; }
		$creation = self::require_create( $source->post_type );
		if ( is_wp_error( $creation ) ) { return $creation; }
		// With no run-bound draft, disappearance of a pointer may fall back to
		// creation later. Authorize that possibility as well as the found target.
		return $target > 0 && ! current_user_can( 'edit_post', $target ) ? self::permission_error() : true;
	}

	private static function authorize_new_article( $action, array $run ) {
		// Editorial evaluation always stops for a fresh decision unless a revision
		// request is pending. Historical approval and missing worker setup do not
		// turn that read-only evaluation into a post-creation action.
		$evaluation_stages = array( 'new_article_preflight', 'new_article_contract', 'new_article_collect_corpus', 'new_article_collect_gsc', 'new_article_collect_ga4', 'new_article_analyze_existing', 'new_article_decide' );
		if ( 'marr_resume' === $action && in_array( (string) ( $run['stage'] ?? '' ), $evaluation_stages, true ) ) {
			$row = \MARR\DB::run_artifact( (int) $run['id'], 'review_revision_request' );
			if ( null === $row ) { return true; }
			$revision = is_array( $row ) ? json_decode( (string) $row['payload_json'], true ) : null;
			if ( ! is_array( $revision ) ) { return self::state_error(); }
			if ( 'pending' !== (string) ( $revision['status'] ?? '' ) ) { return true; }
		}
		$draft_id = (int) ( $run['draft_post_id'] ?? 0 );
		if ( $draft_id > 0 ) {
			return get_post( $draft_id ) instanceof \WP_Post && current_user_can( 'edit_post', $draft_id ) ? true : self::permission_error();
		}
		$ids = \MARR\New_Article_Draft::existing_candidate_ids( $run, (int) \MARR\Settings::get( 'worker_user_id', 0 ) );
		if ( is_wp_error( $ids ) ) { return $ids; }
		if ( ! is_array( $ids ) || count( $ids ) > 1 ) { return self::state_error(); }
		$creation = self::require_create( 'post' );
		if ( is_wp_error( $creation ) ) { return $creation; }
		if ( count( $ids ) === 1 ) {
			return get_post( $ids[0] ) instanceof \WP_Post && current_user_can( 'edit_post', $ids[0] ) ? true : self::permission_error();
		}
		return true;
	}

	private static function require_create( $type ) {
		$object = get_post_type_object( $type );
		$capability = is_object( $object ) && isset( $object->cap->create_posts ) ? $object->cap->create_posts : null;
		return is_string( $capability ) && '' !== $capability && current_user_can( $capability ) ? true : self::permission_error();
	}

	private static function permission_error() {
		return new \WP_Error( 'marr_human_article_permission', __( '記事を編集・作成する権限が不足しています。サイト管理者に、このアカウントと対象記事の権限を確認してください。', 'editorial-task-advisor' ), array( 'status' => 403 ) );
	}

	private static function state_error() {
		return new \WP_Error( 'marr_human_article_target', __( '操作対象の原稿を安全に確認できません。処理を再送せず、現在の記事と履歴を確認してください。', 'editorial-task-advisor' ), array( 'status' => 409 ) );
	}
}
