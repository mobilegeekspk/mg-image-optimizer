<?php
/**
 * Dashboard tools: server check, end-to-end self-test, Imagify switch, cache purge.
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class Tools {

	public const TOOLS = [ 'recheck', 'selftest', 'takeover', 'giveback', 'purge', 'htaccess', 'clear-log', 'refresh-stats', 'reset-sizes' ];

	/**
	 * @return array{ok:bool,message:string,data?:mixed}
	 */
	public static function run( string $tool ): array {
		switch ( $tool ) {
			case 'recheck':
				$caps = Capabilities::get( true );
				return [
					'ok'      => isset( $caps['engines']['webp'] ),
					'message' => sprintf(
						/* translators: 1: WebP engine, 2: AVIF engine */
						__( 'WebP: %1$s. AVIF: %2$s.', 'mobile-geeks-image-optimizer' ),
						$caps['engines']['webp'] ?? __( 'not supported', 'mobile-geeks-image-optimizer' ),
						$caps['engines']['avif'] ?? __( 'not supported', 'mobile-geeks-image-optimizer' )
					),
					'data'    => self::server(),
				];
			case 'selftest':
				return self::self_test();
			case 'takeover':
				$ok = Integrations::imagify_set_delivery( false );
				return [
					'ok'      => $ok,
					'message' => $ok ? __( 'Imagify no longer adds <picture> tags. Mobile Geeks Image Optimizer serves WebP/AVIF now, and the page cache was cleared.', 'mobile-geeks-image-optimizer' ) : __( 'Imagify settings were not found.', 'mobile-geeks-image-optimizer' ),
				];
			case 'giveback':
				$ok = Integrations::imagify_set_delivery( true );
				return [
					'ok'      => $ok,
					'message' => $ok ? __( 'Imagify serves WebP again. Mobile Geeks Image Optimizer delivery is paused while Imagify does it.', 'mobile-geeks-image-optimizer' ) : __( 'Imagify settings were not found.', 'mobile-geeks-image-optimizer' ),
				];
			case 'purge':
				Integrations::purge();
				return [ 'ok' => true, 'message' => __( 'Page cache cleared.', 'mobile-geeks-image-optimizer' ) ];
			case 'htaccess':
				$ok = Htaccess::sync();
				return [
					'ok'      => $ok,
					'message' => $ok ? __( 'uploads/.htaccess rules written.', 'mobile-geeks-image-optimizer' ) : __( 'uploads/.htaccess is not writable.', 'mobile-geeks-image-optimizer' ),
				];
			case 'clear-log':
				Log::clear();
				return [ 'ok' => true, 'message' => __( 'Error log cleared.', 'mobile-geeks-image-optimizer' ) ];
			case 'reset-sizes':
				Sizes::forget();
				Integrations::purge();
				return [ 'ok' => true, 'message' => __( 'Learned image widths cleared. Pages use the theme\'s sizes again until visitors\' browsers measure the images again.', 'mobile-geeks-image-optimizer' ) ];
			case 'refresh-stats':
				Stats::get( true );
				return [ 'ok' => true, 'message' => __( 'Statistics recalculated.', 'mobile-geeks-image-optimizer' ) ];
		}
		return [ 'ok' => false, 'message' => __( 'Unknown tool.', 'mobile-geeks-image-optimizer' ) ];
	}

	/**
	 * Everything the dashboard shows about the server and other plugins.
	 */
	public static function server(): array {
		$caps = Capabilities::get();
		return [
			'engines'            => $caps['engines'],
			'versions'           => $caps['versions'],
			'php'                => $caps['php'],
			'errors'             => $caps['errors'],
			'action_scheduler'   => function_exists( 'as_schedule_single_action' ),
			'cloudflare'         => Integrations::cloudflare(),
			'wp_rocket'          => Integrations::wp_rocket(),
			'imagify_active'     => Integrations::imagify_active(),
			'imagify_delivering' => Integrations::imagify_delivering(),
			'delivery_active'    => Rewriter::enabled(),
			'htaccess_rewrite'   => Htaccess::has_rewrite(),
			'memory_limit'       => ini_get( 'memory_limit' ),
			'max_execution_time' => (int) ini_get( 'max_execution_time' ),
		];
	}

	/**
	 * Make a test photo, convert it, then download the WebP/AVIF copies over HTTP the way
	 * a browser would, and check the server sends the right Content-Type.
	 */
	public static function self_test(): array {
		$uploads = wp_get_upload_dir();
		$dir     = $uploads['basedir'] . '/mgio-selftest';
		$url     = $uploads['baseurl'] . '/mgio-selftest';
		$file    = $dir . '/selftest.jpg';
		$lines   = [];
		$ok      = true;

		if ( ! wp_mkdir_p( $dir ) ) {
			return [ 'ok' => false, 'message' => __( 'Cannot create a folder in uploads. Check folder permissions.', 'mobile-geeks-image-optimizer' ) ];
		}
		try {
			self::make_test_photo( $file );
			$row = Optimizer::file( $file, [ 'recompress' => false, 'webp' => true, 'avif' => true, 'force' => true ] );
			if ( '' !== $row['error'] ) {
				throw new \RuntimeException( $row['error'] );
			}
			$lines[] = sprintf( 'JPEG %s, %dx%d', size_format( $row['size'], 1 ), $row['w'], $row['h'] );
			foreach ( [ 'webp', 'avif' ] as $format ) {
				if ( ! Capabilities::supports( $format ) ) {
					$lines[] = strtoupper( $format ) . ': ' . __( 'not supported by this server', 'mobile-geeks-image-optimizer' );
					continue;
				}
				if ( ! $row[ $format ] ) {
					$lines[] = strtoupper( $format ) . ': ' . __( 'not kept (it was not smaller)', 'mobile-geeks-image-optimizer' );
					continue;
				}
				$response = wp_remote_get(
					$url . '/selftest.jpg.' . $format,
					[
						'timeout'             => 15,
						'limit_response_size' => 2048,
						'sslverify'           => apply_filters( 'https_local_ssl_verify', false ),
						'headers'             => [ 'Accept' => 'image/avif,image/webp,*/*' ],
					]
				);
				$type = is_wp_error( $response ) ? $response->get_error_message() : (string) wp_remote_retrieve_header( $response, 'content-type' );
				$good = str_starts_with( $type, 'image/' . $format );
				$ok   = $ok && $good;
				$lines[] = sprintf(
					'%s: %s (%s, q%d) — HTTP Content-Type: %s %s',
					strtoupper( $format ),
					size_format( $row[ $format ], 1 ),
					sprintf( '-%d%%', round( 100 * ( 1 - $row[ $format ] / max( 1, $row['size'] ) ) ) ),
					'webp' === $format ? $row['wq'] : $row['aq'],
					$type ?: '?',
					$good ? '✓' : '✗ ' . __( '(use Tools → "Write uploads/.htaccess rules" to fix MIME types on Apache)', 'mobile-geeks-image-optimizer' )
				);
			}
		} catch ( \Throwable $e ) {
			$ok      = false;
			$lines[] = __( 'Failed:', 'mobile-geeks-image-optimizer' ) . ' ' . $e->getMessage();
		} finally {
			foreach ( [ $file, "$file.webp", "$file.avif" ] as $path ) {
				if ( is_file( $path ) ) {
					wp_delete_file( $path );
				}
			}
			Fs::get()->rmdir( $dir );
		}
		return [ 'ok' => $ok, 'message' => implode( "\n", $lines ) ];
	}

	/**
	 * A 960x640 JPEG with gradients and fine detail, close to a real product photo for compression tests.
	 */
	private static function make_test_photo( string $file ): void {
		if ( function_exists( 'imagecreatetruecolor' ) ) {
			$im = imagecreatetruecolor( 960, 640 );
			for ( $y = 0; $y < 640; $y++ ) {
				$color = imagecolorallocate( $im, (int) ( 40 + $y / 4 ), (int) ( 90 + $y / 8 ), (int) ( 160 - $y / 6 ) );
				imageline( $im, 0, $y, 959, $y, $color );
			}
			$seed = 42;
			for ( $i = 0; $i < 1800; $i++ ) {
				$color = imagecolorallocatealpha( $im, self::noise( $seed, 0, 255 ), self::noise( $seed, 0, 255 ), self::noise( $seed, 0, 255 ), self::noise( $seed, 30, 110 ) );
				imagefilledellipse( $im, self::noise( $seed, 0, 959 ), self::noise( $seed, 0, 639 ), self::noise( $seed, 4, 60 ), self::noise( $seed, 4, 60 ), $color );
			}
			imagejpeg( $im, $file, 92 );
			return;
		}
		$im = new \Imagick();
		$im->newPseudoImage( 960, 640, 'plasma:fractal' );
		$im->setImageFormat( 'jpeg' );
		$im->setImageCompressionQuality( 92 );
		$im->writeImage( $file );
		$im->clear();
	}

	/**
	 * Small repeatable number generator for the test pictures, so every self-test encodes the same image.
	 */
	private static function noise( int &$seed, int $min, int $max ): int {
		$seed = ( $seed * 1103515245 + 12345 ) & 0x7fffffff;
		return $min + $seed % ( $max - $min + 1 );
	}
}
