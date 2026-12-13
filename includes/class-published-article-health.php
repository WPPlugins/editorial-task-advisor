<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Published-state observation only. It records state/evidence and candidate next
 * actions; Daily_Brief/Decision remains the sole prioritizer.
 */
final class Published_Article_Health implements \MARR\Contracts\Published_Article_Health_Provider {
	const VERSION = 'published-article-health-v1';
	const PROVIDER_ID = 'core-health-v1';

	public function id() { return self::PROVIDER_ID; }

	public function discover( array $article_artifact ) {
		$post_id = absint( $article_artifact['post_id'] ?? 0 );
		if ( ! empty( $article_artifact['refresh'] ) ) {
			return self::refresh( $post_id, ! empty( $article_artifact['allow_remote'] ) );
		}
		return self::latest( $post_id );
	}

	public function explain( array $health_snapshot ) {
		$items = array();
		foreach ( (array) ( $health_snapshot['checks'] ?? array() ) as $key => $check ) {
			if ( ! is_array( $check ) ) { continue; }
			$items[] = array(
				'check_key'=>sanitize_key((string)$key), 'label'=>wp_strip_all_tags((string)($check['label']??$key)),
				'status'=>sanitize_key((string)($check['status']??'unknown')), 'severity'=>sanitize_key((string)($check['severity']??'info')),
				'detail'=>wp_strip_all_tags((string)($check['detail']??'')),
				'candidate_action'=>wp_strip_all_tags((string)($check['candidate_action']??'')),
			);
		}
		return array( 'provider'=>self::PROVIDER_ID, 'health_version'=>self::VERSION, 'priority_engine'=>false, 'items'=>$items );
	}

	public function repair_preview( array $health_snapshot ) { return new \WP_Error( 'marr_health_repair_not_in_batch3', '第3便のPublished Article Healthは状態確認と候補提示までです。自動修復は実装済みとして扱いません。' ); }
	public function repair_execute( array $human_approved_plan ) { return new \WP_Error( 'marr_health_repair_not_in_batch3', '第3便のPublished Article Healthは記事や外部サービスを自動修復しません。' ); }

	public static function refresh( $post_id, $allow_remote = true ) {
		$gate = Entitlement_Resolver::gate( 'health.refresh', 'admin_post' );
		if ( is_wp_error( $gate ) ) { return $gate; }
		$post_id = absint( $post_id ); $post = get_post( $post_id );
		if ( ! $post || 'publish' !== (string) $post->post_status ) { return new \WP_Error( 'marr_health_published_only', '公開済み記事だけをPublished Article Healthの対象にします。' ); }
		$audit_all = Internal_Audit::all();
		if ( is_wp_error( $audit_all ) ) { return $audit_all; }
		$audit = is_array( $audit_all ) && isset( $audit_all[ $post_id ] ) && is_array( $audit_all[ $post_id ] ) ? $audit_all[ $post_id ] : array();
		$decision = Decision::latest_checked( $post_id );
		$metrics = array();
		if ( is_array( $decision ) ) {
			$decoded = json_decode( (string) ( $decision['metrics_json'] ?? '' ), true );
			if ( is_array( $decoded ) ) { $metrics = $decoded; }
		}
		$checks = array();
		$checks['index'] = self::index_check( $post_id, $allow_remote );
		$checks['search_performance'] = self::search_check( $metrics, $decision );
		$checks['revenue'] = self::revenue_check( $metrics, $audit, $post_id );
		if ( class_exists( Social_Preparation_Store::class ) ) { $checks['sns'] = self::social_check( $post_id ); }
		$checks['youtube'] = self::youtube_check( $post_id );
		$checks['freshness'] = self::freshness_check( $audit );
		$checks['broken_link'] = self::broken_link_check( $audit, $audit_all );
		$checks['product_offer_availability'] = self::offer_check( $post_id, $audit );
		$checks['technical'] = self::technical_check( $post_id, $post, $audit );

		foreach ( $checks as $key => $check ) {
			$saved = self::persist_check( $post_id, $key, $check );
			if ( is_wp_error( $saved ) ) { return $saved; }
		}
		$latest = self::latest( $post_id );
		if ( is_wp_error( $latest ) ) { return $latest; }
		DB::event( 0, 'info', 'published_article_health_refreshed', '公開後の記事状態を更新しました。記事本文や外部サービスは変更していません。', array( 'post_id'=>$post_id, 'remote_index_check'=>(bool)$allow_remote, 'check_count'=>count($checks) ) );
		return $latest;
	}

	public static function latest( $post_id ) {
		global $wpdb;
		$post_id = absint( $post_id );
		if ( $post_id < 1 ) { return array( 'provider'=>self::PROVIDER_ID, 'health_version'=>self::VERSION, 'post_id'=>0, 'checks'=>array(), 'priority_engine'=>false ); }
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE post_id = %d AND provider_id = %s ORDER BY check_key ASC', DB::table('article_health'), $post_id, self::PROVIDER_ID ), ARRAY_A );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) { return new \WP_Error( 'marr_health_read', 'Published Article Healthの保存済み状態を読み取れません。' ); }
		$checks=array(); $observed_at='';
		foreach($rows as $row){$snapshot=json_decode((string)($row['snapshot_json']??''),true); if(!is_array($snapshot)){$snapshot=array();} $snapshot['status']=(string)($row['status']??'unknown'); $snapshot['severity']=(string)($row['severity']??'info'); $snapshot['observed_at']=(string)($row['observed_at']??''); $checks[(string)$row['check_key']]=$snapshot; if((string)$row['observed_at']>$observed_at){$observed_at=(string)$row['observed_at'];}}
		return array('provider'=>self::PROVIDER_ID,'health_version'=>self::VERSION,'post_id'=>$post_id,'observed_at'=>$observed_at,'checks'=>$checks,'priority_engine'=>false,'today_decision_owner'=>'MARR\\Decision / MARR\\Daily_Brief');
	}

	private static function index_check( $post_id, $allow_remote ) {
		$base=array('label'=>'Googleインデックス','status'=>'unknown','severity'=>'info','detail'=>'GoogleのURL検査は未実行です。','candidate_action'=>'Google接続後に人間が状態更新を実行できます。','provider_state'=>Provider_State::UNVERIFIED,'source'=>'google_url_inspection');
		if(!$allow_remote){$base['detail']='保存済みローカル状態だけを確認しています。GoogleのURL検査は今回実行していません。'; return $base;}
		$connection=Service_Connection::google(); if('active'!==(string)($connection['state']??'')){$base['provider_state']=Provider_State::AUTH_REQUIRED; $base['detail']='Google検索・アクセス接続を確認できないため、インデックス状態は未確認です。'; return $base;}
		$site_url=trim((string)Settings::get('gsc_site_url','')); if(''===$site_url){$base['provider_state']=Provider_State::PERMISSION_PENDING; $base['detail']='Search Consoleプロパティが未設定のため、GoogleのURL検査を実行していません。'; return $base;}
		$url=get_permalink($post_id); $inspection=Google::url_inspect($url,$site_url); if(is_wp_error($inspection)){$base['provider_state']=Provider_State::from_error($inspection); $base['detail']='URL Inspectionを完了できませんでした: '.$inspection->get_error_message(); return $base;}
		$idx=isset($inspection['indexStatusResult'])&&is_array($inspection['indexStatusResult'])?$inspection['indexStatusResult']:array();
		$verdict=strtoupper((string)($idx['verdict']??'')); $coverage=wp_strip_all_tags((string)($idx['coverageState']??'')); $indexing=wp_strip_all_tags((string)($idx['indexingState']??''));
		$status='PASS'===$verdict?'healthy':(''===$verdict?'unknown':'attention'); $severity='attention'===$status?'warning':'info';
		return array('label'=>'Googleインデックス','status'=>$status,'severity'=>$severity,'detail'=>'verdict: '.($verdict?:'unknown').($coverage!==''?' / '.$coverage:''),'candidate_action'=>'attention'===$status?'Search ConsoleでGoogleのURL検査の詳細を人間が確認してください。':'','provider_state'=>Provider_State::AVAILABLE,'source'=>'google_url_inspection','evidence'=>array('verdict'=>$verdict,'coverage_state'=>$coverage,'indexing_state'=>$indexing,'robots_txt_state'=>(string)($idx['robotsTxtState']??''),'page_fetch_state'=>(string)($idx['pageFetchState']??''),'last_crawl_time'=>(string)($idx['lastCrawlTime']??'')));
	}

	private static function search_check( array $metrics, $decision ) {
		if(is_wp_error($decision)){return array('label'=>'検索パフォーマンス','status'=>'unknown','severity'=>'warning','detail'=>$decision->get_error_message(),'candidate_action'=>'統合意思決定データを安全に再取得してください。','source'=>'decision_snapshot');}
		$gsc=isset($metrics['gsc']['current'])&&is_array($metrics['gsc']['current'])?$metrics['gsc']['current']:array();
		if(empty($gsc)){return array('label'=>'検索パフォーマンス','status'=>'unknown','severity'=>'info','detail'=>'現在のDecisionスナップショットにSearch Console指標がありません。','candidate_action'=>'Google検索データを更新すると判断材料を追加できます。','source'=>'decision_snapshot');}
		$impressions=(float)($gsc['impressions']??0); $clicks=(float)($gsc['clicks']??0); $status=$impressions>0?'observed':'unknown';
		return array('label'=>'検索パフォーマンス','status'=>$status,'severity'=>'info','detail'=>sprintf('表示 %.0f / クリック %.0f。順位付けではなく観測値として表示します。',$impressions,$clicks),'candidate_action'=>'','source'=>'decision_snapshot','evidence'=>array('impressions'=>$impressions,'clicks'=>$clicks,'ctr'=>(float)($gsc['ctr']??0),'position'=>(float)($gsc['position']??0)));
	}

	private static function revenue_check( array $metrics, array $audit, $post_id ) {
		$r=isset($metrics['revenue'])&&is_array($metrics['revenue'])?$metrics['revenue']:array(); $store=Affiliate_Record_Store::summary($post_id); $amount=(float)($r['amount']??0)+(float)($r['external_confirmed_amount']??0); $observed=$amount>0 || !empty($r['affiliate_tracking_observed']) || (int)($store['active_count']??0)>0 || (int)($audit['affiliate_outbound']??0)>0;
		return array('label'=>'収益','status'=>$observed?'observed':'unknown','severity'=>'info','detail'=>$observed?'収益・Affiliate導線の観測材料があります。':'収益またはAffiliate導線の観測材料を確認できません。','candidate_action'=>'','source'=>'decision_and_owned_affiliate_records','evidence'=>array('observed_amount'=>$amount,'affiliate_outbound'=>(int)($audit['affiliate_outbound']??0),'owned_active_offers'=>(int)($store['active_count']??0),'tracking_observed'=>!empty($r['affiliate_tracking_observed'])));
	}
	private static function social_check($post_id){$s=Social_Preparation_Store::summary($post_id); $count=0; foreach((array)($s['media']??array()) as $row){if(!empty($row['prepared'])){$count++;}} return array('label'=>'SNS準備','status'=>$count>0?'observed':'unknown','severity'=>'info','detail'=>$count>0?sprintf('4媒体中%d媒体の人間確認用下書きを保存済みです。',$count):'保存済みのSNS下書きはありません。','candidate_action'=>$count<4?'必要な媒体だけ投稿文を準備できます。':'','source'=>'social_preparation_store','evidence'=>array('prepared_media'=>$count,'total_media'=>4));}
	private static function youtube_check($post_id){$y=YouTube_Article_Evidence::snapshot($post_id); $count=count((array)($y['embedded']??array()))+count((array)($y['candidates']??array())); return array('label'=>'YouTube','status'=>$count>0?'observed':'unknown','severity'=>'info','detail'=>$count>0?sprintf('埋め込みまたは候補のYouTube evidenceが%d件あります。',$count):'YouTube候補・再利用evidenceはありません。','candidate_action'=>'','source'=>'article_context_youtube_evidence','evidence'=>array('embedded_count'=>count((array)($y['embedded']??array())),'candidate_count'=>count((array)($y['candidates']??array()))));}
	private static function freshness_check(array $audit){if(empty($audit)){return array('label'=>'情報鮮度','status'=>'unknown','severity'=>'info','detail'=>'ローカル監査情報を取得できません。','candidate_action'=>'サイト記事データを更新すると確認できます。','source'=>'internal_audit');} $age=(int)($audit['age_days']??9999); $risk=(array)($audit['risk_hits']??array()); $attention=!empty($risk)&&$age>=180; return array('label'=>'情報鮮度','status'=>$attention?'attention':'healthy','severity'=>$attention?'warning':'info','detail'=>$attention?'時間依存性の高い内容が180日以上更新されていません。':sprintf('最終更新から約%d日です。',$age),'candidate_action'=>$attention?'内容の現行性を人間が確認してください。':'','source'=>'internal_audit','evidence'=>array('age_days'=>$age,'risk_hits'=>$risk));}
	private static function broken_link_check(array $audit,$audit_all){if(is_wp_error($audit_all)||empty($audit)){return array('label'=>'壊れた内部リンク','status'=>'unknown','severity'=>'info','detail'=>'削除済みURL台帳との照合を完了できません。外部リンク切れを0件とは判断しません。','candidate_action'=>'サイト記事データを更新して再確認してください。','source'=>'internal_audit');} $removed=(array)($audit['removed_link_targets']??array()); return array('label'=>'壊れた内部リンク','status'=>empty($removed)?'healthy':'attention','severity'=>empty($removed)?'info':'warning','detail'=>empty($removed)?'削除済みコンテンツを指す既知の内部リンクは検出されませんでした。':sprintf('削除済みコンテンツを指す内部リンクを%d件検出しました。',count($removed)),'candidate_action'=>empty($removed)?'':'リンク先を人間が確認してください。','source'=>'internal_audit_removed_corpus','scope_note'=>'外部URLの実ネットワーク疎通はこの判定に含みません。','evidence'=>array('known_removed_internal_links'=>count($removed)));}
	private static function offer_check( $post_id, array $audit ) {
		$rows = Affiliate_Record_Store::active( $post_id );
		$imported = Importer_Record_Store::summary_for_post( $post_id );
		$imported_read_ok = ! array_key_exists( 'read_ok', $imported ) || true === $imported['read_ok'];
		$imported_count = $imported_read_ok ? (int) ( $imported['active_count'] ?? 0 ) : null;
		$expired = 0; $today = Settings::site_date_key();
		foreach ( $rows as $row ) {
			$expiry = trim( (string) ( $row['offer']['expiry'] ?? '' ) );
			if ( '' !== $expiry && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $expiry ) && $expiry < $today ) { ++$expired; }
		}
		$active = count( $rows );
		if ( $expired > 0 ) {
			$status='attention'; $severity='warning';
			$detail=sprintf('AI編集部所有の有効記録%d件のうち期限超過候補が%d件あります。',$active,$expired);
			if ( ! $imported_read_ok ) { $detail .= ' Importerの関連資産は読み取れず、件数不明です。'; }
			$action='案件の提供可否を人間が確認し、必要なら所有記録をロールバックしてください。';
		} elseif ( ! $imported_read_ok ) {
			$status='unknown'; $severity='warning'; $detail='Importerの関連資産を読み取れないため、件数や有無を判定していません。';
			$action='技術情報と保存状態を確認し、読取エラーが解消してから再確認してください。';
		} elseif ( $active > 0 || $imported_count > 0 ) {
			$status='observed'; $severity='info'; $detail=sprintf('AI編集部所有の収益化記録%d件、Importerで取り込んだ関連資産%d件を確認しています。',$active,$imported_count); $action='';
		} elseif ( (int) ( $audit['affiliate_outbound'] ?? 0 ) > 0 ) {
			$status='observed'; $severity='info'; $detail='記事内にAffiliate導線がありますが、AI編集部所有記録とは限りません。'; $action='';
		} else {
			$status='unknown'; $severity='info'; $detail='商品・案件の利用可能性を判断する所有記録がありません。'; $action='';
		}
		return array('label'=>'商品・案件の利用可能性','status'=>$status,'severity'=>$severity,'detail'=>$detail,'candidate_action'=>$action,'source'=>'owned_affiliate_records_importer_and_internal_audit','evidence'=>array('owned_active'=>$active,'owned_expired_candidates'=>$expired,'imported_related_assets'=>$imported_count,'importer_read_ok'=>$imported_read_ok,'importer_error_code'=>(string)($imported['error_code']??''),'import_adapters'=>(array)($imported['adapters']??array()),'affiliate_outbound'=>(int)($audit['affiliate_outbound']??0)));
	}
	private static function technical_check($post_id,$post,array $audit){$issues=array(); if('publish'!==(string)$post->post_status){$issues[]='公開状態ではありません。';} if(empty(get_permalink($post_id))){$issues[]='パーマリンクを確認できません。';} if(!empty($audit['meta_missing'])){$issues[]='SEOメタディスクリプションが空です。';} if(!empty($audit['heading_issue'])){$issues[]='見出し構造に要確認があります。';} return array('label'=>'技術状態','status'=>empty($issues)?'healthy':'attention','severity'=>empty($issues)?'info':'warning','detail'=>empty($issues)?'公開状態・URL・既知のSEO/見出し監査に重大な要確認はありません。':implode(' ',$issues),'candidate_action'=>empty($issues)?'':'該当項目を人間が確認してください。','source'=>'wordpress_and_internal_audit','evidence'=>array('issue_count'=>count($issues)));}

	private static function persist_check($post_id,$key,array $check){global $wpdb; $safe=self::safe_value($check); $json=wp_json_encode($safe,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); if(!is_string($json)){return new \WP_Error('marr_health_encode','Published Article Healthの状態を安全に保存できません。');} $hash=hash('sha256',$json); $status=sanitize_key((string)($safe['status']??'unknown')); $severity=sanitize_key((string)($safe['severity']??'info')); $now=DB::now_mysql(); $old=$wpdb->get_row($wpdb->prepare('SELECT status FROM %i WHERE post_id=%d AND provider_id=%s AND check_key=%s',DB::table('article_health'),$post_id,self::PROVIDER_ID,sanitize_key($key)),ARRAY_A); if ( '' !== (string) $wpdb->last_error || ( null !== $old && ( ! is_array( $old ) || ! isset( $old['status'] ) || ! is_string( $old['status'] ) ) ) ) { return new \WP_Error( 'marr_health_read', 'Published Article Healthの保存済み状態を読み取れません。' ); } $resolved=is_array($old)&&'attention'===(string)($old['status']??'')&&'attention'!==$status?$now:null; $ok=$wpdb->replace(DB::table('article_health'),array('post_id'=>$post_id,'provider_id'=>self::PROVIDER_ID,'check_key'=>sanitize_key($key),'status'=>$status,'severity'=>$severity,'snapshot_hash'=>$hash,'snapshot_json'=>$json,'observed_at'=>$now,'resolved_at'=>$resolved),array('%d','%s','%s','%s','%s','%s','%s','%s','%s')); if(false===$ok){return new \WP_Error('marr_health_save','Published Article Healthの状態を保存できません。');} $row=$wpdb->get_row($wpdb->prepare('SELECT snapshot_hash FROM %i WHERE post_id=%d AND provider_id=%s AND check_key=%s',DB::table('article_health'),$post_id,self::PROVIDER_ID,sanitize_key($key)),ARRAY_A); if(!is_array($row)||empty($row['snapshot_hash'])||!hash_equals($hash,(string)$row['snapshot_hash'])){return new \WP_Error('marr_health_readback','Published Article Healthを保存後に読み戻して確認できません。');} return true;}
	private static function safe_value($value,$key=''){if(preg_match('/(?:secret|token|password|private[_-]?key|api[_-]?key|authorization|cookie)/i',(string)$key)){return '[redacted]';} if(is_array($value)){$out=array();foreach($value as $k=>$v){$out[$k]=self::safe_value($v,(string)$k);}return $out;} if(is_bool($value)||is_int($value)||is_float($value)||null===$value){return $value;} return self::clip(wp_strip_all_tags((string)$value),2000);}
	private static function clip($text,$limit){return function_exists('mb_substr')?mb_substr((string)$text,0,(int)$limit,'UTF-8'):substr((string)$text,0,(int)$limit);}
}
