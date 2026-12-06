<?php
/**
 * Removes settings and per-image data. Image files are left alone: optimized images stay
 * optimized, WebP/AVIF copies and uploads/mgio-backups stay on disk.
 *
 * @package MGIO
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

foreach ( [ 'mgio_settings', 'mgio_caps', 'mgio_bulk', 'mgio_log', 'mgio_batch_lock', 'mgio_found', 'mgio_found_lock', 'mgio_sizes_home', 'mgio_sizes_product', 'mgio_sizes_archive', 'mgio_sizes_single', 'mgio_sizes_other', 'mgio_sizes_schema' ] as $mgio_option ) {
	delete_option( $mgio_option );
}
delete_transient( 'mgio_stats' );
delete_transient( 'mgio_welcome' );
delete_transient( 'mgio_sizes_lock' );
delete_transient( 'mgio_kick' );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_mgio\\_sizes\\_purged\\_%' OR option_name LIKE '\\_transient\\_timeout\\_mgio\\_sizes\\_purged\\_%'" );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'mgio\\_lock\\_%'" );
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ('_mgio_data', '_mgio_status')" );
