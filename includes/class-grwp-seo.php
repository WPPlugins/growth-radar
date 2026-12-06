<?php
defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes one post's SEO fields wherever the site keeps them, so a value Growth Radar
 * applies shows up in the Yoast SEO or Rank Math editor box like one the owner typed.
 */
class GRWP_Seo {
	const OWN_META = array(
		'title'       => '_grwp_title',
		'description' => '_grwp_description',
		'canonical'   => '_grwp_canonical',
		'noindex'     => '_grwp_noindex',
	);

	const YOAST_META = array(
		'title'         => '_yoast_wpseo_title',
		'description'   => '_yoast_wpseo_metadesc',
		'canonical'     => '_yoast_wpseo_canonical',
		'noindex'       => '_yoast_wpseo_meta-robots-noindex',
		'focus_keyword' => '_yoast_wpseo_focuskw',
	);

	const RANKMATH_META = array(
		'title'         => 'rank_math_title',
		'description'   => 'rank_math_description',
		'canonical'     => 'rank_math_canonical_url',
		'noindex'       => 'rank_math_robots',
		'focus_keyword' => 'rank_math_focus_keyword',
	);

	public static function plugin() {
		if ( defined( 'WPSEO_VERSION' ) ) {
			return 'yoast';
		}
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			return 'rankmath';
		}
		if ( defined( 'AIOSEO_VERSION' ) ) {
			return 'aioseo';
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			return 'seopress';
		}
		if ( defined( 'THE_SEO_FRAMEWORK_VERSION' ) ) {
			return 'seoframework';
		}
		if ( defined( 'SLIM_SEO_VER' ) ) {
			return 'slimseo';
		}
		return 'none';
	}

	/**
	 * True when this site's SEO plugin prints the head tags, so Growth Radar must not print its own.
	 * Rank Math prints nothing at all until its setup wizard is finished, so an unfinished install
	 * still gets its tags from here while the values keep living in Rank Math's fields.
	 */
	public static function head_is_owned() {
		$plugin = self::plugin();
		if ( 'rankmath' === $plugin && function_exists( 'rank_math' ) ) {
			$container = rank_math()->container;
			return ! ( isset( $container['registration'] ) && $container['registration']->invalid );
		}
		return 'none' !== $plugin;
	}

	private static function keys() {
		switch ( self::plugin() ) {
			case 'yoast':
				return self::YOAST_META;
			case 'rankmath':
				return self::RANKMATH_META;
			default:
				return self::OWN_META;
		}
	}

	/** @return string '' when unset. Noindex reads as '1' or ''. */
	public static function get( $post_id, $field ) {
		$keys = self::keys();
		if ( empty( $keys[ $field ] ) ) {
			return '';
		}
		$raw = get_post_meta( $post_id, $keys[ $field ], true );
		if ( 'noindex' === $field ) {
			if ( 'rankmath' === self::plugin() ) {
				return is_array( $raw ) && in_array( 'noindex', $raw, true ) ? '1' : '';
			}
			return '1' === (string) $raw ? '1' : '';
		}
		return (string) $raw;
	}

	public static function set( $post_id, $field, $value ) {
		$keys = self::keys();
		if ( empty( $keys[ $field ] ) ) {
			return false;
		}
		$key = $keys[ $field ];
		if ( '' === $value ) {
			delete_post_meta( $post_id, $key );
		} elseif ( 'noindex' === $field && 'rankmath' === self::plugin() ) {
			update_post_meta( $post_id, $key, array( 'noindex' ) );
		} else {
			update_post_meta( $post_id, $key, wp_slash( $value ) );
		}
		self::refresh( $post_id );
		return true;
	}

	/** Yoast serves from its indexable table, so a meta write alone never reaches the page. */
	private static function refresh( $post_id ) {
		if ( 'yoast' === self::plugin() && function_exists( 'YoastSEO' ) ) {
			try {
				$builder = YoastSEO()->classes->get( \Yoast\WP\SEO\Builders\Indexable_Builder::class );
				$repo    = YoastSEO()->classes->get( \Yoast\WP\SEO\Repositories\Indexable_Repository::class );
				$builder->build_for_id_and_type( $post_id, 'post', $repo->find_by_id_and_type( $post_id, 'post' ) );
			} catch ( \Throwable $e ) {
				self::log( $e );
			}
		}
		clean_post_cache( $post_id );
		self::purge_caches( $post_id );
	}

	public static function purge_caches( $post_id = 0 ) {
		$url = $post_id ? get_permalink( $post_id ) : home_url( '/' );
		do_action( 'litespeed_purge_url', $url );
		do_action( 'cache_enabler_clear_page_cache_by_url', $url );
		do_action( 'breeze_clear_all_cache' );
		if ( function_exists( 'rocket_clean_post' ) && $post_id ) {
			rocket_clean_post( $post_id );
		} elseif ( function_exists( 'rocket_clean_home' ) ) {
			rocket_clean_home();
		}
		if ( function_exists( 'w3tc_flush_url' ) ) {
			w3tc_flush_url( $url );
		}
		if ( function_exists( 'wp_cache_post_change' ) && $post_id ) {
			wp_cache_post_change( $post_id );
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache( $url );
		}
	}

	/** The blog-listing home page has no post row: both SEO plugins keep it in their settings option. */
	public static function get_home( $field ) {
		switch ( self::plugin() ) {
			case 'yoast':
				$opts = (array) get_option( 'wpseo_titles', array() );
				$key  = 'title' === $field ? 'title-home-wpseo' : 'metadesc-home-wpseo';
				return isset( $opts[ $key ] ) ? (string) $opts[ $key ] : '';
			case 'rankmath':
				$opts = (array) get_option( 'rank-math-options-titles', array() );
				$key  = 'title' === $field ? 'homepage_title' : 'homepage_description';
				return isset( $opts[ $key ] ) ? (string) $opts[ $key ] : '';
			default:
				$opts = (array) get_option( 'grwp_site_fields', array() );
				$key  = 'home_' . $field;
				return isset( $opts[ $key ] ) ? (string) $opts[ $key ] : '';
		}
	}

	public static function set_home( $field, $value ) {
		switch ( self::plugin() ) {
			case 'yoast':
				$opts = (array) get_option( 'wpseo_titles', array() );
				$opts[ 'title' === $field ? 'title-home-wpseo' : 'metadesc-home-wpseo' ] = $value;
				update_option( 'wpseo_titles', $opts );
				try {
					$builder = YoastSEO()->classes->get( \Yoast\WP\SEO\Builders\Indexable_Builder::class );
					$repo    = YoastSEO()->classes->get( \Yoast\WP\SEO\Repositories\Indexable_Repository::class );
					$builder->build_for_home_page( $repo->find_for_home_page() );
				} catch ( \Throwable $e ) {
					self::log( $e );
				}
				break;
			case 'rankmath':
				$opts = (array) get_option( 'rank-math-options-titles', array() );
				$opts[ 'title' === $field ? 'homepage_title' : 'homepage_description' ] = $value;
				update_option( 'rank-math-options-titles', $opts );
				break;
			default:
				$opts                   = (array) get_option( 'grwp_site_fields', array() );
				$opts[ 'home_' . $field ] = $value;
				update_option( 'grwp_site_fields', $opts );
		}
		self::purge_caches();
	}

	/** What the page really shows, template variables resolved, when the SEO plugin can say. */
	public static function effective( $post_id ) {
		$out = array( 'title' => '', 'description' => '' );
		if ( 'yoast' === self::plugin() && function_exists( 'YoastSEO' ) ) {
			try {
				$meta               = YoastSEO()->meta->for_post( $post_id );
				$out['title']       = $meta ? (string) $meta->title : '';
				$out['description'] = $meta ? (string) $meta->description : '';
			} catch ( \Throwable $e ) {
				self::log( $e );
			}
		}
		return $out;
	}

	/** The plugin's own content grade, so the planner can leave well-kept pages alone. */
	public static function score( $post_id ) {
		switch ( self::plugin() ) {
			case 'yoast':
				return get_post_meta( $post_id, '_yoast_wpseo_linkdex', true );
			case 'rankmath':
				return get_post_meta( $post_id, 'rank_math_seo_score', true );
			default:
				return '';
		}
	}

	/** Who already serves /llms.txt, so Growth Radar never fights it. */
	public static function llms_owner() {
		if ( file_exists( ABSPATH . 'llms.txt' ) ) {
			return 'file';
		}
		if ( class_exists( 'WPSEO_Options' ) && WPSEO_Options::get( 'enable_llms_txt', false ) ) {
			return 'yoast';
		}
		if ( 'rankmath' === self::plugin() && in_array( 'llms-txt', (array) get_option( 'rank_math_modules', array() ), true ) ) {
			return 'rankmath';
		}
		return '';
	}

	private static function log( $e ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'Growth Radar: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
