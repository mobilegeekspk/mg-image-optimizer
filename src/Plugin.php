<?php
/**
 * Wires everything together.
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	public static function boot(): void {
		Queue::init();
		Found::init();
		MediaHooks::init();
		Integrations::init();
		Rewriter::init();
		Sizes::maybe_upgrade();
		Abilities::init();
		add_action( 'rest_api_init', [ Rest::class, 'register' ] );
		if ( is_admin() ) {
			Admin::init();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'mgio', Cli::class );
		}
	}

	public static function activate(): void {
		if ( false === get_option( Settings::OPTION ) ) {
			add_option( Settings::OPTION, Settings::DEFAULTS, '', true );
		}
		Capabilities::get( true );
		Htaccess::sync();
		set_transient( 'mgio_welcome', 1, HOUR_IN_SECONDS );
	}

	public static function deactivate(): void {
		Queue::stop();
		foreach ( [ Queue::SINGLE, Found::HOOK ] as $hook ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $hook, [], 'mgio' );
			}
			wp_unschedule_hook( $hook );
		}
		Htaccess::remove();
	}
}
