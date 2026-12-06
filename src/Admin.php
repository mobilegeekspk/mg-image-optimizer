<?php
/**
 * Admin screens: Media → MG Image Optimizer (Dashboard, Settings, Tools) and the Media Library column.
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class Admin {

	private const PAGE = 'mgio';

	public static function init(): void {
		add_action( 'admin_menu', [ self::class, 'menu' ] );
		add_action( 'admin_enqueue_scripts', [ self::class, 'assets' ] );
		add_action( 'admin_post_mgio_save', [ self::class, 'save' ] );
		add_filter( 'manage_media_columns', [ self::class, 'column' ] );
		add_action( 'manage_media_custom_column', [ self::class, 'column_value' ], 10, 2 );
		add_filter( 'attachment_fields_to_edit', [ self::class, 'attachment_field' ], 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( MGIO_FILE ), [ self::class, 'action_links' ] );
		add_action( 'admin_notices', [ self::class, 'notices' ] );
	}

	public static function url( string $tab = 'dashboard' ): string {
		return admin_url( 'upload.php?page=' . self::PAGE . ( 'dashboard' === $tab ? '' : '&tab=' . $tab ) );
	}

	public static function menu(): void {
		add_media_page( __( 'MG Image Optimizer', 'mg-image-optimizer' ), __( 'MG Image Optimizer', 'mg-image-optimizer' ), 'manage_options', self::PAGE, [ self::class, 'page' ] );
	}

	public static function assets( string $hook ): void {
		if ( ! in_array( $hook, [ 'media_page_' . self::PAGE, 'upload.php', 'post.php' ], true ) ) {
			return;
		}
		wp_enqueue_style( 'mgio-admin', MGIO_URL . 'assets/admin.css', [], MGIO_VERSION );
		wp_enqueue_script( 'mgio-admin', MGIO_URL . 'assets/admin.js', [], MGIO_VERSION, true );
		wp_localize_script(
			'mgio-admin',
			'MGIO',
			[
				'rest'  => esc_url_raw( rest_url( Rest::NS . '/' ) ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
				'i18n'  => [
					'working'  => __( 'Working…', 'mg-image-optimizer' ),
					'confirm'  => __( 'Re-optimize every image? This re-creates all WebP/AVIF files and can take hours on a large library.', 'mg-image-optimizer' ),
					'restore'  => __( 'Restore the original image and delete its WebP/AVIF copies?', 'mg-image-optimizer' ),
					'done'     => __( 'Finished.', 'mg-image-optimizer' ),
					'stopped'  => __( 'Stopped.', 'mg-image-optimizer' ),
					'idle'     => __( 'Not running.', 'mg-image-optimizer' ),
					'failed'   => __( 'Request failed:', 'mg-image-optimizer' ),
				],
			]
		);
	}

	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Dashboard', 'mg-image-optimizer' ) . '</a>' );
		return $links;
	}

	public static function notices(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( get_transient( 'mgio_welcome' ) ) {
			delete_transient( 'mgio_welcome' );
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'MG Image Optimizer is active. New uploads are optimized automatically.', 'mg-image-optimizer' ),
				esc_url( self::url() ),
				esc_html__( 'Open the dashboard to optimize existing images.', 'mg-image-optimizer' )
			);
		}
		if ( ! Capabilities::supports( 'webp' ) ) {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'MG Image Optimizer: this server cannot create WebP images (neither Imagick nor GD supports it). Ask your host to enable Imagick or GD with WebP.', 'mg-image-optimizer' )
			);
		}
	}

	/** ------------------------------------------------------------------ Page */

	public static function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab  = sanitize_key( $_GET['tab'] ?? 'dashboard' );
		$tabs = [
			'dashboard' => __( 'Dashboard', 'mg-image-optimizer' ),
			'settings'  => __( 'Settings', 'mg-image-optimizer' ),
			'tools'     => __( 'Tools', 'mg-image-optimizer' ),
		];
		$tab = isset( $tabs[ $tab ] ) ? $tab : 'dashboard';

		echo '<div class="wrap mgio-wrap">';
		echo '<h1 class="mgio-title">' . esc_html__( 'MG Image Optimizer', 'mg-image-optimizer' ) . ' <span class="mgio-version">' . esc_html( MGIO_VERSION ) . '</span></h1>';
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf( '<a href="%s" class="nav-tab%s">%s</a>', esc_url( self::url( $key ) ), $key === $tab ? ' nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav>';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved. Page cache cleared where needed.', 'mg-image-optimizer' ) . '</p></div>';
		}
		if ( Integrations::imagify_delivering() ) {
			self::imagify_callout();
		}

		match ( $tab ) {
			'settings' => self::settings_tab(),
			'tools'    => self::tools_tab(),
			default    => self::dashboard_tab(),
		};
		echo '</div>';
	}

	private static function imagify_callout(): void {
		?>
		<div class="mgio-callout">
			<div>
				<strong><?php esc_html_e( 'Imagify is still serving WebP on your pages.', 'mg-image-optimizer' ); ?></strong>
				<p><?php esc_html_e( 'MG Image Optimizer will not add <picture> tags while Imagify does, so pages never get two. Run the bulk optimization first (it re-uses Imagify\'s WebP files and adds AVIF), then switch.', 'mg-image-optimizer' ); ?></p>
			</div>
			<button type="button" class="button button-primary mgio-tool" data-tool="takeover" data-reload="1"><?php esc_html_e( 'Switch delivery to MG Image Optimizer', 'mg-image-optimizer' ); ?></button>
		</div>
		<?php
	}

	private static function dashboard_tab(): void {
		$stats  = Stats::get();
		$bulk   = Queue::state();
		$server = Tools::server();
		$found  = Found::counts();
		$pct    = (float) $stats['percent'];
		?>
		<div class="mgio-grid" id="mgio-dashboard">
			<section class="mgio-card">
				<h2><?php esc_html_e( 'Media Library', 'mg-image-optimizer' ); ?></h2>
				<div class="mgio-big">
					<span data-k="stats.percent"><?php echo esc_html( $pct ); ?></span>%
					<small><?php esc_html_e( 'optimized', 'mg-image-optimizer' ); ?></small>
				</div>
				<div class="mgio-bar"><span data-bar="stats.percent" style="width:<?php echo esc_attr( $pct ); ?>%"></span></div>
				<dl class="mgio-dl">
					<dt><?php esc_html_e( 'Images', 'mg-image-optimizer' ); ?></dt><dd data-k="stats.total"><?php echo esc_html( number_format_i18n( $stats['total'] ) ); ?></dd>
					<dt><?php esc_html_e( 'Optimized', 'mg-image-optimizer' ); ?></dt><dd data-k="stats.optimized"><?php echo esc_html( number_format_i18n( $stats['optimized'] ) ); ?></dd>
					<dt><?php esc_html_e( 'Done by Imagify, AVIF still to add', 'mg-image-optimizer' ); ?></dt><dd data-k="stats.imagify"><?php echo esc_html( number_format_i18n( $stats['imagify'] ) ); ?></dd>
					<dt><?php esc_html_e( 'Not optimized yet', 'mg-image-optimizer' ); ?></dt><dd data-k="stats.remaining"><?php echo esc_html( number_format_i18n( $stats['remaining'] ) ); ?></dd>
					<dt><?php esc_html_e( 'Errors', 'mg-image-optimizer' ); ?></dt><dd data-k="stats.errors"><?php echo esc_html( number_format_i18n( $stats['errors'] ) ); ?></dd>
				</dl>
			</section>

			<section class="mgio-card">
				<h2><?php esc_html_e( 'Savings', 'mg-image-optimizer' ); ?></h2>
				<div class="mgio-big">
					<span data-k="stats.saved_pct"><?php echo esc_html( $stats['saved_pct'] ); ?></span>%
					<small><?php esc_html_e( 'smaller', 'mg-image-optimizer' ); ?></small>
				</div>
				<dl class="mgio-dl">
					<dt><?php esc_html_e( 'Before', 'mg-image-optimizer' ); ?></dt><dd data-k="stats.orig" data-fmt="bytes"><?php echo esc_html( size_format( $stats['orig'], 1 ) ); ?></dd>
					<dt><?php esc_html_e( 'Served now', 'mg-image-optimizer' ); ?></dt><dd data-k="stats.served" data-fmt="bytes"><?php echo esc_html( size_format( $stats['served'], 1 ) ); ?></dd>
					<dt><?php esc_html_e( 'Files (all sizes)', 'mg-image-optimizer' ); ?></dt><dd data-k="stats.files"><?php echo esc_html( number_format_i18n( $stats['files'] ) ); ?></dd>
					<dt><?php esc_html_e( 'WebP files', 'mg-image-optimizer' ); ?></dt><dd data-k="stats.webp"><?php echo esc_html( number_format_i18n( $stats['webp'] ) ); ?></dd>
					<dt><?php esc_html_e( 'AVIF files', 'mg-image-optimizer' ); ?></dt><dd data-k="stats.avif"><?php echo esc_html( number_format_i18n( $stats['avif'] ) ); ?></dd>
					<dt title="<?php esc_attr_e( 'Files still above Lighthouse\'s 1/6 byte-per-pixel limit after optimization. Usually tiny or already-minimal files.', 'mg-image-optimizer' ); ?>"><?php esc_html_e( 'Still flagged by Lighthouse', 'mg-image-optimizer' ); ?></dt><dd data-k="stats.lighthouse"><?php echo esc_html( number_format_i18n( $stats['lighthouse'] ) ); ?></dd>
					<dt title="<?php esc_attr_e( 'Images pages use from wp-content/uploads that are not in the Media Library. Found automatically when pages are built.', 'mg-image-optimizer' ); ?>"><?php esc_html_e( 'Outside Media Library: done / waiting', 'mg-image-optimizer' ); ?></dt><dd><span data-k="found.done"><?php echo esc_html( number_format_i18n( $found['done'] ) ); ?></span> / <span data-k="found.pending"><?php echo esc_html( number_format_i18n( $found['pending'] ) ); ?></span></dd>
					<dt title="<?php esc_attr_e( 'Images whose real on-screen width has been measured by visitors\' browsers, so sizes="" matches it.', 'mg-image-optimizer' ); ?>"><?php esc_html_e( 'Images with measured widths', 'mg-image-optimizer' ); ?></dt><dd data-k="sizes.total"><?php echo esc_html( number_format_i18n( Sizes::counts()['total'] ) ); ?></dd>
				</dl>
			</section>

			<section class="mgio-card mgio-bulk">
				<h2><?php esc_html_e( 'Bulk optimization', 'mg-image-optimizer' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Runs in the background on the server. You can close this page; it keeps going.', 'mg-image-optimizer' ); ?></p>
				<div class="mgio-bar mgio-bar-bulk"><span data-bar="bulk.pct" style="width:<?php echo esc_attr( $bulk['total'] ? round( 100 * $bulk['done'] / $bulk['total'], 1 ) : 0 ); ?>%"></span></div>
				<p class="mgio-bulk-status" data-k="bulk.text"><?php echo esc_html( self::bulk_text( $bulk ) ); ?></p>
				<p class="mgio-current" data-k="bulk.current"><?php echo esc_html( $bulk['running'] ? $bulk['current'] : '' ); ?></p>
				<div class="mgio-actions">
					<button type="button" class="button button-primary mgio-bulk-btn" data-scope="missing" <?php disabled( $bulk['running'] ); ?>><?php esc_html_e( 'Optimize all remaining images', 'mg-image-optimizer' ); ?></button>
					<button type="button" class="button mgio-bulk-btn" data-scope="errors" <?php disabled( $bulk['running'] ); ?>><?php esc_html_e( 'Retry errors', 'mg-image-optimizer' ); ?></button>
					<button type="button" class="button mgio-bulk-btn" data-scope="all" <?php disabled( $bulk['running'] ); ?>><?php esc_html_e( 'Re-optimize everything', 'mg-image-optimizer' ); ?></button>
					<button type="button" class="button mgio-bulk-stop" <?php disabled( ! $bulk['running'] ); ?>><?php esc_html_e( 'Stop', 'mg-image-optimizer' ); ?></button>
				</div>
			</section>

			<section class="mgio-card">
				<h2><?php esc_html_e( 'Server check', 'mg-image-optimizer' ); ?></h2>
				<?php self::server_table( $server ); ?>
			</section>

			<section class="mgio-card mgio-wide">
				<h2><?php esc_html_e( 'Recent errors', 'mg-image-optimizer' ); ?></h2>
				<ul class="mgio-log" id="mgio-log"><?php self::log_items(); ?></ul>
			</section>
		</div>
		<?php
	}

	public static function bulk_text( array $bulk ): string {
		if ( $bulk['running'] ) {
			return sprintf(
				/* translators: 1: done, 2: total, 3: errors */
				__( 'Running: %1$s of %2$s images, %3$s errors.', 'mg-image-optimizer' ),
				number_format_i18n( $bulk['done'] ),
				number_format_i18n( $bulk['total'] ),
				number_format_i18n( $bulk['errors'] )
			);
		}
		if ( $bulk['finished'] ) {
			return sprintf(
				/* translators: 1: done, 2: errors, 3: date */
				__( 'Last run: %1$s images, %2$s errors, finished %3$s.', 'mg-image-optimizer' ),
				number_format_i18n( $bulk['done'] ),
				number_format_i18n( $bulk['errors'] ),
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $bulk['finished'] )
			);
		}
		return __( 'Not run yet.', 'mg-image-optimizer' );
	}

	private static function server_table( array $s ): void {
		$yes  = '<span class="mgio-yes">✓</span> ';
		$no   = '<span class="mgio-no">✗</span> ';
		$rows = [
			[ __( 'WebP', 'mg-image-optimizer' ), isset( $s['engines']['webp'] ), $s['engines']['webp'] ?? __( 'Not supported', 'mg-image-optimizer' ) ],
			[ __( 'AVIF', 'mg-image-optimizer' ), isset( $s['engines']['avif'] ), $s['engines']['avif'] ?? __( 'Not supported: WebP only', 'mg-image-optimizer' ) ],
			[ __( 'JPEG / PNG compression', 'mg-image-optimizer' ), isset( $s['engines']['jpeg'] ), ( $s['engines']['jpeg'] ?? '-' ) . ' / ' . ( $s['engines']['png'] ?? '-' ) ],
			[ 'PHP', true, $s['php'] . ' · ' . $s['memory_limit'] . ' · ' . ( $s['max_execution_time'] ?: '∞' ) . 's' ],
			[ 'Imagick', '' !== $s['versions']['imagick'], $s['versions']['imagick'] ?: __( 'Not installed', 'mg-image-optimizer' ) ],
			[ 'GD', '' !== $s['versions']['gd'], $s['versions']['gd'] ?: __( 'Not installed', 'mg-image-optimizer' ) ],
			[ __( 'Background queue', 'mg-image-optimizer' ), true, $s['action_scheduler'] ? 'Action Scheduler' : 'WP-Cron' ],
			[ __( 'Serving WebP/AVIF on pages', 'mg-image-optimizer' ), $s['delivery_active'], $s['delivery_active'] ? __( 'Yes, with <picture> tags', 'mg-image-optimizer' ) : ( $s['imagify_delivering'] ? __( 'Paused: Imagify is serving', 'mg-image-optimizer' ) : __( 'Off in Settings', 'mg-image-optimizer' ) ) ],
			[ 'WP Rocket', true, $s['wp_rocket'] ? __( 'Detected: cache is cleared after changes', 'mg-image-optimizer' ) : __( 'Not active', 'mg-image-optimizer' ) ],
			[ 'Cloudflare', ! ( $s['cloudflare'] && $s['htaccess_rewrite'] ), $s['cloudflare'] ? ( $s['htaccess_rewrite'] ? __( 'Detected with .htaccess rewrite ON: turn it off', 'mg-image-optimizer' ) : __( 'Detected: <picture> delivery is cache-safe', 'mg-image-optimizer' ) ) : __( 'Not detected', 'mg-image-optimizer' ) ],
			[ 'Imagify', ! $s['imagify_active'], $s['imagify_active'] ? __( 'Active: JPEG/PNG are not compressed twice', 'mg-image-optimizer' ) : __( 'Not active', 'mg-image-optimizer' ) ],
		];
		echo '<table class="mgio-table"><tbody>';
		foreach ( $rows as [ $label, $good, $value ] ) {
			echo '<tr><th>' . esc_html( $label ) . '</th><td>' . ( $good ? $yes : $no ) . esc_html( $value ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</tbody></table>';
		foreach ( $s['errors'] as $error ) {
			echo '<p class="description">' . esc_html( $error ) . '</p>';
		}
	}

	private static function log_items(): void {
		$log = array_reverse( array_slice( Log::all(), -10 ) );
		if ( ! $log ) {
			echo '<li class="mgio-muted">' . esc_html__( 'No errors.', 'mg-image-optimizer' ) . '</li>';
			return;
		}
		foreach ( $log as $entry ) {
			printf(
				'<li><a href="%s">#%d</a> %s <span class="mgio-muted">%s</span></li>',
				esc_url( get_edit_post_link( $entry['id'] ) ?: '#' ),
				(int) $entry['id'],
				esc_html( $entry['message'] ),
				esc_html( human_time_diff( $entry['time'] ) )
			);
		}
	}

	/** ------------------------------------------------------------------ Settings */

	private static function settings_tab(): void {
		$s     = Settings::all();
		$caps  = Capabilities::get();
		$sizes = wp_get_registered_image_subsizes();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mgio-settings">
			<input type="hidden" name="action" value="mgio_save">
			<?php wp_nonce_field( 'mgio_save' ); ?>

			<section class="mgio-card">
				<h2><?php esc_html_e( 'Compression', 'mg-image-optimizer' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Level', 'mg-image-optimizer' ); ?></th>
						<td>
							<?php
							$levels = [
								'smart'    => __( 'Smart (recommended): no visible change, much smaller files', 'mg-image-optimizer' ),
								'lossy'    => __( 'Lossy: smallest files, small quality loss', 'mg-image-optimizer' ),
								'lossless' => __( 'Lossless: pixel-perfect, bigger files', 'mg-image-optimizer' ),
							];
							foreach ( $levels as $value => $label ) {
								printf( '<label class="mgio-radio"><input type="radio" name="mgio[level]" value="%s" %s> %s</label>', esc_attr( $value ), checked( $s['level'], $value, false ), esc_html( $label ) );
							}
							?>
						</td>
					</tr>
					<?php
					self::checkbox( 'budget', __( 'Lighthouse budget', 'mg-image-optimizer' ), __( 'If a WebP/AVIF file is above the byte-per-pixel limit Lighthouse checks, lower its quality step by step (never below a safe floor) until it passes.', 'mg-image-optimizer' ), $s );
					?>
					<tr>
						<th scope="row"><label for="mgio-bpp"><?php esc_html_e( 'Budget (bytes per pixel)', 'mg-image-optimizer' ); ?></label></th>
						<td><input id="mgio-bpp" type="number" step="0.01" min="0.05" max="0.16" name="mgio[budget_bpp]" value="<?php echo esc_attr( $s['budget_bpp'] ); ?>" class="small-text">
							<p class="description"><?php esc_html_e( 'Lighthouse flags above 0.167. Default 0.14 keeps a safety margin.', 'mg-image-optimizer' ); ?></p></td>
					</tr>
					<?php
					self::checkbox( 'auto_optimize', __( 'Optimize new uploads', 'mg-image-optimizer' ), __( 'In the background, a few seconds after upload.', 'mg-image-optimizer' ), $s );
					self::checkbox( 'recompress_originals', __( 'Compress JPEG/PNG files too', 'mg-image-optimizer' ), __( 'Also makes the JPEG/PNG smaller (used by old browsers, social shares, emails). Skipped for images Imagify already compressed.', 'mg-image-optimizer' ), $s );
					self::checkbox( 'backup', __( 'Keep a backup of originals', 'mg-image-optimizer' ), __( 'Saved in uploads/mgio-backups so you can restore. Not needed when WordPress already kept the untouched upload.', 'mg-image-optimizer' ), $s );
					self::checkbox( 'strip_metadata', __( 'Remove EXIF/GPS data', 'mg-image-optimizer' ), __( 'The colour profile is kept, so colours stay correct.', 'mg-image-optimizer' ), $s );
					?>
					<tr>
						<th scope="row"><label for="mgio-maxw"><?php esc_html_e( 'Resize uploads larger than', 'mg-image-optimizer' ); ?></label></th>
						<td><input id="mgio-maxw" type="number" min="0" max="10000" name="mgio[max_width]" value="<?php echo esc_attr( $s['max_width'] ); ?>" class="small-text"> px
							<p class="description"><?php esc_html_e( 'Uses WordPress\'s own "-scaled" copy; the original upload is kept. 0 = WordPress default (2560).', 'mg-image-optimizer' ); ?></p></td>
					</tr>
				</table>
			</section>

			<section class="mgio-card">
				<h2><?php esc_html_e( 'WebP and AVIF', 'mg-image-optimizer' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					self::checkbox( 'webp', __( 'Create WebP', 'mg-image-optimizer' ), isset( $caps['engines']['webp'] ) ? __( 'Supported on this server.', 'mg-image-optimizer' ) : __( 'Not supported on this server.', 'mg-image-optimizer' ), $s );
					self::checkbox( 'avif', __( 'Create AVIF', 'mg-image-optimizer' ), isset( $caps['engines']['avif'] ) ? __( 'Supported. AVIF is about 20-30% smaller than WebP; Chrome, Safari 16+ and Firefox use it.', 'mg-image-optimizer' ) : __( 'Not supported on this server; only WebP will be created.', 'mg-image-optimizer' ), $s );
					?>
					<tr>
						<th scope="row"><label for="mgio-speed"><?php esc_html_e( 'AVIF speed', 'mg-image-optimizer' ); ?></label></th>
						<td><input id="mgio-speed" type="number" min="0" max="9" name="mgio[avif_speed]" value="<?php echo esc_attr( $s['avif_speed'] ); ?>" class="small-text">
							<p class="description"><?php esc_html_e( '0 = slowest/smallest, 9 = fastest. 6 is a good balance for shared hosting.', 'mg-image-optimizer' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Sizes to optimize', 'mg-image-optimizer' ); ?></th>
						<td class="mgio-sizes">
							<input type="hidden" name="mgio[all_sizes]" value="<?php echo esc_attr( implode( ',', array_keys( $sizes ) ) ); ?>">
							<?php
							foreach ( $sizes as $name => $size ) {
								printf(
									'<label><input type="checkbox" name="mgio[sizes][]" value="%s" %s> %s <span class="mgio-muted">%dx%d</span></label>',
									esc_attr( $name ),
									checked( ! in_array( sanitize_key( $name ), $s['skip_sizes'], true ), true, false ),
									esc_html( $name ),
									(int) $size['width'],
									(int) $size['height']
								);
							}
							?>
							<p class="description"><?php esc_html_e( 'The full-size image is always optimized.', 'mg-image-optimizer' ); ?></p>
						</td>
					</tr>
				</table>
			</section>

			<section class="mgio-card">
				<h2><?php esc_html_e( 'Delivery on your pages', 'mg-image-optimizer' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Serve WebP/AVIF', 'mg-image-optimizer' ); ?></th>
						<td>
							<label class="mgio-radio"><input type="radio" name="mgio[delivery]" value="picture" <?php checked( $s['delivery'], 'picture' ); ?>> <?php esc_html_e( 'With <picture> tags (recommended; safe with Cloudflare and page caches)', 'mg-image-optimizer' ); ?></label>
							<label class="mgio-radio"><input type="radio" name="mgio[delivery]" value="off" <?php checked( $s['delivery'], 'off' ); ?>> <?php esc_html_e( 'Off (only create files)', 'mg-image-optimizer' ); ?></label>
						</td>
					</tr>
					<?php
					self::checkbox( 'add_srcset', __( 'Add missing srcset', 'mg-image-optimizer' ), __( 'Page-builder and theme images often use one fixed size. Adds srcset + sizes so phones download a smaller file (fixes "image larger than needed").', 'mg-image-optimizer' ), $s );
					self::checkbox( 'learn_sizes', __( 'Learn real image widths', 'mg-image-optimizer' ), __( 'Themes often tell browsers an image is bigger than it is shown (fixes "image larger than needed" when srcset exists). A tiny script measures the real width on some visitors\' screens after the page has loaded, and sizes="" is set from that.', 'mg-image-optimizer' ), $s );
					self::checkbox( 'css_backgrounds', __( 'CSS background images', 'mg-image-optimizer' ), __( 'Switch url(...) backgrounds in inline styles to WebP.', 'mg-image-optimizer' ), $s );
					self::checkbox( 'woo_swap', __( 'WooCommerce gallery', 'mg-image-optimizer' ), __( 'Product gallery and variation images switch to WebP directly, so changing a variation still changes the photo.', 'mg-image-optimizer' ), $s );
					self::checkbox( 'found_images', __( 'Images outside the Media Library', 'mg-image-optimizer' ), __( 'Files in wp-content/uploads that pages use but the Media Library does not list (hero banners, theme images). WebP/AVIF copies are made in the background; JPEG/PNG files are never changed.', 'mg-image-optimizer' ), $s );
					?>
					<tr>
						<th scope="row"><label for="mgio-exclude"><?php esc_html_e( 'Exclude images', 'mg-image-optimizer' ); ?></label></th>
						<td><textarea id="mgio-exclude" name="mgio[exclude]" rows="3" class="large-text code" placeholder="custom-logo&#10;slider-image"><?php echo esc_textarea( $s['exclude'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'One per line. An <img> tag containing this text (class, file name, attribute) is left as it is. You can also add the class "mgio-skip".', 'mg-image-optimizer' ); ?></p></td>
					</tr>
					<?php
					self::checkbox(
						'htaccess',
						__( 'Apache rewrite rules', 'mg-image-optimizer' ),
						Integrations::cloudflare()
							? __( 'Cloudflare detected: leave this OFF. Cloudflare would cache one format and send AVIF to browsers that cannot show it.', 'mg-image-optimizer' )
							: __( 'Also serve WebP/AVIF for images in CSS files, based on the browser. Only for Apache without a CDN.', 'mg-image-optimizer' ),
						$s
					);
					?>
				</table>
			</section>

			<?php submit_button( __( 'Save settings', 'mg-image-optimizer' ) ); ?>
		</form>
		<?php
	}

	private static function checkbox( string $key, string $label, string $help, array $s ): void {
		printf(
			'<tr><th scope="row">%1$s</th><td><label><input type="checkbox" name="mgio[%2$s]" value="1" %3$s> %4$s</label></td></tr>',
			esc_html( $label ),
			esc_attr( $key ),
			checked( ! empty( $s[ $key ] ), true, false ),
			esc_html( $help )
		);
	}

	public static function save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'mg-image-optimizer' ) );
		}
		check_admin_referer( 'mgio_save' );
		$posted = wp_unslash( (array) ( $_POST['mgio'] ?? [] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$all    = array_filter( explode( ',', (string) ( $posted['all_sizes'] ?? '' ) ) );
		$keep   = array_map( 'strval', (array) ( $posted['sizes'] ?? [] ) );

		$posted['skip_sizes'] = array_values( array_diff( $all, $keep ) );
		unset( $posted['all_sizes'], $posted['sizes'] );
		Settings::save_form( $posted );
		Capabilities::get();
		wp_safe_redirect( add_query_arg( 'saved', 1, self::url( 'settings' ) ) );
		exit;
	}

	/** ------------------------------------------------------------------ Tools */

	private static function tools_tab(): void {
		$imagify = Integrations::imagify_active();
		?>
		<div class="mgio-grid">
			<section class="mgio-card">
				<h2><?php esc_html_e( 'Self-test', 'mg-image-optimizer' ); ?></h2>
				<p><?php esc_html_e( 'Makes a test photo, converts it to WebP and AVIF, then downloads them from your site like a browser and checks the server sends the right file type.', 'mg-image-optimizer' ); ?></p>
				<p><button type="button" class="button button-primary mgio-tool" data-tool="selftest"><?php esc_html_e( 'Run self-test', 'mg-image-optimizer' ); ?></button>
					<button type="button" class="button mgio-tool" data-tool="recheck"><?php esc_html_e( 'Re-check server', 'mg-image-optimizer' ); ?></button></p>
				<pre class="mgio-tool-result" data-for="selftest recheck"></pre>
			</section>

			<section class="mgio-card">
				<h2><?php esc_html_e( 'Imagify', 'mg-image-optimizer' ); ?></h2>
				<?php if ( $imagify ) : ?>
					<p><?php esc_html_e( 'Imagify\'s WebP files have the same names (photo.jpg.webp) and are re-used. Its backups in uploads/backup are used for Restore.', 'mg-image-optimizer' ); ?></p>
					<p>
						<?php if ( Integrations::imagify_delivering() ) : ?>
							<button type="button" class="button button-primary mgio-tool" data-tool="takeover" data-reload="1"><?php esc_html_e( 'Switch delivery to MG Image Optimizer', 'mg-image-optimizer' ); ?></button>
						<?php else : ?>
							<button type="button" class="button mgio-tool" data-tool="giveback" data-reload="1"><?php esc_html_e( 'Give delivery back to Imagify', 'mg-image-optimizer' ); ?></button>
						<?php endif; ?>
					</p>
					<p class="description"><?php esc_html_e( 'After switching and checking your pages for a few days, deactivate Imagify. Keep the uploads/backup folder.', 'mg-image-optimizer' ); ?></p>
				<?php else : ?>
					<p><?php esc_html_e( 'Imagify is not active. Images it optimized before are still detected and not compressed twice.', 'mg-image-optimizer' ); ?></p>
				<?php endif; ?>
				<pre class="mgio-tool-result" data-for="takeover giveback"></pre>
			</section>

			<section class="mgio-card">
				<h2><?php esc_html_e( 'Maintenance', 'mg-image-optimizer' ); ?></h2>
				<p>
					<button type="button" class="button mgio-tool" data-tool="purge"><?php esc_html_e( 'Clear page cache', 'mg-image-optimizer' ); ?></button>
					<button type="button" class="button mgio-tool" data-tool="refresh-stats"><?php esc_html_e( 'Recalculate statistics', 'mg-image-optimizer' ); ?></button>
					<button type="button" class="button mgio-tool" data-tool="htaccess"><?php esc_html_e( 'Write uploads/.htaccess rules', 'mg-image-optimizer' ); ?></button>
					<button type="button" class="button mgio-tool" data-tool="clear-log"><?php esc_html_e( 'Clear error log', 'mg-image-optimizer' ); ?></button>
					<button type="button" class="button mgio-tool" data-tool="reset-sizes"><?php esc_html_e( 'Reset learned image widths', 'mg-image-optimizer' ); ?></button>
				</p>
				<pre class="mgio-tool-result" data-for="purge refresh-stats htaccess clear-log reset-sizes"></pre>
			</section>

			<section class="mgio-card">
				<h2><?php esc_html_e( 'Compare before and after', 'mg-image-optimizer' ); ?></h2>
				<p><?php esc_html_e( 'Add ?mgio=off to any page address to see it without WebP/AVIF delivery, for example:', 'mg-image-optimizer' ); ?></p>
				<p><code><?php echo esc_html( home_url( '/?mgio=off' ) ); ?></code></p>
				<p><?php esc_html_e( 'WP-CLI:', 'mg-image-optimizer' ); ?> <code>wp mgio status</code>, <code>wp mgio optimize --all</code>, <code>wp mgio restore 123</code></p>
			</section>
		</div>
		<?php
	}

	/** ------------------------------------------------------------------ Media Library */

	public static function column( array $columns ): array {
		$columns['mgio'] = __( 'Optimizer', 'mg-image-optimizer' );
		return $columns;
	}

	public static function column_value( string $column, int $id ): void {
		if ( 'mgio' === $column ) {
			echo self::cell( $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	public static function attachment_field( array $fields, \WP_Post $post ): array {
		if ( Attachment::is_image( $post->ID ) && current_user_can( 'upload_files' ) ) {
			$fields['mgio'] = [
				'label' => __( 'Optimizer', 'mg-image-optimizer' ),
				'input' => 'html',
				'html'  => self::cell( $post->ID ),
			];
		}
		return $fields;
	}

	/**
	 * Status, savings and buttons for one image. Re-rendered by the REST API after each action.
	 */
	public static function cell( int $id ): string {
		if ( ! Attachment::is_image( $id ) ) {
			return '<span class="mgio-muted">—</span>';
		}
		$s    = Attachment::summary( $id );
		$html = '<div class="mgio-cell" data-id="' . $id . '">';

		switch ( $s['status'] ) {
			case 'optimized':
				$html .= '<strong class="mgio-saved">' . esc_html( sprintf( '-%s%%', number_format_i18n( $s['saved_pct'], 1 ) ) ) . '</strong> ';
				$html .= '<span class="mgio-muted">' . esc_html( size_format( $s['orig'], 1 ) . ' → ' . size_format( $s['served'], 1 ) ) . '</span><br>';
				$html .= '<span class="mgio-badge' . ( $s['avif'] ? ' on' : '' ) . '">AVIF ' . (int) $s['avif'] . '/' . (int) $s['files'] . '</span>';
				$html .= '<span class="mgio-badge' . ( $s['webp'] ? ' on' : '' ) . '">WebP ' . (int) $s['webp'] . '/' . (int) $s['files'] . '</span>';
				if ( $s['lighthouse'] ) {
					$html .= '<span class="mgio-badge warn" title="' . esc_attr__( 'Files still above Lighthouse\'s byte-per-pixel limit', 'mg-image-optimizer' ) . '">LH ' . (int) $s['lighthouse'] . '</span>';
				}
				$html .= '<br>' . self::button( $id, 'reoptimize', __( 'Re-optimize', 'mg-image-optimizer' ) );
				break;
			case 'error':
				$html .= '<span class="mgio-no">' . esc_html__( 'Error', 'mg-image-optimizer' ) . '</span> <span class="mgio-muted">' . esc_html( $s['error'] ) . '</span><br>';
				$html .= self::button( $id, 'optimize', __( 'Try again', 'mg-image-optimizer' ) );
				break;
			case 'imagify':
				$html .= '<span class="mgio-muted">' . esc_html__( 'Compressed by Imagify', 'mg-image-optimizer' ) . '</span><br>';
				$html .= self::button( $id, 'optimize', __( 'Add AVIF / check WebP', 'mg-image-optimizer' ) );
				break;
			default:
				$html .= '<span class="mgio-muted">' . esc_html__( 'Not optimized', 'mg-image-optimizer' ) . '</span><br>';
				$html .= self::button( $id, 'optimize', __( 'Optimize now', 'mg-image-optimizer' ), true );
		}
		if ( $s['backup'] && in_array( $s['status'], [ 'optimized', 'imagify', 'error' ], true ) ) {
			$html .= self::button( $id, 'restore', __( 'Restore original', 'mg-image-optimizer' ) );
		}
		return $html . '</div>';
	}

	private static function button( int $id, string $act, string $label, bool $primary = false ): string {
		return sprintf(
			'<button type="button" class="button button-small%s mgio-act" data-id="%d" data-act="%s">%s</button> ',
			$primary ? ' button-primary' : '',
			$id,
			esc_attr( $act ),
			esc_html( $label )
		);
	}
}
