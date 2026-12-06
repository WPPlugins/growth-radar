<?php
defined( 'ABSPATH' ) || exit;

class GRWP_Client {
	public static function connected() {
		return (bool) get_option( 'grwp_token' );
	}

	/**
	 * @return array|WP_Error Decoded JSON body.
	 */
	public static function request( $method, $path, $body = null, $timeout = 15 ) {
		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => array(
				'Authorization' => 'Bearer ' . get_option( 'grwp_token', '' ),
				'Content-Type'  => 'application/json',
				'User-Agent'    => 'GrowthRadarWP/' . GRWP_VERSION,
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$res = wp_remote_request( GRWP_API_BASE . $path, $args );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$json = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 401 === $code ) {
			return new WP_Error( 'grwp_unauthorized', __( 'Growth Radar no longer accepts this connection. Connect the site again.', 'growth-radar' ) );
		}
		if ( $code < 200 || $code >= 300 || ! is_array( $json ) ) {
			$msg = is_array( $json ) && ! empty( $json['error'] ) ? (string) $json['error'] : sprintf( 'HTTP %d', $code );
			return new WP_Error( 'grwp_http', $msg );
		}
		return $json;
	}

	public static function forget() {
		foreach ( array( 'grwp_token', 'grwp_push_secret', 'grwp_manifest', 'grwp_project', 'grwp_cursor', 'grwp_cycle' ) as $option ) {
			delete_option( $option );
		}
		delete_transient( 'grwp_summary' );
		delete_transient( 'grwp_summary_failed' );
	}
}
