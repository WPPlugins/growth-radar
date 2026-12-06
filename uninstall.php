<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
$grwp_token = (string) get_option( 'grwp_token', '' );
if ( '' !== $grwp_token ) {
	// The plugin is not loaded here, and a token left live would keep working after the site let it go.
	wp_remote_post(
		( defined( 'GRWP_API_BASE' ) ? GRWP_API_BASE : 'https://growthradar.app' ) . '/api/wp/disconnect',
		array(
			'timeout' => 3,
			'headers' => array(
				'Authorization' => 'Bearer ' . $grwp_token,
				'Content-Type'  => 'application/json',
			),
			'body'    => '{}',
		)
	);
}
foreach ( array( 'grwp_token', 'grwp_push_secret', 'grwp_manifest', 'grwp_site_fields', 'grwp_last_sync', 'grwp_cursor', 'grwp_cycle', 'grwp_settings', 'grwp_project', 'grwp_publish_queue', 'grwp_home_prev', 'grwp_llms_txt', 'grwp_undo', 'grwp_sync_lock' ) as $grwp_option ) {
	delete_option( $grwp_option );
}
// Values written into Yoast SEO or Rank Math stay: they are the owner's SEO data now.
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_grwp\\_%'" );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_grwp\\_%' OR option_name LIKE '\\_transient\\_timeout\\_grwp\\_%'" );
