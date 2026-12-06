<?php
/**
 * REST API used by the dashboard and the Media Library buttons: /wp-json/mgio/v1/...
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class Rest {

	public const NS = 'mgio/v1';

	public static function register(): void {
		register_rest_route(
			self::NS,
			'/status',
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'status' ],
				'permission_callback' => [ self::class, 'can_manage' ],
			]
		);
		register_rest_route(
			self::NS,
			'/bulk',
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'bulk' ],
				'permission_callback' => [ self::class, 'can_manage' ],
				'args'                => [
					'action' => [ 'type' => 'string', 'enum' => [ 'start', 'stop', 'tick' ], 'required' => true ],
					'scope'  => [ 'type' => 'string', 'enum' => Queue::SCOPES, 'default' => 'missing' ],
				],
			]
		);
		register_rest_route(
			self::NS,
			'/media/(?P<id>\d+)/(?P<act>optimize|reoptimize|restore)',
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'media' ],
				'permission_callback' => static fn( $request ) => current_user_can( 'upload_files' ) && current_user_can( 'edit_post', (int) $request['id'] ),
			]
		);
		// Image widths measured by visitors' browsers (see Sizes). Public: values are checked and only ever used as sizes="" hints.
		register_rest_route(
			self::NS,
			'/sizes',
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'sizes' ],
				'permission_callback' => '__return_true',
			]
		);
		register_rest_route(
			self::NS,
			'/tools/(?P<tool>[a-z-]+)',
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'tool' ],
				'permission_callback' => [ self::class, 'can_manage' ],
			]
		);
	}

	public static function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	public static function payload( bool $fresh = false ): array {
		Queue::heal();
		return [
			'stats'  => Stats::get( $fresh ),
			'found'  => Found::counts(),
			'sizes'  => Sizes::counts(),
			'bulk'   => Queue::state(),
			'server' => Tools::server(),
			'log'    => array_reverse( array_slice( Log::all(), -10 ) ),
			'now'    => time(),
		];
	}

	public static function status( \WP_REST_Request $request ): \WP_REST_Response {
		return rest_ensure_response( self::payload( (bool) $request->get_param( 'fresh' ) ) );
	}

	public static function bulk( \WP_REST_Request $request ): \WP_REST_Response {
		match ( $request['action'] ) {
			'start' => Queue::start( (string) $request['scope'] ),
			'stop'  => Queue::stop(),
			'tick'  => Queue::run_batch( 8.0 ),
		};
		return rest_ensure_response( self::payload() );
	}

	public static function media( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id     = (int) $request['id'];
		$result = match ( $request['act'] ) {
			'optimize'   => Attachment::process( $id ),
			'reoptimize' => Attachment::process( $id, [ 'force' => true ] ),
			'restore'    => Attachment::restore( $id ),
		};
		Stats::forget();
		if ( is_wp_error( $result ) ) {
			$result->add_data( [ 'status' => 400, 'html' => Admin::cell( $id ) ] );
			return $result;
		}
		return rest_ensure_response(
			[
				'ok'      => true,
				'html'    => Admin::cell( $id ),
				'summary' => Attachment::summary( $id ),
			]
		);
	}

	public static function sizes( \WP_REST_Request $request ): \WP_REST_Response {
		$body   = $request->get_body();
		$report = strlen( $body ) < 32768 ? json_decode( $body, true ) : null;
		if ( Sizes::enabled() && is_array( $report ) && Sizes::record( $report ) > 0 ) {
			// New widths only show once cached pages are rebuilt: clear just the page that measured
			// them, at most hourly each. Other pages of the same type pick them up as they expire.
			$page = self::reporting_page( $request );
			$key  = 'mgio_sizes_purged_' . md5( $page );
			if ( $page && ! get_transient( $key ) ) {
				set_transient( $key, 1, HOUR_IN_SECONDS );
				Integrations::purge_urls( [ $page ] );
			}
		}
		return new \WP_REST_Response( null, 204 );
	}

	/**
	 * The page the measuring script ran on, from the beacon's Referer. Empty unless it is on this site.
	 */
	private static function reporting_page( \WP_REST_Request $request ): string {
		$referer = wp_parse_url( (string) $request->get_header( 'referer' ) );
		$home    = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( empty( $referer['host'] ) || '' === $home || strtolower( $referer['host'] ) !== strtolower( $home ) ) {
			return '';
		}
		return Urls::page( $referer['path'] ?? '/' );
	}

	public static function tool( \WP_REST_Request $request ): \WP_REST_Response {
		$result = Tools::run( (string) $request['tool'] );
		return rest_ensure_response( $result + [ 'server' => Tools::server() ] );
	}
}
