<?php
/**
 * Rules in wp-content/uploads/.htaccess (Apache only; ignored by Nginx).
 * Always: correct MIME types for .avif/.webp. Optional: serve WebP/AVIF by the browser's
 * Accept header for images the HTML rewrite cannot reach (CSS files). Not safe behind Cloudflare,
 * which caches one format for every visitor.
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class Htaccess {

	private const MARKER = 'Mobile Geeks Image Optimizer';

	public static function path(): string {
		return trailingslashit( wp_get_upload_dir()['basedir'] ) . '.htaccess';
	}

	public static function sync(): bool {
		return self::write( self::rules( (bool) Settings::get( 'htaccess' ) ) );
	}

	public static function remove(): bool {
		return self::write( [] );
	}

	public static function has_rewrite(): bool {
		$content = is_readable( self::path() ) ? (string) file_get_contents( self::path() ) : '';
		return str_contains( $content, 'mgio_ng' );
	}

	/**
	 * @return string[]
	 */
	public static function rules( bool $rewrite ): array {
		$lines = [
			'<IfModule mod_mime.c>',
			'AddType image/avif .avif',
			'AddType image/webp .webp',
			'</IfModule>',
		];
		if ( ! $rewrite ) {
			return $lines;
		}
		return array_merge(
			$lines,
			[
				'<IfModule mod_rewrite.c>',
				'RewriteEngine On',
				'RewriteCond %{HTTP_ACCEPT} image/avif',
				'RewriteCond %{REQUEST_FILENAME}.avif -f',
				'RewriteRule ^(.+)\.(jpe?g|png|gif|webp)$ $1.$2.avif [NC,T=image/avif,E=mgio_ng:1,L]',
				'RewriteCond %{HTTP_ACCEPT} image/webp',
				'RewriteCond %{REQUEST_FILENAME}.webp -f',
				'RewriteRule ^(.+)\.(jpe?g|png|gif)$ $1.$2.webp [NC,T=image/webp,E=mgio_ng:1,L]',
				'</IfModule>',
				'<IfModule mod_headers.c>',
				'<FilesMatch "\.(?i:jpe?g|png|gif|webp)$">',
				'Header merge Vary Accept',
				'</FilesMatch>',
				'</IfModule>',
			]
		);
	}

	private static function write( array $lines ): bool {
		$path = self::path();
		if ( ! is_file( $path ) && ! $lines ) {
			return true;
		}
		if ( ( is_file( $path ) && ! wp_is_writable( $path ) ) || ( ! is_file( $path ) && ! wp_is_writable( dirname( $path ) ) ) ) {
			return false;
		}
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		return (bool) insert_with_markers( $path, self::MARKER, $lines );
	}
}
