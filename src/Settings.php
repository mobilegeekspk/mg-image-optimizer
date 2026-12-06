<?php
/**
 * Plugin settings: defaults, storage and sanitizing.
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class Settings {

	public const OPTION = 'mgio_settings';

	public const DEFAULTS = [
		'auto_optimize'        => true,
		'level'                => 'smart',
		'recompress_originals' => true,
		'webp'                 => true,
		'avif'                 => true,
		'budget'               => true,
		'budget_bpp'           => 0.14,
		'max_width'            => 2560,
		'strip_metadata'       => true,
		'backup'               => true,
		'skip_sizes'           => [],
		'delivery'             => 'picture',
		'css_backgrounds'      => true,
		'add_srcset'           => true,
		// Measures image widths in visitors' browsers, so the site owner has to turn it on.
		'learn_sizes'          => false,
		'woo_swap'             => true,
		'found_images'         => true,
		'exclude'              => '',
		'htaccess'             => false,
		'avif_speed'           => 6,
	];

	/**
	 * Start quality and lowest quality the budget search may use, per level and format.
	 * Lossless keeps WebP lossless and AVIF near-lossless, and never re-encodes JPEG.
	 */
	private const QUALITY = [
		'smart'    => [ 'jpeg' => [ 82, 82 ], 'webp' => [ 80, 62 ], 'avif' => [ 60, 42 ] ],
		'lossy'    => [ 'jpeg' => [ 74, 74 ], 'webp' => [ 72, 55 ], 'avif' => [ 50, 35 ] ],
		'lossless' => [ 'jpeg' => [ 0, 0 ], 'webp' => [ 100, 100 ], 'avif' => [ 90, 90 ] ],
	];

	private static ?array $cache = null;

	public static function all(): array {
		if ( null === self::$cache ) {
			$saved       = get_option( self::OPTION, [] );
			self::$cache = array_merge( self::DEFAULTS, is_array( $saved ) ? $saved : [] );
		}
		return self::$cache;
	}

	public static function get( string $key ): mixed {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Change some settings and keep the rest.
	 */
	public static function update( array $values ): array {
		return self::store( self::sanitize( array_merge( self::all(), $values ) ) );
	}

	/**
	 * Save a full settings form, where a missing checkbox means "off".
	 */
	public static function save_form( array $posted ): array {
		return self::store( self::sanitize( $posted ) );
	}

	private static function store( array $clean ): array {
		$old = self::all();
		update_option( self::OPTION, $clean, true );
		self::$cache = null;
		do_action( 'mgio_settings_updated', $clean, $old );
		return $clean;
	}

	public static function sanitize( array $in ): array {
		$out = self::DEFAULTS;
		foreach ( self::DEFAULTS as $key => $default ) {
			if ( ! array_key_exists( $key, $in ) ) {
				// Unchecked checkboxes are absent from a submitted form.
				if ( is_bool( $default ) ) {
					$out[ $key ] = false;
				}
				continue;
			}
			$value = $in[ $key ];
			$out[ $key ] = match ( true ) {
				is_bool( $default )  => (bool) $value,
				is_int( $default )   => (int) $value,
				is_float( $default ) => (float) $value,
				is_array( $default ) => array_values( array_filter( array_map( 'sanitize_key', (array) $value ) ) ),
				default              => is_string( $value ) ? $value : $default,
			};
		}

		$out['level']      = in_array( $out['level'], [ 'smart', 'lossy', 'lossless' ], true ) ? $out['level'] : 'smart';
		$out['delivery']   = in_array( $out['delivery'], [ 'picture', 'off' ], true ) ? $out['delivery'] : 'picture';
		$out['budget_bpp'] = min( 0.16, max( 0.05, $out['budget_bpp'] ) );
		$out['max_width']  = 0 === $out['max_width'] ? 0 : min( 10000, max( 640, $out['max_width'] ) );
		$out['avif_speed'] = min( 9, max( 0, $out['avif_speed'] ) );
		$out['exclude']    = sanitize_textarea_field( $out['exclude'] );

		return $out;
	}

	/**
	 * @return array{0:int,1:int} Start quality and floor.
	 */
	public static function quality( string $format ): array {
		$level = self::get( 'level' );
		return self::QUALITY[ $level ][ $format ] ?? self::QUALITY['smart'][ $format ];
	}

	public static function is_lossless(): bool {
		return 'lossless' === self::get( 'level' );
	}

	/**
	 * Exclusion patterns, one per line.
	 *
	 * @return string[]
	 */
	public static function exclusions(): array {
		$lines = preg_split( '/\R/', (string) self::get( 'exclude' ) ) ?: [];
		return array_values( array_filter( array_map( 'trim', $lines ), 'strlen' ) );
	}
}
