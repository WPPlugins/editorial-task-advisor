<?php
namespace MARR\Rebuild\Feedback;
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__.'/FixedReceiverTransport.php';

/** Separate opt-in, durable capability and same-batch retry state. */
final class SharingClient {
	const OPTION='marr_usage_feedback_sharing_v1';
	const HOOK='marr_feedback_share_tick';
	const MAX_ATTEMPTS=3;
	private static $registered=false;
	private static function initial(){return array('schema'=>'aed-feedback-sharing-v1','revision'=>'','enabled'=>false,'purpose_id'=>'','token'=>'','consent_at'=>0,'phase'=>'off','status'=>'off','pending'=>array(),'local_hash'=>'','attempts'=>0,'retry_at'=>0,'last_attempt_at'=>0);}
	private static function uuid($v){return is_string($v)&&1===preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D',$v);}
	private static function error($code){return new \WP_Error('marr_feedback_share_'.$code,'改善用集計の共有状態を確認してください。ローカル集計や記事の処理は継続します。');}
	private static function decode($value){
		if(false===$value){return self::initial();}
		if(!is_array($value)||count($value)!==count(self::initial())||array_diff(array_keys($value),array_keys(self::initial()))||'aed-feedback-sharing-v1'!==($value['schema']??null)||!is_bool($value['enabled']??null)||!is_string($value['revision']??null)||(''!==$value['revision']&&!self::uuid($value['revision']))||!in_array($value['phase']??null,array('off','enroll','active','erase'),true)||!in_array($value['status']??null,array('off','enroll_pending','active','pending_unknown','erasing','erased','paused','expired','conflict','erase_unknown'),true)||!is_array($value['pending']??null)){return self::error('invalid');}
		foreach(array('consent_at','attempts','retry_at','last_attempt_at')as $k){if(!is_int($value[$k]??null)||$value[$k]<0){return self::error('invalid');}}
		if(!is_string($value['local_hash']??null)||(''!==$value['local_hash']&&!preg_match('/^[a-f0-9]{64}$/D',$value['local_hash']))){return self::error('invalid');}
		if('off'===$value['phase']){if($value['enabled']||''!==$value['token']||''!==$value['purpose_id']||$value['pending']){return self::error('invalid');}}
		elseif(!self::uuid($value['purpose_id']??null)||!is_string($value['token']??null)||!preg_match('/^[a-f0-9]{64}$/D',$value['token'])||('erase'===$value['phase']&&$value['enabled'])||('erase'!==$value['phase']&&!$value['enabled'])){return self::error('invalid');}
		if($value['pending']&&(!UsageFeedback::valid_report($value['pending'],false)||$value['pending']['purpose_id']!==$value['purpose_id']||''===$value['local_hash'])){return self::error('invalid');}
		return $value;
	}
	private static function store(){return new \MARR\Rebuild\Database\OptionStore(\MARR\Rebuild\Database\Services::wordpress()->connection());}
	private static function read(){return self::decode(\MARR\DB::read_option_fresh(self::OPTION,false));}
	public static function register(){if(self::$registered){return;}self::$registered=true;add_action(self::HOOK,array(self::class,'worker'));add_action('marr_tick',array(self::class,'schedule'),110);self::schedule();}
	/** Age is independent of retry admission; paused work must not retain old counts. */
	private static function expired_payload(array $s){
		return !empty($s['pending'])&&$s['pending']['period_start']<gmdate('Y-m-d',time()-29*DAY_IN_SECONDS);
	}
	public static function maintain(){
		try{$seen=self::read();if(is_wp_error($seen)||!self::expired_payload($seen)){return false;}
			return \MARR\Rebuild\Database\RunSession::execute(static function(){return self::under_lease(static function($store,$before,$s,$lease){
				if(!self::expired_payload($s)){return false;}
				// Rotate the epoch before discarding the body. Unknown remote delivery stays unknown.
				$s['enabled']=false;$s['revision']=wp_generate_uuid4();$s['phase']='erase';$s['status']='expired';$s['pending']=array();$s['local_hash']='';$s['attempts']=self::MAX_ATTEMPTS;$s['retry_at']=0;
				return !is_wp_error(self::decode($s))&&$store->write_feedback_sharing_verified($s,$before['raw'],$lease)?true:self::error('retention_unconfirmed');
			});});
		}catch(\Throwable $failure){return self::error('retention_unconfirmed');}
	}
	public static function schedule(){
		try{$s=self::read();if(is_wp_error($s)){return;}if(self::expired_payload($s)){self::maintain();$s=self::read();}
			if(is_wp_error($s)||'off'===$s['phase']||$s['attempts']>=self::MAX_ATTEMPTS){return;}
			\MARR\Rebuild\Database\RunSession::execute(static function()use($s){if(!wp_next_scheduled(self::HOOK)){wp_schedule_single_event(max(time()+5,$s['retry_at']),self::HOOK);}});}
		catch(\Throwable $failure){return;}
	}
	public static function admin_snapshot(){
		if(!current_user_can('manage_options')){return self::error('forbidden');}
		try{$s=self::read();if(is_wp_error($s)){return $s;}
			return array('enabled'=>$s['enabled'],'revision'=>$s['revision'],'phase'=>$s['phase'],'status'=>$s['status'],'purpose_id'=>$s['purpose_id'],'consent_at'=>$s['consent_at'],'pending_report'=>$s['pending']);}
		catch(\Throwable $failure){return self::error('storage');}
	}
	/** Controller supplies POST+nonce; direct calls still require administrator capability. */
	public static function act($op,$revision,$confirm=false){
		if(!current_user_can('manage_options')||!in_array($op,array('remote_enable','remote_stop','remote_retry'),true)||!is_string($revision)||(''!==$revision&&!self::uuid($revision))){return self::error('forbidden');}
		if('remote_enable'===$op&&true!==$confirm){return self::error('consent_required');}
		try{$result=\MARR\Rebuild\Database\RunSession::execute(static function()use($op,$revision){
			if('remote_stop'===$op){return self::stop_owned($revision);}
			return self::under_lease(static function($store,$before,$s,$lease)use($op,$revision){
				if($s['revision']!==$revision){return self::error('stale_form');}
				if('remote_enable'===$op){
					if('off'!==$s['phase']){return self::error('erase_or_share_pending');}
					if(!UsageFeedback::local_collection_active()){return self::error('local_off');}
					$s=self::initial();$s['revision']=wp_generate_uuid4();$s['enabled']=true;$s['purpose_id']=wp_generate_uuid4();$s['token']=bin2hex(random_bytes(32));$s['consent_at']=time();$s['phase']='enroll';$s['status']='enroll_pending';
				}else{if('off'===$s['phase']||!in_array($s['status'],array('pending_unknown','paused','enroll_pending'),true)||('active'===$s['phase']&&!$s['pending'])){return self::error('no_pending_retry');}$s['attempts']=0;$s['retry_at']=0;$s['status']='erase'===$s['phase']?'erasing':'pending_unknown';}
				if(is_wp_error(self::decode($s))||!$store->write_feedback_sharing_verified($s,$before['raw'],$lease)){return self::error('storage');}return true;
			});
		});if(!is_wp_error($result)){self::schedule();}return $result;}
		catch(\Throwable $failure){return self::error('storage');}
	}
	/** Called before local OFF/purge, so the local consent never implies remote consent. */
	public static function stop_for_local(){
		try{$result=\MARR\Rebuild\Database\RunSession::execute(static function(){return self::stop_owned(null);});if(!is_wp_error($result)){self::schedule();}return $result;}
		catch(\Throwable $failure){return self::error('storage');}
	}
	private static function stop_owned($revision){
		$store=self::store();$before=$store->feedback_sharing_snapshot();$s=self::decode($before['value']);if(is_wp_error($s)){return $s;}
		if(null!==$revision&&$s['revision']!==$revision){return self::error('stale_form');}
		if('off'===$s['phase']){return true;}
		$s['enabled']=false;$s['revision']=wp_generate_uuid4();$s['phase']='erase';$s['status']='erasing';$s['pending']=array();$s['local_hash']='';$s['attempts']=0;$s['retry_at']=0;
		return self::uuid($s['revision'])&&$store->revoke_feedback_sharing_verified($s,$before['raw'])?true:self::error('stop_unconfirmed');
	}
	/** The lease serializes ordinary workers; revocation is a priority prior-raw CAS. */
	private static function under_lease(callable $callback){
		$owner=wp_generate_uuid4();if(!self::uuid($owner)||!\MARR\DB::acquire_named_lock(UsageFeedback::LOCK,$owner,30)){return self::error('busy');}
		try{$lease=\MARR\DB::named_lock_token(UsageFeedback::LOCK,$owner);if(!is_array($lease)){return self::error('lease');}
			$store=self::store();$before=$store->feedback_sharing_snapshot();$s=self::decode($before['value']);if(is_wp_error($s)){return $s;}return $callback($store,$before,$s,$lease);}
		finally{\MARR\DB::release_named_lock(UsageFeedback::LOCK,$owner);}
	}
	public static function worker(){
		// Only scheduled maintenance sends; business observers and admin consent never send.
		if(!wp_doing_cron()){return;}
		self::maintain();
		try{\MARR\Rebuild\Database\RunSession::execute(static function(){return self::under_lease(static function($store,$before,$s,$lease){
			if('off'===$s['phase']||$s['attempts']>=self::MAX_ATTEMPTS||$s['retry_at']>time()){return false;}
			if('erase'!==$s['phase']&&!UsageFeedback::local_collection_active()){return self::stop_owned(null);}
			if('active'===$s['phase']&&!$s['pending']){
				$local=UsageFeedback::prepare_shared_locked($lease);if(is_wp_error($local)){$s['retry_at']=time()+21600;$store->write_feedback_sharing_verified($s,$before['raw'],$lease);return $local;}
				$s['local_hash']=$local['hash'];$s['pending']=$local['report'];$s['pending']['purpose_id']=$s['purpose_id'];
			}
			if($s['pending']&&!UsageFeedback::valid_report($s['pending'])){$s['status']='expired';$s['attempts']=self::MAX_ATTEMPTS;$store->write_feedback_sharing_verified($s,$before['raw'],$lease);return self::error('expired');}
			$s['attempts']++;$s['last_attempt_at']=time();$s['retry_at']=time()+900;$s['status']='erase'===$s['phase']?'erasing':'pending_unknown';
			if(!$store->write_feedback_sharing_verified($s,$before['raw'],$lease)){return self::error('storage');}
			$epoch=$s['revision'];$phase=$s['phase'];$token=$s['token'];$purpose=$s['purpose_id'];$pending=$s['pending'];
			$admit=static function()use($store,$lease,$epoch,$phase,$token,$purpose,$pending){
				$fresh=self::decode($store->feedback_sharing_snapshot()['value']);$live=\MARR\DB::named_lock_token(UsageFeedback::LOCK,$lease['owner']);
				return !is_wp_error($fresh)&&$fresh['revision']===$epoch&&$fresh['phase']===$phase&&hash_equals($token,$fresh['token'])&&$fresh['purpose_id']===$purpose&&$fresh['pending']===$pending
					&&is_array($live)&&$live===$lease&&$live['expires_at']>=time()+FixedReceiverTransport::TIMEOUT+2&&('erase'===$phase||($fresh['enabled']&&UsageFeedback::local_collection_active()));
			};
			$transport=new FixedReceiverTransport($token,$purpose,$admit);
			// No SQL transaction is open: RunSession owns an autocommit connection only.
			$ack='enroll'===$phase?$transport->enroll():('erase'===$phase?$transport->erase($purpose):$transport->send($pending));
			$fresh=$store->feedback_sharing_snapshot();$now=self::decode($fresh['value']);
			if(is_wp_error($now)||$now['revision']!==$epoch||$now['phase']!==$phase||$now['token']!==$token||$now['pending']!==$pending){return self::error('revoked');}
			if(is_wp_error($ack)){
				$kind=$ack->get_error_data()['kind']??'unknown';$now['status']=in_array($kind,array('denied','conflict'),true)?'conflict':($now['attempts']>=self::MAX_ATTEMPTS?'paused':'pending_unknown');if(in_array($kind,array('denied','conflict'),true)){$now['attempts']=self::MAX_ATTEMPTS;}
			}else{
				$now['attempts']=0;$now['retry_at']=time()+5;
				if('enroll'===$phase){$now['phase']='active';$now['status']='active';}
				elseif('erase'===$phase){$revision=$now['revision'];$now=self::initial();$now['revision']=$revision;$now['status']='erased';}
				else{if(!UsageFeedback::clear_shared_locked($now['local_hash'],$lease)){return self::error('local_cleanup');}$now['pending']=array();$now['local_hash']='';$now['status']='active';$now['retry_at']=time()+21600;}
			}
			return $store->write_feedback_sharing_verified($now,$fresh['raw'],$lease)?true:self::error('storage');
		});});}catch(\Throwable $failure){/* Keep durable pending state; never log a token or response. */}
		self::schedule();
	}
}
