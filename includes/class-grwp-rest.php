<?php
defined( 'ABSPATH' ) || exit;

class GRWP_Rest {
	const NS             = 'growth-radar/v1';
	const SUMMARY_TIMEOUT = 4;

	public static function routes() {
		register_rest_route(
			self::NS,
			'/nudge',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'nudge' ),
				'permission_callback' => array( __CLASS__, 'signed' ),
			)
		);
		register_rest_route(
			self::NS,
			'/post/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'post_panel' ),
				'permission_callback' => array( __CLASS__, 'can_edit' ),
			)
		);
		register_rest_route(
			self::NS,
			'/decide',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'decide' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
	}

	public static function can_edit( WP_REST_Request $req ) {
		return current_user_can( 'edit_post', (int) $req['id'] );
	}

	public static function can_manage() {
		return current_user_can( 'manage_options' );
	}

	/** Growth Radar may only ask this site to sync sooner; the body carries nothing it acts on. */
	public static function signed( WP_REST_Request $req ) {
		$secret = (string) get_option( 'grwp_push_secret', '' );
		$stamp  = (string) $req->get_header( 'x_gr_timestamp' );
		$given  = (string) $req->get_header( 'x_gr_signature' );
		if ( '' === $secret || '' === $given || ! ctype_digit( $stamp ) || abs( time() - (int) $stamp ) > 300 ) {
			return false;
		}
		return hash_equals( hash_hmac( 'sha256', $stamp, $secret ), $given );
	}

	public static function nudge() {
		wp_schedule_single_event( time(), GRWP_Sync::HOOK );
		spawn_cron();
		return new WP_REST_Response( array( 'ok' => true ), 202 );
	}

	/** Rendered inside wp-admin screens, so an unreachable API is remembered rather than waited on again. */
	public static function summary( $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( 'grwp_summary' );
			if ( is_array( $cached ) ) {
				return $cached;
			}
			$failed = get_transient( 'grwp_summary_failed' );
			if ( is_array( $failed ) ) {
				return new WP_Error( $failed['code'], $failed['message'] );
			}
		}
		$res = GRWP_Client::request( 'GET', '/api/wp/summary', null, self::SUMMARY_TIMEOUT );
		if ( is_wp_error( $res ) ) {
			set_transient( 'grwp_summary_failed', array( 'code' => $res->get_error_code(), 'message' => $res->get_error_message() ), 5 * MINUTE_IN_SECONDS );
			return $res;
		}
		delete_transient( 'grwp_summary_failed' );
		set_transient( 'grwp_summary', $res, 5 * MINUTE_IN_SECONDS );
		return $res;
	}

	public static function post_panel( WP_REST_Request $req ) {
		$id      = (int) $req['id'];
		$summary = GRWP_Client::connected() ? self::summary() : array();
		$changes = array();
		if ( is_array( $summary ) ) {
			foreach ( (array) ( $summary['changes'] ?? array() ) as $c ) {
				if ( 'post' === ( $c['target'] ?? '' ) && (int) ( $c['wp_id'] ?? 0 ) === $id && in_array( $c['status'] ?? '', array( 'proposed', 'applied', 'approved' ), true ) ) {
					$changes[] = $c;
				}
			}
		}
		return array(
			'connected' => GRWP_Client::connected(),
			'canManage' => current_user_can( 'manage_options' ),
			'seoPlugin' => GRWP_Seo::plugin(),
			'changes'   => $changes,
		);
	}

	public static function decide( WP_REST_Request $req ) {
		$action = (string) $req->get_param( 'action' );
		$id     = (int) $req->get_param( 'id' );
		if ( ! in_array( $action, array( 'approve', 'reject', 'revert' ), true ) ) {
			return new WP_Error( 'grwp_action', 'Unknown action.', array( 'status' => 400 ) );
		}
		$res = GRWP_Client::request( 'POST', '/api/wp/decide', array( 'id' => $id, 'action' => $action ), GRWP_Sync::ADMIN_TIMEOUT );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'grwp_failed', $res->get_error_message(), array( 'status' => 502 ) );
		}
		delete_transient( 'grwp_summary' );
		GRWP_Sync::apply_now();
		return array( 'ok' => true );
	}
}
