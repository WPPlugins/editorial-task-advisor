<?php
namespace MARR\Rebuild\Feedback;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Dedicated pseudonymous capability; no site/Owner/support/Freemius authentication. */
final class FixedReceiverTransport implements Transport {
	const BASE = 'https://aieditorialdesk.com/wp-json/comdecis-feedback/v1/';
	const TIMEOUT = 5;
	private $token;
	private $purpose;
	private $admit;
	private $http_code=0;
	public function __construct( $token, $purpose, callable $admit ) { $this->token=$token; $this->purpose=$purpose; $this->admit=$admit; }
	public function configured() { return is_string($this->token) && 1 === preg_match('/^[a-f0-9]{64}$/D',$this->token) && is_string($this->purpose) && 1 === preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D',$this->purpose); }
	private function binding() { $p=AEDPolicy::definition(); return array('product_id'=>$p['product_id'],'metric_set_version'=>$p['metric_set_version'],'recipient_id'=>$p['recipient_id'],'consent_revision'=>$p['consent_revision'],'purpose_id'=>$this->purpose); }
	public function enroll() {
		$body=array_merge(array('schema'=>'COMDECIS_USAGE_FEEDBACK_ENROLL_V1'),$this->binding());
		$ack=$this->post('enroll',$body); if(is_wp_error($ack)){return $ack;}
		$expected=array_merge(array('schema'=>'COMDECIS_USAGE_FEEDBACK_ENROLL_RECEIPT_V1','status'=>$ack['status']??''),$this->binding());
		return (($this->http_code===201&&($ack['status']??'')==='enrolled')||($this->http_code===200&&($ack['status']??'')==='existing')) && self::exact($ack,$expected) ? $ack : self::failure('unknown');
	}
	public function send( array $report ) {
		if(!UsageFeedback::valid_report($report) || $report['purpose_id']!==$this->purpose){return self::failure('invalid');}
		$ack=$this->post('batch',$report);if(is_wp_error($ack)){return $ack;}
		return (($this->http_code===201&&($ack['status']??'')==='stored')||($this->http_code===200&&($ack['status']??'')==='duplicate')) && \COMDECIS\Feedback\V1\Protocol::valid_receipt($ack,$report,AEDPolicy::definition()) ? $ack : self::failure('unknown');
	}
	public function erase( $purpose_id ) {
		if($purpose_id!==$this->purpose){return self::failure('invalid');}
		$p=$this->binding();unset($p['metric_set_version']);$body=array_merge(array('schema'=>'COMDECIS_USAGE_FEEDBACK_ERASE_V1'),$p);
		$ack=$this->post('erase',$body);if(is_wp_error($ack)){return $ack;}
		$expected=array_merge(array('schema'=>'COMDECIS_USAGE_FEEDBACK_ERASE_RECEIPT_V1','status'=>'erased'),$p,array('retained_batches'=>0));
		return 200===$this->http_code && self::exact($ack,$expected) ? $ack : self::failure('unknown');
	}
	private static function exact(array $a,array $b){ksort($a);ksort($b);return $a===$b;}
	private static function failure($kind){return new \WP_Error('marr_feedback_remote_'.$kind,'改善用集計の共有結果を確認できません。記事などの処理は継続します。',array('kind'=>$kind));}
	private function post($route,array $body){
		if(!$this->configured() || !in_array($route,array('enroll','batch','erase'),true)){return self::failure('invalid');}
		$raw=\COMDECIS\Feedback\V1\Protocol::canonical($body);if(strlen($raw)>1024 || true!==call_user_func($this->admit)){return self::failure('revoked');}
		// Leave WordPress's certificate/CA selection intact; reject redirects and cookies.
		$response=wp_safe_remote_post(self::BASE.$route,array('timeout'=>self::TIMEOUT,'redirection'=>0,'sslverify'=>true,'reject_unsafe_urls'=>true,'blocking'=>true,'decompress'=>false,'limit_response_size'=>4096,'cookies'=>array(),'user-agent'=>'COMDECIS-AED-UsageFeedback/1','headers'=>array('Authorization'=>'Bearer '.$this->token,'Content-Type'=>'application/json','Accept'=>'application/json'),'body'=>$raw,'data_format'=>'body'));
		if(is_wp_error($response)){return self::failure('unknown');}
		$code=(int)wp_remote_retrieve_response_code($response);$this->http_code=$code;
		if(409===$code){return self::failure('conflict');}if(in_array($code,array(400,401,403,410),true)){return self::failure('denied');}
		if(!in_array($code,array(200,201),true)){return self::failure('unknown');}
		$raw=wp_remote_retrieve_body($response);if(!is_string($raw)||strlen($raw)>4096){return self::failure('unknown');}
		$ack=json_decode($raw,true);if(!is_array($ack)||JSON_ERROR_NONE!==json_last_error()){return self::failure('unknown');}
		return $ack;
	}
}
