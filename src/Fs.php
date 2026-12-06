<?php
/**
 * WordPress filesystem access for writing optimized images. Image files live in the uploads
 * folder that WordPress itself writes to, so the direct method is used (no FTP credentials).
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class Fs {

	private static ?\WP_Filesystem_Direct $fs = null;

	public static function get(): \WP_Filesystem_Direct {
		if ( null === self::$fs ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			self::$fs = new \WP_Filesystem_Direct( null );
		}
		return self::$fs;
	}

	/** File permissions WordPress uses for new files. */
	public static function file_mode(): int {
		return defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : ( fileperms( ABSPATH . 'index.php' ) & 0777 | 0644 );
	}
}
