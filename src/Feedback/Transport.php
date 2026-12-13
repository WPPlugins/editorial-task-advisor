<?php
namespace MARR\Rebuild\Feedback;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** A future receiver must supply a separate purpose-bound client and consent. */
interface Transport {
	public function configured();
	public function send( array $report );
	public function erase( $purpose_id );
}

/** There is deliberately no HTTP endpoint or support/Freemius credential here. */
final class UnconfiguredTransport implements Transport {
	public function configured() { return false; }
	public function send( array $report ) { return self::unavailable(); }
	public function erase( $purpose_id ) { return self::unavailable(); }
	private static function unavailable() {
		return new \WP_Error( 'marr_feedback_transport_unconfigured', '改善用集計の共有先は未接続です。外部送信は行っていません。' );
	}
}
