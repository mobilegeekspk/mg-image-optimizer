<?php
/**
 * WordPress media hooks: optimize new uploads, re-check edited images, clean up on delete.
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class MediaHooks {

	public static function init(): void {
		add_filter( 'big_image_size_threshold', [ self::class, 'threshold' ], 20 );
		add_filter( 'wp_generate_attachment_metadata', [ self::class, 'on_generate' ], 9999, 2 );
		add_filter( 'wp_update_attachment_metadata', [ self::class, 'on_update' ], 9999, 2 );
		add_filter( 'wp_delete_file', [ self::class, 'on_delete_file' ] );
		add_action( 'delete_attachment', [ self::class, 'on_delete_attachment' ] );
	}

	/**
	 * Resize huge uploads with WordPress's own "-scaled" copy. The original upload is kept.
	 */
	public static function threshold( $threshold ) {
		$max = (int) Settings::get( 'max_width' );
		return $max > 0 ? $max : $threshold;
	}

	/**
	 * Runs once after WordPress has created every thumbnail of a new upload.
	 */
	public static function on_generate( $meta, $id ) {
		if ( ! Attachment::$busy && Settings::get( 'auto_optimize' ) && Attachment::is_image( (int) $id ) ) {
			Queue::single( (int) $id, 10 );
		}
		return $meta;
	}

	/**
	 * Thumbnails regenerated or the image edited: process files that are new.
	 */
	public static function on_update( $meta, $id ) {
		if ( ! Attachment::$busy && Settings::get( 'auto_optimize' ) && '' !== (string) get_post_meta( (int) $id, Attachment::STATUS, true ) ) {
			Queue::single( (int) $id, 30 );
		}
		return $meta;
	}

	/**
	 * When WordPress deletes an image file, delete its WebP/AVIF copies too.
	 */
	public static function on_delete_file( $file ) {
		if ( is_string( $file ) && preg_match( '/\.(jpe?g|png|gif|webp)$/i', $file ) ) {
			Attachment::delete_nextgen( $file );
		}
		return $file;
	}

	public static function on_delete_attachment( $id ): void {
		Attachment::delete_backup( (int) $id );
	}
}
