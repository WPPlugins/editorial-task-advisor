<?php

namespace MARR;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Explicitly reused presentation/domain resources from the reference Admin.
 * Route registration, HTTP validation and authorization live in MARR\Rebuild\Admin.
 */
trait Admin_Response_Resources {
	private function prepare_context_save_return( $default_view, $default_anchor ) {
		$back_view = isset( $_POST['marr_back_view'] ) ? sanitize_key( wp_unslash( $_POST['marr_back_view'] ) ) : '';
		if ( $this->valid_context_view( $back_view ) && ! in_array( $back_view, array( 'settings', 'connections', 'rules' ), true ) ) {
			$_POST['marr_return_view'] = $back_view;
			if ( isset( $_POST['marr_back_post_id'] ) ) { $_POST['marr_return_post_id'] = absint( $_POST['marr_back_post_id'] ); }
			if ( isset( $_POST['marr_back_draft_id'] ) ) { $_POST['marr_return_draft_id'] = absint( $_POST['marr_back_draft_id'] ); }
			if ( isset( $_POST['marr_back_setup_step'] ) ) { $_POST['marr_return_setup_step'] = absint( $_POST['marr_back_setup_step'] ); }
			unset( $_POST['marr_return_anchor'] );
			return;
		}
		$_POST['marr_return_view'] = sanitize_key( (string) $default_view );
		$_POST['marr_return_anchor'] = sanitize_html_class( (string) $default_anchor );
	}

	private function result_redirect( $result, $success ) {
		if ( is_wp_error( $result ) ) {
			$code = sanitize_key( (string) $result->get_error_code() );
			$error_data = $result->get_error_data();
			$error_run_id = is_array( $error_data ) ? max( 0, (int) ( $error_data['run_id'] ?? 0 ) ) : 0;
			$guide = $this->run_error_guidance( $code, $result->get_error_message(), $error_run_id );
			$this->redirect( (string) $guide['what'], 'error', array(
				'code' => $code,
				'error_source' => (string) $result->get_error_message(),
				'error_run_id' => $error_run_id,
				'impact' => (string) $guide['impact'],
				'guide_next' => (string) $guide['next'],
				'guide_url' => (string) $guide['url'],
				'guide_label' => (string) $guide['label'],
			) );
		}
		if ( is_array( $success ) && isset( $success['template'], $success['values'], $success['user_indices'] ) ) {
			$this->redirect( '', 'success', array( 'typed_notice' => $success ) );
		}
		$this->redirect( $success );
	}

	private function redirect( $text, $type = 'success', array $extra = array() ) {
		$typed = is_array( $text ) && isset( $text['template'], $text['values'], $text['user_indices'] ) ? $text : null;
		$message = array( 'text' => $typed ? '' : Admin_UI_Localization::canonical_source( wp_strip_all_tags( $text ) ), 'type' => $type, 'locale_notice_schema' => 2 );
		if ( $typed ) { $message['typed_notice'] = $typed; }
		if ( isset( $extra['typed_notice'] ) && is_array( $extra['typed_notice'] ) ) { $message['typed_notice'] = $extra['typed_notice']; }
		if ( isset( $extra['error_source'] ) ) { $message['error_source'] = (string) $extra['error_source']; $message['error_run_id'] = max( 0, (int) ( $extra['error_run_id'] ?? 0 ) ); }
		foreach ( array( 'code', 'impact', 'guide_next', 'guide_url', 'guide_label' ) as $key ) {
			if ( isset( $extra[ $key ] ) && '' !== (string) $extra[ $key ] ) { $message[ $key ] = in_array( $key, array( 'impact', 'guide_next', 'guide_label' ), true ) ? Admin_UI_Localization::canonical_source( (string) $extra[ $key ] ) : (string) $extra[ $key ]; }
		}
		set_transient( 'marr_admin_message_' . get_current_user_id(), $message, 5 * MINUTE_IN_SECONDS );
		$url = admin_url( 'admin.php?page=' . self::PAGE );
		$return_view = isset( $_POST['marr_return_view'] ) ? sanitize_key( wp_unslash( $_POST['marr_return_view'] ) ) : '';
		if ( in_array( $return_view, array( 'dashboard', 'update', 'prepare', 'new', 'working', 'review', 'compare', 'insights', 'published', 'guide', 'faq', 'plans', 'legal', 'swell', 'setup', 'settings', 'connections', 'rules', 'help', 'logs', 'advanced' ), true ) ) {
			$url = add_query_arg( 'marr_view', $return_view, $url );
		}
		if ( 'update' === $return_view ) {
			$return_post_id = isset( $_POST['marr_return_post_id'] ) ? absint( $_POST['marr_return_post_id'] ) : 0;
			if ( $return_post_id > 0 ) { $url = add_query_arg( 'marr_post_id', $return_post_id, $url ); }
		}
		if ( 'prepare' === $return_view ) {
			$return_post_id = isset( $_POST['marr_return_post_id'] ) ? absint( $_POST['marr_return_post_id'] ) : 0;
			if ( $return_post_id > 0 ) { $url = add_query_arg( 'post_id', $return_post_id, $url ); }
		}
		if ( 'published' === $return_view ) {
			$return_post_id = isset( $_POST['marr_return_post_id'] ) ? absint( $_POST['marr_return_post_id'] ) : 0;
			if ( $return_post_id > 0 ) { $url = add_query_arg( 'marr_post_id', $return_post_id, $url ); }
		}
		if ( 'setup' === $return_view ) {
			$return_step = isset( $_POST['marr_return_setup_step'] ) ? absint( $_POST['marr_return_setup_step'] ) : 0;
			if ( $return_step >= 1 && $return_step <= 6 ) { $url = add_query_arg( 'marr_setup_step', $return_step, $url ); }
		}
		if ( 'compare' === $return_view ) {
			$return_draft_id = isset( $_POST['marr_return_draft_id'] ) ? absint( $_POST['marr_return_draft_id'] ) : 0;
			if ( $return_draft_id > 0 ) { $url = add_query_arg( 'marr_draft_id', $return_draft_id, $url ); }
		}
		if ( 'settings' === $return_view ) {
			$back_view = isset( $_POST['marr_back_view'] ) ? sanitize_key( wp_unslash( $_POST['marr_back_view'] ) ) : '';
			if ( $this->valid_context_view( $back_view ) && 'settings' !== $back_view ) {
				$url = add_query_arg( 'marr_back_view', $back_view, $url );
				$back_post_id = isset( $_POST['marr_back_post_id'] ) ? absint( $_POST['marr_back_post_id'] ) : 0;
				$back_draft_id = isset( $_POST['marr_back_draft_id'] ) ? absint( $_POST['marr_back_draft_id'] ) : 0;
				$back_setup_step = isset( $_POST['marr_back_setup_step'] ) ? absint( $_POST['marr_back_setup_step'] ) : 0;
				if ( $back_post_id > 0 ) { $url = add_query_arg( 'marr_back_post_id', $back_post_id, $url ); }
				if ( $back_draft_id > 0 ) { $url = add_query_arg( 'marr_back_draft_id', $back_draft_id, $url ); }
				if ( $back_setup_step >= 1 && $back_setup_step <= 6 ) { $url = add_query_arg( 'marr_back_setup_step', $back_setup_step, $url ); }
			}
			$return_section = isset( $_POST['marr_return_settings_section'] ) ? sanitize_key( wp_unslash( $_POST['marr_return_settings_section'] ) ) : '';
			if ( in_array( $return_section, array( 'basic', 'ai', 'google', 'editorial', 'cost', 'automation' ), true ) ) {
				$url = add_query_arg( 'marr_settings_section', $return_section, $url );
			}
		}
		$return_anchor = isset( $_POST['marr_return_anchor'] ) && is_string( $_POST['marr_return_anchor'] ) ? sanitize_html_class( ltrim( wp_unslash( $_POST['marr_return_anchor'] ), '#' ) ) : '';
		if ( $return_anchor !== '' ) { $url .= '#' . $return_anchor; }
		wp_safe_redirect( $url );
		exit;
	}
}
