<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Explicitly reused presentation/domain resources from the reference Admin.
 * Route registration, HTTP validation and authorization live in MARR\Rebuild\Admin.
 */
trait Admin_ImportsSupport_Commands {
	private function command_import_revenue() {
		$file = isset( $_FILES['revenue_csv'] ) && is_array( $_FILES['revenue_csv'] ) ? $_FILES['revenue_csv'] : array();
		$source = isset( $_POST['revenue_source'] ) ? wp_unslash( $_POST['revenue_source'] ) : '';
		$coverage_start = isset( $_POST['coverage_start'] ) ? wp_unslash( $_POST['coverage_start'] ) : '';
		$coverage_end = isset( $_POST['coverage_end'] ) ? wp_unslash( $_POST['coverage_end'] ) : '';
		$result = Revenue_Import::import_uploaded( $file, $source, $coverage_start, $coverage_end );
		$message = '';
		if ( ! is_wp_error( $result ) ) {
			if ( ! empty( $result['duplicate'] ) ) {
				$message = $this->typed_notice( '同じ収益CSVはすでに取り込み済みです。二重計上はしていません（%s・確定¥%s）。', array( $this->ui_count_argument( (int) $result['row_count'], 'row' ), number_format( (float) $result['confirmed_amount'], 0 ) ) );
			} else {
				$message = $this->typed_notice( '%sの収益CSVを取り込みました。取込: %s、確定: %s・確定¥%sです。改善おすすめを更新すると重要記事の保護判断へ反映されます。', array( (string) $result['source'], $this->ui_count_argument( (int) $result['row_count'], 'row' ), $this->ui_count_argument( (int) $result['confirmed_rows'], 'row' ), number_format( (float) $result['confirmed_amount'], 0 ) ), array( 0 ) );
			}
		}
		$this->result_redirect( $result, $message );
	}

	private function command_send_support_diagnostics() {
		$note = isset( $_POST['marr_support_note'] ) ? $_POST['marr_support_note'] : '';
		$screenshots = isset( $_FILES['marr_support_screenshots'] ) ? $_FILES['marr_support_screenshots'] : array();
		$result = Support_Diagnostics::send( $note, $screenshots );
		$_POST['marr_return_view'] = 'advanced';
		$_POST['marr_return_anchor'] = 'marr-support-diagnostics';
		if ( is_wp_error( $result ) ) {
			$this->result_redirect( $result, '' );
		}
		$receipt = (string) ( $result['receipt_id'] ?? '' );
		$duplicate = ! empty( $result['duplicate'] );
		$message = $this->typed_notice( $duplicate ? '同じ内容の診断は既存の受付へまとめました。受付番号: %s' : '診断結果・不具合を開発者へ送信しました。受付番号: %s', array( $receipt ), array(), array( 0 ) );
		$this->result_redirect( $result, $message );
	}

	private function command_check_support_diagnostics() {
		$result = Support_Diagnostics::check_last_status();
		$_POST['marr_return_view'] = 'advanced';
		$_POST['marr_return_anchor'] = 'marr-support-diagnostics';
		if ( is_wp_error( $result ) ) {
			$this->result_redirect( $result, '' );
		}
		$receipt = (string) ( $result['receipt_id'] ?? '' );
		$status = $this->support_status_label( (string) ( $result['status'] ?? '' ) );
		$this->result_redirect( $result, $this->typed_notice( '' !== $receipt ? '受付状況を確認しました。受付番号: %s ／ %s' : '受付状況を確認しました。', '' !== $receipt ? array( $receipt, $status ) : array(), array(), array( 0 ) ) );
	}
}
