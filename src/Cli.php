<?php
/**
 * WP-CLI: wp mgio <command>
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class Cli {

	/**
	 * Show library statistics and what the server supports.
	 *
	 * ## EXAMPLES
	 *     wp mgio status
	 */
	public function status(): void {
		$stats  = Stats::get( true );
		$server = Tools::server();
		\WP_CLI::log( sprintf( 'Images: %d · optimized %d (%s%%) · Imagify-only %d · remaining %d · errors %d', $stats['total'], $stats['optimized'], $stats['percent'], $stats['imagify'], $stats['remaining'], $stats['errors'] ) );
		\WP_CLI::log( sprintf( 'Size: %s → %s served (-%s%%) · %d files · WebP %d · AVIF %d · still flagged by Lighthouse %d', size_format( $stats['orig'], 1 ), size_format( $stats['served'], 1 ), $stats['saved_pct'], $stats['files'], $stats['webp'], $stats['avif'], $stats['lighthouse'] ) );
		\WP_CLI::log( sprintf( 'Engines: WebP=%s AVIF=%s JPEG=%s PNG=%s · delivery %s', $server['engines']['webp'] ?? '-', $server['engines']['avif'] ?? '-', $server['engines']['jpeg'] ?? '-', $server['engines']['png'] ?? '-', $server['delivery_active'] ? 'on' : 'off' ) );
		$bulk = Queue::state();
		\WP_CLI::log( 'Bulk: ' . Admin::bulk_text( $bulk ) );
	}

	/**
	 * Optimize images now, in this process.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Attachment IDs.
	 *
	 * [--all]
	 * : Every image that is not optimized yet (includes images done only by Imagify).
	 *
	 * [--force]
	 * : Re-create WebP/AVIF even when they already pass.
	 *
	 * ## EXAMPLES
	 *     wp mgio optimize 123 456
	 *     wp mgio optimize --all
	 *
	 * @param array $args       IDs.
	 * @param array $assoc_args Flags.
	 */
	public function optimize( array $args, array $assoc_args ): void {
		$force = ! empty( $assoc_args['force'] );
		$ids   = array_map( 'intval', $args );
		if ( ! empty( $assoc_args['all'] ) ) {
			global $wpdb;
			$ids = array_map(
				'intval',
				$wpdb->get_col(
					$wpdb->prepare(
						"SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} s ON ( s.post_id = p.ID AND s.meta_key = %s )
						WHERE p.post_type = 'attachment' AND p.post_mime_type IN (" . Stats::mime_sql() . ') AND ' . ( $force ? '1=1' : 's.meta_id IS NULL' ) . ' ORDER BY p.ID', // phpcs:ignore WordPress.DB.PreparedSQL
						Attachment::STATUS
					)
				)
			);
		}
		if ( ! $ids ) {
			\WP_CLI::error( 'Give attachment IDs or --all.' );
		}
		$progress = \WP_CLI\Utils\make_progress_bar( 'Optimizing', count( $ids ) );
		$errors   = 0;
		foreach ( $ids as $id ) {
			$result = Attachment::process( $id, [ 'force' => $force ] );
			if ( is_wp_error( $result ) || '' !== ( $result['error'] ?? '' ) ) {
				$errors++;
				\WP_CLI::warning( "#$id: " . ( is_wp_error( $result ) ? $result->get_error_message() : $result['error'] ) );
			}
			$progress->tick();
		}
		$progress->finish();
		Stats::forget();
		Integrations::purge();
		\WP_CLI::success( sprintf( '%d images processed, %d errors.', count( $ids ), $errors ) );
	}

	/**
	 * Restore originals and delete their WebP/AVIF copies.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : Attachment IDs.
	 *
	 * @param array $args IDs.
	 */
	public function restore( array $args ): void {
		foreach ( array_map( 'intval', $args ) as $id ) {
			$result = Attachment::restore( $id );
			if ( is_wp_error( $result ) ) {
				\WP_CLI::warning( "#$id: " . $result->get_error_message() );
			} else {
				\WP_CLI::log( "#$id restored." );
			}
		}
		Stats::forget();
	}

	/**
	 * Show the result for one image, file by file.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Attachment ID.
	 *
	 * @param array $args ID.
	 */
	public function info( array $args ): void {
		$id   = (int) $args[0];
		$data = Attachment::data( $id );
		$rows = [];
		foreach ( (array) ( $data['sizes'] ?? [] ) as $size => $row ) {
			$served = Attachment::served_size( $row );
			$rows[] = [
				'size'      => $size,
				'file'      => $row['file'],
				'dims'      => $row['w'] . 'x' . $row['h'],
				'before'    => size_format( $row['orig'], 1 ),
				'now'       => size_format( $row['size'], 1 ),
				'webp'      => $row['webp'] ? size_format( $row['webp'], 1 ) . ' q' . $row['wq'] : '-',
				'avif'      => $row['avif'] ? size_format( $row['avif'], 1 ) . ' q' . $row['aq'] : '-',
				'B/px'      => $row['w'] ? round( $served / ( $row['w'] * $row['h'] ), 3 ) : '-',
				'lighthouse' => $row['w'] && Optimizer::lighthouse_flags( $served, (int) $row['w'], (int) $row['h'] ) ? 'FLAG' : 'ok',
				'note'      => $row['error'] ?: $row['note'],
			];
		}
		\WP_CLI::log( 'Status: ' . Attachment::status( $id ) );
		if ( $rows ) {
			\WP_CLI\Utils\format_items( 'table', $rows, array_keys( $rows[0] ) );
		}
	}

	/**
	 * Background bulk run: start, stop or show progress.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : start, stop or status.
	 *
	 * [--scope=<scope>]
	 * : missing (default), all, errors.
	 *
	 * @param array $args       Action.
	 * @param array $assoc_args Scope.
	 */
	public function bulk( array $args, array $assoc_args ): void {
		$state = match ( $args[0] ?? 'status' ) {
			'start' => Queue::start( (string) ( $assoc_args['scope'] ?? 'missing' ) ),
			'stop'  => Queue::stop(),
			default => Queue::state(),
		};
		\WP_CLI::log( Admin::bulk_text( $state ) );
	}

	/**
	 * Re-detect what the server can encode and run the self-test.
	 */
	public function selftest(): void {
		Capabilities::get( true );
		$result = Tools::self_test();
		\WP_CLI::log( $result['message'] );
		$result['ok'] ? \WP_CLI::success( 'Self-test passed.' ) : \WP_CLI::warning( 'Self-test found a problem.' );
	}
}
