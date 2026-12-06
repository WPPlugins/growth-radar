<?php
defined( 'ABSPATH' ) || exit;

class GRWP_CLI {
	/** Syncs now: applies approved changes and sends the page list. */
	public function sync() {
		$res = GRWP_Sync::run();
		if ( is_wp_error( $res ) ) {
			WP_CLI::error( $res->get_error_message() );
		}
		WP_CLI::success( 'Synced.' );
	}

	/** Shows the connection and what this site reports. */
	public function status() {
		WP_CLI::line( wp_json_encode( array( 'connected' => GRWP_Client::connected(), 'project' => get_option( 'grwp_project' ), 'last_sync' => get_option( 'grwp_last_sync' ), 'env' => GRWP_Sync::environment() ), JSON_PRETTY_PRINT ) );
	}
}
WP_CLI::add_command( 'growth-radar', 'GRWP_CLI' );
