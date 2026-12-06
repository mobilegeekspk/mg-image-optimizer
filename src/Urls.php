<?php
/**
 * Maps image URLs in page HTML to files in the uploads folder.
 * Handles http/https, www/non-www, protocol-relative, root-relative and CDN host URLs.
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class Urls {

	private static ?array $ctx = null;

	public static function reset(): void {
		self::$ctx = null;
	}

	private static function ctx(): array {
		if ( null !== self::$ctx ) {
			return self::$ctx;
		}
		$uploads = wp_get_upload_dir();
		$parts   = wp_parse_url( $uploads['baseurl'] );
		$hosts   = [];
		foreach ( [ $uploads['baseurl'], home_url(), site_url() ] as $url ) {
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( $host ) {
				$hosts[] = $host;
				$hosts[] = str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : 'www.' . $host;
			}
		}
		return self::$ctx = [
			'hosts' => array_values( array_unique( array_merge( $hosts, Integrations::cdn_hosts() ) ) ),
			'path'  => rtrim( (string) ( $parts['path'] ?? '' ), '/' ) . '/',
			'dir'   => rtrim( $uploads['basedir'], '/' ) . '/',
		];
	}

	/**
	 * Absolute file path for an uploads URL, or null when the URL is not a local upload.
	 */
	public static function to_path( string $url ): ?string {
		$url = html_entity_decode( trim( $url ), ENT_QUOTES | ENT_HTML5 );
		$url = (string) preg_replace( '/[?#].*$/s', '', $url );
		if ( '' === $url || str_starts_with( $url, 'data:' ) ) {
			return null;
		}
		$ctx = self::ctx();
		if ( str_starts_with( $url, '//' ) ) {
			$url = 'https:' . $url;
		}
		if ( str_starts_with( $url, '/' ) ) {
			$path = $url;
		} else {
			$parts = wp_parse_url( $url );
			if ( empty( $parts['host'] ) || ! in_array( strtolower( $parts['host'] ), $ctx['hosts'], true ) ) {
				return null;
			}
			$path = (string) ( $parts['path'] ?? '' );
		}
		if ( ! str_starts_with( $path, $ctx['path'] ) ) {
			return null;
		}
		$relative = rawurldecode( substr( $path, strlen( $ctx['path'] ) ) );
		if ( '' === $relative || str_contains( $relative, '..' ) || str_contains( $relative, "\0" ) ) {
			return null;
		}
		return $ctx['dir'] . $relative;
	}

	/**
	 * Path relative to the uploads folder, e.g. "2026/10/photo.jpg".
	 */
	public static function relative( string $path ): string {
		$dir = self::ctx()['dir'];
		return str_starts_with( $path, $dir ) ? substr( $path, strlen( $dir ) ) : $path;
	}

	/**
	 * Split a URL into the part before the query string and the query string (with "?").
	 *
	 * @return array{0:string,1:string}
	 */
	public static function split( string $url ): array {
		$pos = strcspn( $url, '?#' );
		return [ substr( $url, 0, $pos ), substr( $url, $pos ) ];
	}

	/**
	 * Full URL of a page on this site from its path, without query string: page caches keep one
	 * copy per path. Empty for an empty path.
	 */
	public static function page( string $path ): string {
		$path = self::split( $path )[0];
		if ( '' === $path ) {
			return '';
		}
		$home = wp_parse_url( home_url( '/' ) );
		$port = isset( $home['port'] ) ? ':' . $home['port'] : '';
		return $home['scheme'] . '://' . $home['host'] . $port . '/' . ltrim( $path, '/' );
	}
}
