<?php
/**
 * Library-wide numbers for the dashboard. Cached for 10 minutes; reading 5,000 items takes a moment.
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class Stats {

	private const CACHE = 'mgio_stats';

	public static function get( bool $fresh = false ): array {
		$cached = $fresh ? false : get_transient( self::CACHE );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		$mimes = self::mime_sql();

		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN ($mimes)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$statuses = $wpdb->get_results(
			$wpdb->prepare( "SELECT meta_value AS status, COUNT(*) AS n FROM {$wpdb->postmeta} WHERE meta_key = %s GROUP BY meta_value", Attachment::STATUS ),
			OBJECT_K
		);
		$imagify  = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} i
				LEFT JOIN {$wpdb->postmeta} s ON ( s.post_id = i.post_id AND s.meta_key = %s )
				WHERE i.meta_key = '_imagify_status' AND i.meta_value IN ('success','already_optimized') AND s.meta_id IS NULL",
				Attachment::STATUS
			)
		);

		$sum  = [ 'orig' => 0, 'size' => 0, 'served' => 0, 'files' => 0, 'webp' => 0, 'avif' => 0, 'lighthouse' => 0 ];
		$last = 0;
		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_id > %d ORDER BY meta_id ASC LIMIT 500", Attachment::DATA, $last )
			);
			foreach ( $rows as $row ) {
				$last = (int) $row->meta_id;
				$data = maybe_unserialize( $row->meta_value );
				foreach ( (array) ( $data['sizes'] ?? [] ) as $file ) {
					$served = Attachment::served_size( $file );
					$sum['files']++;
					$sum['orig']   += (int) $file['orig'];
					$sum['size']   += (int) $file['size'];
					$sum['served'] += $served;
					$sum['webp']   += $file['webp'] > 0 ? 1 : 0;
					$sum['avif']   += $file['avif'] > 0 ? 1 : 0;
					if ( ! empty( $file['w'] ) && Optimizer::lighthouse_flags( $served, (int) $file['w'], (int) $file['h'] ) ) {
						$sum['lighthouse']++;
					}
				}
			}
		} while ( 500 === count( $rows ) );

		$optimized = (int) ( $statuses['optimized']->n ?? 0 );
		$errors    = (int) ( $statuses['error']->n ?? 0 );
		$out       = [
			'total'      => $total,
			'optimized'  => $optimized,
			'errors'     => $errors,
			'imagify'    => $imagify,
			'remaining'  => max( 0, $total - $optimized - $errors ),
			'percent'    => $total ? round( 100 * $optimized / $total, 1 ) : 0,
			'orig'       => $sum['orig'],
			'served'     => $sum['served'],
			'saved'      => max( 0, $sum['orig'] - $sum['served'] ),
			'saved_pct'  => $sum['orig'] ? round( 100 * ( 1 - $sum['served'] / $sum['orig'] ), 1 ) : 0,
			'files'      => $sum['files'],
			'webp'       => $sum['webp'],
			'avif'       => $sum['avif'],
			'lighthouse' => $sum['lighthouse'],
			'time'       => time(),
		];
		set_transient( self::CACHE, $out, 10 * MINUTE_IN_SECONDS );
		return $out;
	}

	public static function forget(): void {
		delete_transient( self::CACHE );
	}

	public static function mime_sql(): string {
		return "'" . implode( "','", Image::MIME_TYPES ) . "'";
	}
}
