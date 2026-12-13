<?php

namespace MARR\Contracts;

if ( ! defined( 'ABSPATH' ) ) { exit; }

interface Affiliate_Provider_Adapter {
	public function id();
	public function capabilities();
	public function discover( array $context );
	public function preview( array $context );
	public function execute( array $human_approved_plan );
}

interface Manual_Affiliate_Provider extends Affiliate_Provider_Adapter {
	public function validate_manual_offer( array $offer );
}

interface SNS_Connector {
	public function id();
	public function detect( array $context );
	public function prepare( array $article_artifact, array $context );
	public function share( array $human_approved_post );
	public function direct_post( array $human_approved_post );
}

interface Importer_Adapter {
	public function id();
	public function discover( array $context );
	public function preview( array $context );
	public function validate_test_import( array $plan );
	public function execute( array $human_approved_plan );
	public function rollback( array $existing_import );
}

interface Published_Article_Health_Provider {
	public function id();
	public function discover( array $article_artifact );
	public function explain( array $health_snapshot );
	public function repair_preview( array $health_snapshot );
	public function repair_execute( array $human_approved_plan );
}

interface External_Connection_Provider {
	public function id();
	public function status();
	public function safe_configuration_summary();
}
