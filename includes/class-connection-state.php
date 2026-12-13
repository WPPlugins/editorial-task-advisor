<?php
namespace MARR;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Canonical user-facing state vocabulary for connected services and data sources. */
final class Connection_State {
    const VERSION = 'connection-state-v2';
    const ACTIVE = 'active';
    const CONNECTED_INACTIVE = 'connected_inactive';
    const NOT_CONNECTED = 'not_connected';
    const OFF = 'off';
    const ATTENTION = 'attention';
    const PREPARING = 'preparing';
    const ERROR = 'error';
    const UNSUPPORTED = 'unsupported';

    public static function label( $state ) {
        $labels = array(
            self::ACTIVE => __( '利用中', 'editorial-task-advisor' ),
            self::CONNECTED_INACTIVE => __( '接続済み・現在は未使用', 'editorial-task-advisor' ),
            self::NOT_CONNECTED => __( '未接続', 'editorial-task-advisor' ),
            self::OFF => 'OFF',
            self::ATTENTION => __( '要確認', 'editorial-task-advisor' ),
            self::PREPARING => __( '準備中', 'editorial-task-advisor' ),
            self::ERROR => __( '接続エラー', 'editorial-task-advisor' ),
            self::UNSUPPORTED => __( '現在の環境では未対応', 'editorial-task-advisor' ),
        );
        return isset( $labels[ $state ] ) ? $labels[ $state ] : __( '要確認', 'editorial-task-advisor' );
    }

    public static function tone( $state ) {
        if ( self::ACTIVE === $state ) { return 'is-ready'; }
        if ( in_array( $state, array( self::NOT_CONNECTED, self::OFF, self::CONNECTED_INACTIVE, self::PREPARING, self::UNSUPPORTED ), true ) ) { return 'is-pending'; }
        return 'is-warning';
    }
}
