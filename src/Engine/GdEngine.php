<?php
/**
 * GD engine. Used when Imagick is missing or cannot write a format.
 * GD drops all metadata, including the colour profile.
 *
 * @package MGIO
 */

namespace MGIO\Engine;

use MGIO\Image;

defined( 'ABSPATH' ) || exit;

final class GdEngine implements Engine {

	private ?\GdImage $im = null;

	private bool $alpha = false;

	private int $quality = 0;

	public static function id(): string {
		return 'gd';
	}

	public static function can_write( string $format ): bool {
		if ( ! function_exists( 'imagetypes' ) ) {
			return false;
		}
		return match ( $format ) {
			'jpeg'  => function_exists( 'imagejpeg' ) && (bool) ( imagetypes() & IMG_JPG ),
			'png'   => function_exists( 'imagepng' ) && (bool) ( imagetypes() & IMG_PNG ),
			'webp'  => function_exists( 'imagewebp' ) && (bool) ( imagetypes() & IMG_WEBP ),
			'avif'  => function_exists( 'imageavif' ) && defined( 'IMG_AVIF' ) && (bool) ( imagetypes() & IMG_AVIF ),
			default => false,
		};
	}

	public function load( string $path ): void {
		$this->free();
		$type = Image::type( $path );
		$im   = match ( $type ) {
			'jpeg'  => @imagecreatefromjpeg( $path ),
			'png'   => @imagecreatefrompng( $path ),
			'gif'   => @imagecreatefromgif( $path ),
			'webp'  => function_exists( 'imagecreatefromwebp' ) ? @imagecreatefromwebp( $path ) : false,
			default => false,
		};
		if ( ! $im instanceof \GdImage ) {
			throw new \RuntimeException( 'GD could not read the image.' );
		}
		if ( ! imageistruecolor( $im ) ) {
			imagepalettetotruecolor( $im );
		}
		imagealphablending( $im, false );
		imagesavealpha( $im, true );

		$this->alpha   = Image::has_alpha( $path );
		$this->quality = 'jpeg' === $type ? Image::jpeg_quality( $path ) : 0;
		$this->im      = $im;
	}

	public function width(): int {
		return $this->im ? imagesx( $this->im ) : 0;
	}

	public function height(): int {
		return $this->im ? imagesy( $this->im ) : 0;
	}

	public function has_alpha(): bool {
		return $this->alpha;
	}

	public function source_quality(): int {
		return $this->quality;
	}

	public function encode( string $format, int $quality, array $opts = [] ): string {
		if ( ! $this->im ) {
			throw new \RuntimeException( 'No image loaded.' );
		}
		$im = $this->im;
		// Progressive JPEG.
		imageinterlace( $im, 'jpeg' === $format );
		ob_start();
		try {
			$ok = match ( $format ) {
				'jpeg'  => imagejpeg( $im, null, $quality ),
				'png'   => imagepng( $im, null, 9 ),
				'webp'  => imagewebp( $im, null, ! empty( $opts['lossless'] ) && defined( 'IMG_WEBP_LOSSLESS' ) ? IMG_WEBP_LOSSLESS : $quality ),
				'avif'  => imageavif( $im, null, $quality, (int) ( $opts['speed'] ?? 6 ) ),
				default => false,
			};
		} finally {
			$bytes = (string) ob_get_clean();
			imageinterlace( $im, false );
		}
		if ( ! $ok || '' === $bytes ) {
			throw new \RuntimeException( esc_html( "GD could not encode $format." ) );
		}
		return $bytes;
	}

	public function free(): void {
		$this->im = null;
	}
}
