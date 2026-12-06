<?php
defined( 'ABSPATH' ) || exit;

class GRWP_Sync {
	const HOOK           = 'grwp_sync';
	const PUBLISH_HOOK   = 'grwp_flush_published';
	const INVENTORY_HOOK = 'grwp_push_inventory';
	const LOCK           = 'grwp_sync_lock';
	const LOCK_SECONDS   = 300;
	const LLMS_OPTION    = 'grwp_llms_txt';
	const UNDO_OPTION    = 'grwp_undo';
	const BATCH          = 100;
	const NEXT_BATCH_IN  = 120;
	const ADMIN_TIMEOUT  = 8;
	const POST_FIELDS    = array( 'title', 'description', 'canonical', 'noindex', 'focus_keyword' );

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( self::PUBLISH_HOOK, array( __CLASS__, 'flush_published' ) );
		add_action( self::INVENTORY_HOOK, array( __CLASS__, 'inventory_event' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'on_status' ), 10, 3 );
		if ( GRWP_Client::connected() && ! wp_next_scheduled( self::HOOK ) ) {
			self::schedule();
		}
		$fields = (array) get_option( 'grwp_site_fields', array() );
		if ( isset( $fields['llms_txt'] ) ) {
			update_option( self::LLMS_OPTION, $fields['llms_txt'], false );
			unset( $fields['llms_txt'] );
			update_option( 'grwp_site_fields', $fields, true );
		}
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, 'hourly', self::HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::PUBLISH_HOOK );
		wp_clear_scheduled_hook( self::INVENTORY_HOOK );
	}

	/** add_option upserts, so two racing requests would both believe they hold the lock. */
	private static function lock() {
		global $wpdb;
		$now = time();
		if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK, $now ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return true;
		}
		$held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $now - (int) $held < self::LOCK_SECONDS ) {
			return false;
		}
		return (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $now, self::LOCK, $held ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private static function unlock() {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::LOCK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private static function not_connected() {
		return new WP_Error( 'grwp_not_connected', __( 'This site is not connected yet.', 'growth-radar' ) );
	}

	private static function record_sync( $result ) {
		update_option( 'grwp_last_sync', array( 'at' => time(), 'error' => is_wp_error( $result ) ? $result->get_error_message() : '' ), false );
	}

	/**
	 * The scheduled sync: changes first, then one batch of pages.
	 *
	 * @return true|WP_Error
	 */
	public static function run() {
		if ( ! GRWP_Client::connected() ) {
			return self::not_connected();
		}
		if ( ! self::lock() ) {
			wp_schedule_single_event( time() + 30, self::HOOK );
			return true;
		}
		try {
			$done = self::work( 15 );
			if ( is_wp_error( $done ) ) {
				self::record_sync( $done );
				return $done;
			}
			self::record_sync( self::push_inventory() );
			return true;
		} finally {
			self::unlock();
		}
	}

	/**
	 * For a person waiting on a wp-admin screen: an approval lands now, and the slower page list follows
	 * in the background.
	 *
	 * @return true|WP_Error
	 */
	public static function apply_now() {
		if ( ! GRWP_Client::connected() ) {
			return self::not_connected();
		}
		if ( ! self::lock() ) {
			wp_schedule_single_event( time() + 30, self::HOOK );
			return true;
		}
		try {
			$done = self::work( self::ADMIN_TIMEOUT );
			self::record_sync( $done );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
		} finally {
			self::unlock();
		}
		wp_schedule_single_event( time(), self::INVENTORY_HOOK );
		spawn_cron();
		return true;
	}

	public static function inventory_event() {
		if ( ! GRWP_Client::connected() ) {
			return;
		}
		if ( ! self::lock() ) {
			wp_schedule_single_event( time() + 30, self::INVENTORY_HOOK );
			return;
		}
		try {
			self::record_sync( self::push_inventory() );
		} finally {
			self::unlock();
		}
	}

	/** @return true|WP_Error */
	private static function work( $timeout ) {
		$manifest = GRWP_Client::request( 'GET', '/api/wp/manifest', null, $timeout );
		if ( is_wp_error( $manifest ) ) {
			return $manifest;
		}
		$clean  = self::clean_manifest( $manifest );
		$before = (array) get_option( 'grwp_manifest', array() );
		update_option( 'grwp_manifest', $clean, true );
		// A cached home page would hide a new ownership tag from the check that reads it.
		if ( ( $before['verification'] ?? null ) !== $clean['verification'] ) {
			GRWP_Seo::purge_caches();
		}

		$results = array();
		foreach ( (array) ( $manifest['changes'] ?? array() ) as $change ) {
			$results[] = self::apply( (array) $change );
		}
		delete_transient( 'grwp_summary' );
		if ( ! $results ) {
			return true;
		}
		$ack = GRWP_Client::request( 'POST', '/api/wp/ack', array( 'results' => $results ), $timeout );
		if ( is_wp_error( $ack ) ) {
			return $ack;
		}
		$kept = (array) get_option( self::UNDO_OPTION, array() );
		foreach ( $results as $row ) {
			unset( $kept[ $row['id'] ] );
		}
		update_option( self::UNDO_OPTION, $kept, false );
		return true;
	}

	/** On a retry the live value is the one we wrote, so the value from before our first try is the undo value. */
	private static function first_previous( $id, $current ) {
		$kept = (array) get_option( self::UNDO_OPTION, array() );
		if ( array_key_exists( $id, $kept ) ) {
			return (string) $kept[ $id ];
		}
		$kept[ $id ] = (string) $current;
		update_option( self::UNDO_OPTION, $kept, false );
		return (string) $current;
	}

	/** llms.txt can reach 200 KB and is read on one URL, so it stays out of what loads on every page. */
	private static function site_field( $field ) {
		if ( 'llms_txt' === $field ) {
			return get_option( self::LLMS_OPTION, null );
		}
		$fields = (array) get_option( 'grwp_site_fields', array() );
		return $fields[ $field ] ?? null;
	}

	private static function save_site_field( $field, $value ) {
		if ( 'llms_txt' === $field ) {
			if ( null === $value ) {
				delete_option( self::LLMS_OPTION );
			} else {
				update_option( self::LLMS_OPTION, $value, false );
			}
		} else {
			$fields = (array) get_option( 'grwp_site_fields', array() );
			if ( null === $value ) {
				unset( $fields[ $field ] );
			} else {
				$fields[ $field ] = $value;
			}
			update_option( 'grwp_site_fields', $fields, true );
		}
		GRWP_Seo::purge_caches();
	}

	/** Growth Radar sends data, never markup: anything outside these shapes is dropped here. */
	public static function clean_manifest( array $m ) {
		$clean = array(
			'tracker_key'  => '',
			'verification' => array(),
			'indexnow_key' => '',
			'crawlers'     => array(),
			'paused'       => ! empty( $m['paused'] ),
		);
		if ( isset( $m['tracker_key'] ) && preg_match( '/^grw_[A-Za-z0-9_]{8,128}$/', (string) $m['tracker_key'] ) ) {
			$clean['tracker_key'] = (string) $m['tracker_key'];
		}
		if ( isset( $m['indexnow_key'] ) && preg_match( '/^[A-Za-z0-9-]{8,128}$/', (string) $m['indexnow_key'] ) ) {
			$clean['indexnow_key'] = (string) $m['indexnow_key'];
		}
		foreach ( (array) ( $m['verification'] ?? array() ) as $tag ) {
			$name    = is_array( $tag ) ? (string) ( $tag['name'] ?? '' ) : '';
			$content = is_array( $tag ) ? (string) ( $tag['content'] ?? '' ) : '';
			if ( in_array( $name, array( 'growth-radar-verification', 'google-site-verification', 'msvalidate.01' ), true ) && preg_match( '/^[A-Za-z0-9_.:=-]{1,200}$/', $content ) ) {
				$clean['verification'][] = array( 'name' => $name, 'content' => $content );
			}
		}
		foreach ( (array) ( $m['crawlers'] ?? array() ) as $ua ) {
			if ( is_string( $ua ) && preg_match( '/^[A-Za-z0-9._ -]{2,60}$/', $ua ) ) {
				$clean['crawlers'][] = $ua;
			}
		}
		if ( isset( $m['project'] ) && is_array( $m['project'] ) ) {
			update_option( 'grwp_project', array_map( 'sanitize_text_field', array_filter( $m['project'], 'is_string' ) ), false );
		}
		return $clean;
	}

	/** @return array One acknowledgement row. */
	public static function apply( array $change ) {
		$id     = (int) ( $change['id'] ?? 0 );
		$target = (string) ( $change['target'] ?? '' );
		$field  = (string) ( $change['field'] ?? '' );
		$action = (string) ( $change['action'] ?? 'apply' );
		$wp_id  = (int) ( $change['wp_id'] ?? 0 );
		$raw    = $change['value'] ?? '';
		$value  = '' === $raw && 'revert' === $action ? '' : self::clean_value( $target, $field, $raw );
		if ( is_wp_error( $value ) ) {
			return array( 'id' => $id, 'status' => 'failed', 'error' => $value->get_error_message() );
		}

		if ( 'revert' === $action ) {
			return self::revert( $id, $target, $wp_id, $field, $value, (string) ( $change['previous'] ?? '' ) );
		}

		if ( 'post' === $target ) {
			$post = get_post( $wp_id );
			if ( ! $post || 'publish' !== $post->post_status ) {
				return array( 'id' => $id, 'status' => 'failed', 'error' => 'That page no longer exists or is not published.' );
			}
			$previous = self::first_previous( $id, GRWP_Seo::get( $wp_id, $field ) );
			GRWP_Seo::set( $wp_id, $field, $value );
			return array( 'id' => $id, 'status' => 'applied', 'previous' => $previous, 'url' => get_permalink( $wp_id ) );
		}
		if ( 'home' === $target ) {
			$previous = self::first_previous( $id, GRWP_Seo::get_home( $field ) );
			GRWP_Seo::set_home( $field, $value );
			return array( 'id' => $id, 'status' => 'applied', 'previous' => $previous, 'url' => home_url( '/' ) );
		}
		$current  = self::site_field( $field );
		$previous = self::first_previous( $id, null === $current ? '' : wp_json_encode( $current, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		self::save_site_field( $field, $value );
		return array( 'id' => $id, 'status' => 'applied', 'previous' => $previous, 'url' => home_url( '/' ) );
	}

	/**
	 * What the owner had may be longer or looser than anything we would write, so only markup is held back.
	 * The value came back through Growth Radar, and a title reaches the page unescaped.
	 */
	private static function restorable( $field, $previous ) {
		if ( 'canonical' === $field ) {
			return esc_url_raw( $previous );
		}
		return false === strpos( $previous, '<' ) ? $previous : wp_strip_all_tags( $previous );
	}

	/** Undoes a change only while the live value is still the one we wrote: an owner's later edit wins. */
	private static function revert( $id, $target, $wp_id, $field, $value, $previous ) {
		if ( 'post' === $target ) {
			if ( GRWP_Seo::get( $wp_id, $field ) !== (string) $value ) {
				return array( 'id' => $id, 'status' => 'superseded' );
			}
			GRWP_Seo::set( $wp_id, $field, self::restorable( $field, $previous ) );
			return array( 'id' => $id, 'status' => 'reverted' );
		}
		if ( 'home' === $target ) {
			if ( GRWP_Seo::get_home( $field ) !== (string) $value ) {
				return array( 'id' => $id, 'status' => 'superseded' );
			}
			GRWP_Seo::set_home( $field, self::restorable( $field, $previous ) );
			return array( 'id' => $id, 'status' => 'reverted' );
		}
		$restored = '' === $previous ? new WP_Error( 'grwp_empty', '' ) : self::clean_value( 'site', $field, json_decode( $previous, true ) );
		self::save_site_field( $field, is_wp_error( $restored ) ? null : $restored );
		return array( 'id' => $id, 'status' => 'reverted' );
	}

	/** @return mixed|WP_Error The value safe to store, or why it was refused. */
	public static function clean_value( $target, $field, $value ) {
		if ( 'post' === $target || 'home' === $target ) {
			$allowed = 'home' === $target ? array( 'title', 'description' ) : self::POST_FIELDS;
			if ( ! in_array( $field, $allowed, true ) ) {
				return new WP_Error( 'grwp_field', 'This plugin version does not accept that field.' );
			}
			if ( ! is_string( $value ) ) {
				return new WP_Error( 'grwp_value', 'Expected text.' );
			}
			switch ( $field ) {
				case 'canonical':
					$url = esc_url_raw( $value );
					if ( wp_parse_url( $url, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
						return new WP_Error( 'grwp_value', 'A canonical must stay on this site.' );
					}
					return $url;
				case 'noindex':
					return '1' === $value ? '1' : '';
				default:
					return mb_substr( sanitize_text_field( $value ), 0, 300 );
			}
		}
		if ( 'site' !== $target ) {
			return new WP_Error( 'grwp_target', 'Unknown target.' );
		}
		switch ( $field ) {
			case 'llms_txt':
				if ( ! is_string( $value ) || strlen( $value ) > 200000 ) {
					return new WP_Error( 'grwp_value', 'Expected text under 200 KB.' );
				}
				return wp_check_invalid_utf8( $value );
			case 'schema':
				$decoded = is_string( $value ) ? json_decode( $value, true ) : $value;
				if ( ! is_array( $decoded ) || empty( $decoded['@type'] ) ) {
					return new WP_Error( 'grwp_value', 'Expected a JSON-LD object.' );
				}
				return $decoded;
			case 'ai_allow':
				$tokens = is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : array();
				return array_values( array_filter( $tokens, static function ( $t ) {
					return (bool) preg_match( '/^[A-Za-z0-9._-]{2,60}$/', $t );
				} ) );
			default:
				return new WP_Error( 'grwp_field', 'This plugin version does not accept that field.' );
		}
	}

	public static function environment() {
		global $wp_version;
		return array(
			'home_url'        => home_url( '/' ),
			'wp_version'      => $wp_version,
			'php_version'     => PHP_VERSION,
			'plugin_version'  => GRWP_VERSION,
			'seo_plugin'      => GRWP_Seo::plugin(),
			'seo_head_owned'  => GRWP_Seo::head_is_owned(),
			'tracking'        => (bool) wp_parse_args( (array) get_option( 'grwp_settings', array() ), array( 'tracking' => true ) )['tracking'],
			'theme'           => wp_get_theme()->get( 'Name' ),
			'woocommerce'     => class_exists( 'WooCommerce' ),
			'site_name'       => get_bloginfo( 'name' ),
			'site_tagline'    => get_bloginfo( 'description' ),
			'language'        => get_bloginfo( 'language' ),
			'search_hidden'   => '0' === (string) get_option( 'blog_public' ),
			'robots_file'     => file_exists( ABSPATH . 'robots.txt' ),
			'llms_owner'      => GRWP_Seo::llms_owner(),
			'static_home'     => 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0,
		);
	}

	private static function post_row( WP_Post $post ) {
		$content = wp_strip_all_tags( strip_shortcodes( $post->post_content ) );
		$effect  = GRWP_Seo::effective( $post->ID );
		$row     = array(
			'wp_id'          => $post->ID,
			'type'           => $post->post_type,
			'url'            => get_permalink( $post ),
			'title'          => get_the_title( $post ),
			'seo_title'      => GRWP_Seo::get( $post->ID, 'title' ),
			'seo_description' => GRWP_Seo::get( $post->ID, 'description' ),
			'focus_keyword'  => GRWP_Seo::get( $post->ID, 'focus_keyword' ),
			'effective_title' => $effect['title'],
			'effective_description' => $effect['description'],
			'plugin_score'   => GRWP_Seo::score( $post->ID ),
			'noindex'        => '1' === GRWP_Seo::get( $post->ID, 'noindex' ),
			'modified_at'    => get_post_modified_time( 'c', true, $post ),
			'word_count'     => str_word_count( $content ),
			'excerpt'        => mb_substr( trim( preg_replace( '/\s+/', ' ', $content ) ), 0, 1200 ),
		);
		return $row;
	}

	/**
	 * One batch at a time, by id rather than offset so a post published or trashed mid-crawl cannot make
	 * a live page look gone. A cycle id marks one full pass, which is what lets Growth Radar drop pages
	 * the pass did not see.
	 *
	 * @return array|WP_Error
	 */
	private static function push_inventory() {
		global $wpdb;
		$cursor = (int) get_option( 'grwp_cursor', 0 );
		$cycle  = (string) get_option( 'grwp_cycle', '' );
		if ( '' === $cycle ) {
			$cursor = 0;
			$cycle  = wp_generate_password( 16, false );
			update_option( 'grwp_cycle', $cycle, false );
		}
		$types = array_values( array_diff( array_values( get_post_types( array( 'public' => true ) ) ), array( 'attachment' ) ) );
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ($in) AND post_status = 'publish' AND post_password = '' AND ID > %d ORDER BY ID ASC LIMIT %d", array_merge( $types, array( $cursor, self::BATCH ) ) ) );
		if ( '' !== $wpdb->last_error ) {
			return new WP_Error( 'grwp_db', $wpdb->last_error );
		}
		$pages = array();
		foreach ( $ids as $id ) {
			$pages[] = self::post_row( get_post( (int) $id ) );
		}
		$env = self::environment();
		if ( 0 === $cursor && ! $env['static_home'] ) {
			$pages[] = array(
				'wp_id'           => 0,
				'type'            => 'home',
				'url'             => home_url( '/' ),
				'title'           => get_bloginfo( 'name' ),
				'seo_title'       => GRWP_Seo::get_home( 'title' ),
				'seo_description' => GRWP_Seo::get_home( 'description' ),
				'excerpt'         => get_bloginfo( 'description' ),
			);
		}
		$done = count( $ids ) < self::BATCH;
		$res  = GRWP_Client::request( 'POST', '/api/wp/inventory', array( 'env' => $env, 'pages' => $pages, 'done' => $done, 'first' => 0 === $cursor, 'cycle' => $cycle ), 30 );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( $done ) {
			delete_option( 'grwp_cursor' );
			delete_option( 'grwp_cycle' );
		} else {
			update_option( 'grwp_cursor', (int) end( $ids ), false );
			wp_schedule_single_event( time() + self::NEXT_BATCH_IN, self::INVENTORY_HOOK );
		}
		if ( ! empty( $res['refused'] ) ) {
			return new WP_Error( 'grwp_refused', __( 'Growth Radar could not accept some pages because their address is not on this site.', 'growth-radar' ) );
		}
		return $res;
	}

	public static function on_status( $new_status, $old_status, $post ) {
		if ( 'publish' !== $new_status || ! GRWP_Client::connected() || wp_is_post_revision( $post ) ) {
			return;
		}
		$type = get_post_type_object( $post->post_type );
		if ( ! $type || ! $type->public || 'attachment' === $post->post_type ) {
			return;
		}
		$queue   = (array) get_option( 'grwp_publish_queue', array() );
		$queue[] = (int) $post->ID;
		update_option( 'grwp_publish_queue', array_slice( array_values( array_unique( $queue ) ), -100 ), false );
		if ( ! wp_next_scheduled( self::PUBLISH_HOOK ) ) {
			wp_schedule_single_event( time() + 60, self::PUBLISH_HOOK );
		}
	}

	public static function flush_published() {
		$queue = (array) get_option( 'grwp_publish_queue', array() );
		delete_option( 'grwp_publish_queue' );
		$urls = array();
		foreach ( $queue as $id ) {
			if ( 'publish' === get_post_status( $id ) && '1' !== GRWP_Seo::get( $id, 'noindex' ) ) {
				$urls[] = get_permalink( $id );
			}
		}
		if ( $urls ) {
			GRWP_Client::request( 'POST', '/api/wp/published', array( 'urls' => $urls ) );
		}
	}
}
