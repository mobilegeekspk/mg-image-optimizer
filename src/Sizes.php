<?php
/**
 * Learned image widths. Themes often write a sizes="" hint that is far bigger than the box the
 * image really fills (a 320px hint for a 165px product card on phones), so browsers download a
 * file that is too big. A tiny script measures the real width of each image on visitors' screens
 * and sends it here; the page rewriter then writes the measured width into sizes="".
 *
 * Widths are stored per page type and per screen class: phones (under 768px wide, as a share of
 * the screen width) and larger screens (in CSS pixels). The value used is the upper quarter of
 * the measurements, so an odd or fake report can make a file bigger at most, never blurry.
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class Sizes {

	public const CONTEXTS = [ 'home', 'product', 'archive', 'single', 'other' ];

	/** Measurements kept per image and screen class. */
	private const SAMPLES = 7;

	/** Measurements needed before a learned width is used. */
	private const MIN_SAMPLES = 2;

	/** The measuring script keeps running on a page until every image has this many. */
	private const ENOUGH = 5;

	/** Images remembered per page type. */
	private const MAX_KEYS = 2000;

	/** Learned widths are measured again after this long. */
	private const MAX_AGE = 30 * DAY_IN_SECONDS;

	private static array $cache = [];

	public static function enabled(): bool {
		return (bool) Settings::get( 'learn_sizes' );
	}

	/**
	 * Page type of the current request. Images can be shown at different widths on different templates.
	 */
	public static function context(): string {
		return match ( true ) {
			is_front_page()                                                       => 'home',
			function_exists( 'is_product' ) && is_product()                       => 'product',
			( function_exists( 'is_woocommerce' ) && is_woocommerce() )
				|| is_archive() || is_search() || is_home()                       => 'archive',
			is_singular()                                                         => 'single',
			default                                                               => 'other',
		};
	}

	/** Version of the key format. Measurements stored under an older format are cleared once. */
	private const SCHEMA = 2;

	/**
	 * Short id for one placement of an image. All thumbnail sizes of a file share it ("2026/10/photo-300x300.jpg" and
	 * "2026/10/photo.jpg"), but the same photo shown in two places (a large gallery image and a small thumbnail in a sticky
	 * bar) gets two ids, told apart by the placement: the img's width attribute and the theme's own sizes value.
	 */
	public static function key( string $relative, string $placement = '' ): string {
		$base = (string) preg_replace( '/-(?:\d+x\d+|scaled)$/', '', (string) preg_replace( '/\.[a-z0-9]+$/i', '', $relative ) );
		return substr( md5( $base . '|' . $placement ), 0, 10 );
	}

	/**
	 * Measurements from 1.2.0 were keyed by file only and mixed placements together; start again once.
	 */
	public static function maybe_upgrade(): void {
		if ( self::SCHEMA !== (int) get_option( 'mgio_sizes_schema', 0 ) ) {
			self::forget();
			update_option( 'mgio_sizes_schema', self::SCHEMA, true );
		}
	}

	private static function data( string $context ): array {
		if ( ! isset( self::$cache[ $context ] ) ) {
			$data                    = get_option( 'mgio_sizes_' . $context, [] );
			self::$cache[ $context ] = is_array( $data ) ? $data : [];
		}
		return self::$cache[ $context ];
	}

	private static function fresh( array $row ): bool {
		return ( $row['t'] ?? 0 ) >= time() - self::MAX_AGE;
	}

	/**
	 * A sizes="" value built from measured widths, or null when not enough is known yet.
	 *
	 * @param string $original The page's own sizes value, kept for the screen class not measured yet.
	 */
	public static function sizes_for( string $context, string $key, string $original ): ?string {
		$row = self::data( $context )[ $key ] ?? null;
		if ( ! $row || ! self::fresh( $row ) ) {
			return null;
		}
		$phone   = count( $row['m'] ?? [] ) >= self::MIN_SAMPLES ? self::upper( $row['m'] ) : 0.0;
		$desktop = count( $row['d'] ?? [] ) >= self::MIN_SAMPLES ? self::upper( $row['d'] ) : 0.0;
		if ( ! $phone && ! $desktop ) {
			return null;
		}
		// Round up to a whole unit only: extra margin can push the browser to the next, much bigger file.
		$phone_part   = '(max-width: 767px) ' . min( 100, (int) ceil( $phone * 100 ) ) . 'vw';
		$desktop_part = (int) ceil( $desktop ) . 'px';
		$fallback     = trim( (string) preg_replace( '/^\s*auto\s*,?/i', '', $original ) ) ?: '100vw';

		$sizes = match ( true ) {
			$phone && $desktop => $phone_part . ', ' . $desktop_part,
			(bool) $phone      => $phone_part . ', ' . $fallback,
			default            => '(min-width: 768px) ' . $desktop_part . ', ' . $fallback,
		};
		// "auto" lets the browser use the real layout width for lazy images; keep it in front.
		return preg_match( '/^\s*auto\b/i', $original ) ? 'auto, ' . $sizes : $sizes;
	}

	/**
	 * Which screen classes still need measuring for the images on this page.
	 *
	 * @param string[] $keys
	 * @return array{m:bool,d:bool}
	 */
	public static function needed( string $context, array $keys ): array {
		$data = self::data( $context );
		$need = [ 'm' => false, 'd' => false ];
		foreach ( $keys as $key ) {
			$row = $data[ $key ] ?? [];
			foreach ( [ 'm', 'd' ] as $class ) {
				if ( ! self::fresh( $row ) || count( $row[ $class ] ?? [] ) < self::ENOUGH ) {
					$need[ $class ] = true;
				}
			}
			if ( $need['m'] && $need['d'] ) {
				break;
			}
		}
		return $need;
	}

	/**
	 * Store one visitor's measurements.
	 *
	 * @param array $report c: page type, b: "m" or "d", v: screen width, w: key => width in CSS px.
	 * @return int Number of images whose learned width became usable with this report.
	 */
	public static function record( array $report ): int {
		$context = (string) ( $report['c'] ?? '' );
		$class   = (string) ( $report['b'] ?? '' );
		$screen  = (int) ( $report['v'] ?? 0 );
		$widths  = $report['w'] ?? null;
		if ( ! in_array( $context, self::CONTEXTS, true ) || ! in_array( $class, [ 'm', 'd' ], true ) || $screen < 240 || $screen > 8000 || ! is_array( $widths ) || count( $widths ) > 400 ) {
			return 0;
		}
		if ( ( 'm' === $class ) !== ( $screen < 768 ) ) {
			return 0;
		}
		// Many visitors can report at once; one write every few seconds is plenty.
		if ( get_transient( 'mgio_sizes_lock' ) ) {
			return 0;
		}
		set_transient( 'mgio_sizes_lock', 1, 10 );

		$data    = self::data( $context );
		$changed = false;
		$learned = 0;
		foreach ( $widths as $key => $px ) {
			$key = (string) $key;
			$px  = (int) $px;
			if ( ! preg_match( '/^[a-f0-9]{10}$/', $key ) || $px < 8 || $px > $screen ) {
				continue;
			}
			$row = $data[ $key ] ?? [];
			if ( ! self::fresh( $row ) ) {
				$row = [];
			}
			$samples = $row[ $class ] ?? [];
			if ( count( $samples ) >= self::SAMPLES ) {
				continue;
			}
			$samples[]     = 'm' === $class ? round( max( 0.05, $px / $screen ), 3 ) : $px;
			$row[ $class ] = $samples;
			$row['t']      = time();
			$data[ $key ]  = $row;
			$changed       = true;
			if ( self::MIN_SAMPLES === count( $samples ) ) {
				++$learned;
			}
		}
		if ( ! $changed ) {
			return 0;
		}
		if ( count( $data ) > self::MAX_KEYS ) {
			// Keep the images measured most often, then the most recent.
			uasort(
				$data,
				static fn( $a, $b ) => [ count( $b['m'] ?? [] ) + count( $b['d'] ?? [] ), $b['t'] ?? 0 ] <=> [ count( $a['m'] ?? [] ) + count( $a['d'] ?? [] ), $a['t'] ?? 0 ]
			);
			$data = array_slice( $data, 0, self::MAX_KEYS, true );
		}
		self::$cache[ $context ] = $data;
		update_option( 'mgio_sizes_' . $context, $data, false );
		return $learned;
	}

	/**
	 * Number of images with a usable learned width, per page type and in total.
	 */
	public static function counts(): array {
		$out = [ 'total' => 0 ];
		foreach ( self::CONTEXTS as $context ) {
			$out[ $context ] = count(
				array_filter(
					self::data( $context ),
					static fn( $row ) => self::fresh( $row ) && ( count( $row['m'] ?? [] ) >= self::MIN_SAMPLES || count( $row['d'] ?? [] ) >= self::MIN_SAMPLES )
				)
			);
			$out['total'] += $out[ $context ];
		}
		return $out;
	}

	public static function forget(): void {
		foreach ( self::CONTEXTS as $context ) {
			delete_option( 'mgio_sizes_' . $context );
		}
		self::$cache = [];
	}

	/**
	 * Signature for one page of this site. It is printed with the measuring script and sent back with
	 * the report, so only pages this site really built can report widths or have their cache cleared.
	 * Not a nonce: pages are cached for days and visitors are not logged in. Empty for odd paths.
	 */
	public static function sign( string $context, string $path ): string {
		if ( '' === $path || preg_match( '#(?:^|/)(?:\.|%2e){1,2}(?:/|$)#i', $path ) ) {
			return '';
		}
		return substr( wp_hash( 'mgio-sizes|' . $context . '|' . $path ), 0, 20 );
	}

	/**
	 * The report in a request body, or null when it is not signed by this site.
	 */
	public static function verified( string $body ): ?array {
		$report = strlen( $body ) < 32768 ? json_decode( $body, true ) : null;
		if ( ! is_array( $report ) ) {
			return null;
		}
		foreach ( [ 'c', 'p', 's' ] as $field ) {
			if ( ! is_string( $report[ $field ] ?? null ) ) {
				return null;
			}
		}
		$signature = self::sign( $report['c'], $report['p'] );
		return '' !== $signature && hash_equals( $signature, $report['s'] ) ? $report : null;
	}

	/**
	 * The measuring script (about 1 KB). It starts when the browser is idle after the page has
	 * loaded and watches each <img data-mgio-k> with an IntersectionObserver, so widths come from
	 * the browser's own rendering: reading them never forces a layout (getBoundingClientRect did,
	 * for whole product grids that were not rendered yet). Images are measured as the visitor
	 * comes near them; one beacon goes out when the page is hidden or after 30 seconds. Only a
	 * share of visits measure (all of them with ?mgio-learn=1). "nowprocket" keeps WP Rocket from delaying it.
	 *
	 * @param array{m:bool,d:bool} $need
	 */
	public static function script( string $context, array $need, string $path ): string {
		$signature = self::sign( $context, $path );
		if ( '' === $signature ) {
			return '';
		}
		$rate = min( 1, max( 0, (float) apply_filters( 'mgio_sizes_sample_rate', 0.3 ) ) );
		$js   = '(function(){var need=' . wp_json_encode( $need ) . ';'
			. 'if(!navigator.sendBeacon||!window.IntersectionObserver||(Math.random()>' . $rate . '&&location.search.indexOf("mgio-learn")<0))return;'
			. 'var v=0,b,o={},n=0,io,done=0;'
			. 'function send(){if(done)return;done=1;io.disconnect();'
			. 'if(n)navigator.sendBeacon(' . wp_json_encode( esc_url_raw( rest_url( Rest::NS . '/sizes' ) ) ) . ',JSON.stringify({c:' . wp_json_encode( $context ) . ',p:' . wp_json_encode( $path ) . ',s:' . wp_json_encode( $signature ) . ',b:b,v:v,w:o}))}'
			// The observer calls back after layout, so reading the window width here is free too.
			. 'function seen(es){if(done)return;if(!v){v=window.innerWidth;b=v<768?"m":"d";if(!need[b]){done=1;io.disconnect();return}}'
			. 'es.forEach(function(e){var r=e.boundingClientRect,w=Math.round(r.width),k=e.target.getAttribute("data-mgio-k");'
			. 'if(!e.isIntersecting||w<8||r.height<8)return;if(!o[k]){o[k]=w;n++}else if(w>o[k])o[k]=w})}'
			. 'function go(){io=new IntersectionObserver(seen,{rootMargin:"200px 0px"});'
			. 'document.querySelectorAll("img[data-mgio-k]").forEach(function(i){io.observe(i)});'
			. 'addEventListener("pagehide",send);document.addEventListener("visibilitychange",function(){if(document.visibilityState==="hidden")send()});'
			. 'setTimeout(send,30000)}'
			. 'function later(){setTimeout(function(){window.requestIdleCallback?requestIdleCallback(go):go()},2500)}'
			. 'if(document.readyState==="complete")later();else addEventListener("load",later)})();';
		return wp_get_inline_script_tag(
			$js,
			[
				'id'               => 'mgio-sizes',
				'nowprocket'       => true,
				'data-no-optimize' => '1',
				'data-cfasync'     => 'false',
			]
		);
	}

	/**
	 * Upper-quarter value: with 2-3 measurements the largest, later the largest but one or two.
	 */
	private static function upper( array $values ): float {
		sort( $values );
		$n = count( $values );
		return $n ? (float) $values[ max( 0, (int) ceil( 0.75 * $n ) - 1 ) ] : 0.0;
	}
}
