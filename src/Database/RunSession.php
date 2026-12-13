<?php
namespace MARR\Rebuild\Database;

/** Fresh request-scoped connection for the tick and human recovery actions.
 * Reuses V39's connection proof. Only this new session is reset or closed;
 * caller transactions and their service bindings never become action state.
 */
final class RunSession {
 private static $current = null;
 private static $identity = null;
 public static function isCurrent(): bool {
  global $wpdb;
  if(null === self::$current || $wpdb !== self::$current){return false;}
  $actual=self::$current->get_row('SELECT DATABASE() AS database_name, CONNECTION_ID() AS connection_id',ARRAY_A);
  return ''===self::$current->last_error && is_array($actual) && (string)$actual['database_name']===self::$identity['database_name'] && (string)$actual['connection_id']===self::$identity['connection_id'];
 }
 public static function execute(callable $action) {
  global $wpdb;
  if (null !== self::$current) { return new \WP_Error('marr_run_session_nested','別の実行処理内では新しいDB処理を開始しません。'); }
  $original=$wpdb;
  try { $opened=self::open($original); }
  catch (\Throwable $failure) { return new \WP_Error('marr_run_session_connection','実行専用DB接続を確立できないため処理を開始しません。'); }
  if (is_wp_error($opened)) { return $opened; }
  $owned=$opened['connection'];$guard=null;$uncertain=false;$close_failed=false;$result=null;
  try {
   $prefix=$owned->prefix;$tables=$owned->tables('all');$properties=array();
   foreach(array_keys($tables)as$key){$properties[$key]=$owned->$key;}
   $blog=(int)get_current_blog_id();
   $guard=static function($sql)use($owned,$prefix,$tables,$properties,$blog,&$uncertain){
    global $wpdb;
    $actual=array();foreach(array_keys($properties)as$key){$actual[$key]=$owned->$key;}
    if($wpdb!==$owned||$owned->prefix!==$prefix||$owned->tables('all')!==$tables||$actual!==$properties||(int)get_current_blog_id()!==$blog){$uncertain=true;throw new \RuntimeException('Run connection changed.');}
    return $sql;
   };
   $wpdb=$owned;self::$current=$owned;self::$identity=$opened;add_filter('query',$guard,PHP_INT_MAX);
   $result=call_user_func($action);
   $guard('');if(!self::isCurrent()){$uncertain=true;}
  } catch (\Throwable $failure) {
   $uncertain=true;
  } finally {
   try {
    if(null!==$guard){remove_filter('query',$guard,PHP_INT_MAX);}
    try { $close_failed=false===$owned->close(); } catch(\Throwable $failure){$close_failed=true;}
   } finally { self::$current=null;self::$identity=null;$wpdb=$original; }
  }
  if($uncertain||$close_failed){return new \WP_Error('marr_run_session_uncertain','実行処理の結果または専用DB接続の終了を確認できません。同じ操作を繰り返さず、履歴・保守で状態を確認してください。',array('state_uncertain'=>true,'do_not_retry'=>true));}
  return $result;
 }
	private static function open( $original ) {
		if ( ! $original instanceof \wpdb ) { return new \WP_Error( 'marr_run_session_connection', '実行処理のDB接続を確認できません。' ); }
		$class = get_class( $original );
		$constructor = ( new \ReflectionClass( $class ) )->getConstructor();
		if ( ! $constructor || ! $constructor->isPublic() || $constructor->getNumberOfRequiredParameters() > 4 || ( ! $constructor->isVariadic() && $constructor->getNumberOfParameters() < 4 ) ) {
			return new \WP_Error( 'marr_run_session_connection', '現在のDB接続方式で安全な実行専用接続を作成できません。' );
		}
		$before = $original->get_row( 'SELECT DATABASE() AS database_name, CONNECTION_ID() AS connection_id', ARRAY_A );
		if ( '' !== $original->last_error || ! is_array( $before ) ) { return new \WP_Error( 'marr_run_session_connection', '現在のDB接続を読み取れません。' ); }
		// Retain the existing wpdb subclass, including its SQL safety boundary.
		// No credentials leave this request or enter logs.
		$owned = new $class( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		// WordPress otherwise reconnects and may resend SQL after a lost socket.
		// Change only this action-owned connection, never the original driver.
		$owned->reconnect_retries = 0;
		$after = $owned->get_row( 'SELECT DATABASE() AS database_name, CONNECTION_ID() AS connection_id', ARRAY_A );
		if ( '' !== $owned->last_error || ! is_array( $after ) || (string) $after['connection_id'] === (string) $before['connection_id'] ) {
			// A pooled/shared connection has not been proven ours to close or reset.
			return new \WP_Error( 'marr_run_session_connection', '独立した実行専用DB接続を確認できません。' );
		}
		try {
		$valid = (string) $after['database_name'] === (string) $before['database_name'] && $owned->ready && 0 === (int) $owned->reconnect_retries;
		$owned->set_prefix( $original->base_prefix );
		$owned->set_blog_id( (int) $original->blogid, (int) $original->siteid );
		$owned->field_types = $original->field_types;
		$valid = $valid && $owned->prefix === $original->prefix && $owned->tables( 'all' ) === $original->tables( 'all' ) && $owned->charset === $original->charset && $owned->collate === $original->collate;
		foreach ( array_keys( $original->tables( 'all' ) ) as $table_property ) { $valid = $valid && $owned->$table_property === $original->$table_property; }
		if ( ! $valid ) { $owned->close(); return new \WP_Error( 'marr_run_session_connection', '実行専用接続のDB・テーブル・文字コードが現在のサイトと一致しません。' ); }
		// This newly constructed connection owns no caller data. These statements
		// never run on $original, even if it already has an open transaction.
		foreach ( array( 'ROLLBACK', 'SET SESSION autocommit = 1', 'SET SESSION innodb_lock_wait_timeout = 5', 'SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED' ) as $statement ) {
			if ( false === $owned->query( $statement ) || '' !== $owned->last_error ) { $owned->close(); return new \WP_Error( 'marr_run_session_connection', '実行専用DB接続の安全設定を確認できません。' ); }
		}
		} catch ( \Throwable $failure ) {
			try { $owned->close(); } catch ( \Throwable $close_failure ) { /* Closure unverified; no action ran. */ }
			return new \WP_Error( 'marr_run_session_connection', '実行専用DB接続を準備できないため処理を開始しません。' );
		}
		return array( 'connection'=>$owned, 'connection_id'=>(string) $after['connection_id'], 'database_name'=>(string) $after['database_name'] );
	}

}
