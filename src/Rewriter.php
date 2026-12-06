<?php
/**
 * Rewrites the page HTML so browsers get WebP/AVIF:
 * - <img> becomes <picture> with AVIF and WebP <source>s; the <img> stays as the fallback.
 * - <img> tags from page builders without srcset get srcset + sizes from the attachment's sizes.
 * - <link rel="preload" as="image"> points at the same format the <picture> serves (no double download).
 * - CSS url(...) backgrounds in inline styles and <style> blocks switch to WebP.
 * - sizes="" uses the width each image really has on visitors' screens, once measured (see Sizes).
 * - WooCommerce gallery images and variation data switch to WebP in place, because WooCommerce's
 *   JavaScript swaps <img src> directly and would not update a <picture> source.
 *
 * The buffer starts at template_redirect, inside WP Rocket's buffer, so WP Rocket's lazy load
 * and page cache see the final markup.
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class Rewriter {

	private const IMG_RE  = '/<img\b(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>/i';
	private const LINK_RE = '/<link\b(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>/i';
	private const ATTR_RE = '/([^\s=\/>"\']++)(?:\s*=\s*(?:"([^"]*+)"|\'([^\']*+)\'|([^\s"\'>]++)))?/';

	private array $protected = [];

	/** @var array<string,?string> Cache of "format|url" => next-gen URL or null. */
	private array $nextgen = [];

	/** @var array<string,string> Decoded original URL => format we serve for it. */
	private array $served = [];

	/** @var array<string,int> Upload base key => attachment ID (0 = none). */
	private array $attachments = [];

	/** @var array<string,bool> Absolute paths of uploads images seen without a WebP/AVIF copy. */
	private array $missing = [];

	private array $formats = [];

	/** @var array<string,bool> Learned-width keys of the images on this page. */
	private array $keys = [];

	/** @var array<string,string> Decoded image URL => learned sizes value, for preloads of the same image. */
	private array $learned = [];

	private static ?string $context = null;

	/** Path of the page being built. Empty on "not found" pages, which are never measured. */
	private static string $page = '';

	public static function init(): void {
		add_action( 'template_redirect', [ self::class, 'start' ], -1000 );
	}

	public static function enabled(): bool {
		return 'picture' === Settings::get( 'delivery' ) && ! Integrations::imagify_delivering();
	}

	public static function start(): void {
		if ( self::should_run() ) {
			self::$context = Sizes::context();
			$uri           = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
			self::$page    = is_404() ? '' : (string) wp_parse_url( Urls::page( $uri ), PHP_URL_PATH );
			ob_start( [ self::class, 'callback' ] );
		}
	}

	private static function should_run(): bool {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || is_feed() || is_embed() || is_robots() || is_trackback() ) {
			return false;
		}
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return false;
		}
		// ?mgio=off shows the page without this plugin, for before/after tests.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['mgio'] ) && 'off' === $_GET['mgio'] ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['elementor-preview'] ) || isset( $_GET['fl_builder'] ) || isset( $_GET['et_fb'] ) ) {
			return false;
		}
		if ( function_exists( 'amp_is_request' ) && amp_is_request() ) {
			return false;
		}
		return (bool) apply_filters( 'mgio_rewrite_enabled', self::enabled() );
	}

	/**
	 * Output buffer callback. Never breaks the page: on any problem it returns the HTML unchanged.
	 */
	public static function callback( $buffer ) {
		if ( ! is_string( $buffer ) || strlen( $buffer ) < 256 || ! preg_match( '/<html|<!doctype/i', substr( $buffer, 0, 1024 ) ) ) {
			return $buffer;
		}
		try {
			$html = ( new self() )->rewrite( $buffer );
			return '' !== $html ? $html : $buffer;
		} catch ( \Throwable $e ) {
			return $buffer;
		}
	}

	public function __construct() {
		if ( Settings::get( 'avif' ) ) {
			$this->formats[] = 'avif';
		}
		if ( Settings::get( 'webp' ) ) {
			$this->formats[] = 'webp';
		}
	}

	public function rewrite( string $html ): string {
		$html = $this->protect( $html );

		if ( preg_match_all( self::IMG_RE, $html, $matches ) ) {
			$tags = array_values( array_unique( $matches[0] ) );
			if ( Settings::get( 'add_srcset' ) ) {
				$this->find_attachments( $tags );
			}
			$map = [];
			foreach ( $tags as $tag ) {
				$new = $this->image( $tag );
				if ( $new !== $tag ) {
					$map[ $tag ] = $new;
				}
			}
			if ( $map ) {
				$html = strtr( $html, $map );
			}
		}

		if ( Settings::get( 'css_backgrounds' ) && Settings::get( 'webp' ) ) {
			$html = (string) preg_replace_callback(
				'/url\(\s*(&quot;|&#0?39;|["\']|)\s*([^"\'()\s&]+?\.(?:jpe?g|png|gif))(\?[^"\'()\s&]*)?\s*\1\s*\)/i',
				[ $this, 'css_url' ],
				$html
			);
		}

		if ( Settings::get( 'woo_swap' ) && Settings::get( 'webp' ) ) {
			$html = (string) preg_replace_callback(
				'/(\sdata-(?:product_variations|thumb|thumb-srcset|large_image)\s*=\s*)(["\'])(.*?)\2/s',
				fn( $m ) => $m[1] . $m[2] . $this->swap_urls_in( $m[3] ) . $m[2],
				$html
			);
		}

		// After images and CSS, so each preload knows which format the page really uses.
		$html = (string) preg_replace_callback( self::LINK_RE, [ $this, 'preload' ], $html );

		if ( Settings::get( 'found_images' ) ) {
			// WebP backgrounds stay WebP in CSS, but a heavy one still gets re-compressed by the Found queue.
			if ( Settings::get( 'avif' ) && preg_match_all( '/url\(\s*(?:&quot;|&#0?39;|["\'])?\s*([^"\'()\s&]+?\.webp)/i', $html, $css ) ) {
				foreach ( array_unique( $css[1] ) as $url ) {
					$path = Urls::to_path( self::decode( $url ) );
					if ( $path && is_file( $path ) && ! is_file( $path . '.avif' ) ) {
						$this->missing[ $path ] = true;
					}
				}
			}
			if ( $this->missing ) {
				Found::remember( array_keys( $this->missing ) );
			}
		}

		$html = strtr( $html, $this->protected );

		if ( $this->keys && Sizes::enabled() ) {
			$need = Sizes::needed( self::$context ?? 'other', array_map( 'strval', array_keys( $this->keys ) ) );
			$body = strripos( $html, '</body>' );
			if ( ( $need['m'] || $need['d'] ) && false !== $body ) {
				$html = substr_replace( $html, Sizes::script( self::$context ?? 'other', $need, self::$page ), $body, 0 );
			}
		}
		return $html;
	}

	/**
	 * Hide scripts, noscript, existing <picture>, SVG and comments so they are left exactly as they are.
	 */
	private function protect( string $html ): string {
		$this->protected = [];
		$out             = preg_replace_callback(
			'#<!--(?:[^-]++|-(?!->))*+-->|<(script|noscript|textarea|picture|svg|template)\b[^>]*+>(?:[^<]++|<(?!/\1\b))*+</\1\s*>#i',
			function ( $m ) {
				$key                     = "\x1Amgio" . count( $this->protected ) . "\x1A";
				$this->protected[ $key ] = $m[0];
				return $key;
			},
			$html
		);
		if ( null === $out ) {
			throw new \RuntimeException( 'HTML too complex to parse.' );
		}
		return $out;
	}

	/**
	 * Rewrite one <img> tag.
	 */
	private function image( string $tag ): string {
		$attrs = self::parse_attrs( $tag );
		if ( isset( $attrs['data-mgio-skip'] ) || str_contains( (string) ( $attrs['class'] ?? '' ), 'mgio-skip' ) ) {
			return $tag;
		}
		foreach ( Settings::exclusions() as $needle ) {
			if ( str_contains( $tag, $needle ) ) {
				return $tag;
			}
		}

		// Which attribute holds the real image: src, or a lazy-load attribute if src is a placeholder.
		$src_attr = 'src';
		$src      = (string) ( $attrs['src'] ?? '' );
		if ( '' === $src || str_starts_with( $src, 'data:' ) ) {
			foreach ( [ 'data-lazy-src', 'data-src' ] as $lazy ) {
				if ( ! empty( $attrs[ $lazy ] ) ) {
					$src_attr = $lazy;
					$src      = (string) $attrs[ $lazy ];
					break;
				}
			}
		}
		$src = self::decode( $src );
		if ( '' === $src || str_starts_with( $src, 'data:' ) || null === Urls::to_path( $src ) ) {
			return $tag;
		}
		// A lazy-load plugin may already have moved src/srcset/sizes into data-* attributes
		// (WP Rocket does this on cached pages). Read and write the same set it uses.
		[ $srcset_attr, $sizes_attr ] = match ( $src_attr ) {
			'data-lazy-src' => [ 'data-lazy-srcset', 'data-lazy-sizes' ],
			'data-src'      => [ 'data-srcset', 'data-sizes' ],
			default         => [ 'srcset', 'sizes' ],
		};
		$srcset  = self::decode( (string) ( $attrs[ $srcset_attr ] ?? '' ) );
		$changed = false;

		if ( '' === trim( $srcset ) && Settings::get( 'add_srcset' ) ) {
			[ $built, $sizes ] = $this->build_srcset( $src, $attrs );
			if ( '' !== $built ) {
				$srcset                  = $built;
				$attrs[ $srcset_attr ]   = esc_attr( $built );
				$attrs[ $sizes_attr ]  ??= esc_attr( $sizes );
				$changed                 = true;
			}
		}

		if ( Sizes::enabled() && $this->learn_sizes( $src, $srcset, $sizes_attr, $attrs ) ) {
			$changed = true;
		}

		// WooCommerce gallery: swap to WebP in place.
		if ( isset( $attrs['data-large_image'] ) && Settings::get( 'woo_swap' ) && Settings::get( 'webp' ) ) {
			foreach ( [ 'src', 'data-src', 'data-lazy-src', 'data-large_image', 'srcset', 'data-srcset', 'data-lazy-srcset' ] as $name ) {
				if ( ! empty( $attrs[ $name ] ) ) {
					$swapped = $this->swap_urls_in( (string) $attrs[ $name ] );
					if ( $swapped !== $attrs[ $name ] ) {
						$attrs[ $name ] = $swapped;
						$changed        = true;
					}
				}
			}
			$this->served[ $src ] = 'webp';
			return $changed ? self::build_tag( 'img', $attrs ) : $tag;
		}

		// Without sizes a <source> means "full screen width" and the browser picks the biggest file.
		$sizes = (string) ( $attrs[ $sizes_attr ] ?? $attrs['sizes'] ?? '' );
		$sources = '';
		foreach ( $this->formats as $format ) {
			$set = '' !== trim( $srcset ) ? $this->convert_srcset( $srcset, $format ) : (string) $this->nextgen_url( $src, $format );
			if ( '' === $set ) {
				continue;
			}
			// Remember the format for the src and every srcset file, so preloads of any of them match.
			foreach ( array_merge( [ $src ], array_column( self::parse_srcset( $srcset ), 0 ) ) as $url ) {
				$this->served[ $url ] ??= $format;
			}
			$sources .= '<source type="image/' . $format . '" ' . $srcset_attr . '="' . esc_attr( $set ) . '"'
				. ( '' !== $sizes ? ' ' . $sizes_attr . '="' . $sizes . '"' : '' ) . '>';
		}

		$img = $changed ? self::build_tag( 'img', $attrs ) : $tag;
		if ( '' === $sources ) {
			return $img;
		}
		// display:contents keeps the layout exactly as if the <img> had no wrapper (flex/grid items, % widths).
		return '<picture class="mgio" style="display:contents">' . $sources . $img . '</picture>';
	}

	/**
	 * Tag the image so visitors' browsers can measure it, and use the measured width in sizes=""
	 * once it is known. Only for srcset with widths ("300w"): otherwise sizes changes nothing.
	 */
	private function learn_sizes( string $src, string $srcset, string $sizes_attr, array &$attrs ): bool {
		if ( ! preg_match( '/\s\d+w\s*(?:,|$)/', $srcset . ' ' ) ) {
			return false;
		}
		$path = Urls::to_path( Urls::split( $src )[0] );
		if ( ! $path ) {
			return false;
		}
		$current = self::decode( (string) ( $attrs[ $sizes_attr ] ?? $attrs['sizes'] ?? '' ) );
		// The theme's sizes value and the width attribute tell one placement of a photo from another on the same page.
		$placement            = (string) ( $attrs['width'] ?? '' ) . '|' . trim( (string) preg_replace( '/^\s*auto\s*,?|\s+/i', ' ', $current ) );
		$key                  = Sizes::key( Urls::relative( $path ), $placement );
		$this->keys[ $key ]   = true;
		$attrs['data-mgio-k'] = $key;

		$learned = Sizes::sizes_for( self::$context ?? 'other', $key, $current );
		if ( null !== $learned && $learned !== $current ) {
			$attrs[ $sizes_attr ] = esc_attr( $learned );
			if ( 'sizes' !== $sizes_attr && isset( $attrs['sizes'] ) ) {
				$attrs['sizes'] = esc_attr( $learned );
			}
			foreach ( array_merge( [ $src ], array_column( self::parse_srcset( $srcset ), 0 ) ) as $url ) {
				$this->learned[ $url ] = $learned;
			}
		}
		return true;
	}

	/**
	 * Point image preloads at the format the page will really use.
	 */
	private function preload( array $m ): string {
		$tag = $m[0];
		if ( ! preg_match( '/\brel\s*=\s*["\']?preload\b/i', $tag ) || ! preg_match( '/\bas\s*=\s*["\']?image\b/i', $tag ) ) {
			return $tag;
		}
		$attrs = self::parse_attrs( $tag );
		$href  = self::decode( (string) ( $attrs['href'] ?? '' ) );
		$set   = self::decode( (string) ( $attrs['imagesrcset'] ?? '' ) );

		// The preload must use the same sizes as the <img>, or the browser downloads two files.
		if ( isset( $attrs['imagesizes'] ) ) {
			foreach ( array_merge( [ $href ], array_column( self::parse_srcset( $set ), 0 ) ) as $url ) {
				if ( isset( $this->learned[ $url ] ) ) {
					$attrs['imagesizes'] = esc_attr( $this->learned[ $url ] );
					$tag                 = self::build_tag( 'link', $attrs );
					break;
				}
			}
		}
		if ( preg_match( '/\stype\s*=\s*["\']?image\/avif/i', $tag ) ) {
			return $tag;
		}
		// A preload that already says type="image/webp" is rewritten too; otherwise the browser
		// preloads the WebP and then the <picture> downloads the AVIF as well.
		// Only follow what the page really shows: if no image on this page is served in a new
		// format from these files (excluded, or a CSS background that stays WebP), leave the preload alone.
		$known = '' !== $href ? ( $this->served[ $href ] ?? null ) : null;
		foreach ( '' !== $set ? self::parse_srcset( $set ) : [] as [ $url ] ) {
			$known ??= $this->served[ $url ] ?? null;
		}
		if ( ! $known ) {
			return $tag;
		}
		foreach ( [ $known ] as $format ) {
			$new_href = '' !== $href ? $this->nextgen_url( $href, $format ) : null;
			$new_set  = '' !== $set ? $this->convert_srcset( $set, $format ) : '';
			if ( ( '' !== $href && ! $new_href ) || ( '' !== $set && count( self::parse_srcset( $new_set ) ) !== count( self::parse_srcset( $set ) ) ) ) {
				continue;
			}
			if ( $new_href ) {
				$attrs['href'] = esc_attr( $new_href );
			}
			if ( '' !== $new_set ) {
				$attrs['imagesrcset'] = esc_attr( $new_set );
			}
			$attrs['type'] = 'image/' . $format;
			return self::build_tag( 'link', $attrs );
		}
		return $tag;
	}

	private function css_url( array $m ): string {
		$url  = self::decode( $m[2] );
		$webp = $this->nextgen_url( $url, 'webp' );
		if ( ! $webp ) {
			return $m[0];
		}
		$this->served[ $url ] ??= 'webp';
		// The URL is the page's own URL plus ".webp", so it needs no new escaping.
		return 'url(' . $m[1] . $webp . ( $m[3] ?? '' ) . $m[1] . ')';
	}

	/**
	 * Replace every uploads image URL inside an attribute value (plain, srcset, or JSON with \/ escapes) with its WebP copy.
	 */
	private function swap_urls_in( string $value ): string {
		return (string) preg_replace_callback(
			'#(?:https?:)?(?:\\\\?/){2}[^\s"\'&,<>]+?\.(?:jpe?g|png|gif)(?=[\s"\'&,<>]|$)#i',
			function ( $m ) {
				$escaped = str_contains( $m[0], '\\/' );
				$url     = $escaped ? str_replace( '\\/', '/', $m[0] ) : $m[0];
				$webp    = $this->nextgen_url( $url, 'webp' );
				if ( ! $webp ) {
					return $m[0];
				}
				return $escaped ? str_replace( '/', '\\/', $webp ) : $webp;
			},
			$value
		);
	}

	/**
	 * URL of the next-gen copy if the file exists, else null.
	 */
	private function nextgen_url( string $url, string $format ): ?string {
		$key = $format . '|' . $url;
		if ( array_key_exists( $key, $this->nextgen ) ) {
			return $this->nextgen[ $key ];
		}
		[ $base, $query ] = Urls::split( $url );
		$path             = Urls::to_path( $base );
		$result           = null;
		if ( $path && preg_match( '/\.(jpe?g|png|gif|webp)$/i', $path, $ext ) && ! ( 'webp' === $format && 'webp' === strtolower( $ext[1] ) ) ) {
			if ( is_file( $path . '.' . $format ) ) {
				$result = $base . '.' . $format . $query;
			} elseif ( is_file( $path ) ) {
				// No copy yet: maybe a file outside the Media Library. The Found queue will make one.
				$this->missing[ $path ] = true;
			}
		}
		return $this->nextgen[ $key ] = $result;
	}

	/**
	 * Convert a srcset to this format, but only when every candidate has a copy.
	 * A partial list would let the browser pick a too-small file and show a blurry image.
	 */
	private function convert_srcset( string $srcset, string $format ): string {
		$out = [];
		foreach ( self::parse_srcset( $srcset ) as [ $url, $descriptor ] ) {
			$new = $this->nextgen_url( $url, $format );
			if ( ! $new ) {
				return '';
			}
			$out[] = trim( $new . ' ' . $descriptor );
		}
		return implode( ', ', $out );
	}

	/**
	 * Look up, in one query, the attachments behind <img> tags that have no srcset.
	 */
	private function find_attachments( array $tags ): void {
		$wanted = [];
		foreach ( $tags as $tag ) {
			if ( preg_match( '/\s(?:data-lazy-|data-)?srcset\s*=/i', $tag ) || preg_match( '/\bwp-image-\d+/', $tag ) ) {
				continue;
			}
			// The real image: a lazy-load attribute wins over a placeholder src="data:...".
			$attrs = self::parse_attrs( $tag );
			$real  = '';
			foreach ( [ 'data-lazy-src', 'data-src', 'src' ] as $name ) {
				$value = self::decode( (string) ( $attrs[ $name ] ?? '' ) );
				if ( '' !== $value && ! str_starts_with( $value, 'data:' ) ) {
					$real = $value;
					break;
				}
			}
			if ( '' === $real ) {
				continue;
			}
			$path = Urls::to_path( $real );
			if ( ! $path ) {
				continue;
			}
			foreach ( self::base_keys( Urls::relative( $path ) ) as $key ) {
				$cached = wp_cache_get( $key, 'mgio_att' );
				if ( false !== $cached ) {
					$this->attachments[ $key ] = (int) $cached;
				} else {
					$wanted[ $key ] = true;
				}
			}
		}
		if ( ! $wanted ) {
			return;
		}

		$files = [];
		foreach ( array_keys( $wanted ) as $key ) {
			foreach ( [ 'jpg', 'jpeg', 'png', 'gif', 'webp' ] as $ext ) {
				$files[ "$key.$ext" ]        = $key;
				$files[ "$key-scaled.$ext" ] = $key;
			}
		}
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $files ), '%s' ) );
		$rows         = $wpdb->get_results(
			$wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value IN ($placeholders)", array_keys( $files ) ) // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders
		);
		foreach ( array_keys( $wanted ) as $key ) {
			$this->attachments[ $key ] = 0;
		}
		foreach ( $rows as $row ) {
			$this->attachments[ $files[ $row->meta_value ] ] = (int) $row->post_id;
		}
		foreach ( array_keys( $wanted ) as $key ) {
			wp_cache_set( $key, $this->attachments[ $key ], 'mgio_att', DAY_IN_SECONDS );
		}
	}

	/**
	 * "2026/10/roll-768x768.webp" => ["2026/10/roll", "2026/10/roll-768x768"].
	 *
	 * @return string[]
	 */
	private static function base_keys( string $relative ): array {
		$no_ext = (string) preg_replace( '/\.[a-z0-9]+$/i', '', $relative );
		$keys   = [ (string) preg_replace( '/-(?:\d+x\d+|scaled)$/', '', $no_ext ), $no_ext ];
		return array_values( array_unique( $keys ) );
	}

	/**
	 * Build srcset + sizes for an <img> that has none, from the attachment's registered sizes
	 * with the same aspect ratio as the file in src.
	 *
	 * @return array{0:string,1:string}
	 */
	private function build_srcset( string $src, array $attrs ): array {
		$path = Urls::to_path( Urls::split( $src )[0] );
		if ( ! $path ) {
			return [ '', '' ];
		}
		$id = 0;
		if ( preg_match( '/\bwp-image-(\d+)\b/', (string) ( $attrs['class'] ?? '' ), $m ) ) {
			$id = (int) $m[1];
		}
		foreach ( self::base_keys( Urls::relative( $path ) ) as $key ) {
			$id = $id ?: ( $this->attachments[ $key ] ?? 0 );
		}
		$meta = $id ? wp_get_attachment_metadata( $id ) : null;
		if ( empty( $meta['sizes'] ) || empty( $meta['width'] ) ) {
			return [ '', '' ];
		}

		$candidates = [ [ wp_basename( (string) $meta['file'] ), (int) $meta['width'], (int) $meta['height'] ] ];
		foreach ( $meta['sizes'] as $size ) {
			$candidates[] = [ (string) $size['file'], (int) $size['width'], (int) $size['height'] ];
		}
		$file    = wp_basename( $path );
		$current = null;
		foreach ( $candidates as $c ) {
			if ( $c[0] === $file ) {
				$current = $c;
				break;
			}
		}
		if ( ! $current || ! $current[1] || ! $current[2] ) {
			return [ '', '' ];
		}

		$display = isset( $attrs['width'] ) && ctype_digit( (string) $attrs['width'] ) ? (int) $attrs['width'] : $current[1];
		$limit   = max( $current[1], 2 * $display );
		$base    = substr( Urls::split( $src )[0], 0, -strlen( $file ) );
		$set     = [];
		foreach ( $candidates as [ $name, $w, $h ] ) {
			if ( $w && $h && $w <= $limit && wp_image_matches_ratio( $current[1], $current[2], $w, $h ) && is_file( dirname( $path ) . '/' . $name ) ) {
				$set[ $w ] = $base . $name . ' ' . $w . 'w';
			}
		}
		if ( count( $set ) < 2 ) {
			return [ '', '' ];
		}
		ksort( $set );
		return [ implode( ', ', $set ), sprintf( '(max-width: %1$dpx) 100vw, %1$dpx', $display ) ];
	}

	/**
	 * @return array<int,array{0:string,1:string}> URL and descriptor ("300w", "2x" or "").
	 */
	private static function parse_srcset( string $srcset ): array {
		$out = [];
		foreach ( preg_split( '/,\s+|,(?=\S+\s+\d)/', trim( $srcset ) ) ?: [] as $candidate ) {
			$parts = preg_split( '/\s+/', trim( $candidate ), 2 );
			if ( ! empty( $parts[0] ) ) {
				$out[] = [ $parts[0], $parts[1] ?? '' ];
			}
		}
		return $out;
	}

	/**
	 * Attributes in order. Values stay HTML-encoded; null means an attribute with no value.
	 *
	 * @return array<string,?string>
	 */
	private static function parse_attrs( string $tag ): array {
		$inner = (string) preg_replace( '/^<[a-z0-9]+|\/?>$/i', '', $tag );
		preg_match_all( self::ATTR_RE, $inner, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL );
		$attrs = [];
		foreach ( $matches as $m ) {
			$name = strtolower( (string) $m[1] );
			if ( ! isset( $attrs[ $name ] ) ) {
				$attrs[ $name ] = $m[2] ?? $m[3] ?? $m[4];
			}
		}
		return $attrs;
	}

	private static function build_tag( string $name, array $attrs ): string {
		$html = '<' . $name;
		foreach ( $attrs as $key => $value ) {
			if ( null === $value ) {
				$html .= ' ' . $key;
			} elseif ( str_contains( $value, '"' ) ) {
				$html .= ' ' . $key . "='" . $value . "'";
			} else {
				$html .= ' ' . $key . '="' . $value . '"';
			}
		}
		return $html . '>';
	}

	private static function decode( string $value ): string {
		return html_entity_decode( $value, ENT_QUOTES | ENT_HTML5 );
	}
}
