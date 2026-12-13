<?php
namespace MARR;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Optional Google OAuth authorization-code flow for read-only Search Console / Analytics. */
final class Google_OAuth {
    const VERSION = 'google-oauth-v1';
    const TOKEN_OPTION = 'marr_google_oauth_refresh_token_v1';
    const ACCESS_TRANSIENT = 'marr_google_oauth_access_v1';
    const STATE_PREFIX = 'marr_google_oauth_state_';
    const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

    public static function register_hooks() {
        if ( ! is_admin() ) { return; }
        add_action( 'admin_post_marr_google_oauth_start', array( __CLASS__, 'handle_start' ) );
        add_action( 'admin_post_marr_google_oauth_callback', array( __CLASS__, 'handle_callback' ) );
        add_action( 'admin_post_marr_google_oauth_disconnect', array( __CLASS__, 'handle_disconnect' ) );
    }

    public static function configured() {
        return self::client_id() !== '' && self::client_secret() !== '' && self::crypto_available();
    }

    public static function connected() { return ! is_wp_error( self::refresh_token() ); }

    public static function status() {
        return array(
            'configured' => self::configured(),
            'connected' => self::connected(),
            'redirect_uri' => self::redirect_uri(),
            'scopes' => self::scopes(),
            'stores_encrypted_refresh_token' => true,
        );
    }

    public static function access_token() {
        $cached = get_transient( self::ACCESS_TRANSIENT );
        if ( is_string( $cached ) && $cached !== '' ) { return $cached; }
        $refresh = self::refresh_token();
        if ( is_wp_error( $refresh ) ) { return $refresh; }
        if ( ! self::configured() ) { return new \WP_Error( 'marr_google_oauth_client_missing', 'Google OAuthの配布用接続情報がサーバーに設定されていません。' ); }
        $response = wp_safe_remote_post( self::TOKEN_URL, array(
            'timeout'=>25,'redirection'=>0,
            'headers'=>array('Content-Type'=>'application/x-www-form-urlencoded'),
            'body'=>array('client_id'=>self::client_id(),'client_secret'=>self::client_secret(),'refresh_token'=>$refresh,'grant_type'=>'refresh_token'),
        ) );
        if ( is_wp_error( $response ) ) { return new \WP_Error( 'marr_google_oauth_refresh_transport', 'Google接続の更新に失敗しました: '.$response->get_error_message() ); }
        $code=(int)wp_remote_retrieve_response_code($response); $data=json_decode(wp_remote_retrieve_body($response),true);
        if ( $code < 200 || $code >= 300 || !is_array($data) || empty($data['access_token']) || !is_string($data['access_token']) || ( isset($data['expires_in']) && ( !is_numeric($data['expires_in']) || !is_finite((float)$data['expires_in']) ) ) ) {
            return new \WP_Error( 'marr_google_oauth_refresh_failed', 'Google接続を更新できません。Googleをもう一度接続してください。' );
        }
        $ttl=max(60,min(3300,(int)($data['expires_in']??3600)-120));
        set_transient(self::ACCESS_TRANSIENT,(string)$data['access_token'],$ttl);
        return (string)$data['access_token'];
    }

    public static function handle_start() {
        self::guard(); check_admin_referer('marr_google_oauth_start');
        if ( ! self::configured() ) { wp_safe_redirect(self::setup_url('oauth_unavailable')); exit; }
        $state=wp_generate_password(48,false,false); $key=self::STATE_PREFIX.hash('sha256',$state);
        set_transient($key,array('user_id'=>get_current_user_id(),'created_at'=>time()),10*MINUTE_IN_SECONDS);
        $url=add_query_arg(array(
            'client_id'=>self::client_id(),'redirect_uri'=>self::redirect_uri(),'response_type'=>'code',
            'scope'=>implode(' ',self::scopes()),'access_type'=>'offline','include_granted_scopes'=>'true','prompt'=>'consent','state'=>$state,
        ),self::AUTH_URL);
        add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_google_authorization_host' ), 10, 2 );
        wp_safe_redirect( esc_url_raw( $url ) );
        remove_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_google_authorization_host' ), 10 );
        exit;
    }

    public static function allow_google_authorization_host( $hosts, $host ) {
        if ( strtolower( (string) $host ) === 'accounts.google.com' ) {
            $hosts[] = 'accounts.google.com';
        }
        return array_values( array_unique( $hosts ) );
    }

    public static function handle_callback() {
        self::guard();
        $state=isset($_GET['state'])?sanitize_text_field(wp_unslash($_GET['state'])):'';
        $code=isset($_GET['code'])?sanitize_text_field(wp_unslash($_GET['code'])):'';
        $key=self::STATE_PREFIX.hash('sha256',$state); $saved=$state!==''?get_transient($key):false;
        if ( !is_array($saved) || (int)($saved['user_id']??0)!==get_current_user_id() || $code==='' ) { wp_safe_redirect(self::setup_url('oauth_state')); exit; }
        if ( true !== delete_transient( $key ) ) { wp_safe_redirect(self::setup_url('oauth_state')); exit; }
        $response=wp_safe_remote_post(self::TOKEN_URL,array(
            'timeout'=>25,'redirection'=>0,'headers'=>array('Content-Type'=>'application/x-www-form-urlencoded'),
            'body'=>array('code'=>$code,'client_id'=>self::client_id(),'client_secret'=>self::client_secret(),'redirect_uri'=>self::redirect_uri(),'grant_type'=>'authorization_code'),
        ));
        if ( is_wp_error($response) ) { wp_safe_redirect(self::setup_url('oauth_exchange')); exit; }
        $http=(int)wp_remote_retrieve_response_code($response); $data=json_decode(wp_remote_retrieve_body($response),true);
        if ( $http<200 || $http>=300 || !is_array($data) || empty($data['refresh_token']) || !is_string($data['refresh_token']) ) { wp_safe_redirect(self::setup_url('oauth_refresh_missing')); exit; }
        if ( array_key_exists( 'scope', $data ) && ! is_string( $data['scope'] ) ) { wp_safe_redirect(self::setup_url('oauth_scope')); exit; }
        if ( ! empty( $data['scope'] ) ) {
            $granted = preg_split( '/\s+/', trim( (string) $data['scope'] ) );
            $granted = is_array( $granted ) ? $granted : array();
            foreach ( self::scopes() as $required_scope ) {
                if ( ! in_array( $required_scope, $granted, true ) ) { wp_safe_redirect(self::setup_url('oauth_scope')); exit; }
            }
        }
        $enc=self::encrypt((string)$data['refresh_token']);
        if ( is_wp_error($enc) || !update_option(self::TOKEN_OPTION,$enc,false) ) {
            // update_option may return false when value is unchanged; verify before treating it as a failure.
            $stored=get_option(self::TOKEN_OPTION,''); if ( !is_string($enc) || !hash_equals($enc,(string)$stored) ) { wp_safe_redirect(self::setup_url('oauth_save')); exit; }
        }
        delete_transient(self::ACCESS_TRANSIENT);
        wp_safe_redirect(self::setup_url('oauth_connected')); exit;
    }

    public static function handle_disconnect() {
        self::guard();
        if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
            wp_die( esc_html__( 'POSTリクエストだけを受け付けます。', 'editorial-task-advisor' ), '', array( 'response' => 405 ) );
        }
        $nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] )
            ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
        if ( ! wp_verify_nonce( $nonce, 'marr_google_oauth_disconnect' ) ) {
            wp_die( esc_html__( '操作を確認できません。設定画面からやり直してください。', 'editorial-task-advisor' ), '', array( 'response' => 403 ) );
        }
        $refresh=self::refresh_token();
        if ( !is_wp_error($refresh) ) {
            wp_safe_remote_post(self::REVOKE_URL,array('timeout'=>10,'redirection'=>0,'headers'=>array('Content-Type'=>'application/x-www-form-urlencoded'),'body'=>array('token'=>$refresh)));
        }
        delete_option(self::TOKEN_OPTION); delete_transient(self::ACCESS_TRANSIENT);
        wp_safe_redirect(self::setup_url('oauth_disconnected')); exit;
    }

    private static function refresh_token() {
        $raw=get_option(self::TOKEN_OPTION,'');
        if ( !is_string($raw) || $raw==='' ) { return new \WP_Error('marr_google_oauth_not_connected','Google OAuthは未接続です。'); }
        return self::decrypt($raw);
    }

    private static function encrypt($plain) {
        $key=self::key();
        if ( function_exists('sodium_crypto_secretbox') ) {
            $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            return 's1:'.base64_encode($nonce.sodium_crypto_secretbox($plain,$nonce,$key));
        }
        if ( function_exists('openssl_encrypt') ) {
            $iv=random_bytes(12); $tag='';
            $cipher=openssl_encrypt($plain,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,'marr-google-oauth');
            if ( false!==$cipher ) { return 'o1:'.base64_encode($iv.$tag.$cipher); }
        }
        return new \WP_Error('marr_google_oauth_crypto_missing','Google接続情報を暗号化して保存できないため、OAuth接続を開始しません。');
    }

    private static function decrypt($encoded) {
        $key=self::key();
        if ( 0===strpos($encoded,'s1:') && function_exists('sodium_crypto_secretbox_open') ) {
            $bin=base64_decode(substr($encoded,3),true); $n=SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
            if ( is_string($bin) && strlen($bin)>$n ) { $plain=sodium_crypto_secretbox_open(substr($bin,$n),substr($bin,0,$n),$key); if(false!==$plain)return $plain; }
        }
        if ( 0===strpos($encoded,'o1:') && function_exists('openssl_decrypt') ) {
            $bin=base64_decode(substr($encoded,3),true);
            if ( is_string($bin) && strlen($bin)>28 ) { $plain=openssl_decrypt(substr($bin,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($bin,0,12),substr($bin,12,16),'marr-google-oauth'); if(false!==$plain)return $plain; }
        }
        return new \WP_Error('marr_google_oauth_token_unreadable','保存済みGoogle接続情報を安全に読み取れません。Googleをもう一度接続してください。');
    }

    private static function key() {
        if ( function_exists( 'wp_salt' ) ) {
            $material = (string) wp_salt( 'auth' ) . '|' . (string) wp_salt( 'secure_auth' );
        } else {
            $material=(defined('AUTH_KEY')?AUTH_KEY:'').(defined('SECURE_AUTH_KEY')?SECURE_AUTH_KEY:'').(defined('LOGGED_IN_KEY')?LOGGED_IN_KEY:'').(defined('NONCE_KEY')?NONCE_KEY:'');
        }
        return hash('sha256','marr-google-oauth-v1|'.$material,true);
    }
    private static function crypto_available(){ return function_exists('sodium_crypto_secretbox') || (function_exists('openssl_encrypt')&&function_exists('openssl_decrypt')); }
    private static function client_id(){ return defined('MARR_GOOGLE_OAUTH_CLIENT_ID')?trim((string)MARR_GOOGLE_OAUTH_CLIENT_ID):trim((string)getenv('MARR_GOOGLE_OAUTH_CLIENT_ID')); }
    private static function client_secret(){ return defined('MARR_GOOGLE_OAUTH_CLIENT_SECRET')?trim((string)MARR_GOOGLE_OAUTH_CLIENT_SECRET):trim((string)getenv('MARR_GOOGLE_OAUTH_CLIENT_SECRET')); }
    public static function redirect_uri(){ return admin_url('admin-post.php?action=marr_google_oauth_callback'); }
    private static function scopes(){ return array('https://www.googleapis.com/auth/webmasters.readonly','https://www.googleapis.com/auth/analytics.readonly'); }
    private static function guard(){
        if(!current_user_can('manage_options'))wp_die(esc_html__('権限がありません。','editorial-task-advisor'),'',array('response'=>403));
        $gate=Entitlement_Resolver::gate('external_connection.manage','admin_post');
        if(is_wp_error($gate))wp_die(esc_html($gate->get_error_message()),'',array('response'=>403));
    }
    private static function setup_url($notice=''){ return add_query_arg(array('page'=>'marr-rewriter','marr_view'=>'setup','marr_setup_step'=>4,'marr_google_oauth_notice'=>sanitize_key($notice)),admin_url('admin.php')); }
}
