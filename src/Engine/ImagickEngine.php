<?php
/**
 * Imagick engine. Preferred: it keeps the colour profile and controls WebP/AVIF options.
 *
 * @package MGIO
 */

namespace MGIO\Engine;

use MGIO\Image;

defined( 'ABSPATH' ) || exit;

final class ImagickEngine implements Engine {

	private ?\Imagick $im = null;

	private ?string $icc = null;

	private bool $alpha = false;

	private int $quality = 0;

	public static function id(): string {
		return 'imagick';
	}

	public static function can_write( string $format ): bool {
		static $formats = null;
		if ( ! class_exists( '\Imagick' ) ) {
			return false;
		}
		if ( null === $formats ) {
			try {
				$formats = array_map( 'strtoupper', \Imagick::queryFormats() );
			} catch ( \Throwable $e ) {
				$formats = [];
			}
		}
		return in_array( strtoupper( $format ), $formats, true );
	}

	public function load( string $path ): void {
		$this->free();
		try {
			$im = new \Imagick( $path );
			if ( $im->getNumberImages() > 1 ) {
				$im->setIteratorIndex( 0 );
				$im = $im->getImage();
			}
		} catch ( \Throwable $e ) {
			throw new \RuntimeException( esc_html( 'Imagick could not read the image: ' . $e->getMessage() ) );
		}

		$orientation = $im->getImageOrientation();
		if ( ! in_array( $orientation, [ \Imagick::ORIENTATION_UNDEFINED, \Imagick::ORIENTATION_TOPLEFT ], true ) ) {
			$im->clear();
			throw new \RuntimeException( 'Image has an EXIF rotation flag; skipped so it is not shown sideways.' );
		}

		if ( \Imagick::COLORSPACE_CMYK === $im->getImageColorspace() ) {
			$im->transformImageColorspace( \Imagick::COLORSPACE_SRGB );
		}
		if ( $im->getImageDepth() > 8 ) {
			$im->setImageDepth( 8 );
		}

		try {
			$this->icc = $im->getImageProfiles( 'icc', true )['icc'] ?? null;
		} catch ( \Throwable $e ) {
			$this->icc = null;
		}

		$this->alpha = $im->getImageAlphaChannel() && Image::has_alpha( $path ) && ! $this->is_opaque( $im );
		if ( ! $this->alpha && $im->getImageAlphaChannel() ) {
			$im->setImageAlphaChannel( \Imagick::ALPHACHANNEL_OFF );
		}

		$this->quality = 'jpeg' === Image::type( $path ) ? Image::jpeg_quality( $path ) : 0;
		$this->im      = $im;
	}

	/**
	 * A PNG can have an alpha channel where every pixel is solid. Encoding that alpha wastes bytes.
	 */
	private function is_opaque( \Imagick $im ): bool {
		try {
			$range = $im->getImageChannelRange( \Imagick::CHANNEL_ALPHA );
			$max   = \Imagick::getQuantum();
			return isset( $range['minima'] ) && $range['minima'] >= $max * 0.999;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	public function width(): int {
		return $this->im ? $this->im->getImageWidth() : 0;
	}

	public function height(): int {
		return $this->im ? $this->im->getImageHeight() : 0;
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
		$im = clone $this->im;
		try {
			if ( ! empty( $opts['strip'] ) ) {
				$im->stripImage();
				if ( $this->icc ) {
					$im->profileImage( 'icc', $this->icc );
				}
			}
			switch ( $format ) {
				case 'jpeg':
					$im->setImageFormat( 'jpeg' );
					$im->setImageCompression( \Imagick::COMPRESSION_JPEG );
					$im->setImageCompressionQuality( $quality );
					$im->setInterlaceScheme( \Imagick::INTERLACE_PLANE );
					$im->setImageInterlaceScheme( \Imagick::INTERLACE_PLANE );
					$im->setSamplingFactors( [ '2x2', '1x1', '1x1' ] );
					$im->setOption( 'jpeg:optimize-coding', 'true' );
					break;
				case 'png':
					$im->setImageFormat( 'png' );
					$im->setOption( 'png:compression-level', '9' );
					$im->setOption( 'png:compression-filter', '5' );
					$im->setOption( 'png:compression-strategy', '1' );
					break;
				case 'webp':
					$im->setImageFormat( 'webp' );
					$im->setImageCompressionQuality( $quality );
					$im->setOption( 'webp:method', '5' );
					$im->setOption( 'webp:use-sharp-yuv', 'true' );
					$im->setOption( 'webp:lossless', empty( $opts['lossless'] ) ? 'false' : 'true' );
					if ( $this->alpha ) {
						$im->setOption( 'webp:alpha-quality', '90' );
					}
					break;
				case 'avif':
					$im->setImageFormat( 'avif' );
					$im->setImageCompressionQuality( $quality );
					$im->setOption( 'heic:speed', (string) ( $opts['speed'] ?? 6 ) );
					$im->setOption( 'heic:chroma', '420' );
					break;
				default:
					throw new \RuntimeException( "Unknown format $format." );
			}
			$blob = $im->getImageBlob();
		} catch ( \ImagickException $e ) {
			throw new \RuntimeException( esc_html( "Imagick could not encode $format: " . $e->getMessage() ) );
		} finally {
			$im->clear();
		}
		if ( '' === $blob ) {
			throw new \RuntimeException( esc_html( "Imagick returned an empty $format file." ) );
		}
		return $blob;
	}

	public function free(): void {
		if ( $this->im ) {
			$this->im->clear();
			$this->im = null;
		}
		$this->icc = null;
	}
}
