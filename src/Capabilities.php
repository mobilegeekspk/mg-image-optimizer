<?php
/**
 * Finds out what this server can encode, by really encoding a tiny test image.
 * Some hosts list AVIF support but fail on the first real file, so a list is not enough.
 *
 * @package MGIO
 */

namespace MGIO;

use MGIO\Engine\Engine;
use MGIO\Engine\GdEngine;
use MGIO\Engine\ImagickEngine;

defined( 'ABSPATH' ) || exit;

final class Capabilities {

	private const OPTION = 'mgio_caps';

	private const ENGINES = [
		'imagick' => ImagickEngine::class,
		'gd'      => GdEngine::class,
	];

	// 16x16 RGBA PNG with a colour gradient and some transparent pixels.
	private const PROBE_PNG = 'iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAYAAAAf8/9hAAABdklEQVR42hXQQa1lIRRFwSvhS0ACEpCABCQwfEMkIAEJSEACEpCAg+5iUFnJHpwQvu9rv7+v/QtEEtlWtNLoDNvUxeZwbd/31/79EYikv/bLWqg0um3oZLE5tqvfFxwgEEP7Jc0UKs3WdTBZbNvRG96B6AAhtl/URKZQbU07g8mybT3c+A4kB1L7BY0kMsVWtdEZTNvSzeGmdyD7xOwFRBLZVrTS6Azb1MXmcPP7xOIFBCKp+EQtVBrdNnSy2BzbLe8F1QECsfpEzRQqzdZ1MFls29Fb34HmAKH5RE1kCtXWtDOYLNvWw23vQHeg+0SNJDLFVrXRGUzb0s3h9ndg+MThBUQS2Va00ugM29TF5nDH+8TpBQQiafpELVQa3TZ0stgc253vBcsBAnH5RM0UKs3WdTBZbNvRu96B7QBh+0RNZArV1rQzmCzb1sPd78Bx4PhEjSQyxVa10RlM29LN4Z534PrE6wVEEtlWtNLoDNvUxeZwbf8BwMVTs5XmZhwAAAAASUVORK5CYII=';

	private static ?array $cache = null;

	public static function get( bool $fresh = false ): array {
		if ( ! $fresh && null !== self::$cache ) {
			return self::$cache;
		}
		$saved = $fresh ? null : get_option( self::OPTION );
		if ( is_array( $saved ) && ( $saved['version'] ?? '' ) === MGIO_VERSION && ( $saved['checked'] ?? 0 ) > time() - DAY_IN_SECONDS ) {
			return self::$cache = $saved;
		}
		self::$cache = self::detect();
		update_option( self::OPTION, self::$cache, false );
		return self::$cache;
	}

	public static function forget(): void {
		self::$cache = null;
		delete_option( self::OPTION );
	}

	/**
	 * Engine class to use for a format, or null when no engine can write it.
	 *
	 * @return class-string<Engine>|null
	 */
	public static function engine_for( string $format ): ?string {
		$id = self::get()['engines'][ $format ] ?? null;
		return self::ENGINES[ $id ] ?? null;
	}

	public static function supports( string $format ): bool {
		return null !== self::engine_for( $format );
	}

	private static function detect(): array {
		$out = [
			'version'  => MGIO_VERSION,
			'checked'  => time(),
			'php'      => PHP_VERSION,
			'versions' => [
				'imagick' => class_exists( '\Imagick' ) ? ( \Imagick::getVersion()['versionString'] ?? 'yes' ) : '',
				'gd'      => function_exists( 'gd_info' ) ? ( gd_info()['GD Version'] ?? 'yes' ) : '',
			],
			'formats'  => [],
			'engines'  => [],
			'errors'   => [],
		];

		require_once ABSPATH . 'wp-admin/includes/file.php';
		$small = wp_tempnam( 'mgio-probe.png' );
		file_put_contents( $small, base64_decode( self::PROBE_PNG ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		// Some builds encode tiny images but return nothing for real photo sizes, so test one too.
		$photo = self::make_photo_probe();

		foreach ( self::ENGINES as $id => $class ) {
			foreach ( [ 'jpeg', 'png', 'webp', 'avif' ] as $format ) {
				$out['formats'][ $id ][ $format ] = false;
				if ( ! $class::can_write( $format ) ) {
					continue;
				}
				try {
					foreach ( array_filter( [ $small, $photo ] ) as $probe ) {
						$engine = new $class();
						$engine->load( $probe );
						$bytes = $engine->encode( $format, 70, [ 'speed' => 9 ] );
						$engine->free();
						if ( strlen( $bytes ) < 64 || Image::type_from_bytes( substr( $bytes, 0, 32 ) ) !== $format ) {
							throw new \RuntimeException( 'empty or invalid output for a ' . ( $probe === $photo ? '640x480 photo' : '16x16 image' ) );
						}
					}
					$out['formats'][ $id ][ $format ] = true;
				} catch ( \Throwable $e ) {
					$out['errors'][] = "$id $format: " . $e->getMessage();
				}
			}
		}
		wp_delete_file( $small );
		if ( $photo ) {
			wp_delete_file( $photo );
		}

		/**
		 * Engine preference. Imagick first: it keeps colour profiles.
		 *
		 * @param string[] $order Engine ids.
		 */
		$order = (array) apply_filters( 'mgio_engine_order', [ 'imagick', 'gd' ] );
		foreach ( [ 'jpeg', 'png', 'webp', 'avif' ] as $format ) {
			foreach ( $order as $id ) {
				if ( ! empty( $out['formats'][ $id ][ $format ] ) ) {
					$out['engines'][ $format ] = $id;
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * A 640x480 PNG with shapes, or null when no library can draw one.
	 */
	private static function make_photo_probe(): ?string {
		$path = wp_tempnam( 'mgio-probe-photo.png' );
		try {
			if ( function_exists( 'imagecreatetruecolor' ) ) {
				$im = imagecreatetruecolor( 640, 480 );
				$seed = 3;
				for ( $i = 0; $i < 300; $i++ ) {
					imagefilledellipse( $im, self::noise( $seed, 0, 639 ), self::noise( $seed, 0, 479 ), self::noise( $seed, 6, 90 ), self::noise( $seed, 6, 90 ), imagecolorallocate( $im, self::noise( $seed, 0, 255 ), self::noise( $seed, 0, 255 ), self::noise( $seed, 0, 255 ) ) );
				}
				imagepng( $im, $path );
				return $path;
			}
			if ( class_exists( '\Imagick' ) ) {
				$im = new \Imagick();
				$im->newPseudoImage( 640, 480, 'plasma:fractal' );
				$im->setImageFormat( 'png' );
				$im->writeImage( $path );
				$im->clear();
				return $path;
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		wp_delete_file( $path );
		return null;
	}

	/**
	 * Small repeatable number generator for the test pictures, so every self-test encodes the same image.
	 */
	private static function noise( int &$seed, int $min, int $max ): int {
		$seed = ( $seed * 1103515245 + 12345 ) & 0x7fffffff;
		return $min + $seed % ( $max - $min + 1 );
	}
}
