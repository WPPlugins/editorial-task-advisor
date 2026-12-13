<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only service connection inventory for first-run UX.
 *
 * This layer never stores credentials and never performs network requests.
 * Runtime clients remain authoritative for actual connection tests.
 */
final class Service_Connection {
	const CONTRACT_VERSION = 'service-connection-v2';

	public static function ai() {
		$source = Settings::api_key_source();
		$configured = 'missing' !== $source;
		$state = $configured ? Connection_State::ACTIVE : Connection_State::NOT_CONNECTED;
		return array(
			'id' => 'openai', 'label' => 'OpenAI', 'configured' => $configured,
			'state' => $state, 'state_label' => Connection_State::label( $state ), 'state_tone' => Connection_State::tone( $state ),
			'source' => $source, 'source_label' => self::secret_source_label( $source ),
			'stores_secret_in_wordpress' => false,
			'action' => $configured ? array() : array( 'view'=>'setup', 'step'=>2, 'label'=>__( 'AIを接続', 'editorial-task-advisor' ) ),
			'capabilities' => array( 'text', 'structured_output', 'web_research', 'usage', 'image' ),
		);
	}

	public static function google() {
		$status = Google::credential_status();
		$oauth = class_exists( __NAMESPACE__ . '\\Google_OAuth' ) ? Google_OAuth::status() : array( 'configured'=>false, 'connected'=>false );
		if ( is_wp_error( $status ) ) {
			$state = ! empty( $oauth['connected'] ) ? Connection_State::ATTENTION : Connection_State::NOT_CONNECTED;
			return array(
				'id'=>'google-data','label'=>__( 'Google検索・アクセス', 'editorial-task-advisor' ),'configured'=>false,
				'state'=>$state,'state_label'=>Connection_State::label($state),'state_tone'=>Connection_State::tone($state),
				'method'=>!empty($oauth['connected'])?'oauth':'not-connected','detail'=>$status->get_error_message(),
				'action'=>array('view'=>'setup','step'=>4,'label'=>!empty($oauth['connected'])?__( 'Google接続を直す', 'editorial-task-advisor' ):__( 'Googleを接続', 'editorial-task-advisor' )),
			);
		}
		$state = Connection_State::ACTIVE;
		$method = isset( $status['method'] ) ? (string) $status['method'] : ( isset( $status['source'] ) && 'oauth' === (string) $status['source'] ? 'oauth' : 'service-account' );
		return array(
			'id'=>'google-data','label'=>__( 'Google検索・アクセス', 'editorial-task-advisor' ),'configured'=>true,
			'state'=>$state,'state_label'=>Connection_State::label($state),'state_tone'=>Connection_State::tone($state),
			'method'=>$method,
			'detail'=>'oauth'===$method?__( 'Googleアカウントで読取接続済み', 'editorial-task-advisor' ):__( 'サービスアカウントで読取接続済み', 'editorial-task-advisor' ),
			'client_email'=>!empty($status['client_email'])?(string)$status['client_email']:'',
			'action'=>array(),
		);
	}

	public static function ai_setup_steps() {
		return array(
			array( 'label' => __( 'OpenAIでAI編集部用のプロジェクトを用意', 'editorial-task-advisor' ), 'detail' => __( '普段の利用と分けると、AI編集部の利用状況を管理しやすくなります。', 'editorial-task-advisor' ) ),
			array( 'label' => __( 'AI編集部専用APIキーを作成', 'editorial-task-advisor' ), 'detail' => __( 'キーは作成後に安全な場所へ保管し、公開ページや記事本文へ貼りません。', 'editorial-task-advisor' ) ),
			array( 'label' => __( 'サーバー側へ登録', 'editorial-task-advisor' ), 'detail' => __( 'AI編集部はWordPress設定画面や通常ログへAPIキーを保存しません。', 'editorial-task-advisor' ) ),
			array( 'label' => __( 'AI編集部で接続確認', 'editorial-task-advisor' ), 'detail' => __( 'キー文字列を表示せず、利用するモデルへ接続できるか確認します。', 'editorial-task-advisor' ) ),
		);
	}

	private static function secret_source_label( $source ) {
		if ( 'constant' === $source ) {
			return __( 'wp-config.php等のサーバー定数から読込', 'editorial-task-advisor' );
		}
		if ( 'environment' === $source ) {
			return __( 'サーバー環境変数から読込', 'editorial-task-advisor' );
		}
		return __( '未設定', 'editorial-task-advisor' );
	}
}
