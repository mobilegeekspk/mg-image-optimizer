<?php
/**
 * An image library wrapper that can load one image and encode it many times.
 *
 * @package MGIO
 */

namespace MGIO\Engine;

defined( 'ABSPATH' ) || exit;

interface Engine {

	/**
	 * Engine id: 'imagick' or 'gd'.
	 */
	public static function id(): string;

	/**
	 * Whether the library is loaded and can write this format ('jpeg', 'png', 'webp', 'avif').
	 */
	public static function can_write( string $format ): bool;

	/**
	 * Load a file. Throws \RuntimeException when the file cannot be decoded.
	 */
	public function load( string $path ): void;

	public function width(): int;

	public function height(): int;

	public function has_alpha(): bool;

	/**
	 * Encode the loaded image and return the bytes.
	 *
	 * @param string $format  'jpeg', 'png', 'webp' or 'avif'.
	 * @param int    $quality 1-100. 100 with $lossless means lossless where the format allows it.
	 * @param array  $opts    lossless (bool), speed (int, AVIF), strip (bool).
	 */
	public function encode( string $format, int $quality, array $opts = [] ): string;

	/**
	 * Estimated JPEG quality of the loaded file, or 0 when unknown.
	 */
	public function source_quality(): int;

	public function free(): void;
}
