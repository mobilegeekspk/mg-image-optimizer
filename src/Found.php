<?php
/**
 * Images on pages that are not in the Media Library: files copied into wp-content/uploads by
 * hand or by a theme (hero banners, "-opt.webp" files). The page rewriter reports any uploads
 * image it sees without a WebP/AVIF copy; this queue then creates the copies in the background.
 * JPEG/PNG files are never changed. A WebP file over the byte budget is re-compressed in place,
 * after a backup to uploads/mgio-backups.
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class Found {

	public const HOOK = 'mgio_found_batch';

	private const OPTION = 'mgio_found';

	private const LOCK = 'mgio_found_lock';

	/**
	 * Most files remembered. Done entries are dropped oldest first.
	 */
	private const MAX = 1000;

	/**
	 * A processed file is not looked at again for this long, even if it still has no copy
	 * (copy not worth keeping, animated, too large).
	 */
	private const RECHECK = 30 * DAY_IN_SECONDS;

	/**
	 * Pages remembered per pending file. Only these are cleared from the page cache once its
	 * copies exist; other pages showing it pick them up when their cache next expires.
	 */
	private const PAGES = 20;

	public static function init(): void {
		add_action( self::HOOK, [ self::class, 'run' ] );
	}

	/**
	 * Entries: relative path => [ 's' => pending|done|error, 't' => time, 'r' => [orig, size, webp, avif], 'e' => error, 'p' => page URLs seen on (pending only) ].
	 */
	public static function all(): array {
		wp_cache_delete( self::OPTION, 'options' );
		$found = get_option( self::OPTION, [] );
		return is_array( $found ) ? $found : [];
	}

	/**
	 * Called by the page rewriter with absolute paths of uploads images that have no copy yet.
	 *
	 * @param string[] $paths
	 */
	public static function remember( array $paths ): void {
		if ( ! Settings::get( 'found_images' ) || ! $paths ) {
			return;
		}
		$found   = self::all();
		$page    = Urls::page( isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '' );
		$changed = false;
		foreach ( $paths as $path ) {
			$rel = Urls::relative( $path );
			if ( $rel === $path || str_starts_with( $rel, 'mgio-' ) ) {
				continue;
			}
			$known = $found[ $rel ] ?? null;
			if ( $known && 'pending' === $known['s'] ) {
				// Already queued: note this page too, so it is refreshed once the copies exist.
				$pages = $known['p'] ?? [];
				if ( $page && count( $pages ) < self::PAGES && ! in_array( $page, $pages, true ) ) {
					$found[ $rel ]['p'] = array_merge( $pages, [ $page ] );
					$changed            = true;
				}
				continue;
			}
			if ( $known && $known['t'] > time() - self::RECHECK ) {
				continue;
			}
			$found[ $rel ] = [ 's' => 'pending', 't' => time(), 'p' => $page ? [ $page ] : [] ];
			$changed       = true;
		}
		if ( ! $changed ) {
			return;
		}
		if ( count( $found ) > self::MAX ) {
			uasort( $found, static fn( $a, $b ) => ( 'pending' === $a['s'] ) <=> ( 'pending' === $b['s'] ) ?: $a['t'] <=> $b['t'] );
			$found = array_slice( $found, -self::MAX, null, true );
		}
		update_option( self::OPTION, $found, false );
		self::schedule();
	}

	public static function counts(): array {
		$out = [ 'pending' => 0, 'done' => 0, 'error' => 0, 'saved' => 0 ];
		foreach ( self::all() as $entry ) {
			$out[ $entry['s'] ] = ( $out[ $entry['s'] ] ?? 0 ) + 1;
			if ( ! empty( $entry['r'] ) ) {
				[ $orig, $size, $webp, $avif ] = $entry['r'];
				$served        = min( array_filter( [ $size, $webp, $avif ] ) ?: [ $orig ] );
				$out['saved'] += max( 0, $orig - $served );
			}
		}
		return $out;
	}

	private static function schedule( int $delay = 5 ): void {
		if ( function_exists( 'as_schedule_single_action' ) && function_exists( 'as_has_scheduled_action' ) ) {
			if ( ! as_has_scheduled_action( self::HOOK, [], 'mgio' ) ) {
				as_schedule_single_action( time() + $delay, self::HOOK, [], 'mgio' );
			}
		} elseif ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + $delay, self::HOOK );
		}
	}

	/**
	 * Process pending files for up to 20 seconds, then queue the rest.
	 */
	public static function run(): void {
		if ( ! add_option( self::LOCK, time() + 120, '', false ) ) {
			if ( (int) get_option( self::LOCK ) >= time() ) {
				self::schedule( MINUTE_IN_SECONDS );
				return;
			}
			update_option( self::LOCK, time() + 120, false );
		}

		$start = microtime( true );
		$base  = trailingslashit( wp_get_upload_dir()['basedir'] );
		$pages = [];
		$left  = false;
		try {
			foreach ( self::all() as $rel => $entry ) {
				if ( 'pending' !== $entry['s'] ) {
					continue;
				}
				if ( microtime( true ) - $start > 20 ) {
					$left = true;
					break;
				}
				$result = self::process( $base . $rel );
				// Re-read before writing: the rewriter may have added files or pages meanwhile.
				$found         = self::all();
				$seen          = $found[ $rel ]['p'] ?? $entry['p'] ?? [];
				$found[ $rel ] = $result;
				update_option( self::OPTION, $found, false );
				if ( 'done' === $result['s'] && ( $result['r'][2] || $result['r'][3] || $result['r'][1] < $result['r'][0] ) ) {
					$pages = array_merge( $pages, $seen );
				}
			}
		} finally {
			delete_option( self::LOCK );
		}

		// New copies only show once cached pages are rebuilt: clear just the pages that use them.
		Integrations::purge_urls( $pages );
		if ( $left ) {
			self::schedule( 1 );
		}
	}

	private static function process( string $path ): array {
		if ( ! is_file( $path ) ) {
			return [ 's' => 'error', 't' => time(), 'e' => 'File not found.' ];
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 );
		}
		$row = Optimizer::file(
			$path,
			[
				// JPEG/PNG outside the Media Library are left exactly as they are; only heavy WebP is re-compressed.
				'recompress'   => 'webp' === Image::type( $path ),
				'webp'         => (bool) Settings::get( 'webp' ),
				'avif'         => (bool) Settings::get( 'avif' ),
				'force'        => false,
				'before_write' => Settings::get( 'backup' ) ? [ self::class, 'backup' ] : null,
			]
		);
		if ( '' !== $row['error'] ) {
			Log::add( 0, Urls::relative( $path ) . ': ' . $row['error'] );
			return [ 's' => 'error', 't' => time(), 'e' => $row['error'] ];
		}
		return [ 's' => 'done', 't' => time(), 'r' => [ $row['orig'], $row['size'], $row['webp'], $row['avif'] ] ];
	}

	/**
	 * Copy a file to uploads/mgio-backups/<same path> before it is overwritten.
	 */
	public static function backup( string $path ): void {
		$base = trailingslashit( wp_get_upload_dir()['basedir'] );
		$dest = $base . 'mgio-backups/' . Urls::relative( $path );
		if ( is_file( $dest ) ) {
			return;
		}
		if ( ! wp_mkdir_p( dirname( $dest ) ) || ! @copy( $path, $dest ) ) {
			throw new \RuntimeException( 'Could not create a backup in uploads/mgio-backups.' );
		}
	}
}
