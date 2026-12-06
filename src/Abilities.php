<?php
/**
 * WordPress Abilities API (WP 6.9+). Lets an AI client using the MCP Adapter read stats,
 * optimize or restore images and run the bulk job, like Imagify's MCP abilities.
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class Abilities {

	public static function init(): void {
		add_action( 'wp_abilities_api_categories_init', [ self::class, 'category' ] );
		add_action( 'wp_abilities_api_init', [ self::class, 'register' ] );
	}

	public static function category(): void {
		if ( function_exists( 'wp_register_ability_category' ) ) {
			wp_register_ability_category(
				'mgio',
				[
					'label'       => __( 'Mobile Geeks Image Optimizer', 'mobile-geeks-image-optimizer' ),
					'description' => __( 'Image compression, WebP/AVIF creation and delivery.', 'mobile-geeks-image-optimizer' ),
				]
			);
		}
	}

	public static function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		$media_id = [
			'type'       => 'object',
			'properties' => [ 'media_id' => [ 'type' => 'integer', 'description' => 'Attachment ID.' ] ],
			'required'   => [ 'media_id' ],
		];

		self::add(
			'mgio/get-status',
			__( 'Get optimizer status', 'mobile-geeks-image-optimizer' ),
			__( 'Library totals (optimized, remaining, errors, done only by Imagify), bytes saved, WebP/AVIF counts, files still flagged by Lighthouse, bulk progress, and what the server can encode.', 'mobile-geeks-image-optimizer' ),
			null,
			static fn() => Rest::payload( true ),
			true
		);
		self::add(
			'mgio/get-media-status',
			__( 'Get image status', 'mobile-geeks-image-optimizer' ),
			__( 'Per-file result for one attachment: sizes before/after, WebP/AVIF sizes and quality, bytes per pixel and Lighthouse pass/fail.', 'mobile-geeks-image-optimizer' ),
			$media_id,
			static fn( $in ) => [ 'summary' => Attachment::summary( (int) $in['media_id'] ), 'data' => Attachment::data( (int) $in['media_id'] ) ],
			true,
			'upload_files'
		);
		self::add(
			'mgio/optimize-media',
			__( 'Optimize image', 'mobile-geeks-image-optimizer' ),
			__( 'Optimize one attachment now: compress, create WebP/AVIF within the Lighthouse budget. Set force to re-create WebP/AVIF.', 'mobile-geeks-image-optimizer' ),
			[
				'type'       => 'object',
				'properties' => [
					'media_id' => [ 'type' => 'integer' ],
					'force'    => [ 'type' => 'boolean', 'default' => false ],
				],
				'required'   => [ 'media_id' ],
			],
			static function ( $in ) {
				$result = Attachment::process( (int) $in['media_id'], [ 'force' => ! empty( $in['force'] ) ] );
				Stats::forget();
				return is_wp_error( $result ) ? $result : Attachment::summary( (int) $in['media_id'] );
			},
			false,
			'upload_files'
		);
		self::add(
			'mgio/restore-media',
			__( 'Restore image', 'mobile-geeks-image-optimizer' ),
			__( 'Put the original file back, rebuild thumbnails and delete WebP/AVIF copies for one attachment.', 'mobile-geeks-image-optimizer' ),
			$media_id,
			static function ( $in ) {
				$result = Attachment::restore( (int) $in['media_id'] );
				Stats::forget();
				return is_wp_error( $result ) ? $result : [ 'restored' => true ];
			},
			false,
			'upload_files',
			true
		);
		self::add(
			'mgio/bulk-optimize',
			__( 'Bulk optimize', 'mobile-geeks-image-optimizer' ),
			__( 'Start, stop or check the background bulk run. scope: missing (default: not optimized yet, includes Imagify-only images), errors, or all (re-create everything).', 'mobile-geeks-image-optimizer' ),
			[
				'type'       => 'object',
				'properties' => [
					'action' => [ 'type' => 'string', 'enum' => [ 'start', 'stop', 'status' ] ],
					'scope'  => [ 'type' => 'string', 'enum' => Queue::SCOPES, 'default' => 'missing' ],
				],
				'required'   => [ 'action' ],
			],
			static fn( $in ) => match ( $in['action'] ) {
				'start' => Queue::start( (string) ( $in['scope'] ?? 'missing' ) ),
				'stop'  => Queue::stop(),
				default => Queue::state(),
			}
		);
		self::add(
			'mgio/get-settings',
			__( 'Get optimizer settings', 'mobile-geeks-image-optimizer' ),
			__( 'All Mobile Geeks Image Optimizer settings.', 'mobile-geeks-image-optimizer' ),
			null,
			static fn() => Settings::all(),
			true
		);
		self::add(
			'mgio/update-settings',
			__( 'Update optimizer settings', 'mobile-geeks-image-optimizer' ),
			/* translators: %s: list of setting keys */
			sprintf( __( 'Change some settings; others stay as they are. Keys: %s.', 'mobile-geeks-image-optimizer' ), implode( ', ', array_keys( Settings::DEFAULTS ) ) ),
			[
				'type'       => 'object',
				'properties' => [ 'settings' => [ 'type' => 'object' ] ],
				'required'   => [ 'settings' ],
			],
			static fn( $in ) => Settings::update( array_intersect_key( (array) $in['settings'], Settings::DEFAULTS ) )
		);
		self::add(
			'mgio/run-tool',
			__( 'Run optimizer tool', 'mobile-geeks-image-optimizer' ),
			__( 'selftest: convert a test photo and check the server sends WebP/AVIF with the right type. recheck: detect encoders again. takeover: stop Imagify\'s <picture> output so this plugin serves images. giveback: the reverse. purge: clear page cache. refresh-stats, htaccess, clear-log.', 'mobile-geeks-image-optimizer' ),
			[
				'type'       => 'object',
				'properties' => [ 'tool' => [ 'type' => 'string', 'enum' => Tools::TOOLS ] ],
				'required'   => [ 'tool' ],
			],
			static fn( $in ) => Tools::run( (string) $in['tool'] )
		);
	}

	private static function add( string $name, string $label, string $description, ?array $input, callable $run, bool $readonly = false, string $cap = 'manage_options', bool $destructive = false ): void {
		$args = [
			'label'               => $label,
			'description'         => $description,
			'category'            => 'mgio',
			'execute_callback'    => static fn( $input = null ) => $run( is_array( $input ) ? $input : [] ),
			// Abilities for one image also need the right to edit that image, as the Media Library buttons do.
			'permission_callback' => static fn( $input = null ) => current_user_can( $cap )
				&& ( 'upload_files' !== $cap || current_user_can( 'edit_post', (int) ( is_array( $input ) ? $input['media_id'] ?? 0 : 0 ) ) ),
			'meta'                => [
				'show_in_rest' => true,
				'mcp'          => [ 'public' => true ],
				'annotations'  => [
					'readonly'    => $readonly,
					'destructive' => $destructive,
					'idempotent'  => $readonly,
				],
			],
		];
		if ( $input ) {
			$args['input_schema'] = $input;
		}
		wp_register_ability( $name, $args );
	}
}
