<?php
namespace MARR\Rebuild\Feedback;
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/Transport.php';
require_once __DIR__ . '/Protocol.php';
require_once __DIR__ . '/AEDPolicy.php';
require_once __DIR__ . '/SharingClient.php';
require_once __DIR__ . '/SharingControls.php';

/** Optional local counters. Export is separate from consent to remote sharing. */
final class UsageFeedback {
	const OPTION = 'marr_usage_feedback_v1';
	const LOCK = 'marr_usage_feedback_lock_v1';
	const SCHEMA = 'COMDECIS_USAGE_FEEDBACK_V1';
	const RETENTION_DAYS = 30;
	const MAX_COUNT = 99999;
	const COUNTERS = AEDPolicy::COUNTERS;
	private const ACTIONS = array(
		'marr_refresh_decisions'=>'analysis_requested', 'marr_sync_corpus'=>'analysis_requested',
		'marr_queue_run'=>'generation_requested', 'marr_queue_new_article'=>'generation_requested',
		'marr_approve_new_article'=>'review_requested', 'marr_revise_draft'=>'review_requested', 'marr_adopt'=>'review_requested',
		'marr_import_revenue'=>'import_requested', 'marr_importer_execute'=>'import_requested',
		'marr_save_settings'=>'settings_requested', 'marr_save_connections'=>'settings_requested', 'marr_save_rules'=>'settings_requested',
		'marr_send_support_diagnostics'=>'support_requested',
	);
	private const EVENTS = array(
		'scheduler_degraded'=>'scheduler_error', 'scheduler_stale'=>'scheduler_error',
		'gsc_detail_sync_failed'=>'operation_error', 'decision_observation_refresh_failed'=>'operation_error',
		'internal_links_tick_failed'=>'operation_error', 'settings_auto_defer_clear_failed'=>'operation_error',
	);

	private static $registered = false;
	private static $enabled = false;
	private static $epoch = '';
	private static $purpose = '';
	private static $buffer = array();
	private static $prune_needed = false;
	public static function register() {
		if ( self::$registered ) { return; } self::$registered = true;
		if ( ! self::protocol_ready() ) { return; }
		try { $state = self::read(); if ( ! is_wp_error( $state ) ) { self::remember( $state ); } } catch ( \Throwable $failure ) { self::$enabled = false; }
		add_action( 'marr_usage_feedback_observed_event', array( self::class, 'record_event' ), 10, 2 );
		add_action( 'shutdown', array( self::class, 'maintain' ), 1000 );
		add_action( 'marr_tick', array( self::class, 'maintain' ), 100 );
		SharingClient::register();
	}
	private static function protocol_ready() { return defined( 'COMDECIS\\Feedback\\V1\\Protocol::IMPLEMENTATION_VERSION' ) && '1' === \COMDECIS\Feedback\V1\Protocol::IMPLEMENTATION_VERSION; }
	private static function protocol_error() { return new \WP_Error( 'marr_feedback_protocol_incompatible', '改善用集計の共通形式を確認できないため、集計・共有を停止しました。' ); }
	private static function remember( array $state ) { self::$enabled = $state['collect']; self::$epoch = $state['revision']; self::$purpose = $state['purpose_id']; }

	/** Called only after the Controller's POST/capability/nonce authorization. */
	public static function record_action( $action ) {
		if ( ! is_string( $action ) || ! current_user_can( 'manage_options' ) || ! isset( self::ACTIONS[ $action ] ) ) { return false; }
		return self::increment( self::ACTIONS[ $action ] );
	}

	/** Observe only successfully stored allowlisted events; never message/context. */
	public static function record_event( $level, $code ) {
		if ( ! is_string( $code ) || ! in_array( $level, array( 'warning', 'error' ), true ) || ! isset( self::EVENTS[ $code ] ) ) { return false; }
		return self::increment( self::EVENTS[ $code ] );
	}

	private static function initial() {
		return array( 'schema'=>'aed-local-feedback-v1', 'revision'=>'', 'collect'=>false, 'purpose_id'=>'', 'consent_at'=>0, 'binding'=>array(), 'days'=>array(), 'pending'=>array() );
	}
	private static function uuid( $id ) {
		return is_string( $id ) && 1 === preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $id );
	}
	private static function date( $day ) {
		if ( ! is_string( $day ) || ! preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $day ) ) { return false; }
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $day, new \DateTimeZone( 'UTC' ) );
		return $date && $date->format( 'Y-m-d' ) === $day;
	}
	private static function counts( $counts ) {
		if ( ! is_array( $counts ) || count( $counts ) > count( self::COUNTERS ) ) { return false; }
		foreach ( $counts as $key=>$value ) {
			if ( ! in_array( $key, self::COUNTERS, true ) || ! is_int( $value ) || $value < 1 || $value > self::MAX_COUNT ) { return false; }
		}
		return true;
	}
	private static function read() { return self::decode( \MARR\DB::read_option_fresh( self::OPTION, false ) ); }
	private static function decode( $value ) {
		if ( false === $value ) { return self::initial(); }
		if ( ! is_array( $value ) || array_diff( array_keys( $value ), array_keys( self::initial() ) )
			|| count( $value ) !== count( self::initial() ) || 'aed-local-feedback-v1' !== ( $value['schema'] ?? null )
			|| ! is_string( $value['revision'] ?? null ) || ( '' !== $value['revision'] && ! self::uuid( $value['revision'] ) ) || ! is_bool( $value['collect'] ?? null )
			|| ! is_int( $value['consent_at'] ?? null ) || ! is_array( $value['binding'] ?? null ) || ! is_array( $value['days'] ?? null ) || ! is_array( $value['pending'] ?? null )
			|| ( '' !== ( $value['purpose_id'] ?? null ) && ! self::uuid( $value['purpose_id'] ) )
			|| ( $value['collect'] && ( ! self::uuid( $value['purpose_id'] ) || $value['binding'] !== \COMDECIS\Feedback\V1\Protocol::binding( AEDPolicy::definition() ) ) )
			|| ( ! $value['collect'] && ( '' !== $value['purpose_id'] || $value['binding'] || $value['days'] || $value['pending'] ) ) || count( $value['days'] ) > self::RETENTION_DAYS ) { return self::invalid(); }
		foreach ( $value['days'] as $day=>$counts ) { if ( ! self::date( $day ) || ! self::counts( $counts ) ) { return self::invalid(); } }
		if ( $value['pending'] && ( ! self::valid_report( $value['pending'], false ) || $value['pending']['purpose_id'] !== $value['purpose_id'] ) ) { return self::invalid(); }
		$pruned = self::prune( $value ); if ( $pruned !== $value ) { self::$prune_needed = true; } return $pruned;
	}
	private static function invalid() { return new \WP_Error( 'marr_feedback_state_invalid', '改善用集計を安全に読み取れないため、集計・共有を停止しました。' ); }
	private static function prune( array $state ) {
		$today = gmdate( 'Y-m-d' ); $cutoff = gmdate( 'Y-m-d', time() - 29 * DAY_IN_SECONDS );
		foreach ( array_keys( $state['days'] ) as $day ) { if ( $day < $cutoff || $day > $today ) { unset( $state['days'][ $day ] ); } }
		if ( $state['pending'] && ( $state['pending']['period_start'] < $cutoff || $state['pending']['period_end'] > $today ) ) { $state['pending'] = array(); }
		return $state;
	}
	private static function store() { return new \MARR\Rebuild\Database\OptionStore( \MARR\Rebuild\Database\Services::wordpress()->connection() ); }
	private static function locked( $callback ) {
		$owner = wp_generate_uuid4();
		if ( ! self::uuid( $owner ) || ! \MARR\DB::acquire_named_lock( self::LOCK, $owner, 15 ) ) { return new \WP_Error( 'marr_feedback_busy', '改善用集計を更新中です。時間をおいてもう一度操作してください。' ); }
		try {
			$store = self::store(); $before = $store->feedback_snapshot();
			$lease = \MARR\DB::named_lock_token( self::LOCK, $owner );
			if ( ! is_array( $lease ) ) { return self::invalid(); }
			$state = self::decode( $before['value'] ); if ( is_wp_error( $state ) ) { return $state; }
			$next = call_user_func( $callback, $state ); if ( is_wp_error( $next ) ) { return $next; }
			if ( ! $store->write_feedback_state_verified( $next, $before['raw'], $lease ) ) { return new \WP_Error( 'marr_feedback_save_failed', '改善用集計の保存を確認できませんでした。共有完了として扱いません。' ); }
			return $next;
		} finally { \MARR\DB::release_named_lock( self::LOCK, $owner ); }
	}
	private static function increment( $metric ) {
		// No SQL, lock or network inside an observed business transaction.
		if ( ! self::$enabled || ! in_array( $metric, self::COUNTERS, true ) ) { return false; }
		self::$buffer[ $metric ] = min( self::MAX_COUNT, ( self::$buffer[ $metric ] ?? 0 ) + 1 ); return true;
	}
	public static function flush() {
		$counts = self::$buffer; self::$buffer = array();
		if ( ! self::$enabled || ! $counts ) { return false; }
		$epoch = self::$epoch; $purpose = self::$purpose;
		try {
			$result = \MARR\Rebuild\Database\RunSession::execute( static function() use ( $counts, $epoch, $purpose ) {
				return self::locked( static function( $fresh ) use ( $counts, $epoch, $purpose ) {
					if ( ! $fresh['collect'] || $fresh['revision'] !== $epoch || $fresh['purpose_id'] !== $purpose ) { return new \WP_Error( 'marr_feedback_revoked', '利用状況集計の設定変更後のため、処理中の集計は保存しませんでした。' ); }
					$day = gmdate( 'Y-m-d' );
					foreach ( $counts as $metric=>$count ) { $fresh['days'][ $day ][ $metric ] = min( self::MAX_COUNT, ( $fresh['days'][ $day ][ $metric ] ?? 0 ) + $count ); }
					return $fresh;
				} );
			} );
			if ( ! is_wp_error( $result ) ) { self::$prune_needed = false; } return ! is_wp_error( $result );
		} catch ( \Throwable $failure ) { return false; }
	}
	public static function maintain() {
		self::flush(); if ( ! self::$enabled || ! self::$prune_needed ) { return; }
		try { $result = \MARR\Rebuild\Database\RunSession::execute( static function() { return self::locked( static function( $fresh ) { return $fresh; } ); } ); if ( ! is_wp_error( $result ) ) { self::$prune_needed = false; } }
		catch ( \Throwable $failure ) { return; }
	}

	/** Controller remains the HTTP method/nonce boundary; this also checks direct calls. */
	public static function act( $operation, $expected_revision, $confirm = false ) {
		if ( ! current_user_can( 'manage_options' ) ) { return new \WP_Error( 'marr_feedback_forbidden', 'この操作を行う権限がありません。' ); }
		if ( is_string( $operation ) && in_array( $operation, array( 'remote_enable','remote_stop','remote_retry' ), true ) ) { return SharingClient::act( $operation, $expected_revision, $confirm ); }
		if ( ! is_string( $operation ) || ! in_array( $operation, array( 'enable', 'disable', 'purge', 'prepare', 'send', 'erase_remote' ), true )
			|| ! is_string( $expected_revision ) || ( '' !== $expected_revision && ! self::uuid( $expected_revision ) ) ) { return self::invalid(); }
		if ( ! self::protocol_ready() && 'purge' !== $operation ) { return self::protocol_error(); }
		if ( 'purge' === $operation && true !== $confirm ) { return new \WP_Error( 'marr_feedback_consent_required', 'ローカル集計データの削除を確認してください。' ); }
		if ( in_array( $operation, array( 'disable','purge' ), true ) ) { $stopped = SharingClient::stop_for_local(); if ( is_wp_error( $stopped ) ) { return $stopped; } }
		if ( in_array( $operation, array( 'send', 'erase_remote' ), true ) ) {
			// This build has no receiver client or remote-sharing consent. Never reuse support credentials.
			$transport = new UnconfiguredTransport();
			return 'send' === $operation ? $transport->send( array() ) : $transport->erase( '' );
		}
		try {
			if ( 'purge' === $operation ) {
				$result = \MARR\Rebuild\Database\RunSession::execute( static function() use ( $confirm ) { return self::purge( $confirm ); } );
				if ( ! is_wp_error( $result ) ) { self::$buffer = array(); self::remember( $result ); } return $result;
			}
			$result = \MARR\Rebuild\Database\RunSession::execute( static function() use ( $operation, $expected_revision, $confirm ) { return self::locked( static function( $state ) use ( $operation, $expected_revision, $confirm ) {
				if ( $state['revision'] !== $expected_revision ) { return new \WP_Error( 'marr_feedback_stale_form', '設定が変更されています。画面を再読み込みして確認してください。' ); }
				if ( 'enable' === $operation ) {
					if ( true !== $confirm ) { return new \WP_Error( 'marr_feedback_consent_required', '利用状況のローカル集計への同意を確認してください。' ); }
					if ( ! $state['collect'] ) { $state = self::initial(); $state['revision'] = $expected_revision; $state['purpose_id'] = wp_generate_uuid4(); }
					if ( ! self::uuid( $state['purpose_id'] ) ) { return self::invalid(); }
					$state['collect'] = true; $state['consent_at'] = time(); $state['binding'] = \COMDECIS\Feedback\V1\Protocol::binding( AEDPolicy::definition() );
				} elseif ( in_array( $operation, array( 'disable', 'purge' ), true ) ) {
					$state = self::initial(); $state['revision'] = $expected_revision;
				} elseif ( 'prepare' === $operation ) {
					if ( ! $state['collect'] ) { return new \WP_Error( 'marr_feedback_not_enabled', '利用状況のローカル集計はOFFです。' ); }
					if ( ! $state['pending'] ) {
						$report = self::build_report( $state ); if ( is_wp_error( $report ) ) { return $report; }
						$state['pending'] = $report; $state['days'] = array();
					}
				}
				$state['revision'] = wp_generate_uuid4(); if ( ! self::uuid( $state['revision'] ) ) { return self::invalid(); } return $state;
			} ); } );
			if ( ! is_wp_error( $result ) ) { self::$buffer = array(); self::remember( $result ); } return $result;
		} catch ( \Throwable $failure ) { return new \WP_Error( 'marr_feedback_storage_failed', '改善用集計を更新できませんでした。外部送信は行っていません。' ); }
	}
	/** Explicit local erase works even when a stored counter record is malformed. */
	private static function purge( $confirm ) {
		if ( true !== $confirm ) { return new \WP_Error( 'marr_feedback_consent_required', 'ローカル集計データの削除を確認してください。' ); }
		$owner = wp_generate_uuid4();
		if ( ! self::uuid( $owner ) || ! \MARR\DB::acquire_named_lock( self::LOCK, $owner, 15 ) ) { return new \WP_Error( 'marr_feedback_busy', '改善用集計を更新中です。時間をおいてもう一度操作してください。' ); }
		try {
			$store = self::store(); $before = $store->feedback_snapshot(); $lease = \MARR\DB::named_lock_token( self::LOCK, $owner );
			$state = self::initial(); $state['revision'] = wp_generate_uuid4();
			if ( ! is_array( $lease ) || ! self::uuid( $state['revision'] ) || ! $store->write_feedback_state_verified( $state, $before['raw'], $lease ) ) { return self::invalid(); }
			return $state;
		} finally { \MARR\DB::release_named_lock( self::LOCK, $owner ); }
	}

	private static function build_report( array $state ) {
		$counts = array(); $days = array_keys( $state['days'] ); sort( $days, SORT_STRING );
		if ( ! $days ) { return new \WP_Error( 'marr_feedback_empty', '書き出せる利用状況の集計はまだありません。' ); }
		foreach ( $state['days'] as $values ) { foreach ( $values as $metric=>$value ) { $counts[ $metric ] = min( self::MAX_COUNT, ( $counts[ $metric ] ?? 0 ) + $value ); } }
		global $wp_version;
		$wp = is_string( $wp_version ) && preg_match( '/^([0-9]{1,3}\.[0-9]{1,3})/', $wp_version, $m ) ? $m[1] : '';
		$report = array_merge( \COMDECIS\Feedback\V1\Protocol::binding( AEDPolicy::definition() ), array( 'batch_id'=>wp_generate_uuid4(), 'purpose_id'=>$state['purpose_id'], 'product_version'=>defined( 'MARR_VERSION' ) ? (string) MARR_VERSION : '',
			'edition'=>\MARR\Commercial::is_free_code() ? 'free' : 'premium', 'runtime'=>array( 'wordpress'=>$wp, 'php'=>PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION ),
			'period_start'=>reset( $days ), 'period_end'=>end( $days ), 'counters'=>$counts ) );
		return self::valid_report( $report ) ? $report : self::invalid();
	}

	/** Trusted maintenance seam: count consent is still checked fresh, without admin UI identity. */
	public static function local_collection_active() { try { $s=self::read(); return !is_wp_error($s)&&$s['collect']; } catch(\Throwable $failure){return false;} }
	public static function prepare_shared_locked( array $lease ) {
		$store=self::store();$before=$store->feedback_snapshot();$s=self::decode($before['value']);
		if(is_wp_error($s)||!$s['collect']){return new \WP_Error('marr_feedback_local_off','ローカル集計はOFFです。');}
		if(!$s['pending']){$report=self::build_report($s);if(is_wp_error($report)){return $report;}$s['pending']=$report;$s['days']=array();
			if(!$store->write_feedback_state_verified($s,$before['raw'],$lease)){return self::invalid();}}
		return array('report'=>$s['pending'],'hash'=>hash('sha256',self::canonical($s['pending'])));
	}
	public static function clear_shared_locked( $hash, array $lease ) {
		$store=self::store();$before=$store->feedback_snapshot();$s=self::decode($before['value']);if(is_wp_error($s)||!$s['collect']){return false;}
		if(!$s['pending']){return true;}if(!is_string($hash)||!hash_equals($hash,hash('sha256',self::canonical($s['pending'])))){return false;}
		$s['pending']=array();return $store->write_feedback_state_verified($s,$before['raw'],$lease);
	}
	public static function valid_report( $report, $current_period = true ) {
		return self::protocol_ready() && \COMDECIS\Feedback\V1\Protocol::valid_report( $report, AEDPolicy::definition(), null, $current_period );
	}
	public static function canonical( array $report ) { return self::protocol_ready() ? \COMDECIS\Feedback\V1\Protocol::canonical( $report ) : ''; }

	public static function snapshot() {
		if ( ! self::protocol_ready() ) { return self::protocol_error(); }
		if ( ! current_user_can( 'manage_options' ) ) { return new \WP_Error( 'marr_feedback_forbidden', 'この操作を行う権限がありません。' ); }
		try { return self::read(); } catch ( \Throwable $failure ) { return self::invalid(); }
	}
	public static function render_controls() {
		$state = self::snapshot(); if ( is_wp_error( $state ) ) { echo '<p role="status">' . esc_html( $state->get_error_message() ) . '</p>'; self::erase_form( '' ); return; }
		echo '<details class="marr-panel marr-fold marr-view-advanced" id="marr-usage-feedback"><summary><strong>' . esc_html__( '製品改善のための利用状況', 'editorial-task-advisor' ) . '</strong><span>' . esc_html( $state['collect'] ? __( 'ローカル集計中', 'editorial-task-advisor' ) : __( 'OFF（初期設定）', 'editorial-task-advisor' ) ) . '</span></summary><div class="marr-fold-body">';
		echo '<p>' . esc_html__( '任意の機能です。機能の操作要求件数と決められたエラー分類だけを、このサイト内で最大30日分集計します。期限切れの記録は、次回のプラグイン実行時に削除します。レポートには製品・版・実行環境の大きな版番号・対象日・用途限定のランダム識別子も含まれます。記事本文、URL、メールアドレス、IP、ユーザーID、認証情報、ライセンス情報、Cookie、操作内容の自由文は集計しません。', 'editorial-task-advisor' ) . '</p>';
		echo '<p role="status">' . esc_html__( 'ローカル集計を有効にしても外部送信は始まりません。COMDECISへの共有は、下の別の同意で有効にします。サポート診断・Freemiusの同意とも別です。', 'editorial-task-advisor' ) . '</p>';
		foreach ( $state['collect'] ? array( 'disable'=>'集計を停止してローカルデータを削除', 'prepare'=>'集計レポートを準備' ) : array( 'enable'=>'ローカル集計を有効にする' ) as $operation=>$label ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="marr-inline"><input type="hidden" name="action" value="marr_usage_feedback"><input type="hidden" name="feedback_op" value="' . esc_attr( $operation ) . '"><input type="hidden" name="feedback_revision" value="' . esc_attr( (string) $state['revision'] ) . '">';
			wp_nonce_field( 'marr_usage_feedback' );
			if ( 'enable' === $operation ) { echo '<label><input type="checkbox" name="feedback_confirm" value="1" required> ' . esc_html__( '上記の範囲で、このサイト内の利用状況集計に同意します。', 'editorial-task-advisor' ) . '</label> '; }
			echo '<button class="button">' . esc_html( \MARR\Admin_UI_Format::text( $label ) ) . '</button></form>';
		}
		if ( $state['pending'] ) { echo '<p>' . esc_html__( 'このレポートには、集計値と製品・版・実行環境・対象期間・用途限定のランダム識別子が含まれます。コピーや手動書き出しは、自動共有への同意として扱いません。自動共有の停止と、その専用送信キーで受け付けた集計の削除依頼は下の共有設定で行います。', 'editorial-task-advisor' ) . '</p><div data-marr-feedback-copy-scope><textarea class="large-text code" rows="8" readonly data-marr-feedback-export aria-label="' . esc_attr__( '改善用の集計レポート', 'editorial-task-advisor' ) . '">' . esc_textarea( self::canonical( $state['pending'] ) ) . '</textarea><p><button type="button" class="button" data-marr-copy-feedback>' . esc_html__( '集計レポートをコピー', 'editorial-task-advisor' ) . '</button> <span role="status" aria-live="polite" data-marr-copy-feedback-status></span></p></div>'; }
		SharingControls::render( SharingClient::admin_snapshot() );
		self::erase_form( $state['revision'] );
		echo '</div></details>';
	}
	private static function erase_form( $revision ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="marr_usage_feedback"><input type="hidden" name="feedback_op" value="purge"><input type="hidden" name="feedback_revision" value="' . esc_attr( $revision ) . '">';
		wp_nonce_field( 'marr_usage_feedback' );
		echo '<label><input type="checkbox" name="feedback_confirm" value="1" required> ' . esc_html__( 'このサイト内の改善用集計とローカル集計用の識別子を削除し、ローカル集計と外部共有をOFFにします。受信済み集計の削除確認までは、専用送信キーを削除依頼のためだけに保持します。共有先の再受付防止ハッシュの消去を意味しません。', 'editorial-task-advisor' ) . '</label> <button class="button">' . esc_html__( 'ローカル集計を削除', 'editorial-task-advisor' ) . '</button></form>';
	}

}
