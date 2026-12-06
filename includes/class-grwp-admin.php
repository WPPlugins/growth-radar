<?php
defined( 'ABSPATH' ) || exit;

class GRWP_Admin {
	const SLUG = 'growth-radar';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'finish_connect' ) );
		add_action( 'admin_post_grwp_connect', array( __CLASS__, 'start_connect' ) );
		add_action( 'admin_post_grwp_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( 'admin_post_grwp_sync', array( __CLASS__, 'sync_now' ) );
		add_action( 'admin_post_grwp_decide', array( __CLASS__, 'decide' ) );
		add_action( 'admin_post_grwp_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'editor_assets' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'dashboard_widget' ) );
		add_filter( 'site_status_tests', array( __CLASS__, 'site_health' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( GRWP_FILE ), array( __CLASS__, 'action_links' ) );
		foreach ( array( 'post', 'page' ) as $type ) {
			add_filter( "manage_{$type}_posts_columns", array( __CLASS__, 'column' ) );
			add_action( "manage_{$type}_posts_custom_column", array( __CLASS__, 'column_value' ), 10, 2 );
		}
	}

	public static function menu() {
		$pending = self::pending_count();
		$label   = __( 'Growth Radar', 'growth-radar' );
		if ( $pending ) {
			$label .= sprintf( ' <span class="awaiting-mod">%d</span>', $pending );
		}
		add_menu_page( __( 'Growth Radar', 'growth-radar' ), $label, 'manage_options', self::SLUG, array( __CLASS__, 'page' ), self::menu_icon(), 81 );
	}

	/** A data URI so wp-admin tints the mark with the menu's own colours. */
	private static function menu_icon() {
		return 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyNTYgMjU2Ij48cGF0aCBmaWxsPSIjYTdhYWFkIiBkPSJNMjMwLjQyIDEwOS45NEExMDQgMTA0IDAgMSAxIDE0Ni4wNiAyNS41OEExOCAxOCAwIDAgMSAxMzkuODEgNjEuMDNBNjggNjggMCAxIDAgMTk0Ljk3IDExNi4xOUExOCAxOCAwIDAgMSAyMzAuNDIgMTA5Ljk0WiIvPjxjaXJjbGUgZmlsbD0iI2E3YWFhZCIgY3g9IjE4OC44MSIgY3k9IjY3LjE5IiByPSIyNyIvPjxjaXJjbGUgZmlsbD0iI2E3YWFhZCIgY3g9IjEyOCIgY3k9IjEyOCIgcj0iMjgiLz48L3N2Zz4=';
	}

	private static function menu_icon_ink() {
		return 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyNTYgMjU2Ij48cGF0aCBmaWxsPSIjMGE0Yjk0IiBkPSJNMjMwLjQyIDEwOS45NEExMDQgMTA0IDAgMSAxIDE0Ni4wNiAyNS41OEExOCAxOCAwIDAgMSAxMzkuODEgNjEuMDNBNjggNjggMCAxIDAgMTk0Ljk3IDExNi4xOUExOCAxOCAwIDAgMSAyMzAuNDIgMTA5Ljk0WiIvPjxjaXJjbGUgZmlsbD0iIzBhNGI5NCIgY3g9IjE4OC44MSIgY3k9IjY3LjE5IiByPSIyNyIvPjxjaXJjbGUgZmlsbD0iIzBhNGI5NCIgY3g9IjEyOCIgY3k9IjEyOCIgcj0iMjgiLz48L3N2Zz4=';
	}

	/** Reads only what is cached: a slow API must never slow every admin screen. */
	private static function pending_count() {
		$summary = get_transient( 'grwp_summary' );
		return is_array( $summary ) ? count( self::by_status( $summary, 'proposed' ) ) : 0;
	}

	private static function by_status( $summary, $status ) {
		return array_values(
			array_filter(
				(array) ( $summary['changes'] ?? array() ),
				static function ( $c ) use ( $status ) {
					return ( $c['status'] ?? '' ) === $status;
				}
			)
		);
	}

	public static function assets( $hook ) {
		if ( 'toplevel_page_' . self::SLUG === $hook ) {
			wp_enqueue_style( 'grwp-admin', plugins_url( 'assets/admin.css', GRWP_FILE ), array(), GRWP_VERSION );
		}
	}

	public static function editor_assets() {
		wp_enqueue_script( 'grwp-editor', plugins_url( 'assets/editor.js', GRWP_FILE ), array( 'wp-plugins', 'wp-edit-post', 'wp-element', 'wp-components', 'wp-data', 'wp-api-fetch', 'wp-i18n' ), GRWP_VERSION, true );
	}

	private static function page_url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	private static function action_url( $action, array $args = array() ) {
		return wp_nonce_url( add_query_arg( array_merge( array( 'action' => $action ), $args ), admin_url( 'admin-post.php' ) ), $action );
	}

	private static function back( array $args = array() ) {
		wp_safe_redirect( self::page_url( $args ) );
		exit;
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'growth-radar' ), 403 );
		}
		check_admin_referer( $action );
	}

	public static function start_connect() {
		self::guard( 'grwp_connect' );
		$state    = wp_generate_password( 32, false );
		$verifier = wp_generate_password( 64, false );
		// A new account can wait days for approval, and only this browser's admin ever holds the verifier.
		set_transient( 'grwp_connect_' . get_current_user_id(), array( 'state' => $state, 'verifier' => $verifier ), WEEK_IN_SECONDS );
		$url = add_query_arg(
			rawurlencode_deep(
				array(
					'site'      => home_url( '/' ),
					'return'    => self::page_url(),
					'state'     => $state,
					'challenge' => rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
					'name'      => get_bloginfo( 'name' ),
				)
			),
			GRWP_API_BASE . '/app/connect/wordpress'
		);
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect -- Growth Radar's own sign-in.
		exit;
	}

	public static function finish_connect() {
		// phpcs:disable WordPress.Security.NonceVerification -- the one-time state below is the check.
		if ( empty( $_GET['grwp_code'] ) || ( $_GET['page'] ?? '' ) !== self::SLUG || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$pending = get_transient( 'grwp_connect_' . get_current_user_id() );
		$state   = sanitize_text_field( wp_unslash( $_GET['state'] ?? '' ) );
		$code    = sanitize_text_field( wp_unslash( $_GET['grwp_code'] ) );
		// phpcs:enable
		delete_transient( 'grwp_connect_' . get_current_user_id() );
		if ( ! is_array( $pending ) || ! hash_equals( $pending['state'], $state ) ) {
			self::back( array( 'grwp_error' => rawurlencode( __( 'That connection link has expired. Press Connect to Growth Radar to start again.', 'growth-radar' ) ) ) );
		}
		$res = wp_remote_post(
			GRWP_API_BASE . '/api/wp/exchange',
			array(
				'timeout' => 20,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array( 'code' => $code, 'verifier' => $pending['verifier'], 'home_url' => home_url( '/' ) ) ),
			)
		);
		$json = is_wp_error( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $json ) || empty( $json['token'] ) ) {
			$why = is_wp_error( $res ) ? $res->get_error_message() : ( $json['error'] ?? __( 'Growth Radar did not accept the connection.', 'growth-radar' ) );
			self::back( array( 'grwp_error' => rawurlencode( $why ) ) );
		}
		update_option( 'grwp_token', (string) $json['token'], false );
		update_option( 'grwp_push_secret', (string) ( $json['push_secret'] ?? '' ), false );
		delete_option( 'grwp_cursor' );
		delete_option( 'grwp_cycle' );
		GRWP_Sync::schedule();
		GRWP_Sync::apply_now();
		self::back( array( 'grwp_ok' => 'connected' ) );
	}

	public static function disconnect() {
		self::guard( 'grwp_disconnect' );
		GRWP_Client::request( 'POST', '/api/wp/disconnect', array(), GRWP_Sync::ADMIN_TIMEOUT );
		GRWP_Client::forget();
		GRWP_Sync::unschedule();
		self::back();
	}

	public static function sync_now() {
		self::guard( 'grwp_sync' );
		$res = GRWP_Sync::apply_now();
		delete_transient( 'grwp_summary' );
		self::back( is_wp_error( $res ) ? array( 'grwp_error' => rawurlencode( $res->get_error_message() ) ) : array( 'grwp_ok' => 'synced' ) );
	}

	public static function decide() {
		self::guard( 'grwp_decide' );
		$res = GRWP_Client::request(
			'POST',
			'/api/wp/decide',
			array(
				'id'     => isset( $_GET['id'] ) ? (int) $_GET['id'] : 0,
				'action' => isset( $_GET['decision'] ) ? sanitize_key( $_GET['decision'] ) : '',
			),
			GRWP_Sync::ADMIN_TIMEOUT
		);
		if ( is_wp_error( $res ) ) {
			self::back( array( 'grwp_error' => rawurlencode( $res->get_error_message() ) ) );
		}
		GRWP_Sync::apply_now();
		delete_transient( 'grwp_summary' );
		self::back( array( 'grwp_ok' => 'decided' ) );
	}

	public static function save_settings() {
		self::guard( 'grwp_settings' );
		update_option(
			'grwp_settings',
			array(
				'tracking' => ! empty( $_POST['tracking'] ),
				'crawlers' => ! empty( $_POST['crawlers'] ),
			),
			true
		);
		self::back( array( 'grwp_ok' => 'saved' ) );
	}

	private static function notices() {
		// phpcs:disable WordPress.Security.NonceVerification
		if ( ! empty( $_GET['grwp_error'] ) ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( rawurldecode( sanitize_text_field( wp_unslash( $_GET['grwp_error'] ) ) ) ) );
		}
		$ok = isset( $_GET['grwp_ok'] ) ? sanitize_key( $_GET['grwp_ok'] ) : '';
		// phpcs:enable
		$messages = array(
			'connected' => __( 'Connected. Your pages are on their way to Growth Radar.', 'growth-radar' ),
			'synced'    => __( 'Synced.', 'growth-radar' ),
			'decided'   => __( 'Done.', 'growth-radar' ),
			'saved'     => __( 'Settings saved.', 'growth-radar' ),
		);
		if ( isset( $messages[ $ok ] ) ) {
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( $messages[ $ok ] ) );
		}
	}

	public static function page() {
		echo '<div class="wrap grwp">';
		printf( '<h1><img src="%s" width="24" height="24" alt="" class="grwp-mark" /> %s</h1>', esc_url( self::menu_icon_ink(), array( 'data' ) ), esc_html__( 'Growth Radar', 'growth-radar' ) );
		self::notices();
		$summary = GRWP_Client::connected() ? GRWP_Rest::summary( true ) : array();
		if ( is_wp_error( $summary ) && 'grwp_unauthorized' === $summary->get_error_code() ) {
			printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( $summary->get_error_message() ) );
			GRWP_Client::forget();
		}
		if ( ! GRWP_Client::connected() ) {
			self::page_connect();
		} else {
			self::page_connected( $summary );
		}
		echo '</div>';
	}

	private static function page_connect() {
		$seo = GRWP_Seo::plugin();
		?>
		<div class="card grwp-setup" data-grwp-guide="before">
			<h2><?php esc_html_e( 'Connect this site', 'growth-radar' ); ?></h2>
			<p><strong><?php esc_html_e( 'What happens', 'growth-radar' ); ?></strong></p>
			<ol>
				<li><?php esc_html_e( 'You sign in to Growth Radar, or create an account, and land back here.', 'growth-radar' ); ?></li>
				<li><?php esc_html_e( 'Your page list goes to Growth Radar, and suggestions appear on this screen once we have read it.', 'growth-radar' ); ?></li>
				<li><?php esc_html_e( 'You approve the ones you want. Nothing on your site changes until you do, and you can undo each one.', 'growth-radar' ); ?></li>
				<li><?php esc_html_e( 'We confirm each change on your live site, then set a date to tell you whether it helped.', 'growth-radar' ); ?></li>
			</ol>
			<?php if ( in_array( $seo, array( 'yoast', 'rankmath' ), true ) ) : ?>
				<p>
					<?php
					/* translators: %s: Yoast SEO or Rank Math. */
					printf( esc_html__( 'We found %s. Changes you approve are saved into it, so you keep editing them in the same place.', 'growth-radar' ), esc_html( self::seo_label( $seo ) ) );
					?>
				</p>
			<?php endif; ?>
			<p><a class="button button-primary" href="<?php echo esc_url( self::action_url( 'grwp_connect' ) ); ?>"><?php esc_html_e( 'Connect to Growth Radar', 'growth-radar' ); ?></a></p>
			<p><strong><?php esc_html_e( 'What gets sent', 'growth-radar' ); ?></strong></p>
			<ul class="ul-disc">
				<li><?php esc_html_e( 'Each published page: its address, title, SEO fields, word count, and up to 1,200 characters of its text.', 'growth-radar' ); ?></li>
				<li><?php esc_html_e( 'About the site: its name, tagline and language, your WordPress, PHP and plugin versions, the theme, which SEO plugin you use, and whether WooCommerce is active.', 'growth-radar' ); ?></li>
				<li><?php esc_html_e( 'Once connected, visits counted by our analytics script and visits from AI and search crawlers. You can switch both off on this screen afterwards.', 'growth-radar' ); ?></li>
			</ul>
			<p class="description">
				<?php esc_html_e( 'Password-protected pages are never sent.', 'growth-radar' ); ?>
				<a href="<?php echo esc_url( self::film_url( 'connect' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Watch how connecting works on growthradar.app', 'growth-radar' ); ?></a>
			</p>
		</div>
		<?php
	}

	private static function film_url( $film ) {
		return GRWP_API_BASE . '/wordpress#film-' . rawurlencode( (string) $film );
	}

	private static function seo_label( $seo ) {
		$labels = array(
			'yoast'    => 'Yoast SEO',
			'rankmath' => 'Rank Math',
			'aioseo'   => 'All in One SEO',
			'seopress' => 'SEOPress',
			'seoframework' => 'The SEO Framework',
			'slimseo'  => 'Slim SEO',
			'none'     => __( 'WordPress itself', 'growth-radar' ),
		);
		return $labels[ $seo ] ?? $seo;
	}

	private static function page_connected( $summary ) {
		if ( is_wp_error( $summary ) ) {
			printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( $summary->get_error_message() ) );
			$summary = array();
		}
		$hints = (array) ( $summary['setup']['hints'] ?? array() );
		self::setup_guide( $summary );
		self::stats( $summary );
		self::changes_table( self::by_status( $summary, 'proposed' ), __( 'Waiting for your approval', 'growth-radar' ), true, __( 'Nothing is waiting right now. New suggestions appear after each sync.', 'growth-radar' ), (string) ( $hints['approve'] ?? '' ) );
		$applied = array_merge( self::by_status( $summary, 'approved' ), self::by_status( $summary, 'applied' ), self::by_status( $summary, 'failed' ) );
		self::changes_table( $applied, __( 'Applied', 'growth-radar' ), false, __( 'Nothing applied yet.', 'growth-radar' ), $applied ? (string) ( $hints['undo'] ?? '' ) : '' );
		self::settings_form();
	}

	/** The words and states come from Growth Radar, so this card and the Growth Radar screen always say the same thing. */
	private static function setup_guide( array $summary ) {
		if ( empty( $summary['setup']['steps'] ) ) {
			printf(
				'<div class="card grwp-setup" data-grwp-guide="failed"><p>%s</p><p><a class="button" href="%s">%s</a></p></div>',
				esc_html__( 'We could not check your setup just now, and nothing on your site was touched.', 'growth-radar' ),
				esc_url( self::action_url( 'grwp_sync' ) ),
				esc_html__( 'Try again', 'growth-radar' )
			);
			return;
		}
		$setup = (array) $summary['setup'];
		$notes = array();
		foreach ( (array) ( $setup['problems'] ?? array() ) as $problem ) {
			if ( 'broken' !== ( $problem['kind'] ?? '' ) ) {
				$notes[] = $problem;
				continue;
			}
			printf( '<div class="notice notice-warning inline" data-problem="%s"><p><strong>%s</strong> %s</p>', esc_attr( (string) ( $problem['id'] ?? '' ) ), esc_html( (string) ( $problem['title'] ?? '' ) ), esc_html( (string) ( $problem['body'] ?? '' ) ) );
			self::setup_action( (string) ( $problem['action'] ?? '' ) );
			echo '</div>';
		}
		$open = ! empty( $setup['open'] );
		printf( '<div class="card grwp-setup" data-grwp-guide="%s">', $open ? 'open' : 'complete' );
		if ( $open ) {
			printf( '<h2>%s</h2>', esc_html__( 'Getting set up', 'growth-radar' ) );
			printf(
				'<p class="description">%s</p>',
				esc_html(
					sprintf(
						/* translators: 1: steps finished, 2: all steps. */
						__( '%1$d of %2$d done', 'growth-radar' ),
						(int) ( $setup['doneCount'] ?? 0 ),
						count( (array) $setup['steps'] )
					)
				)
			);
		} else {
			if ( ! empty( $setup['headline'] ) ) {
				printf( '<p class="grwp-hint">%s</p>', esc_html( (string) $setup['headline'] ) );
			}
			printf( '<details><summary>%s</summary>', esc_html__( 'Setup is finished', 'growth-radar' ) );
		}
		echo '<ol class="grwp-steps">';
		foreach ( (array) $setup['steps'] as $step ) {
			$state = (string) ( $step['state'] ?? '' );
			printf( '<li class="grwp-step" data-step="%s" data-state="%s"><span class="grwp-step-title">%s</span>', esc_attr( (string) ( $step['id'] ?? '' ) ), esc_attr( $state ), esc_html( (string) ( $step['title'] ?? '' ) ) );
			if ( 'upcoming' !== $state ) {
				printf( '<span class="grwp-step-line">%s</span>', esc_html( (string) ( $step['line'] ?? '' ) ) );
				self::setup_action( (string) ( $step['action'] ?? '' ) );
				if ( ! empty( $step['film'] ) ) {
					printf( '<p class="grwp-step-action"><a href="%s" target="_blank" rel="noopener">%s</a></p>', esc_url( self::film_url( $step['film'] ) ), esc_html__( 'Watch how this works on growthradar.app', 'growth-radar' ) );
				}
			}
			echo '</li>';
		}
		echo '</ol>';
		foreach ( $notes as $note ) {
			printf( '<p class="grwp-hint" data-problem="%s"><strong>%s.</strong> %s</p>', esc_attr( (string) ( $note['id'] ?? '' ) ), esc_html( (string) ( $note['title'] ?? '' ) ), esc_html( (string) ( $note['body'] ?? '' ) ) );
		}
		echo $open ? '</div>' : '</details></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	private static function setup_action( $action ) {
		$actions = array(
			'review'  => array( '#grwp-waiting', __( 'Review the suggestions', 'growth-radar' ) ),
			'sync'    => array( self::action_url( 'grwp_sync' ), __( 'Sync now', 'growth-radar' ) ),
			'reading' => array( admin_url( 'options-reading.php' ), __( 'Open Reading settings', 'growth-radar' ) ),
		);
		if ( isset( $actions[ $action ] ) ) {
			printf( '<p class="grwp-step-action"><a class="button" href="%s">%s</a></p>', esc_url( $actions[ $action ][0] ), esc_html( $actions[ $action ][1] ) );
		}
	}

	private static function stats( array $summary ) {
		$sync    = (array) get_option( 'grwp_last_sync', array() );
		$stats   = array(
			__( 'Audit score', 'growth-radar' )        => $summary['audit_score'] ?? null,
			__( 'Open issues', 'growth-radar' )        => $summary['open_issues'] ?? null,
			__( 'AI crawler visits, 7 days', 'growth-radar' ) => $summary['crawler_hits_7d'] ?? null,
			__( 'Pages seen', 'growth-radar' )         => $summary['pages'] ?? null,
		);
		echo '<div class="grwp-stats">';
		foreach ( $stats as $label => $value ) {
			printf( '<div class="grwp-stat"><strong>%s</strong><span>%s</span></div>', null === $value ? '&mdash;' : esc_html( number_format_i18n( (float) $value ) ), esc_html( $label ) );
		}
		echo '</div><p>';
		printf(
			/* translators: 1: SEO plugin name, 2: time since last sync. */
			esc_html__( 'SEO fields are kept in %1$s. Last sync: %2$s.', 'growth-radar' ),
			esc_html( self::seo_label( GRWP_Seo::plugin() ) ),
			empty( $sync['at'] ) ? esc_html__( 'not yet', 'growth-radar' ) : esc_html( human_time_diff( (int) $sync['at'] ) . ' ' . __( 'ago', 'growth-radar' ) )
		);
		if ( ! empty( $sync['error'] ) ) {
			printf( ' <span class="grwp-error">%s</span>', esc_html( $sync['error'] ) );
		}
		echo '</p><p>';
		printf( '<a class="button" href="%s">%s</a> ', esc_url( self::action_url( 'grwp_sync' ) ), esc_html__( 'Sync now', 'growth-radar' ) );
		if ( ! empty( $summary['dashboard_url'] ) ) {
			printf( '<a class="button" href="%s" target="_blank" rel="noopener">%s</a>', esc_url( $summary['dashboard_url'] ), esc_html__( 'Open in Growth Radar', 'growth-radar' ) );
		}
		echo '</p>';
	}

	private static function field_label( $field ) {
		$labels = array(
			'title'         => __( 'SEO title', 'growth-radar' ),
			'description'   => __( 'Meta description', 'growth-radar' ),
			'canonical'     => __( 'Canonical URL', 'growth-radar' ),
			'noindex'       => __( 'Hide from search', 'growth-radar' ),
			'focus_keyword' => __( 'Focus keyword', 'growth-radar' ),
			'llms_txt'      => __( 'llms.txt for AI assistants', 'growth-radar' ),
			'schema'        => __( 'Business details for search (schema)', 'growth-radar' ),
			'ai_allow'      => __( 'Let AI crawlers read the site', 'growth-radar' ),
		);
		return $labels[ $field ] ?? $field;
	}

	private static function show_value( $value ) {
		if ( is_array( $value ) ) {
			$value = isset( $value['@type'] ) ? trim( $value['@type'] . ': ' . ( $value['name'] ?? '' ) ) : implode( ', ', array_filter( $value, 'is_string' ) );
		}
		$text = (string) $value;
		if ( '' === $text ) {
			return '—';
		}
		return mb_strlen( $text ) > 240 ? mb_substr( $text, 0, 239 ) . '…' : $text;
	}

	private static function row_actions( $status ) {
		switch ( $status ) {
			case 'proposed':
				return array( 'approve' => __( 'Approve', 'growth-radar' ), 'reject' => __( 'Dismiss', 'growth-radar' ) );
			case 'failed':
				return array( 'approve' => __( 'Retry', 'growth-radar' ), 'reject' => __( 'Dismiss', 'growth-radar' ) );
			case 'applied':
				return array( 'revert' => __( 'Undo', 'growth-radar' ) );
			default:
				return array();
		}
	}

	private static function changes_table( array $changes, $heading, $pending, $empty, $hint = '' ) {
		printf( '<h2%s>%s</h2>', $pending ? ' id="grwp-waiting"' : '', esc_html( $heading ) );
		if ( '' !== $hint ) {
			printf( '<p class="grwp-hint">%s</p>', esc_html( $hint ) );
		}
		if ( ! $changes ) {
			printf( '<p class="description">%s</p>', esc_html( $empty ) );
			return;
		}
		echo '<table class="wp-list-table widefat striped"><thead><tr>';
		$before  = $pending ? __( 'Now', 'growth-radar' ) : __( 'Before', 'growth-radar' );
		$after   = $pending ? __( 'Suggested', 'growth-radar' ) : __( 'Value', 'growth-radar' );
		foreach ( array( __( 'Where', 'growth-radar' ), __( 'Field', 'growth-radar' ), $before, $after, __( 'Why', 'growth-radar' ), '' ) as $h ) {
			printf( '<th scope="col">%s</th>', esc_html( $h ) );
		}
		echo '</tr></thead><tbody>';
		$lead = true;
		foreach ( $changes as $c ) {
			echo '<tr>';
			$where = (string) ( $c['path'] ?? '' );
			if ( ! empty( $c['wp_id'] ) && current_user_can( 'edit_post', (int) $c['wp_id'] ) ) {
				printf( '<td><a href="%s">%s</a></td>', esc_url( (string) get_edit_post_link( (int) $c['wp_id'] ) ), esc_html( $where ) );
			} else {
				printf( '<td>%s</td>', esc_html( $where ) );
			}
			printf( '<td>%s</td>', esc_html( self::field_label( (string) ( $c['field'] ?? '' ) ) ) );
			printf( '<td data-label="%s">%s</td>', esc_attr( $before ), esc_html( self::show_value( $c['previous'] ?? '' ) ) );
			printf( '<td data-label="%s">%s</td>', esc_attr( $after ), esc_html( self::show_value( $c['value'] ?? '' ) ) );
			printf( '<td>%s', esc_html( (string) ( $c['reason'] ?? '' ) ) );
			if ( 'failed' === ( $c['status'] ?? '' ) && ! empty( $c['error'] ) ) {
				printf( '<br><span class="grwp-error">%s</span>', esc_html( $c['error'] ) );
			}
			echo '</td><td class="grwp-actions">';
			$status = (string) ( $c['status'] ?? '' );
			if ( 'approved' === $status ) {
				esc_html_e( 'Waiting to apply', 'growth-radar' );
			}
			foreach ( self::row_actions( $status ) as $action => $word ) {
				printf(
					'<a class="button%s" href="%s">%s</a> ',
					'approve' === $action && $lead ? ' button-primary' : '',
					esc_url( self::action_url( 'grwp_decide', array( 'id' => (int) ( $c['id'] ?? 0 ), 'decision' => $action ) ) ),
					esc_html( $word )
				);
				$lead = $lead && 'approve' !== $action;
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function settings_form() {
		$s = wp_parse_args( (array) get_option( 'grwp_settings', array() ), array( 'tracking' => true, 'crawlers' => true ) );
		?>
		<h2><?php esc_html_e( 'Settings', 'growth-radar' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="grwp_settings" />
			<?php wp_nonce_field( 'grwp_settings' ); ?>
			<table class="form-table" role="presentation">
				<tr><th scope="row"><?php esc_html_e( 'Visitor analytics', 'growth-radar' ); ?></th>
					<td><label><input type="checkbox" name="tracking" value="1" <?php checked( $s['tracking'] ); ?> /> <?php esc_html_e( 'Count visits with the Growth Radar script. Logged-in editors are never counted. If you already pasted the script into your theme, remove it or switch this off, or each visit counts twice.', 'growth-radar' ); ?></label></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'AI crawler log', 'growth-radar' ); ?></th>
					<td><label><input type="checkbox" name="crawlers" value="1" <?php checked( $s['crawlers'] ); ?> /> <?php esc_html_e( 'Record visits from AI and search crawlers. A page cache in front of WordPress hides the visits it answers itself.', 'growth-radar' ); ?></label></td></tr>
			</table>
			<?php submit_button( __( 'Save settings', 'growth-radar' ) ); ?>
		</form>
		<p><a class="button-link-delete" href="<?php echo esc_url( self::action_url( 'grwp_disconnect' ) ); ?>"><?php esc_html_e( 'Disconnect this site', 'growth-radar' ); ?></a></p>
		<?php
	}

	public static function dashboard_widget() {
		if ( current_user_can( 'manage_options' ) && GRWP_Client::connected() ) {
			wp_add_dashboard_widget( 'grwp_dashboard', __( 'Growth Radar', 'growth-radar' ), array( __CLASS__, 'render_widget' ) );
		}
	}

	public static function render_widget() {
		$summary = GRWP_Rest::summary();
		if ( is_wp_error( $summary ) ) {
			printf( '<p>%s</p>', esc_html( $summary->get_error_message() ) );
			return;
		}
		$pending = count( self::by_status( $summary, 'proposed' ) );
		printf(
			'<p>%s</p>',
			esc_html(
				sprintf(
					/* translators: %d: number of suggested changes. */
					_n( '%d change is waiting for your approval.', '%d changes are waiting for your approval.', $pending, 'growth-radar' ),
					$pending
				)
			)
		);
		printf( '<p><a class="button button-primary" href="%s">%s</a></p>', esc_url( self::page_url() ), esc_html__( 'Review', 'growth-radar' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( self::page_url() ), esc_html__( 'Settings', 'growth-radar' ) ) );
		return $links;
	}

	public static function column( $columns ) {
		if ( GRWP_Client::connected() ) {
			$columns['grwp'] = __( 'Growth Radar', 'growth-radar' );
		}
		return $columns;
	}

	public static function column_value( $column, $post_id ) {
		if ( 'grwp' !== $column ) {
			return;
		}
		static $counts = null;
		if ( null === $counts ) {
			$counts  = array();
			$summary = get_transient( 'grwp_summary' );
			foreach ( is_array( $summary ) ? self::by_status( $summary, 'proposed' ) : array() as $c ) {
				if ( 'post' === ( $c['target'] ?? '' ) ) {
					$id            = (int) ( $c['wp_id'] ?? 0 );
					$counts[ $id ] = ( $counts[ $id ] ?? 0 ) + 1;
				}
			}
		}
		if ( ! empty( $counts[ $post_id ] ) ) {
			printf( '<a href="%s">%s</a>', esc_url( self::page_url() ), esc_html( sprintf( /* translators: %d: count. */ _n( '%d suggestion', '%d suggestions', $counts[ $post_id ], 'growth-radar' ), $counts[ $post_id ] ) ) );
		} else {
			echo '<span aria-hidden="true">—</span>';
		}
	}

	public static function site_health( $tests ) {
		$tests['direct']['grwp_connection'] = array(
			'label' => __( 'Growth Radar connection', 'growth-radar' ),
			'test'  => array( __CLASS__, 'health_connection' ),
		);
		$tests['direct']['grwp_files'] = array(
			'label' => __( 'Growth Radar can publish your crawler rules', 'growth-radar' ),
			'test'  => array( __CLASS__, 'health_files' ),
		);
		return $tests;
	}

	private static function health( $label, $ok, $description, $test ) {
		return array(
			'label'       => $label,
			'status'      => $ok ? 'good' : 'recommended',
			'badge'       => array( 'label' => __( 'SEO', 'growth-radar' ), 'color' => $ok ? 'blue' : 'orange' ),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'test'        => $test,
		);
	}

	public static function health_connection() {
		$sync = (array) get_option( 'grwp_last_sync', array() );
		$ok   = GRWP_Client::connected() && ! empty( $sync['at'] ) && empty( $sync['error'] ) && time() - (int) $sync['at'] < 2 * DAY_IN_SECONDS;
		return self::health(
			$ok ? __( 'Growth Radar is syncing', 'growth-radar' ) : __( 'Growth Radar has not synced recently', 'growth-radar' ),
			$ok,
			$ok ? __( 'The site reached Growth Radar in the last two days.', 'growth-radar' ) : ( $sync['error'] ?? __( 'Check that the site is connected and WP-Cron is running.', 'growth-radar' ) ),
			'grwp_connection'
		);
	}

	public static function health_files() {
		$robots = file_exists( ABSPATH . 'robots.txt' );
		$hidden = '0' === (string) get_option( 'blog_public' );
		$plain  = '' === (string) get_option( 'permalink_structure' );
		$ok     = ! $robots && ! $hidden && ! $plain;
		$why    = __( 'WordPress is generating robots.txt and search engines may crawl the site.', 'growth-radar' );
		if ( $hidden ) {
			$why = __( 'Settings > Reading asks search engines not to index this site, so no fix here can bring it traffic.', 'growth-radar' );
		} elseif ( $robots ) {
			$why = __( 'A robots.txt file on the server takes over from WordPress, so crawler rules approved here will not reach it. Delete the file or copy the rules into it.', 'growth-radar' );
		} elseif ( $plain ) {
			$why = __( 'Your permalinks are set to Plain, and on many servers that keeps llms.txt and robots.txt from reaching WordPress. Pick any other structure under Settings > Permalinks.', 'growth-radar' );
		}
		return self::health(
			$ok ? __( 'Crawler rules can be published', 'growth-radar' ) : __( 'Crawler rules cannot be published', 'growth-radar' ),
			$ok,
			$why,
			'grwp_files'
		);
	}
}
GRWP_Admin::init();
