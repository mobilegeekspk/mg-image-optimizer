<?php
/**
 * Optimizes and restores one Media Library item (the main file and all its thumbnail sizes).
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class Attachment {

	public const DATA = '_mgio_data';

	public const STATUS = '_mgio_status';

	private const BACKUP_DIR = 'mgio-backups';

	private const IMAGIFY_BACKUP_DIR = 'backup';

	/**
	 * True while this plugin writes metadata or regenerates thumbnails, so our own hooks ignore it.
	 */
	public static bool $busy = false;

	public static function is_image( int $id ): bool {
		return 'attachment' === get_post_type( $id ) && in_array( get_post_mime_type( $id ), Image::MIME_TYPES, true );
	}

	public static function data( int $id ): array {
		$data = get_post_meta( $id, self::DATA, true );
		return is_array( $data ) ? $data : [];
	}

	/**
	 * '', 'optimized', 'error', or 'imagify' (optimized by Imagify, not by us yet).
	 */
	public static function status( int $id ): string {
		$status = (string) get_post_meta( $id, self::STATUS, true );
		if ( '' === $status && self::imagify_optimized( $id ) ) {
			return 'imagify';
		}
		return $status;
	}

	public static function imagify_optimized( int $id ): bool {
		return in_array( get_post_meta( $id, '_imagify_status', true ), [ 'success', 'already_optimized' ], true );
	}

	/**
	 * Files to process: size name => absolute path. The untouched upload kept by WordPress
	 * as "original_image" is not listed; it is never served and doubles as a backup.
	 *
	 * @param bool $all Include sizes the user chose to skip.
	 * @return array<string,string>
	 */
	public static function files( int $id, bool $all = false ): array {
		$file = get_attached_file( $id, true );
		if ( ! $file ) {
			return [];
		}
		$meta  = wp_get_attachment_metadata( $id );
		$dir   = dirname( $file );
		$skip  = $all ? [] : (array) Settings::get( 'skip_sizes' );
		$files = [ 'full' => $file ];
		$seen  = [ wp_basename( $file ) => true ];
		foreach ( (array) ( $meta['sizes'] ?? [] ) as $size => $info ) {
			if ( empty( $info['file'] ) || in_array( sanitize_key( (string) $size ), $skip, true ) ) {
				continue;
			}
			$name = wp_basename( $info['file'] );
			if ( isset( $seen[ $name ] ) ) {
				continue;
			}
			$seen[ $name ]   = true;
			$files[ $size ] = $dir . '/' . $name;
		}
		return $files;
	}

	/**
	 * @param array $args force (bool): re-encode WebP/AVIF even when the existing files pass.
	 * @return array|\WP_Error The stored optimization data.
	 */
	public static function process( int $id, array $args = [] ): array|\WP_Error {
		$force = ! empty( $args['force'] );
		if ( ! self::is_image( $id ) ) {
			return new \WP_Error( 'mgio_not_image', __( 'Only JPEG, PNG, GIF and WebP images can be optimized.', 'mobile-geeks-image-optimizer' ) );
		}
		if ( ! self::lock( $id ) ) {
			return new \WP_Error( 'mgio_locked', __( 'This image is being optimized right now.', 'mobile-geeks-image-optimizer' ) );
		}
		// One big image with many sizes and AVIF can take longer than a host's default limit (often 30-90 s).
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 );
		}

		try {
			$files = self::files( $id );
			if ( empty( $files['full'] ) || ! is_file( $files['full'] ) ) {
				return self::fail( $id, __( 'The image file is missing on the server.', 'mobile-geeks-image-optimizer' ) );
			}

			$old     = self::data( $id );
			$imagify = self::imagify_optimized( $id );
			// Never compress a JPEG/PNG twice: Imagify already did it, or Imagify is still active and will.
			$recompress = Settings::get( 'recompress_originals' ) && ! $imagify && ! Integrations::imagify_active();

			// Back up the main file only at the moment it is really overwritten.
			$backup = Settings::get( 'backup' ) ? static fn( string $path ) => self::backup( $id, $path ) : null;

			$rows = (array) ( $old['sizes'] ?? [] );
			foreach ( $files as $size => $path ) {
				$prev = $rows[ $size ] ?? null;
				$same = is_array( $prev ) && ( $prev['file'] ?? '' ) === wp_basename( $path );
				$row  = Optimizer::file(
					$path,
					[
						// Each format check is idempotent (JPEG quality, PNG 3% gain, WebP budget); this only saves time.
						'recompress'   => $recompress && ! ( $same && ! empty( $prev['recompressed'] ) ),
						'webp'         => (bool) Settings::get( 'webp' ),
						'avif'         => (bool) Settings::get( 'avif' ),
						'force'        => $force,
						'before_write' => 'full' === $size ? $backup : null,
					]
				);
				if ( $same ) {
					// Keep the size from before our first run, so savings stay true.
					$row['orig']         = max( (int) $prev['orig'], $row['orig'] );
					$row['recompressed'] = $row['recompressed'] || ! empty( $prev['recompressed'] );
					// A kept file was not re-encoded this time; remember the quality it was made with.
					$row['wq'] = $row['wq'] ?: (int) ( $prev['wq'] ?? 0 );
					$row['aq'] = ( $row['avif'] && ! $row['aq'] ) ? (int) ( $prev['aq'] ?? 0 ) : $row['aq'];
				}
				$rows[ $size ] = $row;
			}
			$rows = array_intersect_key( $rows, $files );

			$data = [
				'v'      => 1,
				'time'   => time(),
				'level'  => Settings::get( 'level' ),
				'source' => $imagify ? 'imagify' : 'mgio',
				'sizes'  => $rows,
				'error'  => (string) ( $rows['full']['error'] ?? '' ),
			];
			self::$busy = true;
			update_post_meta( $id, self::DATA, $data );
			update_post_meta( $id, self::STATUS, '' === $data['error'] ? 'optimized' : 'error' );
			self::sync_filesizes( $id, $rows );
			self::$busy = false;

			foreach ( $rows as $size => $row ) {
				if ( '' !== $row['error'] ) {
					Log::add( $id, "$size ({$row['file']}): {$row['error']}" );
				}
			}

			do_action( 'mgio_processed', $id, $data );
			return $data;
		} catch ( \Throwable $e ) {
			// Never let one broken image stop a bulk run.
			return self::fail( $id, $e->getMessage() );
		} finally {
			self::$busy = false;
			self::unlock( $id );
		}
	}

	/**
	 * Put the original back, rebuild thumbnails and delete WebP/AVIF copies.
	 */
	public static function restore( int $id ): bool|\WP_Error {
		$file = get_attached_file( $id, true );
		if ( ! $file || ! self::is_image( $id ) ) {
			return new \WP_Error( 'mgio_not_image', __( 'Not an image.', 'mobile-geeks-image-optimizer' ) );
		}
		$meta = wp_get_attachment_metadata( $id );
		[ $backup, $source ] = self::restore_source( $id );
		if ( ! $source ) {
			return new \WP_Error( 'mgio_no_backup', __( 'No backup of the original was found, so there is nothing to restore.', 'mobile-geeks-image-optimizer' ) );
		}
		if ( ! self::lock( $id ) ) {
			return new \WP_Error( 'mgio_locked', __( 'This image is being optimized right now.', 'mobile-geeks-image-optimizer' ) );
		}

		try {
			foreach ( self::files( $id, true ) as $path ) {
				self::delete_nextgen( $path );
			}
			if ( $backup && ! copy( $backup, $file ) ) {
				return new \WP_Error( 'mgio_restore_failed', __( 'Could not copy the backup over the image.', 'mobile-geeks-image-optimizer' ) );
			}

			require_once ABSPATH . 'wp-admin/includes/image.php';
			self::$busy = true;
			$new        = wp_generate_attachment_metadata( $id, $source );
			if ( $new ) {
				if ( empty( $new['original_image'] ) && ! empty( $meta['original_image'] ) && $backup ) {
					$new['original_image'] = $meta['original_image'];
				}
				wp_update_attachment_metadata( $id, $new );
			}
		} finally {
			self::$busy = false;
			self::unlock( $id );
		}

		if ( $backup && str_contains( $backup, '/' . self::BACKUP_DIR . '/' ) ) {
			wp_delete_file( $backup );
		}
		// The files are originals again, whichever backup was used, so Imagify's data no longer applies.
		delete_post_meta( $id, '_imagify_data' );
		delete_post_meta( $id, '_imagify_status' );
		delete_post_meta( $id, '_imagify_optimization_level' );
		delete_post_meta( $id, self::DATA );
		delete_post_meta( $id, self::STATUS );
		do_action( 'mgio_restored', $id );
		return true;
	}

	public static function can_restore( int $id ): bool {
		return '' !== self::restore_source( $id )[1];
	}

	/**
	 * Where a restore takes the original from.
	 *
	 * @return array{0:string,1:string} Backup file to copy over the main file ('' if none), and the file
	 *                                  to rebuild thumbnails from ('' when restore is impossible).
	 */
	private static function restore_source( int $id ): array {
		$file = get_attached_file( $id, true );
		if ( ! $file ) {
			return [ '', '' ];
		}
		foreach ( [ self::BACKUP_DIR, self::IMAGIFY_BACKUP_DIR ] as $dir ) {
			$backup = self::backup_path( $file, $dir );
			if ( $backup && is_file( $backup ) ) {
				return [ $backup, $file ];
			}
		}
		$meta = wp_get_attachment_metadata( $id );
		if ( ! empty( $meta['original_image'] ) && is_file( dirname( $file ) . '/' . $meta['original_image'] ) ) {
			// WordPress kept the untouched upload; rebuild "-scaled" and thumbnails from it.
			return [ '', dirname( $file ) . '/' . $meta['original_image'] ];
		}
		$data = self::data( $id );
		if ( $data && empty( $data['sizes']['full']['recompressed'] ) && ! self::imagify_optimized( $id ) && is_file( $file ) ) {
			// We never changed the main file; rebuilding thumbnails from it is a full restore.
			return [ '', $file ];
		}
		return [ '', '' ];
	}

	public static function delete_nextgen( string $path ): void {
		foreach ( [ 'webp', 'avif' ] as $ext ) {
			if ( is_file( "$path.$ext" ) ) {
				wp_delete_file( "$path.$ext" );
			}
		}
	}

	public static function delete_backup( int $id ): void {
		$file = get_attached_file( $id, true );
		$path = $file ? self::backup_path( $file, self::BACKUP_DIR ) : null;
		if ( $path && is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Totals for one item, for the Media Library column and the API.
	 */
	public static function summary( int $id ): array {
		$data = self::data( $id );
		$out  = [
			'id'         => $id,
			'status'     => self::status( $id ),
			'files'      => 0,
			'orig'       => 0,
			'size'       => 0,
			'served'     => 0,
			'webp'       => 0,
			'avif'       => 0,
			'saved_pct'  => 0,
			'lighthouse' => 0,
			'backup'     => self::can_restore( $id ),
			'error'      => (string) ( $data['error'] ?? '' ),
			'time'       => (int) ( $data['time'] ?? 0 ),
		];
		foreach ( (array) ( $data['sizes'] ?? [] ) as $row ) {
			$served = self::served_size( $row );
			$out['files']++;
			$out['orig']   += (int) $row['orig'];
			$out['size']   += (int) $row['size'];
			$out['served'] += $served;
			$out['webp']   += $row['webp'] > 0 ? 1 : 0;
			$out['avif']   += $row['avif'] > 0 ? 1 : 0;
			if ( $row['w'] && Optimizer::lighthouse_flags( $served, (int) $row['w'], (int) $row['h'] ) ) {
				$out['lighthouse']++;
			}
		}
		if ( $out['orig'] > 0 ) {
			$out['saved_pct'] = round( 100 * ( 1 - $out['served'] / $out['orig'] ), 1 );
		}
		return $out;
	}

	/**
	 * Bytes a modern browser downloads for this file: the smallest of the original, WebP and AVIF.
	 */
	public static function served_size( array $row ): int {
		$sizes = array_filter( [ (int) $row['size'], (int) $row['webp'], (int) $row['avif'] ] );
		return $sizes ? min( $sizes ) : 0;
	}

	private static function fail( int $id, string $message ): \WP_Error {
		update_post_meta( $id, self::STATUS, 'error' );
		update_post_meta( $id, self::DATA, [ 'v' => 1, 'time' => time(), 'sizes' => [], 'error' => $message ] );
		Log::add( $id, $message );
		return new \WP_Error( 'mgio_failed', $message );
	}

	/**
	 * Copy the main file before we change it, unless WordPress already kept the untouched upload.
	 */
	private static function backup( int $id, string $file ): void {
		$meta = wp_get_attachment_metadata( $id );
		if ( ! empty( $meta['original_image'] ) ) {
			return;
		}
		$imagify = self::backup_path( $file, self::IMAGIFY_BACKUP_DIR );
		$dest    = self::backup_path( $file, self::BACKUP_DIR );
		if ( ! $dest || is_file( $dest ) || ( $imagify && is_file( $imagify ) ) ) {
			return;
		}
		$copied = wp_mkdir_p( dirname( $dest ) ) && ( @copy( $file, $dest ) || false !== @file_put_contents( $dest, (string) file_get_contents( $file ) ) );
		clearstatcache( true, $dest );
		if ( ! $copied || filesize( $dest ) !== filesize( $file ) ) {
			throw new \RuntimeException( esc_html( 'Could not create a backup in uploads/' . self::BACKUP_DIR . '. Check folder permissions.' ) );
		}
	}

	private static function backup_path( string $file, string $dir ): ?string {
		$base = trailingslashit( wp_get_upload_dir()['basedir'] );
		if ( ! str_starts_with( $file, $base ) ) {
			return null;
		}
		return $base . $dir . '/' . substr( $file, strlen( $base ) );
	}

	/**
	 * WordPress keeps file sizes in the attachment metadata. Keep them true after compression.
	 */
	private static function sync_filesizes( int $id, array $rows ): void {
		$meta = wp_get_attachment_metadata( $id, true );
		if ( ! is_array( $meta ) ) {
			return;
		}
		$changed = false;
		if ( isset( $rows['full'] ) && isset( $meta['filesize'] ) && (int) $meta['filesize'] !== (int) $rows['full']['size'] ) {
			$meta['filesize'] = (int) $rows['full']['size'];
			$changed          = true;
		}
		foreach ( (array) ( $meta['sizes'] ?? [] ) as $size => $info ) {
			foreach ( $rows as $row ) {
				if ( ( $info['file'] ?? '' ) === $row['file'] && isset( $info['filesize'] ) && (int) $info['filesize'] !== (int) $row['size'] ) {
					$meta['sizes'][ $size ]['filesize'] = (int) $row['size'];
					$changed                            = true;
				}
			}
		}
		if ( $changed ) {
			update_post_meta( $id, '_wp_attachment_metadata', $meta );
		}
	}

	private static function lock( int $id ): bool {
		$key = "mgio_lock_$id";
		if ( add_option( $key, time() + 300, '', false ) ) {
			return true;
		}
		// A crashed run can leave a lock behind; it expires after 5 minutes.
		if ( (int) get_option( $key ) < time() ) {
			delete_option( $key );
			return add_option( $key, time() + 300, '', false );
		}
		return false;
	}

	private static function unlock( int $id ): void {
		delete_option( "mgio_lock_$id" );
	}
}
