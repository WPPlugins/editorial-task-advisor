<?php
namespace MARR;
/** Reused domain callbacks, source-bound; lifecycle/hook registration is rebuilt in MARR\Rebuild\Kernel. */
if (!defined('ABSPATH')) { exit; }
trait RuntimeOperations {
	public function protect_owned_preview_robots( $robots ) {
		if ( ! is_array( $robots ) || ! $this->owned_preview_post() ) {
			return $robots;
		}
		unset( $robots['index'], $robots['follow'] );
		$robots['noindex']   = true;
		$robots['nofollow']  = true;
		$robots['noarchive'] = true;
		return $robots;
	}

	public function protect_owned_preview_yoast_robots( $robots ) {
		if ( ! is_array( $robots ) || ! $this->owned_preview_post() ) {
			return $robots;
		}
		$robots['index']  = 'noindex';
		$robots['follow'] = 'nofollow';
		return $robots;
	}

	public function owned_preview_canonical( $canonical ) {
		if ( ! $this->owned_preview_post() ) {
			return $canonical;
		}
		return false;
	}

	public function print_owned_preview_canonical() {
		$preview = $this->owned_preview_post();
		if ( ! $preview ) {
			return;
		}
		$source_id  = (int) get_post_meta( $preview->ID, '_marr_source_post_id', true );
		if ( $source_id < 1 ) {
			// New articles have no public source URL. Keep their draft preview
			// canonical suppressed instead of letting get_permalink( 0 ) resolve
			// against the current global post.
			return;
		}
		$source_url = get_permalink( $source_id );
		if ( ! $source_url ) {
			return;
		}
		echo '<link rel="canonical" href="' . esc_url( $source_url ) . '">' . "\n";
	}

	private function owned_preview_post() {
		if ( is_admin() || ! is_preview() ) {
			return null;
		}
		$preview = get_queried_object();
		if ( ! $preview instanceof \WP_Post || $preview->post_status !== 'draft' ) {
			return null;
		}
		$source_id = (int) get_post_meta( $preview->ID, '_marr_source_post_id', true );
		if ( $source_id > 0 && Yoast::is_owned_copy( $preview->ID, $source_id ) ) {
			return $preview;
		}
		return class_exists( __NAMESPACE__ . '\\New_Article_Draft' ) && New_Article_Draft::is_owned_draft( $preview->ID ) ? $preview : null;
	}

	public function after_public_content_update( $post_id, $post_after, $post_before ) {
		if ( ! Decision::enabled() || ! $post_after instanceof \WP_Post || ! $post_before instanceof \WP_Post ) {
			return;
		}
		if ( ! in_array( (string) $post_after->post_type, array( 'post', 'page' ), true ) || 'publish' !== (string) $post_after->post_status ) {
			return;
		}
		$changed = (string) $post_after->post_title !== (string) $post_before->post_title
			|| (string) $post_after->post_content !== (string) $post_before->post_content
			|| (string) $post_after->post_excerpt !== (string) $post_before->post_excerpt
			|| (string) $post_after->post_name !== (string) $post_before->post_name
			|| (string) $post_after->post_status !== (string) $post_before->post_status;
		if ( ! $changed ) {
			return;
		}
		$status = Decision::status();
		if ( ! empty( $status['complete'] ) ) {
			Decision::invalidate( '公開記事または固定ページの本文・タイトル・URL要素が更新されたため、統合意思決定を再計算します。' );
		}
	}

	public function after_public_terms_update( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
		if ( ! Decision::enabled() || ! in_array( (string) $taxonomy, array( 'category', 'post_tag' ), true ) ) {
			return;
		}
		$post = get_post( (int) $object_id );
		if ( ! $post instanceof \WP_Post || ! in_array( (string) $post->post_type, array( 'post', 'page' ), true ) || 'publish' !== (string) $post->post_status ) {
			return;
		}
		$old_ids = array_map( 'intval', is_array( $old_tt_ids ) ? $old_tt_ids : array() );
		$new_ids = array_map( 'intval', is_array( $tt_ids ) ? $tt_ids : array() );
		sort( $old_ids );
		sort( $new_ids );
		if ( $old_ids === $new_ids ) {
			return;
		}
		$status = Decision::status();
		if ( ! empty( $status['complete'] ) ) {
			Decision::invalidate( '公開記事または固定ページのカテゴリ・タグ構成が更新されたため、統合意思決定を再計算します。' );
		}
	}

	public function after_publication_transition( $new_status, $old_status, $post ) {
		if ( 'publish' !== (string) $new_status || 'publish' === (string) $old_status || ! $post instanceof \WP_Post || 'post' !== $post->post_type ) {
			return;
		}
		// Owned Yoast Rewrite & Republish drafts are not new content opportunities.
		if ( (int) get_post_meta( $post->ID, '_marr_source_post_id', true ) > 0 ) {
			return;
		}
		// A READY new article can only arrive here after a human with publish_posts
		// used WordPress itself. Record that fact; never grant or exercise the right.
		if ( class_exists( __NAMESPACE__ . '\\New_Article_Draft' ) ) {
			New_Article_Draft::record_human_publication( $post->ID );
		}
		if ( Decision::enabled() ) {
			Decision::invalidate( '新規記事が公開されたため、既存記事からの内部リンク候補を含む統合意思決定を再計算します。' );
		}
	}

	public function watch_scheduler_health() {
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		$expected = (int) Settings::get( 'enabled', 0 ) || (int) Settings::get( 'decision_engine_enabled', 0 ) || (int) Settings::get( 'internal_links_observation_enabled', 0 ) || (int) Settings::get( 'use_wp_cron_fallback', 0 );
		if ( ! $expected ) {
			return;
		}
		if ( false !== get_transient( 'marr_scheduler_health_watch_throttle' ) ) {
			return;
		}
		set_transient( 'marr_scheduler_health_watch_throttle', 1, 15 * MINUTE_IN_SECONDS );
		$this->maybe_emit_scheduler_alert( DB::scheduler_health( DB::active_run() ? 1800 : DAY_IN_SECONDS ) );
	}

	private function maybe_emit_scheduler_alert( array $health ) {
		$state = (string) ( $health['state'] ?? '' );
		if ( ! in_array( $state, array( 'stale', 'degraded' ), true ) ) {
			return false;
		}
		$previous = get_option( 'marr_scheduler_alert', array() );
		$previous_ts = is_array( $previous ) && ! empty( $previous['created_at'] ) ? strtotime( (string) $previous['created_at'] . ' UTC' ) : false;
		$previous_state = is_array( $previous ) ? (string) ( $previous['state'] ?? '' ) : '';
		if ( $state === $previous_state && false !== $previous_ts && time() - $previous_ts < 6 * HOUR_IN_SECONDS ) {
			return false;
		}
		$alert = array(
			'created_at' => DB::now_mysql(),
			'state' => $state,
			'age_seconds' => (int) ( $health['age_seconds'] ?? 0 ),
			'consecutive_errors' => (int) ( $health['consecutive_errors'] ?? 0 ),
		);
		if ( ! DB::write_state_option_verified( 'marr_scheduler_alert', $alert ) ) {
			return false;
		}
		if ( 'degraded' === $state ) {
			Notifier::scheduler_degraded( $health );
			DB::event( 0, 'warning', 'scheduler_degraded', 'スケジューラーは起動していますが処理エラーが3回以上連続したため通知しました。', array( 'consecutive_errors' => (int) ( $health['consecutive_errors'] ?? 0 ) ) );
		} else {
			Notifier::scheduler_stale( $health );
			DB::event( 0, 'warning', 'scheduler_stale', 'WordPress定期実行の最終起動が現在の許容時間を超えたため通知しました。', array( 'age_seconds' => (int) ( $health['age_seconds'] ?? 0 ) ) );
		}
		return true;
	}

	public function run_tick( $source = '', ?array $expected = null ) {
		// Scheduled execution is WordPress-native. WP-CLI passes an explicit
		// 'wp-cli' source; an empty source is therefore the WP-Cron path.
		if ( ! DB::version_ready() ) {
			return new \WP_Error( 'marr_db_upgrade_incomplete', 'AI編集部の保存データ更新が完全に確定していないため、観測・選定・リライト処理を開始しません。管理画面の「履歴・保守 → 技術情報」で保存データの状態を確認してください。' );
		}
		if ( '' === $source ) {
			$source = 'wp-cron';
		}
		$continuation = 'active-run-continuation' === $source;
		if ( $continuation || null !== $expected ) {
			$target = $continuation ? $this->active_continuation_target( $expected ) : null;
			if ( is_wp_error( $target ) ) { return $target; }
			if ( ! $target ) { return array( 'status'=>'stale_active_continuation' ); }
		}
		$surface = 'wp-cli' === $source ? 'cli' : ( 'wp-cron' === $source ? 'cron' : 'background' );
		$observation_gate = Entitlement_Resolver::gate( 'site_audit.discover', $surface );
		if ( is_wp_error( $observation_gate ) ) {
			return $observation_gate;
		}

		$job = Job_Supervisor::begin( $source );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		$status = 'error';
		$message = '定期実行が完了記録へ到達する前に終了しました。';
		$error_code = 'marr_scheduler_incomplete';
		$job_run_id = 0;
		try {
		$result = null;
		if ( $continuation ) {
			$target = $this->active_continuation_target( $expected );
			if ( is_wp_error( $target ) || ! $target ) {
				$status = 'idle';
				$message = '';
				$error_code = '';
				return is_wp_error( $target ) ? $target : array( 'status'=>'stale_active_continuation' );
			}
		}
		// A continuation advances only its existing article. Independent audit and
		// internal-link observations retain their existing five-minute cadence.
		if ( ! $continuation && 'swell' === Editor_Adapter::provider() && ! Editor_Adapter::is_current() ) {
			$swell_refresh = Editor_Adapter::ensure_current();
			if ( is_wp_error( $swell_refresh ) ) {
				DB::event( 0, 'warning', 'swell_auto_refresh_failed', $swell_refresh->get_error_message(), array( 'source' => sanitize_key( $source ) ) );
			}
		}
		if ( ! $continuation && Decision::enabled() ) {
			$gsc_site_url = trim( (string) Settings::get( 'gsc_site_url', '' ) );
			if ( $gsc_site_url !== '' ) {
				$detail_sync = GSC_Detail::sync_missing( $gsc_site_url, null, true );
				if ( is_wp_error( $detail_sync ) ) {
					if ( false === get_transient( 'marr_gsc_detail_error_logged' ) ) {
						DB::event( 0, 'warning', 'gsc_detail_sync_failed', $detail_sync->get_error_message(), array( 'source' => sanitize_key( $source ) ) );
						set_transient( 'marr_gsc_detail_error_logged', 1, HOUR_IN_SECONDS );
					}
				} else {
					delete_transient( 'marr_gsc_detail_error_logged' );
					if ( ! empty( $detail_sync['became_complete'] ) ) {
						Decision::invalidate( 'GSC日次詳細キャッシュが現期間・前期間とも揃ったため、統合意思決定を再計算します。' );
					}
				}
			}
			$freshness = Decision::scheduler_freshness();
			if ( empty( $freshness['fresh'] ) ) {
				$refresh = Decision::refresh();
				if ( is_wp_error( $refresh ) ) {
					DB::event( 0, 'warning', 'decision_observation_refresh_failed', $refresh->get_error_message(), array( 'source' => sanitize_key( $source ) ) );
					if ( Decision::auto_selection_enabled() ) {
						$result = new \WP_Error( 'marr_decision_refresh_required', '統合意思決定を自動選定へ使う設定ですが、最新のGSC・GA4判断データを取得できないため処理を停止します。' );
					}
				}
			}
		}


		if ( null === $result && ! Job_Supervisor::heartbeat( $job ) ) {
			$result = new \WP_Error( 'marr_scheduler_lock_lost', '定期実行の監督ロックを維持できないため、後続処理を開始しません。' );
		}

		// Internal-link observation/execution is an independent, fail-closed side
		// effect of the integrated decision layer. An ILM compatibility failure
		// stops ILM writes only; it must not break the existing rewrite workflow.
		if ( ! $continuation && null === $result && Internal_Links::enabled() ) {
			$internal_links = Internal_Links::tick();
			if ( is_wp_error( $internal_links ) ) {
				DB::event( 0, 'warning', 'internal_links_tick_failed', $internal_links->get_error_message(), array( 'source' => sanitize_key( $source ), 'error_code' => $internal_links->get_error_code() ) );
			}
		}

		if ( null === $result && ! Job_Supervisor::heartbeat( $job ) ) {
			$result = new \WP_Error( 'marr_scheduler_lock_lost', '定期実行の監督ロックを維持できないため、Run処理を開始しません。' );
		}

		$active = null === $result ? DB::active_run_checked() : null;
		if ( null !== $result ) {
			// Fail closed only when the observation layer itself could not refresh.
		} elseif ( is_wp_error( $active ) ) {
			$result = $active;
		} elseif ( $continuation && ! $this->active_continuation_matches( $active, $expected ) ) {
			$result = array( 'status'=>'stale_active_continuation' );
		} else {
			$result = $active
				? new \WP_Error( 'marr_run_preserved', '既存の処理を保持しています。' )
				: Commercial::recommendation_tick();
		}
		// This is advisory scheduling after a confirmed durable step. Failure to
		// save a one-shot must never turn accepted provider work into a fresh retry.
		$this->maintain_active_continuation( $active, $result );
		$status  = 'idle';
		$message = '';
		$error_code = '';
		if ( is_wp_error( $result ) ) {
			$error_code = $result->get_error_code();
			if ( 'marr_locked' === $error_code ) {
				$status  = 'busy';
				$message = $result->get_error_message();
			} else {
				$status  = 'error';
				$message = $error_code . ': ' . $result->get_error_message();
			}
		} elseif ( is_array( $result ) && ! empty( $result['status'] ) ) {
			$status = sanitize_key( $result['status'] );
		}
		if ( is_array( $result ) && isset( $result['run_id'] ) ) {
			$job_run_id = max( 0, (int) $result['run_id'] );
		}

		$previous_tick = get_option( 'marr_last_tick', array() );
		$previous_errors = is_array( $previous_tick ) ? max( 0, (int) ( $previous_tick['consecutive_errors'] ?? 0 ) ) : 0;
		$consecutive_errors = 'error' === $status ? $previous_errors + 1 : 0;
		$last_success_at = 'error' === $status
			? ( is_array( $previous_tick ) ? (string) ( $previous_tick['last_success_at'] ?? '' ) : '' )
			: DB::now_mysql();
		$last_tick = array(
			'source'              => sanitize_key( $source ),
			'status'              => $status,
			'message'             => wp_strip_all_tags( DB::redact_log_text( $message ) ),
			'consecutive_errors'  => $consecutive_errors,
			'last_success_at'     => $last_success_at,
			'created_at'          => DB::now_mysql(),
		);
		if ( ! DB::write_state_option_verified( 'marr_last_tick', $last_tick ) ) {
			DB::event( 0, 'warning', 'last_tick_state_write_failed', '最終スケジューラー状態を保存して読み戻し確認できませんでした。実行結果そのものは変更しません。' );
		} elseif ( 'error' === $status ) {
			if ( $consecutive_errors >= 3 ) {
				$this->maybe_emit_scheduler_alert( DB::scheduler_health( DB::active_run() ? 1800 : DAY_IN_SECONDS ) );
			}
		} else {
			$active_scheduler_alert = get_option( 'marr_scheduler_alert', array() );
			$last_notice = get_option( 'marr_last_notice', array() );
			$should_mark_recovered = ( is_array( $active_scheduler_alert ) && ! empty( $active_scheduler_alert ) )
				|| Notifier::is_scheduler_problem_notice( $last_notice );
			if ( $should_mark_recovered ) {
				Notifier::scheduler_recovered( $last_tick );
				DB::event( 0, 'info', 'scheduler_recovered', 'スケジューラーの正常起動を確認し、停止・連続エラー通知を復旧済みに更新しました。', array( 'source' => (string) $last_tick['source'] ) );
			}
			DB::delete_state_option_verified( 'marr_scheduler_alert' );
		}
		return $result;
		} finally {
			Job_Supervisor::finish( $job, $status, $message, $error_code, $job_run_id );
		}
	}


	/** One cron callback is bound to one persisted Run generation, never a new Run. */
	public function active_run_tick( $run_id = 0, $state_version = null ) {
		$id = $this->active_continuation_integer( $run_id, 1 );
		$version = $this->active_continuation_integer( $state_version, 0 );
		if ( null === $id || null === $version ) { return array( 'status'=>'stale_active_continuation' ); }
		$expected = array( 'id'=>$id, 'state_version'=>$version );
		if ( ! DB::version_ready() ) { return array( 'status'=>'stale_active_continuation' ); }
		$target = $this->active_continuation_target( $expected );
		if ( is_wp_error( $target ) ) { return $target; }
		if ( ! $target ) { return array( 'status'=>'stale_active_continuation' ); }
		// WP-Cron removes a due single event before dispatch. A direct/early call
		// must not execute the same generation ahead of its saved backoff.
		$event = wp_get_scheduled_event( 'marr_active_run_tick', array( $id, $version ) );
		if ( is_object( $event ) && (int) $event->timestamp > time() ) { return array( 'status'=>'waiting_active_continuation', 'run_id'=>$id ); }
		return $this->run_tick( 'active-run-continuation', $expected );
	}

	private function active_continuation_integer( $value, $minimum ) {
		if ( is_int( $value ) ) { return $value >= $minimum ? $value : null; }
		if ( ! is_string( $value ) || ! preg_match( '/\A(?:0|[1-9][0-9]*)\z/D', $value ) ) { return null; }
		$maximum = (string) PHP_INT_MAX;
		if ( strlen( $value ) > strlen( $maximum ) || ( strlen( $value ) === strlen( $maximum ) && strcmp( $value, $maximum ) > 0 ) ) { return null; }
		return (int) $value >= $minimum ? (int) $value : null;
	}

	private function active_continuation_matches( $run, $expected ) {
		return is_array( $expected ) && count( $expected ) === 2 && isset( $expected['id'], $expected['state_version'] )
			&& is_int( $expected['id'] ) && $expected['id'] > 0 && is_int( $expected['state_version'] ) && $expected['state_version'] >= 0
			&& is_array( $run ) && (int) ( $run['id'] ?? 0 ) === $expected['id'] && isset( $run['state_version'] ) && (int) $run['state_version'] === $expected['state_version']
			&& 'new_article' === (string) ( $run['execution_type'] ?? '' ) && empty( $run['completed_at'] )
			&& in_array( (string) ( $run['status'] ?? '' ), array( 'queued','running','waiting','retry' ), true );
	}

	private function active_continuation_target( $expected ) {
		if ( ! (int) Settings::get( 'use_wp_cron_fallback', 0 ) ) { return null; }
		$run = DB::active_run_checked();
		if ( is_wp_error( $run ) ) { return $run; }
		return $this->active_continuation_matches( $run, $expected ) ? $run : null;
	}

	private function maintain_active_continuation( $before, $result ) {
		if ( ! is_array( $before ) || 'new_article' !== (string) ( $before['execution_type'] ?? '' ) || empty( $before['id'] ) ) { return; }
		$id = (int) $before['id'];
		try {
			$after = DB::get_run( $id );
			if ( ! is_array( $after ) || (int) ( $after['id'] ?? 0 ) !== $id ) { return; }
			if ( ! empty( $after['completed_at'] ) || ! in_array( (string) ( $after['status'] ?? '' ), array( 'queued','running','waiting','retry' ), true ) || ! (int) Settings::get( 'use_wp_cron_fallback', 0 ) ) {
				$this->clear_active_continuation( $id );
				return;
			}
			if ( is_wp_error( $result ) || ! is_array( $result ) || (int) ( $result['run_id'] ?? 0 ) !== $id || ! isset( $after['state_version'], $before['state_version'] ) || (int) $after['state_version'] <= (int) $before['state_version'] ) { return; }
			$stage = (string) ( $after['stage'] ?? '' );
			$poll = in_array( $stage, array( 'new_article_poll_research','new_article_poll_text' ), true );
			if ( $poll ) {
				if ( ! class_exists( New_Article_Runner::class ) || ! is_callable( array( New_Article_Runner::class, 'accepted_poll_response_id' ) ) ) { return; }
				$identity = New_Article_Runner::accepted_poll_response_id( $after );
				if ( is_wp_error( $identity ) ) { return; }
				// Historical/fixed-evidence writer polls retain their row-bound ID.
				if ( null === $identity && 'new_article_poll_text' === $stage ) { $identity = $after['response_id'] ?? null; }
				if ( ! is_string( $identity ) || ! preg_match( '/\Aresp_[A-Za-z0-9_-]{1,240}\z/D', $identity ) ) { return; }
			} elseif ( 'advanced' !== (string) ( $result['status'] ?? '' ) ) { return; }
			$timestamp = time() + ( $poll ? 30 : 15 );
			if ( ! empty( $after['next_attempt_at'] ) ) {
				$backoff = strtotime( (string) $after['next_attempt_at'] . ' UTC' );
				if ( false === $backoff ) { return; }
				$timestamp = max( $timestamp, $backoff );
			}
			$args = array( $id, (int) $after['state_version'] );
			if ( wp_get_scheduled_event( 'marr_active_run_tick', $args ) ) { return; }
			$saved = wp_schedule_single_event( $timestamp, 'marr_active_run_tick', $args, true );
			$readback = wp_get_scheduled_event( 'marr_active_run_tick', $args );
			if ( true !== $saved || ! is_object( $readback ) || (int) $readback->timestamp !== $timestamp || false !== $readback->schedule ) {
				$this->active_continuation_warning( $id );
			}
		} catch ( \Throwable $e ) {
			// Scheduling is not evidence that paid work failed. Never resend here.
			$this->active_continuation_warning( $id );
		}
	}

	private function active_continuation_warning( $run_id ) {
		try { DB::event( (int) $run_id, 'warning', 'active_continuation_unconfirmed', '記事処理の短い間隔での継続予約を確認できませんでした。処理の再送は行わず、既存の定期実行を維持します。' ); }
		catch ( \Throwable $e ) { /* Preserve the accepted operation and native fallback. */ }
	}

	private function clear_active_continuation( $run_id ) {
		$crons = _get_cron_array();
		if ( ! is_array( $crons ) ) { return; }
		foreach ( $crons as $timestamp => $hooks ) {
			if ( (int) $timestamp <= time() || empty( $hooks['marr_active_run_tick'] ) ) { continue; }
			foreach ( $hooks['marr_active_run_tick'] as $event ) {
				$args = $event['args'] ?? null;
				if ( ! is_array( $args ) || count( $args ) !== 2 || $this->active_continuation_integer( $args[0] ?? null, 1 ) !== (int) $run_id || null === $this->active_continuation_integer( $args[1] ?? null, 0 ) ) { continue; }
				$removed = wp_unschedule_event( (int) $timestamp, 'marr_active_run_tick', $args, true );
				if ( true !== $removed || wp_get_scheduled_event( 'marr_active_run_tick', $args ) ) { $this->active_continuation_warning( $run_id ); }
			}
		}
	}

	public function cron_schedules( $schedules ) {
		$schedules['marr_five_minutes'] = array( 'interval' => 5 * MINUTE_IN_SECONDS, 'display' => 'AI編集部 5分間隔' );
		return $schedules;
	}

	public function sync_cron_schedule() {
		$wanted = (int) Settings::get( 'use_wp_cron_fallback', 0 );
		$event  = wp_get_scheduled_event( 'marr_tick' );

		if ( $wanted ) {
			$valid = is_object( $event )
				&& isset( $event->schedule, $event->interval )
				&& 'marr_five_minutes' === (string) $event->schedule
				&& 5 * MINUTE_IN_SECONDS === (int) $event->interval;
			if ( $valid ) {
				return true;
			}

			// Remove a stale/wrong recurrence before creating the single expected one.
			if ( $event ) {
				$cleared = wp_clear_scheduled_hook( 'marr_tick', array(), true );
				if ( is_wp_error( $cleared ) || false === $cleared || false !== wp_get_scheduled_event( 'marr_tick' ) ) {
					return new \WP_Error( 'marr_cron_clear_failed', '古いAI編集部のWP-Cron予約を安全に解除できませんでした。' );
				}
			}

			$scheduled = wp_schedule_event( time() + MINUTE_IN_SECONDS, 'marr_five_minutes', 'marr_tick', array(), true );
			if ( is_wp_error( $scheduled ) || true !== $scheduled ) {
				return is_wp_error( $scheduled )
					? new \WP_Error( 'marr_cron_schedule_failed', 'AI編集部のWP-Cron予約を作成できませんでした: ' . $scheduled->get_error_message() )
					: new \WP_Error( 'marr_cron_schedule_failed', 'AI編集部のWP-Cron予約を作成できませんでした。' );
			}
			$event = wp_get_scheduled_event( 'marr_tick' );
			if ( ! is_object( $event ) || 'marr_five_minutes' !== (string) $event->schedule || 5 * MINUTE_IN_SECONDS !== (int) $event->interval ) {
				return new \WP_Error( 'marr_cron_schedule_readback_failed', 'AI編集部のWP-Cron予約を作成しましたが、5分間隔の予約として読み戻し確認できませんでした。' );
			}
			return true;
		}

		if ( $event ) {
			$cleared = wp_clear_scheduled_hook( 'marr_tick', array(), true );
			if ( is_wp_error( $cleared ) || false === $cleared || false !== wp_get_scheduled_event( 'marr_tick' ) ) {
				return new \WP_Error( 'marr_cron_disable_failed', 'WP-CronフォールバックをOFFにしましたが、既存のAI編集部の予約を解除・確認できませんでした。' );
			}
		}
		return true;
	}

	public function after_republish( $copy, $original ) {
		if ( ! $copy instanceof \WP_Post || ! $original instanceof \WP_Post ) {
			return;
		}
		if ( ! Yoast::is_owned_copy( $copy->ID, $original->ID ) ) {
			return;
		}
		$this->record_human_republish( $copy->ID, $original->ID, false );
	}

	public function after_rewrite_cleanup( $copy_id, $original_id ) {
		$copy     = get_post( (int) $copy_id );
		$original = get_post( (int) $original_id );
		if ( ! $copy instanceof \WP_Post || ! $original instanceof \WP_Post || ! Yoast::is_owned_copy( $copy->ID, $original->ID ) ) {
			return;
		}
		$this->record_human_republish( $copy->ID, $original->ID, true );
	}

	private function record_human_republish( $copy_id, $original_id, $quiet_if_missing ) {
		$copy_id = (int) $copy_id;
		$original_id = (int) $original_id;
		if ( $copy_id < 1 || $original_id < 1 || $copy_id === $original_id ) { return false; }
		$entry_blog_id = (int) get_current_blog_id();
		$observed_run = get_post_meta( $copy_id, '_marr_run_id', true );
		$expected_run = is_scalar( $observed_run ) ? (string) $observed_run : '';
		// The third-party publication already happened. This callback records it;
		// it never publishes again or borrows/commits the caller's transaction.
		$result = \MARR\Rebuild\Database\RunSession::execute( static function () use ( $copy_id, $original_id, $expected_run, $entry_blog_id ) {
			// Metadata filters may switch sites before RunSession opens. Reject
			// that new context before starting any receipt transaction/action SQL.
			if ( (int) get_current_blog_id() !== $entry_blog_id ) {
				return new \WP_Error( 'marr_republish_receipt_unconfirmed', __( '処理結果を確定できません。同じ操作を繰り返さず、履歴・保守で現在の状態を確認してください。', 'editorial-task-advisor' ), array( 'state_uncertain' => false, 'do_not_retry' => true, 'reason' => 'site_admission' ) );
			}
			global $wpdb;
			$db = new \MARR\Rebuild\Database\Connection( $wpdb );
			$transaction = false;
			$commit_attempted = false;
			try {
				if ( false === $db->query( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' ) || false === $db->query( 'START TRANSACTION' ) ) { throw new \RuntimeException( 'transaction' ); }
				$transaction = true;
				if ( false === $db->query( 'SAVEPOINT marr_republish_receipt' ) ) { throw new \RuntimeException( 'transaction' ); }
				// Lock raw durable state, including the metadata gaps. PHP leases and
				// the WordPress object cache cannot fence other metadata writers.
				$posts = $db->get_results( $db->prepare( 'SELECT ID,post_status,post_content,post_title FROM %i WHERE ID IN (%d,%d) ORDER BY ID ASC FOR UPDATE', $wpdb->posts, $copy_id, $original_id ), ARRAY_A );
				$ledgers = $db->get_results( $db->prepare( 'SELECT * FROM %i WHERE source_post_id=%d ORDER BY cycle DESC FOR UPDATE', DB::table( 'ledger' ), $original_id ), ARRAY_A );
				$rows = $db->get_results( $db->prepare( 'SELECT meta_id,post_id,meta_key,meta_value FROM %i WHERE post_id IN (%d,%d) ORDER BY post_id,meta_id FOR UPDATE', $wpdb->postmeta, $copy_id, $original_id ), ARRAY_A );
				// Verify engines after the locked reads acquired transaction-duration
				// metadata locks; no product write has occurred on unsupported tables.
				foreach ( array( $wpdb->posts, $wpdb->postmeta, DB::table( 'ledger' ) ) as $table ) {
					$engine = $db->get_row( $db->prepare( 'SHOW TABLE STATUS LIKE %s', $db->esc_like( $table ) ), ARRAY_A );
					if ( ! is_array( $engine ) || (string) $engine['Name'] !== $table || 'innodb' !== strtolower( (string) $engine['Engine'] ) ) { throw new \RuntimeException( 'engine' ); }
				}
				$post_by_id = array();
				foreach ( $posts as $post ) { $post_by_id[ (int) $post['ID'] ] = $post; }
				if ( ! isset( $post_by_id[ $copy_id ], $post_by_id[ $original_id ] ) || 'draft' !== $post_by_id[ $copy_id ]['post_status'] || 'publish' !== $post_by_id[ $original_id ]['post_status'] ) { throw new \RuntimeException( 'not_eligible' ); }
				$ledger = empty( $ledgers ) ? null : $ledgers[0];
				if ( ! is_array( $ledger ) || (int) $ledger['run_id'] < 1 ) { throw new \RuntimeException( 'ledger_conflict' ); }
				$already_recorded = 0 === (int) $ledger['pending_draft_id'] && ! empty( $ledger['republished_at'] );
				if ( ! $already_recorded && ( (int) $ledger['pending_draft_id'] !== $copy_id || ! empty( $ledger['republished_at'] ) ) ) { throw new \RuntimeException( 'ledger_conflict' ); }
				$published_hash = hash( 'sha256', (string) $post_by_id[ $original_id ]['post_content'] );
				if ( '' === (string) $ledger['output_hash'] || ! hash_equals( (string) $ledger['output_hash'], $published_hash ) ) { throw new \RuntimeException( 'hash_mismatch' ); }
				$copy_meta = array();
				$source_meta = array();
				$internal_keys = Yoast::internal_meta_keys();
				foreach ( $rows as $row ) {
					$id = (int) $row['post_id'];
					$key = (string) $row['meta_key'];
					if ( $id === $copy_id ) {
						// Ambiguous duplicate ownership markers cannot prove one epoch.
						if ( array_key_exists( $key, $copy_meta ) && ( in_array( $key, $internal_keys, true ) || in_array( $key, array( '_dp_is_rewrite_republish_copy', '_dp_original' ), true ) ) ) { throw new \RuntimeException( 'metadata_conflict' ); }
						$copy_meta[ $key ] = (string) $row['meta_value'];
					} elseif ( $id === $original_id && in_array( $key, $internal_keys, true ) ) {
						if ( isset( $source_meta[ $key ] ) ) { throw new \RuntimeException( 'metadata_conflict' ); }
						$source_meta[ $key ] = $row;
					}
				}
				$native = isset( $copy_meta['_marr_native_work_copy'] ) && '1' === $copy_meta['_marr_native_work_copy'];
				$legacy = isset( $copy_meta['_dp_is_rewrite_republish_copy'], $copy_meta['_dp_original'] ) && '1' === $copy_meta['_dp_is_rewrite_republish_copy'] && (string) $original_id === $copy_meta['_dp_original'];
				if ( ( ! $native && ! $legacy ) || ! isset( $copy_meta['_marr_owned'], $copy_meta['_marr_source_post_id'], $copy_meta['_marr_run_id'] ) || '1' !== $copy_meta['_marr_owned'] || (string) $original_id !== $copy_meta['_marr_source_post_id'] || (string) $ledger['run_id'] !== $copy_meta['_marr_run_id'] || $expected_run !== $copy_meta['_marr_run_id'] ) { throw new \RuntimeException( 'ownership_conflict' ); }
				// Both third-party hooks may fire for one completed publication. A
				// verified same-run receipt is a read-only no-op, never another notice
				// or a reason to clean metadata that could now belong to a successor.
				if ( $already_recorded ) {
					if ( false === $db->query( 'ROLLBACK' ) ) { throw new \RuntimeException( 'transaction' ); }
					$transaction = false;
					return array( 'already_recorded' => true );
				}
				// Yoast may transfer all, some, or none of the copy's internal meta.
				// An absent set needs no cleanup. A present set needs the run epoch,
				// then every captured value must belong to the verified copy.
				if ( ! empty( $source_meta ) && ( ! isset( $source_meta['_marr_run_id'] ) || (string) $source_meta['_marr_run_id']['meta_value'] !== (string) $ledger['run_id'] ) ) { throw new \RuntimeException( 'metadata_conflict' ); }
				foreach ( $source_meta as $key => $row ) {
					if ( ! array_key_exists( $key, $copy_meta ) || (string) $row['meta_value'] !== $copy_meta[ $key ] ) { throw new \RuntimeException( 'metadata_conflict' ); }
				}
				$now = DB::now_mysql();
				$written = $db->update( DB::table( 'ledger' ), array( 'republished_at' => $now, 'pending_draft_id' => 0 ), array( 'id' => (int) $ledger['id'], 'source_post_id' => $original_id, 'run_id' => (int) $ledger['run_id'], 'cycle' => (int) $ledger['cycle'], 'pending_draft_id' => $copy_id, 'output_hash' => (string) $ledger['output_hash'], 'republished_at' => $ledger['republished_at'] ) );
				if ( 1 !== $written ) { throw new \RuntimeException( 'ledger_write' ); }
				foreach ( $source_meta as $key => $row ) {
					$deleted = $db->query( $db->prepare( 'DELETE FROM %i WHERE meta_id=%d AND post_id=%d AND meta_key=%s AND BINARY meta_value=BINARY %s', $wpdb->postmeta, (int) $row['meta_id'], $original_id, $key, (string) $row['meta_value'] ) );
					if ( 1 !== $deleted ) { throw new \RuntimeException( 'metadata_write' ); }
				}
				$confirmed = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE id=%d FOR UPDATE', DB::table( 'ledger' ), (int) $ledger['id'] ), ARRAY_A );
				if ( ! is_array( $confirmed ) || (int) $confirmed['pending_draft_id'] !== 0 || (string) $confirmed['republished_at'] !== $now ) { throw new \RuntimeException( 'ledger_readback' ); }
				foreach ( array( 'id', 'source_post_id', 'run_id', 'cycle', 'output_hash' ) as $field ) {
					if ( (string) $confirmed[ $field ] !== (string) $ledger[ $field ] ) { throw new \RuntimeException( 'ledger_readback' ); }
				}
				$after = $db->get_results( $db->prepare( 'SELECT meta_id,post_id,meta_key,meta_value FROM %i WHERE post_id=%d ORDER BY meta_id FOR UPDATE', $wpdb->postmeta, $original_id ), ARRAY_A );
				$before_other = array();
				foreach ( $rows as $row ) { if ( (int) $row['post_id'] === $original_id && ! in_array( (string) $row['meta_key'], $internal_keys, true ) ) { $before_other[] = $row; } }
				if ( $after !== $before_other || ! \MARR\Rebuild\Database\RunSession::isCurrent() || false === $db->query( 'RELEASE SAVEPOINT marr_republish_receipt' ) ) { throw new \RuntimeException( 'state_readback' ); }
				$commit_attempted = true;
				if ( false === $db->query( 'COMMIT' ) ) { throw new \RuntimeException( 'commit_unknown' ); }
				$transaction = false;
				return array( 'run_id' => (int) $ledger['run_id'], 'title' => (string) $post_by_id[ $original_id ]['post_title'] );
			} catch ( \Throwable $failure ) {
				$rolled_back = ! $transaction || false !== $db->query( 'ROLLBACK' );
				return new \WP_Error( 'marr_republish_receipt_unconfirmed', __( '処理結果を確定できません。同じ操作を繰り返さず、履歴・保守で現在の状態を確認してください。', 'editorial-task-advisor' ), array( 'state_uncertain' => $commit_attempted || ! $rolled_back, 'do_not_retry' => true, 'reason' => $failure instanceof \RuntimeException ? $failure->getMessage() : 'database' ) );
			}
		} );
		if ( is_wp_error( $result ) ) {
			// The owned session has returned. Both receipt and RunSession errors
			// expose ambiguity in default data; a COMMIT may have succeeded.
			$error_data = $result->get_error_data();
			$cache_eviction_confirmed = null;
			if ( is_array( $error_data ) && ! empty( $error_data['state_uncertain'] ) ) { $cache_eviction_confirmed = $this->evict_human_republish_meta_cache( $original_id, $entry_blog_id ); }
			DB::event( 0, 'warning', 'republish_receipt_unconfirmed', $result->get_error_message(), array( 'source_id' => $original_id, 'copy_id' => $copy_id, 'do_not_retry' => true, 'quiet_if_missing' => (bool) $quiet_if_missing, 'cache_eviction_confirmed' => $cache_eviction_confirmed ) );
			return false;
		}
		// Evict after the owned session returns, including a verified no-op:
		// a prior ambiguous receipt may have left a cached older epoch.
		if ( ! $this->evict_human_republish_meta_cache( $original_id, $entry_blog_id ) ) {
			DB::event( 0, 'warning', 'republish_receipt_unconfirmed', __( '処理結果を確定できません。同じ操作を繰り返さず、履歴・保守で現在の状態を確認してください。', 'editorial-task-advisor' ), array( 'source_id' => $original_id, 'copy_id' => $copy_id, 'do_not_retry' => true, 'cache_eviction_confirmed' => false ) );
			return false;
		}
		if ( ! empty( $result['already_recorded'] ) ) { return true; }
		DB::event( (int) $result['run_id'], 'info', 'human_republished', '人による再公開を記録しました。', array( 'source_id' => $original_id, 'copy_id' => $copy_id ) );
		// The unowned global defer flag may belong to a successor run. Its normal
		// expiry/revalidation path, rather than this legacy receipt, clears it.
		Decision::invalidate( '記事が人の操作で再公開されたため、統合意思決定を再計算します。' );
		Notifier::republished( $original_id, $result['title'], get_permalink( $original_id ) );
		return true;
	}

	/** Evict only the captured source site's cache; never switch blog/DB state. */
	private function evict_human_republish_meta_cache( $post_id, $entry_blog_id ) {
		$caller_blog_id = (int) get_current_blog_id();
		$switch_needed = $caller_blog_id !== (int) $entry_blog_id;
		$confirmed = false;
		try {
			if ( $switch_needed && false === wp_cache_switch_to_blog( (int) $entry_blog_id ) ) { throw new \RuntimeException( 'cache_namespace' ); }
			wp_cache_delete( (int) $post_id, 'post_meta' );
			$found = false;
			wp_cache_get( (int) $post_id, 'post_meta', false, $found );
			$confirmed = ! $found;
		} catch ( \Throwable $cache_failure ) {
			$confirmed = false;
		} finally {
			if ( $switch_needed ) {
				try { if ( false === wp_cache_switch_to_blog( $caller_blog_id ) ) { $confirmed = false; } }
				catch ( \Throwable $restore_failure ) { $confirmed = false; }
			}
		}
		return $confirmed;
	}
}
