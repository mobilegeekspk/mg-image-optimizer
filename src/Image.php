<?php
/**
 * Small file-level helpers that read image headers without an image library.
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class Image {

	public const SOURCE_TYPES = [ 'jpeg', 'png', 'gif', 'webp' ];

	public const MIME_TYPES = [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ];

	/**
	 * Detect the real format from the first bytes, not the file extension.
	 */
	public static function type( string $path ): string {
		$head = (string) @file_get_contents( $path, false, null, 0, 32 );
		return self::type_from_bytes( $head );
	}

	public static function type_from_bytes( string $head ): string {
		return match ( true ) {
			str_starts_with( $head, "\xFF\xD8\xFF" )                                 => 'jpeg',
			str_starts_with( $head, "\x89PNG\r\n\x1A\n" )                            => 'png',
			str_starts_with( $head, 'GIF8' )                                         => 'gif',
			str_starts_with( $head, 'RIFF' ) && 'WEBP' === substr( $head, 8, 4 )     => 'webp',
			'ftyp' === substr( $head, 4, 4 ) && in_array( substr( $head, 8, 4 ), [ 'avif', 'avis' ], true ) => 'avif',
			default                                                                  => '',
		};
	}

	/**
	 * Animated GIF, APNG and animated WebP are skipped: converting them would keep only the first frame.
	 */
	public static function is_animated( string $path, string $type ): bool {
		if ( ! in_array( $type, [ 'gif', 'png', 'webp' ], true ) ) {
			return false;
		}
		$data = (string) @file_get_contents( $path );
		return match ( $type ) {
			'gif'  => preg_match_all( '#\x00\x21\xF9\x04.{4}\x00[\x2C\x21]#s', $data ) > 1,
			'png'  => false !== ( $pos = strpos( $data, 'acTL' ) ) && $pos < (int) strpos( $data, 'IDAT' ),
			'webp' => 'VP8X' === substr( $data, 12, 4 ) && ( ord( $data[20] ?? "\0" ) & 0x02 ),
		};
	}

	/**
	 * Whether the file can contain transparent pixels.
	 */
	public static function has_alpha( string $path ): bool {
		$type = self::type( $path );
		$head = (string) @file_get_contents( $path, false, null, 0, 64 );
		if ( 'png' === $type ) {
			$color_type = ord( $head[25] ?? "\0" );
			if ( 4 === $color_type || 6 === $color_type ) {
				return true;
			}
			$data = (string) @file_get_contents( $path );
			$idat = strpos( $data, 'IDAT' );
			$trns = strpos( $data, 'tRNS' );
			return false !== $trns && ( false === $idat || $trns < $idat );
		}
		if ( 'webp' === $type ) {
			$chunk = substr( $head, 12, 4 );
			if ( 'VP8X' === $chunk ) {
				return (bool) ( ord( $head[20] ?? "\0" ) & 0x10 );
			}
			if ( 'VP8L' === $chunk ) {
				// Bit 28 of the 32 bits after the signature byte is "alpha is used".
				$bits = unpack( 'V', substr( $head, 21, 4 ) )[1] ?? 0;
				return (bool) ( ( $bits >> 28 ) & 1 );
			}
			return false;
		}
		return 'gif' === $type;
	}

	/**
	 * Estimate the JPEG quality (1-100) from the luminance quantization table, the way libjpeg builds it.
	 * Returns 0 when it cannot be read.
	 */
	public static function jpeg_quality( string $path ): int {
		$data = (string) @file_get_contents( $path, false, null, 0, 65536 );
		$pos  = 2;
		$len  = strlen( $data );
		while ( $pos + 4 < $len ) {
			if ( "\xFF" !== $data[ $pos ] ) {
				return 0;
			}
			$marker = ord( $data[ $pos + 1 ] );
			$size   = ( ord( $data[ $pos + 2 ] ) << 8 ) | ord( $data[ $pos + 3 ] );
			if ( 0xDB === $marker ) {
				$precision = ord( $data[ $pos + 4 ] ) >> 4;
				if ( 0 !== $precision ) {
					return 0;
				}
				$table = array_map( 'ord', str_split( substr( $data, $pos + 5, 64 ) ) );
				return 64 === count( $table ) ? self::quality_from_table( $table ) : 0;
			}
			if ( 0xDA === $marker ) {
				return 0;
			}
			$pos += 2 + $size;
		}
		return 0;
	}

	private static function quality_from_table( array $table ): int {
		static $std = [ 16, 11, 10, 16, 24, 40, 51, 61, 12, 12, 14, 19, 26, 58, 60, 55, 14, 13, 16, 24, 40, 57, 69, 56, 14, 17, 22, 29, 51, 87, 80, 62, 18, 22, 37, 56, 68, 109, 103, 77, 24, 35, 55, 64, 81, 104, 113, 92, 49, 64, 78, 87, 103, 121, 120, 101, 72, 92, 95, 98, 112, 100, 103, 99 ];
		$actual = array_sum( $table );
		$best   = 0;
		$diff   = PHP_INT_MAX;
		for ( $q = 1; $q <= 100; $q++ ) {
			$scale = $q < 50 ? intdiv( 5000, $q ) : 200 - 2 * $q;
			$sum   = 0;
			foreach ( $std as $v ) {
				$sum += min( 255, max( 1, intdiv( $v * $scale + 50, 100 ) ) );
			}
			$d = abs( $sum - $actual );
			if ( $d < $diff ) {
				$diff = $d;
				$best = $q;
			}
		}
		return $best;
	}

	/**
	 * Write bytes atomically and give the file the same permissions WordPress uses for uploads.
	 */
	public static function write( string $path, string $bytes ): void {
		$fs  = Fs::get();
		$tmp = $path . '.mgio-tmp';
		if ( ! $fs->put_contents( $tmp, $bytes, Fs::file_mode() ) ) {
			throw new \RuntimeException( esc_html( 'Cannot write ' . basename( $path ) . '. Check folder permissions.' ) );
		}
		// Atomic replace: WP_Filesystem::move() deletes the old file first, so visitors (and CDNs)
		// could get a missing image for a moment. rename() swaps it in one step.
		if ( ! @rename( $tmp, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged
			wp_delete_file( $tmp );
			throw new \RuntimeException( esc_html( 'Cannot replace ' . basename( $path ) . '.' ) );
		}
		clearstatcache( true, $path );
	}
}
