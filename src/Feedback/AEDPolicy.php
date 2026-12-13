<?php
namespace MARR\Rebuild\Feedback;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Product adapter: no user input may extend these fields or metric names. */
final class AEDPolicy {
	const COUNTERS = array( 'analysis_requested','generation_requested','review_requested','import_requested','settings_requested','support_requested','scheduler_error','operation_error' );
	public static function definition() {
		return array( 'product_id'=>'ai-editorial-desk-for-wp', 'metric_set_version'=>'1', 'recipient_id'=>'comdecis-product-improvement', 'consent_revision'=>'1',
			'version_parts'=>array( 3,3 ), 'editions'=>array( 'free','premium' ), 'runtime_fields'=>array( 'wordpress','php' ), 'counters'=>self::COUNTERS );
	}
}
