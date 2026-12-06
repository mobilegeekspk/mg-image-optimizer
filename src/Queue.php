<?php
/**
 * Background work: one job per new upload, and a bulk run that walks the library in ID order.
 * Uses Action Scheduler (bundled with WooCommerce) when present, WP-Cron otherwise.
 * The dashboard can also push a stuck run forward itself ("tick").
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class Queue {

	public const SINGLE = 'mgio_optimize_attachment';

	public const BATCH = 'mgio_bulk_batch';

	private const GROUP = 'mgio';

	private const STATE = 'mgio_bulk';

	private const LOCK = 'mgio_batch_lock';

	public const SCOPES = [ 'missing', 'all', 'errors' ];

	public static function init(): void {
		add_action( self::SINGLE, [ self::class, 'run_single' ] );
		add_action( self::BATCH, [ self::class, 'run_batch' ] );
		add_action( 'wp_ajax_nopriv_mgio_kick', [ self::class, 'on_kick' ] );
		add_action( 'wp_ajax_mgio_kick', [ self::class, 'on_kick' ] );
	}

	/**
	 * Start the next batch right now with a background request to this site, instead of waiting
	 * up to a minute for the next scheduled run. The scheduled run stays as the safety net.
	 */
	private static function kick(): void {
		if ( ! apply_filters( 'mgio_kick_enabled', true ) ) {
			return;
		}
		$token = wp_generate_password( 32, false );
		set_transient( 'mgio_kick', $token, 5 * MINUTE_IN_SECONDS );
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			[
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
				'body'      => [ 'action' => 'mgio_kick', 'token' => $token ],
			]
		);
	}

	public static function on_kick(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- one-time token instead of a nonce (no user).
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		$saved = (string) get_transient( 'mgio_kick' );
		if ( '' === $token || '' === $saved || ! hash_equals( $saved, $token ) ) {
			wp_die( '', '', 403 );
		}
		delete_transient( 'mgio_kick' );
		ignore_user_abort( true );
		self::run_batch();
		wp_die();
	}

	private static function action_scheduler(): bool {
		return function_exists( 'as_schedule_single_action' ) && function_exists( 'as_has_scheduled_action' );
	}

	/**
	 * Queue one attachment. Repeated calls for the same item are merged.
	 */
	public static function single( int $id, int $delay = 0 ): void {
		$args = [ $id ];
		if ( self::action_scheduler() ) {
			if ( ! as_has_scheduled_action( self::SINGLE, $args, self::GROUP ) ) {
				as_schedule_single_action( time() + $delay, self::SINGLE, $args, self::GROUP );
			}
		} elseif ( ! wp_next_scheduled( self::SINGLE, $args ) ) {
			wp_schedule_single_event( time() + $delay, self::SINGLE, $args );
		}
	}

	public static function run_single( $id ): void {
		$result = Attachment::process( (int) $id );
		if ( is_wp_error( $result ) && 'mgio_locked' === $result->get_error_code() ) {
			self::single( (int) $id, MINUTE_IN_SECONDS );
		}
	}

	public static function state(): array {
		wp_cache_delete( self::STATE, 'options' );
		$state = get_option( self::STATE );
		return array_merge(
			[
				'running'  => false,
				'scope'    => 'missing',
				'total'    => 0,
				'done'     => 0,
				'errors'   => 0,
				'saved'    => 0,
				'cursor'   => 0,
				'current'  => '',
				'started'  => 0,
				'updated'  => 0,
				'finished' => 0,
			],
			is_array( $state ) ? $state : []
		);
	}

	public static function start( string $scope = 'missing' ): array {
		$scope = in_array( $scope, self::SCOPES, true ) ? $scope : 'missing';
		$state = array_merge(
			self::state(),
			[
				'running'  => true,
				'scope'    => $scope,
				'total'    => self::count( $scope ),
				'done'     => 0,
				'errors'   => 0,
				'saved'    => 0,
				'cursor'   => 0,
				'current'  => '',
				'started'  => time(),
				'updated'  => time(),
				'finished' => 0,
			]
		);
		update_option( self::STATE, $state, false );
		self::schedule_batch();
		self::kick();
		return $state;
	}

	public static function stop(): array {
		$state            = self::state();
		$state['running'] = false;
		$state['finished'] = $state['finished'] ?: time();
		update_option( self::STATE, $state, false );
		if ( self::action_scheduler() && function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::BATCH, [], self::GROUP );
		}
		wp_clear_scheduled_hook( self::BATCH );
		return $state;
	}

	/**
	 * Restart a run that stopped moving (cron blocked, PHP killed). Called by the dashboard poll.
	 */
	public static function heal(): void {
		$state = self::state();
		if ( $state['running'] && $state['updated'] < time() - 2 * MINUTE_IN_SECONDS && ! self::locked() ) {
			self::schedule_batch();
		}
	}

	private static function schedule_batch( int $delay = 0 ): void {
		if ( self::action_scheduler() && function_exists( 'as_enqueue_async_action' ) ) {
			if ( ! as_has_scheduled_action( self::BATCH, [], self::GROUP ) ) {
				$delay
					? as_schedule_single_action( time() + $delay, self::BATCH, [], self::GROUP )
					: as_enqueue_async_action( self::BATCH, [], self::GROUP );
			}
			return;
		}
		if ( ! wp_next_scheduled( self::BATCH ) ) {
			wp_schedule_single_event( time() + $delay, self::BATCH );
		}
		spawn_cron();
	}

	/**
	 * Process images until the time budget is used, then queue the next batch.
	 *
	 * @param float|null $seconds Time budget. Defaults to what PHP allows, at most 25 s.
	 */
	public static function run_batch( $seconds = null ): array {
		$state = self::state();
		if ( ! $state['running'] ) {
			return $state;
		}
		if ( ! self::lock() ) {
			// Another batch (often the dashboard's "tick") holds the lock. Try again later so the
			// background chain never stops, even after the dashboard is closed.
			self::schedule_batch( MINUTE_IN_SECONDS );
			return $state;
		}
		$budget = is_numeric( $seconds ) ? (float) $seconds : self::time_budget();
		$start  = microtime( true );

		try {
			while ( microtime( true ) - $start < $budget ) {
				$ids = self::next_ids( $state['scope'], (int) $state['cursor'], 10 );
				if ( ! $ids ) {
					$state['running']  = false;
					$state['finished'] = time();
					break;
				}
				foreach ( $ids as $id ) {
					if ( microtime( true ) - $start >= $budget ) {
						break 2;
					}
					if ( ! self::state()['running'] ) {
						// Stopped from the dashboard.
						return self::state();
					}
					$state['current'] = wp_basename( (string) get_attached_file( $id, true ) );
					// Move the cursor first: an image that crashes PHP must not block the run forever.
					$state['cursor'] = $id;
					update_option( self::STATE, $state, false );
					try {
						$before = Attachment::summary( $id );
						$result = Attachment::process( $id, [ 'force' => 'all' === $state['scope'] ] );
					} catch ( \Throwable $e ) {
						$result = new \WP_Error( 'mgio_failed', $e->getMessage() );
						Log::add( $id, $e->getMessage() );
					}
					$state['done']++;
					if ( is_wp_error( $result ) ) {
						if ( 'mgio_locked' !== $result->get_error_code() ) {
							$state['errors']++;
						}
					} elseif ( '' !== $result['error'] ) {
						$state['errors']++;
					} else {
						$after           = Attachment::summary( $id );
						$state['saved'] += max( 0, ( $before['served'] ?: $after['orig'] ) - $after['served'] );
					}
					$state['updated'] = time();
					update_option( self::STATE, $state, false );
				}
			}
		} finally {
			self::unlock();
		}

		update_option( self::STATE, $state, false );
		if ( $state['running'] ) {
			self::schedule_batch();
			self::kick();
		} else {
			Stats::forget();
			do_action( 'mgio_bulk_finished', $state );
		}
		return $state;
	}

	public static function count( string $scope ): int {
		global $wpdb;
		[ $join, $where ] = self::scope_sql( $scope );
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p $join WHERE p.post_type = 'attachment' AND p.post_mime_type IN (" . Stats::mime_sql() . ") $where" ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * @return int[]
	 */
	private static function next_ids( string $scope, int $after, int $limit ): array {
		global $wpdb;
		[ $join, $where ] = self::scope_sql( $scope );
		$sql = "SELECT p.ID FROM {$wpdb->posts} p $join WHERE p.post_type = 'attachment' AND p.post_mime_type IN (" . Stats::mime_sql() . ") $where AND p.ID > %d ORDER BY p.ID ASC LIMIT %d";
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql, $after, $limit ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	private static function scope_sql( string $scope ): array {
		global $wpdb;
		$join = "LEFT JOIN {$wpdb->postmeta} s ON ( s.post_id = p.ID AND s.meta_key = '" . Attachment::STATUS . "' )";
		return match ( $scope ) {
			'all'    => [ '', '' ],
			'errors' => [ $join, "AND s.meta_value = 'error'" ],
			default  => [ $join, 'AND s.meta_id IS NULL' ],
		};
	}

	private static function time_budget(): float {
		// No PHP time limit (common with PHP-FPM): longer batches mean less time lost between them.
		$max    = (int) ini_get( 'max_execution_time' );
		$budget = $max > 0 ? max( 5, min( 50, $max - 10 ) ) : 50;
		return (float) apply_filters( 'mgio_batch_seconds', $budget );
	}

	private static function lock(): bool {
		if ( add_option( self::LOCK, time() + 120, '', false ) ) {
			return true;
		}
		if ( (int) get_option( self::LOCK ) < time() ) {
			delete_option( self::LOCK );
			return add_option( self::LOCK, time() + 120, '', false );
		}
		return false;
	}

	private static function locked(): bool {
		wp_cache_delete( self::LOCK, 'options' );
		return (int) get_option( self::LOCK ) >= time();
	}

	private static function unlock(): void {
		delete_option( self::LOCK );
	}
}
