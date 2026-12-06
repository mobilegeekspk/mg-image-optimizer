<?php
/**
 * Imagify takeover, cache purging (WP Rocket, LiteSpeed, others) and Cloudflare detection.
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class Integrations {

	/**
	 * Settings that change the HTML, so cached pages must be cleared.
	 */
	private const DELIVERY_KEYS = [ 'delivery', 'webp', 'avif', 'css_backgrounds', 'add_srcset', 'learn_sizes', 'woo_swap', 'exclude' ];

	public static function init(): void {
		add_action( 'mgio_bulk_finished', [ self::class, 'purge' ] );
		add_action( 'mgio_settings_updated', [ self::class, 'settings_changed' ], 10, 2 );
	}

	public static function imagify_active(): bool {
		return defined( 'IMAGIFY_VERSION' );
	}

	/**
	 * Imagify is active and still adds its own &lt;picture&gt; tags.
	 */
	public static function imagify_delivering(): bool {
		if ( ! self::imagify_active() ) {
			return false;
		}
		$options = get_option( 'imagify_settings' );
		return is_array( $options ) && ! empty( $options['display_nextgen'] );
	}

	/**
	 * Turn Imagify's next-gen display on or off. Ours runs whenever Imagify's is off.
	 */
	public static function imagify_set_delivery( bool $on ): bool {
		$options = get_option( 'imagify_settings' );
		if ( ! is_array( $options ) ) {
			return false;
		}
		$options['display_nextgen'] = $on ? 1 : 0;
		update_option( 'imagify_settings', $options );
		self::purge();
		return true;
	}

	public static function settings_changed( array $new, array $old ): void {
		foreach ( self::DELIVERY_KEYS as $key ) {
			if ( ( $new[ $key ] ?? null ) !== ( $old[ $key ] ?? null ) ) {
				self::purge();
				break;
			}
		}
		if ( ( $new['htaccess'] ?? false ) !== ( $old['htaccess'] ?? false ) ) {
			Htaccess::sync();
		}
	}

	/**
	 * Clear page caches so pages get the new &lt;picture&gt; markup.
	 */
	public static function purge(): void {
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
		do_action( 'litespeed_purge_all' );
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
		}
		do_action( 'mgio_purge_cache' );
	}

	/**
	 * Clear only these pages from the page caches, for changes that touch a few pages. A full
	 * purge here would wipe every cached page, and Cloudflare's copies with it, many times a day.
	 *
	 * @param string[] $urls
	 */
	public static function purge_urls( array $urls ): void {
		$urls = array_values( array_unique( array_filter( $urls ) ) );
		if ( ! $urls ) {
			return;
		}
		if ( function_exists( 'rocket_clean_files' ) ) {
			// WP Rocket clears a URL by deleting its cache folder and everything under it, and every
			// page's folder sits inside the homepage's, so the homepage gets its homepage-only clean.
			$pages = array_values( array_filter( $urls, fn ( $url ) => ! self::is_home( $url ) ) );
			if ( count( $pages ) < count( $urls ) && function_exists( 'rocket_clean_home' ) ) {
				rocket_clean_home();
				// What rocket_clean_files() fires per URL, so WP Rocket's preload rebuilds the homepage.
				do_action( 'after_rocket_clean_file', home_url( '/' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
			}
			if ( $pages ) {
				rocket_clean_files( $pages );
			}
		}
		foreach ( $urls as $url ) {
			do_action( 'litespeed_purge_url', $url );
		}
		do_action( 'mgio_purge_urls', $urls );
	}

	private static function is_home( string $url ): bool {
		return '' === trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
	}

	public static function wp_rocket(): bool {
		return defined( 'WP_ROCKET_VERSION' );
	}

	/**
	 * Cloudflare puts these headers on requests it forwards.
	 */
	public static function cloudflare(): bool {
		return isset( $_SERVER['HTTP_CF_RAY'] ) || isset( $_SERVER['HTTP_CF_CONNECTING_IP'] );
	}

	/**
	 * Extra hosts that serve the uploads folder (CDN), from WP Rocket and the mgio_cdn_hosts filter.
	 *
	 * @return string[]
	 */
	public static function cdn_hosts(): array {
		$hosts = [];
		if ( function_exists( 'get_rocket_cdn_cnames' ) ) {
			foreach ( (array) get_rocket_cdn_cnames( [ 'all', 'images' ] ) as $cname ) {
				$host = wp_parse_url( ( str_contains( $cname, '//' ) ? '' : 'https://' ) . $cname, PHP_URL_HOST );
				if ( $host ) {
					$hosts[] = strtolower( $host );
				}
			}
		}
		return (array) apply_filters( 'mgio_cdn_hosts', $hosts );
	}
}
