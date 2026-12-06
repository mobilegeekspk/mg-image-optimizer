<?php
/**
 * Optimizes one image file: re-compresses it in place and writes file.ext.webp / file.ext.avif next to it.
 * The .ext.webp naming is the same as Imagify's, so Imagify's existing files are reused.
 *
 * @package MGIO
 */

namespace MGIO;

use MGIO\Engine\Engine;

defined( 'ABSPATH' ) || exit;

final class Optimizer {

	/**
	 * Lighthouse "Improve image delivery" flags an image above 2/12 byte per pixel
	 * when the saving is over 4 KiB (Chrome DevTools ImageDelivery insight).
	 */
	public const LIGHTHOUSE_BPP = 2 / 12;

	public const LIGHTHOUSE_SLACK = 4096;

	/**
	 * Largest image we will decode, in pixels (about 8000 x 7500).
	 */
	private const MAX_PIXELS = 60000000;

	/**
	 * Byte budget for an image of this size. Files above it are re-encoded at lower quality.
	 * The configured bytes per pixel (below Lighthouse's 1/6) plus Lighthouse's 4 KiB allowance
	 * minus 512 bytes: large photos keep the bytes-per-pixel margin, small logos keep high quality,
	 * and every file stays under Lighthouse's limit.
	 */
	public static function budget( int $width, int $height ): int {
		if ( ! Settings::get( 'budget' ) || Settings::is_lossless() ) {
			return PHP_INT_MAX;
		}
		return (int) floor( $width * $height * (float) Settings::get( 'budget_bpp' ) ) + self::LIGHTHOUSE_SLACK - 512;
	}

	/**
	 * Whether Lighthouse would flag a file of this size for compression.
	 */
	public static function lighthouse_flags( int $bytes, int $width, int $height ): bool {
		$ideal = (int) round( $width * $height * self::LIGHTHOUSE_BPP );
		return $bytes - $ideal > self::LIGHTHOUSE_SLACK;
	}

	/**
	 * @param string $path File to optimize.
	 * @param array  $args {
	 *     @type bool $recompress Re-compress the file in its own format.
	 *     @type bool $webp       Write file.ext.webp.
	 *     @type bool $avif       Write file.ext.avif.
	 *     @type bool $force      Re-encode next-gen files even if they already pass.
	 *     @type callable|null $before_write Called with the path right before the file itself is overwritten (backup).
	 * }
	 * @return array Result row stored in the attachment data.
	 */
	public static function file( string $path, array $args ): array {
		$args = array_merge( [ 'recompress' => true, 'webp' => true, 'avif' => true, 'force' => false, 'before_write' => null ], $args );
		$r    = [
			'file'  => basename( $path ),
			'orig'  => 0,
			'size'  => 0,
			'webp'  => 0,
			'avif'  => 0,
			'wq'    => 0,
			'aq'    => 0,
			'w'     => 0,
			'h'     => 0,
			'recompressed' => false,
			'error' => '',
			'note'  => '',
		];

		clearstatcache( true, $path );
		if ( ! is_file( $path ) ) {
			$r['error'] = 'File not found.';
			return $r;
		}
		$r['orig'] = $r['size'] = (int) filesize( $path );

		$type = Image::type( $path );
		if ( ! in_array( $type, Image::SOURCE_TYPES, true ) ) {
			$r['note'] = 'avif' === $type ? 'Already AVIF.' : 'Not a supported image.';
			return $r;
		}
		if ( Image::is_animated( $path, $type ) ) {
			$r['note'] = 'Animated image kept as it is.';
			return $r;
		}
		$dims = @getimagesize( $path );
		if ( ! $dims ) {
			$r['error'] = 'Cannot read image size.';
			return $r;
		}
		[ $r['w'], $r['h'] ] = [ (int) $dims[0], (int) $dims[1] ];
		if ( $r['w'] * $r['h'] > self::MAX_PIXELS ) {
			$r['note'] = 'Image too large to process safely.';
			return $r;
		}

		$ctx = [
			'budget'   => self::budget( $r['w'], $r['h'] ),
			'lossless' => Settings::is_lossless(),
			'speed'    => (int) Settings::get( 'avif_speed' ),
			'strip'    => (bool) Settings::get( 'strip_metadata' ),
			'type'     => $type,
			'pixels'   => $r['w'] * $r['h'],
		];

		/** @var Engine[] $engines Loaded engines, by id, so each library decodes the file once. */
		$engines = [];
		$load    = static function ( string $format ) use ( &$engines, $path ): ?Engine {
			$class = Capabilities::engine_for( $format );
			if ( ! $class ) {
				return null;
			}
			$id = $class::id();
			if ( ! isset( $engines[ $id ] ) ) {
				$engine = new $class();
				$engine->load( $path );
				$engines[ $id ] = $engine;
			}
			return $engines[ $id ];
		};

		// Each step can fail on its own (one format unsupported for this file) without losing the others.
		$problems = [];
		if ( $args['recompress'] ) {
			try {
				self::recompress( $path, $r, $ctx, $load, $args['before_write'] );
			} catch ( \Throwable $e ) {
				$problems[] = $e->getMessage();
			}
		}
		foreach ( [ 'webp', 'avif' ] as $format ) {
			if ( ! $args[ $format ] || ( 'webp' === $format && 'webp' === $type ) ) {
				continue;
			}
			$ceiling = 'avif' === $format && $r['webp'] > 0 ? min( $r['size'], $r['webp'] ) : $r['size'];
			$q_key   = 'webp' === $format ? 'wq' : 'aq';
			try {
				$r[ $format ] = self::nextgen( $path, $format, $ceiling, $args['force'], $ctx, $load, $r[ $q_key ] );
			} catch ( \Throwable $e ) {
				$r[ $q_key ] = 0;
				$problems[]  = strtoupper( $format ) . ': ' . $e->getMessage();
			}
		}
		foreach ( $engines as $engine ) {
			$engine->free();
		}

		if ( $problems ) {
			$produced = $r['recompressed'] || $r['webp'] || $r['avif'] || is_file( "$path.webp" ) || is_file( "$path.avif" );
			// Nothing came out of this file: that is an error. Otherwise it is a note.
			$r[ $produced ? 'note' : 'error' ] = implode( ' ', array_unique( $problems ) );
		}
		return $r;
	}

	/**
	 * Re-compress in the file's own format. JPEG only when it was saved above our quality,
	 * PNG losslessly, WebP only when it is over the byte budget.
	 */
	private static function recompress( string $path, array &$r, array $ctx, callable $load, ?callable $before_write ): void {
		$bytes = null;
		switch ( $ctx['type'] ) {
			case 'jpeg':
				if ( $ctx['lossless'] ) {
					return;
				}
				[ $quality ] = Settings::quality( 'jpeg' );
				$source_q    = Image::jpeg_quality( $path );
				if ( $source_q && $source_q <= $quality + 2 ) {
					return;
				}
				$engine = $load( 'jpeg' );
				$bytes  = $engine?->encode( 'jpeg', $quality, [ 'strip' => $ctx['strip'] ] );
				break;
			case 'png':
				$engine = $load( 'png' );
				$bytes  = $engine?->encode( 'png', 100, [ 'strip' => $ctx['strip'] ] );
				break;
			case 'webp':
				if ( $r['orig'] <= $ctx['budget'] ) {
					return;
				}
				$engine = $load( 'webp' );
				if ( $engine ) {
					[ $bytes, $r['wq'] ] = self::fit( $engine, 'webp', $ctx );
				}
				break;
		}
		// Keep the new file only when it saves at least 3%.
		if ( null !== $bytes && strlen( $bytes ) < $r['orig'] * 0.97 ) {
			if ( $before_write ) {
				$before_write( $path );
			}
			Image::write( $path, $bytes );
			$r['size']         = strlen( $bytes );
			$r['recompressed'] = true;
		}
	}

	/**
	 * Write path.webp or path.avif. Returns its size, or 0 when no file is kept.
	 *
	 * @param int $ceiling The copy must be smaller than this, or it is not worth serving.
	 */
	private static function nextgen( string $path, string $format, int $ceiling, bool $force, array $ctx, callable $load, int &$quality ): int {
		$target = $path . '.' . $format;

		// Keep an existing copy (ours or Imagify's) that already passes.
		clearstatcache( true, $target );
		if ( ! $force && is_file( $target ) ) {
			$size = (int) filesize( $target );
			if ( $size > 0 && $size <= $ctx['budget'] && $size < $ceiling ) {
				return $size;
			}
		}

		$engine = $load( $format );
		if ( ! $engine ) {
			return 0;
		}
		[ $bytes, $quality ] = self::fit( $engine, $format, $ctx );

		if ( strlen( $bytes ) >= $ceiling ) {
			// A bigger copy would make the page heavier. Remove any old one.
			if ( is_file( $target ) ) {
				wp_delete_file( $target );
			}
			$quality = 0;
			return 0;
		}
		Image::write( $target, $bytes );
		return strlen( $bytes );
	}

	/**
	 * Encode at the level's quality. If the result is over the byte budget, binary-search
	 * down to the quality floor for the highest quality that fits.
	 *
	 * @return array{0:string,1:int} Bytes and the quality used.
	 */
	private static function fit( Engine $engine, string $format, array $ctx ): array {
		[ $quality, $floor ] = Settings::quality( $format );
		$opts                = [ 'speed' => $ctx['speed'], 'strip' => $ctx['strip'], 'lossless' => false ];

		if ( $ctx['lossless'] ) {
			$opts['lossless'] = 'webp' === $format;
			return [ $engine->encode( $format, $quality, $opts ), $quality ];
		}

		$best = [ $engine->encode( $format, $quality, $opts ), $quality ];
		if ( strlen( $best[0] ) > $ctx['budget'] ) {
			$lo    = $floor;
			$hi    = $quality - 1;
			$found = null;
			for ( $tries = 0; $lo <= $hi && $tries < 4; $tries++ ) {
				$mid   = intdiv( $lo + $hi + 1, 2 );
				$bytes = $engine->encode( $format, $mid, $opts );
				if ( strlen( $bytes ) <= $ctx['budget'] ) {
					$found = [ $bytes, $mid ];
					$lo    = $mid + 1;
				} else {
					$hi = $mid - 1;
				}
			}
			$best = $found ?? [ $engine->encode( $format, $floor, $opts ), $floor ];
		}

		// Flat graphics (logos, icons) are often smaller as lossless WebP.
		if ( 'webp' === $format && in_array( $ctx['type'], [ 'png', 'gif' ], true ) && $ctx['pixels'] <= 2000000 ) {
			$opts['lossless'] = true;
			$lossless         = $engine->encode( 'webp', 100, $opts );
			if ( strlen( $lossless ) < strlen( $best[0] ) ) {
				$best = [ $lossless, 100 ];
			}
		}
		return $best;
	}
}
