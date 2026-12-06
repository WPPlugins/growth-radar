<?php
defined( 'ABSPATH' ) || exit;

class GRWP_Frontend {
	public static function init() {
		if ( ! GRWP_Client::connected() ) {
			return;
		}
		add_action( 'init', array( __CLASS__, 'serve_files' ), 1 );
		add_action( 'wp_head', array( __CLASS__, 'head' ), 1 );
		add_filter( 'robots_txt', array( __CLASS__, 'robots' ), 100, 2 );
		add_action( 'shutdown', array( __CLASS__, 'forward_crawler' ) );
		add_filter( 'wp_sitemaps_posts_query_args', array( __CLASS__, 'sitemap_args' ), 10, 2 );

		if ( ! GRWP_Seo::head_is_owned() ) {
			add_filter( 'pre_get_document_title', array( __CLASS__, 'document_title' ), 20 );
			add_filter( 'get_canonical_url', array( __CLASS__, 'canonical' ), 20, 2 );
			add_filter( 'wp_robots', array( __CLASS__, 'robots_meta' ) );
			add_action( 'wp_head', array( __CLASS__, 'own_tags' ), 2 );
		}
		switch ( GRWP_Seo::plugin() ) {
			case 'aioseo':
				add_filter( 'aioseo_title', array( __CLASS__, 'overlay_title' ) );
				add_filter( 'aioseo_description', array( __CLASS__, 'overlay_description' ) );
				break;
			case 'seopress':
				add_filter( 'seopress_titles_title', array( __CLASS__, 'overlay_title' ) );
				add_filter( 'seopress_titles_desc', array( __CLASS__, 'overlay_description' ) );
				break;
		}
	}

	private static function manifest() {
		return (array) get_option( 'grwp_manifest', array() );
	}

	private static function fields() {
		return (array) get_option( 'grwp_site_fields', array() );
	}

	private static function settings() {
		return wp_parse_args( (array) get_option( 'grwp_settings', array() ), array( 'tracking' => true, 'crawlers' => true ) );
	}

	private static function request_path() {
		$path = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/', PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$base = (string) wp_parse_url( home_url(), PHP_URL_PATH );
		return '' !== $base && 0 === strpos( $path, $base ) ? substr( $path, strlen( $base ) ) : $path;
	}

	public static function serve_files() {
		$path = self::request_path();
		if ( '/llms.txt' === $path && '' === GRWP_Seo::llms_owner() ) {
			$llms = (string) get_option( GRWP_Sync::LLMS_OPTION, '' );
			if ( '' !== $llms ) {
				self::send_text( $llms );
			}
		}
		$key = self::manifest()['indexnow_key'] ?? '';
		if ( '' !== $key && '/' . $key . '.txt' === $path ) {
			self::send_text( $key );
		}
	}

	private static function send_text( $body ) {
		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Robots-Tag: noindex', false );
		header( 'X-Content-Type-Options: nosniff' );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput -- served as text/plain.
		exit;
	}

	public static function head() {
		foreach ( (array) ( self::manifest()['verification'] ?? array() ) as $tag ) {
			printf( '<meta name="%s" content="%s" />' . "\n", esc_attr( $tag['name'] ), esc_attr( $tag['content'] ) );
		}
		$key = self::manifest()['tracker_key'] ?? '';
		if ( '' === $key || ! self::settings()['tracking'] || current_user_can( 'edit_posts' ) ) {
			return;
		}
		wp_print_inline_script_tag( 'window.gr=window.gr||{q:[],capture:function(){this.q.push(["capture",[].slice.call(arguments),Date.now()])}}' );
		wp_print_script_tag(
			array(
				'async'    => true,
				'src'      => GRWP_API_BASE . '/gr.js',
				'data-key' => $key,
			)
		);
	}

	private static function page_value( $field ) {
		if ( is_singular() ) {
			return GRWP_Seo::get( get_queried_object_id(), $field );
		}
		if ( is_front_page() && is_home() ) {
			return GRWP_Seo::get_home( $field );
		}
		return '';
	}

	private static function page_description() {
		if ( is_singular() && post_password_required( get_queried_object() ) ) {
			return '';
		}
		$own = self::page_value( 'description' );
		if ( '' !== $own ) {
			return $own;
		}
		if ( is_singular() ) {
			$post = get_queried_object();
			if ( $post && '' !== $post->post_excerpt ) {
				return wp_strip_all_tags( $post->post_excerpt );
			}
			return $post ? wp_trim_words( wp_strip_all_tags( strip_shortcodes( $post->post_content ) ), 28, '' ) : '';
		}
		return is_front_page() ? (string) get_bloginfo( 'description' ) : '';
	}

	public static function document_title( $title ) {
		$own = self::page_value( 'title' );
		return '' !== $own ? $own : $title;
	}

	public static function overlay_title( $title ) {
		$own = self::page_value( 'title' );
		return '' !== $own ? $own : $title;
	}

	public static function overlay_description( $description ) {
		$own = self::page_value( 'description' );
		return '' !== $own ? $own : $description;
	}

	public static function canonical( $url, $post ) {
		$own = GRWP_Seo::get( $post->ID, 'canonical' );
		return '' !== $own ? $own : $url;
	}

	public static function robots_meta( $robots ) {
		if ( is_singular() && '1' === GRWP_Seo::get( get_queried_object_id(), 'noindex' ) ) {
			$robots['noindex'] = true;
			unset( $robots['max-image-preview'] );
		}
		return $robots;
	}

	/** Only when no SEO plugin is active: printing these beside one would duplicate its tags. */
	public static function own_tags() {
		$description = self::page_description();
		if ( '' !== $description ) {
			printf( '<meta name="description" content="%s" />' . "\n", esc_attr( $description ) );
		}
		$title = wp_get_document_title();
		$url   = is_singular() ? wp_get_canonical_url() : home_url( self::request_path() );
		printf( '<meta property="og:title" content="%s" />' . "\n", esc_attr( $title ) );
		printf( '<meta property="og:site_name" content="%s" />' . "\n", esc_attr( get_bloginfo( 'name' ) ) );
		printf( '<meta property="og:type" content="%s" />' . "\n", is_singular( 'post' ) ? 'article' : 'website' );
		if ( $url ) {
			printf( '<meta property="og:url" content="%s" />' . "\n", esc_url( $url ) );
		}
		if ( '' !== $description ) {
			printf( '<meta property="og:description" content="%s" />' . "\n", esc_attr( $description ) );
		}
		$image = is_singular() ? get_the_post_thumbnail_url( get_queried_object_id(), 'large' ) : '';
		if ( $image ) {
			printf( '<meta property="og:image" content="%s" />' . "\n", esc_url( $image ) );
		}
		printf( '<meta name="twitter:card" content="%s" />' . "\n", $image ? 'summary_large_image' : 'summary' );

		$graph  = array();
		$fields = self::fields();
		if ( is_front_page() && ! empty( $fields['schema'] ) && is_array( $fields['schema'] ) ) {
			$graph[] = $fields['schema'];
		}
		if ( is_front_page() ) {
			$graph[] = array(
				'@type' => 'WebSite',
				'name'  => get_bloginfo( 'name' ),
				'url'   => home_url( '/' ),
			);
		}
		if ( is_singular( 'post' ) ) {
			$post    = get_queried_object();
			$article = array(
				'@type'            => 'Article',
				'headline'         => get_the_title( $post ),
				'datePublished'    => get_post_time( 'c', true, $post ),
				'dateModified'     => get_post_modified_time( 'c', true, $post ),
				'mainEntityOfPage' => get_permalink( $post ),
				'author'           => array(
					'@type' => 'Person',
					'name'  => get_the_author_meta( 'display_name', $post->post_author ),
				),
			);
			if ( $image ) {
				$article['image'] = $image;
			}
			$graph[] = $article;
		}
		if ( $graph ) {
			$json = wp_json_encode(
				array(
					'@context' => 'https://schema.org',
					'@graph'   => $graph,
				),
				JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			);
			echo '<script type="application/ld+json">' . $json . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- JSON_HEX_TAG encoded.
		}
	}

	public static function robots( $output, $public ) {
		$allow = self::fields()['ai_allow'] ?? array();
		if ( ! $public || ! is_array( $allow ) || ! $allow ) {
			return $output;
		}
		foreach ( $allow as $token ) {
			$output .= "\nUser-agent: {$token}\nAllow: /\n";
		}
		return $output;
	}

	public static function sitemap_args( $args, $post_type ) {
		if ( GRWP_Seo::head_is_owned() || 'none' !== GRWP_Seo::plugin() ) {
			return $args;
		}
		$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery
			array(
				'key'     => '_grwp_noindex',
				'compare' => 'NOT EXISTS',
			),
		);
		return $args;
	}

	/**
	 * Behind a CDN or proxy the connecting address is not the crawler's, and sending it would mark real
	 * crawlers as fakes. Sending none leaves the visit counted but unverified.
	 */
	private static function crawler_ip() {
		foreach ( array( 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_FASTLY_CLIENT_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_FORWARDED' ) as $header ) {
			if ( ! empty( $_SERVER[ $header ] ) ) {
				return '';
			}
		}
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ? $ip : '';
	}

	/** AI crawlers run no JavaScript, so this is the only way to see them without server logs. */
	public static function forward_crawler() {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( '' === $ua || is_admin() || wp_doing_cron() || wp_doing_ajax() || ! self::settings()['crawlers'] ) {
			return;
		}
		$manifest = self::manifest();
		if ( empty( $manifest['tracker_key'] ) ) {
			return;
		}
		$hit = false;
		foreach ( (array) ( $manifest['crawlers'] ?? array() ) as $needle ) {
			if ( false !== stripos( $ua, $needle ) ) {
				$hit = true;
				break;
			}
		}
		if ( ! $hit ) {
			return;
		}
		wp_remote_post(
			GRWP_API_BASE . '/api/bot-hit',
			array(
				'blocking' => false,
				'timeout'  => 0.5,
				'headers'  => array( 'Content-Type' => 'application/json' ),
				'body'     => wp_json_encode(
					array(
						'key'    => $manifest['tracker_key'],
						'path'   => self::request_path(),
						'ua'     => $ua,
						'ip'     => self::crawler_ip(),
						'status' => http_response_code() ?: 200,
					)
				),
			)
		);
	}
}
