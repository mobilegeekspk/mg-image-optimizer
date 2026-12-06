<?php
/**
 * Keeps the last 50 errors so the dashboard can show what went wrong.
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class Log {

	private const OPTION = 'mgio_log';

	private const MAX = 50;

	public static function add( int $id, string $message ): void {
		$log   = self::all();
		$log[] = [ 'time' => time(), 'id' => $id, 'message' => $message ];
		update_option( self::OPTION, array_slice( $log, -self::MAX ), false );
	}

	public static function all(): array {
		$log = get_option( self::OPTION, [] );
		return is_array( $log ) ? $log : [];
	}

	public static function clear(): void {
		delete_option( self::OPTION );
	}
}
