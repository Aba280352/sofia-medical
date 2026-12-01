<?php
/**
 * Plugin Name: Sofia page cache
 * Description: Serves ready-made copies of the public pages. Made for this site: the copies end exactly when the Elementor form nonce changes, so the forms always get a current one. To turn it off, delete this file (or write "off" to wp-content/cache/sofia-pages/mode).
 * Version: 1.0.0
 * Author: TZD SEO
 *
 * Lives in wp-content/mu-plugins. Rules:
 * - Only GET, only the main domain over https, only visitors who are not logged in, only published Sofia pages at
 *   their exact address, only status 200. Ad and analytics parameters (utm_*, gclid, fbclid...) are ignored; any
 *   other parameter skips the cache. Forms, admin, login, REST, cron, feeds, sitemaps and redirects never touch it.
 * - A copy is used only while: the nonce period is the same (12 hours), nothing was saved on the site since it was
 *   made, and every local CSS / JS file it links to still exists and has not changed.
 * - Mode file: "on" = everyone, "test" = only requests with the header X-Sofia-Cache-Test: 1, anything else = off.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class Sofia_Cache {
	const TICK   = 43200; // half of WordPress's 24 hour nonce life
	const IGNORE = '/^(utm_[a-z_]+|gclid|gbraid|wbraid|gad_source|gad_campaignid|fbclid|msclkid|srsltid|_gl|_ga)$/';

	private static $file  = '';
	private static $path  = '';
	private static $start = 0;
	private static $tick  = 0;
	private static $store = false;

	public static function dir() { return WP_CONTENT_DIR . '/cache/sofia-pages'; }

	private static function tick( $time ) { return (int) ceil( $time / self::TICK ); }

	private static function mode() {
		$m = self::dir() . '/mode';
		return is_file( $m ) ? trim( (string) @file_get_contents( $m ) ) : 'off';
	}

	/* the address this request may be cached under, or '' */
	private static function request_path() {
		$mode = self::mode();
		if ( 'on' !== $mode && ! ( 'test' === $mode && '1' === ( $_SERVER['HTTP_X_SOFIA_CACHE_TEST'] ?? '' ) ) ) { return ''; }
		if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || '/index.php' !== ( $_SERVER['SCRIPT_NAME'] ?? '' ) ) { return ''; }
		if ( is_admin() || ! is_ssl() || defined( 'WP_CLI' ) || wp_doing_cron() || wp_doing_ajax() ) { return ''; }
		if ( ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) || ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) || ! empty( $_SERVER['PHP_AUTH_USER'] ) || ! empty( $_SERVER['HTTP_RANGE'] ) ) { return ''; }
		$host = strtolower( (string) ( $_SERVER['HTTP_HOST'] ?? '' ) );
		if ( ! $host || $host !== strtolower( (string) parse_url( (string) get_option( 'home' ), PHP_URL_HOST ) ) ) { return ''; }
		foreach ( array_keys( $_COOKIE ) as $c ) {
			if ( 'wordpress_test_cookie' !== $c && preg_match( '/^(wordpress|wp-postpass|wp-settings|comment_author|elementor)/i', (string) $c ) ) { return ''; }
		}
		$parts = explode( '?', (string) ( $_SERVER['REQUEST_URI'] ?? '' ), 2 );
		foreach ( array_keys( $_GET ) as $k ) {
			if ( ! preg_match( self::IGNORE, (string) $k ) ) { return ''; }
		}
		if ( ! $_GET && isset( $parts[1] ) && '' !== $parts[1] ) { return ''; }
		$path = rawurldecode( $parts[0] );
		if ( '' === $path || '/' !== $path[0] || '/' !== substr( $path, -1 ) || strlen( $path ) > 700 ) { return ''; }
		if ( preg_match( '#//|\.|\\\\|[\x00-\x1f]|^/wp-#', $path ) ) { return ''; }
		return $path;
	}

	public static function boot() {
		self::$start = microtime( true );
		self::$tick  = self::tick( time() );
		self::$path  = self::request_path();
		if ( '' !== self::$path ) {
			self::$file = self::dir() . '/' . sha1( self::$path ) . '.cache';
			self::serve();
			add_action( 'template_redirect', [ __CLASS__, 'watch' ], 1 );
		}
		self::purge_hooks();
		add_filter( 'cron_schedules', [ __CLASS__, 'schedule' ] );
		add_action( 'sofia_cache_warm', [ __CLASS__, 'warm' ] );
		add_action( 'init', [ __CLASS__, 'plan' ], 99 );
	}

	/* a valid copy: [ meta, html ], or null */
	private static function read( $file, $path ) {
		$raw = is_file( $file ) ? @file_get_contents( $file ) : false;
		if ( ! $raw ) { return null; }
		$cut = strpos( $raw, "\n" );
		if ( ! $cut ) { return null; }
		$meta = json_decode( substr( $raw, 0, $cut ), true );
		$html = substr( $raw, $cut + 1 );
		if ( ! is_array( $meta ) || ( $meta['path'] ?? '' ) !== $path || ( $meta['len'] ?? 0 ) !== strlen( $html ) ) { return null; }
		if ( ( $meta['tick'] ?? 0 ) !== self::tick( time() ) ) { return null; }
		if ( self::purged_at() >= ( $meta['start'] ?? 0 ) ) { return null; }
		foreach ( (array) ( $meta['files'] ?? [] ) as $f => $mtime ) {
			if ( @filemtime( ABSPATH . $f ) !== $mtime ) { return null; }
		}
		return [ $meta, $html ];
	}

	private static function serve() {
		$hit = self::read( self::$file, self::$path );
		if ( ! $hit || headers_sent() ) { return; }
		foreach ( $hit[0]['headers'] as $h ) { header( $h, 0 !== stripos( $h, 'link:' ) ); } // WordPress sends more than one Link header
		header( 'X-Sofia-Cache: HIT' );
		echo $hit[1]; // the same HTML WordPress made for this page
		self::beat();
		exit;
	}

	/* cached views skip WordPress, so once in 5 minutes one of them starts the scheduled tasks, after the page was sent */
	private static function beat() {
		$f = self::dir() . '/beat';
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) { return; }
		if ( is_file( $f ) && time() - (int) @filemtime( $f ) < 300 ) { return; }
		@touch( $f );
		while ( ob_get_level() ) { @ob_end_flush(); }
		flush();
		try {
			// at this early point WordPress has not set its cron constants yet
			if ( ! defined( 'WP_CRON_LOCK_TIMEOUT' ) && function_exists( 'wp_functionality_constants' ) ) { wp_functionality_constants(); }
			if ( function_exists( 'spawn_cron' ) && defined( 'WP_CRON_LOCK_TIMEOUT' ) ) { spawn_cron(); }
		} catch ( \Throwable $e ) { return; }
	}

	/* decide, after redirects, whether this page may be saved */
	public static function watch() {
		if ( $_GET || ! is_page() || is_preview() || is_user_logged_in() || post_password_required() || is_paged() || is_404() ) { return; }
		$id = get_queried_object_id();
		if ( 'publish' !== get_post_status( $id ) || get_post_meta( $id, '_sofia_url', true ) !== self::$path ) { return; }
		// the copy may only live as long as the form nonce, so both clocks must agree
		if ( ! function_exists( 'wp_nonce_tick' ) || (int) wp_nonce_tick( 'elementor_pro_atomic_forms_send_form' ) !== self::$tick ) { return; }
		self::$store = true;
		header( 'X-Sofia-Cache: MISS' );
		ob_start( [ __CLASS__, 'save' ] );
	}

	public static function save( $html, $phase ) {
		$whole = ( $phase & PHP_OUTPUT_HANDLER_START ) && ( $phase & PHP_OUTPUT_HANDLER_FINAL );
		if ( ! $whole || ! self::$store || 200 !== http_response_code() || ! did_action( 'wp_footer' ) ) { return $html; }
		if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) { return $html; }
		$err = error_get_last();
		if ( $err && in_array( $err['type'], [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ], true ) ) { return $html; }
		if ( strlen( $html ) < 20000 || '</html>' !== substr( rtrim( $html ), -7 ) || ! preg_match( '/<h1[\s>]/', $html ) ) { return $html; }
		// a page with a form must carry the nonce the form needs
		if ( false !== strpos( $html, '<form' ) && false === strpos( $html, 'atomicFormsSendForm' ) ) { return $html; }
		$headers = [];
		foreach ( headers_list() as $h ) {
			if ( preg_match( '/^set-cookie:/i', $h ) || preg_match( '/^cache-control:.*(no-store|no-cache|private)/i', $h ) ) { return $html; }
			if ( preg_match( '/^(content-type|link|referrer-policy|x-content-type-options|x-frame-options|x-robots-tag):/i', $h ) ) { $headers[] = $h; }
		}
		if ( self::$tick !== self::tick( time() ) || self::purged_at() >= self::$start ) { return $html; }
		// the files this page depends on, with their exact time
		$files = [];
		if ( preg_match_all( '#(?:href|src)=["\']https://[^/"\']+/(wp-(?:content|includes)/[^"\'?]+\.(?:css|js))#', $html, $m ) ) {
			foreach ( array_unique( $m[1] ) as $f ) {
				$f = rawurldecode( $f );
				if ( false !== strpos( $f, '..' ) ) { return $html; }
				$t = @filemtime( ABSPATH . $f );
				if ( ! $t ) { return $html; } // a missing file: never keep this copy
				$files[ $f ] = $t;
			}
		}
		foreach ( [ WPMU_PLUGIN_DIR . '/sofia-cache.php', WP_PLUGIN_DIR . '/sofia-site/sofia-site.php' ] as $f ) {
			$rel = ltrim( substr( $f, strlen( rtrim( ABSPATH, '/' ) ) ), '/' );
			$t   = @filemtime( ABSPATH . $rel );
			if ( ! $t ) { return $html; }
			$files[ $rel ] = $t;
		}
		$meta = json_encode( [ 'path' => self::$path, 'tick' => self::$tick, 'start' => self::$start, 'len' => strlen( $html ), 'headers' => $headers, 'files' => $files ] );
		if ( ! $meta || ! self::ready() ) { return $html; }
		$tmp  = self::$file . '.' . bin2hex( random_bytes( 5 ) ) . '.tmp';
		$data = $meta . "\n" . $html;
		if ( @file_put_contents( $tmp, $data ) === strlen( $data ) ) { @rename( $tmp, self::$file ); } else { @unlink( $tmp ); }
		return $html;
	}

	private static function ready() {
		$d = self::dir();
		if ( ! is_dir( $d ) && ! @mkdir( $d, 0755, true ) ) { return false; }
		if ( ! is_file( $d . '/index.php' ) ) { @file_put_contents( $d . '/index.php', "<?php // Silence is golden.\n" ); }
		return is_writable( $d );
	}

	/* ---------- clearing: anything saved on the site clears all the copies ---------- */
	private static function purged_at() {
		$f = self::dir() . '/purged';
		return is_file( $f ) ? (float) @file_get_contents( $f ) : 0;
	}

	public static function purge() {
		if ( ! is_dir( self::dir() ) ) { return; }
		@file_put_contents( self::dir() . '/purged', sprintf( '%.4F', microtime( true ) ), LOCK_EX );
		foreach ( (array) glob( self::dir() . '/*.{cache,tmp}', GLOB_BRACE ) as $f ) { @unlink( $f ); }
	}

	public static function purge_post( $id ) {
		$type = get_post_type( $id );
		if ( wp_is_post_revision( $id ) || wp_is_post_autosave( $id ) || in_array( $type, [ 'revision', 'customize_changeset', 'oembed_cache', 'user_request' ], true ) ) { return; }
		self::purge();
	}

	public static function purge_meta( $mid, $id, $key ) {
		// Elementor writes these by itself while a page is shown, they are not edits
		if ( preg_match( '/^_elementor_(css|page_assets|controls_usage|inline_svg)|cache/', (string) $key ) || 'revision' === get_post_type( $id ) ) { return; }
		if ( preg_match( '/^(_elementor_|_sofia_(seo|url)$|_wp_page_template$|_thumbnail_id$|_wp_attachment_|_wp_attached_file$)/', (string) $key ) ) { self::purge(); }
	}

	public static function purge_option( $name ) {
		if ( in_array( $name, [ 'home', 'siteurl', 'blogname', 'blogdescription', 'blog_public', 'site_icon', 'page_on_front', 'show_on_front', 'stylesheet', 'template', 'active_plugins', 'permalink_structure', 'WPLANG', 'timezone_string', 'sidebars_widgets', 'elementor_active_kit', 'elementor_pro_theme_builder_conditions', 'sofia_attrs_mode', 'sofia_media_map', 'sofia_footer_id' ], true ) || 0 === strpos( (string) $name, 'theme_mods_' ) || 0 === strpos( (string) $name, 'elementor_experiment-' ) ) { self::purge(); }
	}

	private static function purge_hooks() {
		foreach ( [ 'save_post', 'before_delete_post', 'trashed_post', 'untrashed_post', 'edit_attachment', 'delete_attachment' ] as $h ) { add_action( $h, [ __CLASS__, 'purge_post' ], 999 ); }
		foreach ( [ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ] as $h ) { add_action( $h, [ __CLASS__, 'purge_meta' ], 999, 3 ); }
		foreach ( [ 'added_option', 'updated_option', 'deleted_option' ] as $h ) { add_action( $h, [ __CLASS__, 'purge_option' ], 999 ); }
		foreach ( [ 'elementor/core/files/clear_cache', 'upgrader_process_complete', 'activated_plugin', 'deactivated_plugin', 'switch_theme', 'customize_save_after', 'wp_update_nav_menu', 'redirection_redirect_updated', 'redirection_redirect_deleted', 'redirection_redirect_enabled', 'redirection_redirect_disabled' ] as $h ) {
			add_action( $h, function () { Sofia_Cache::purge(); }, 999 );
		}
	}

	/* ---------- warming: a few pages at a time, so a visitor rarely meets a page that is not ready ---------- */
	public static function schedule( $s ) {
		$s['sofia_5min'] = [ 'interval' => 300, 'display' => 'Every 5 minutes (Sofia page cache)' ];
		return $s;
	}

	public static function plan() {
		$next = wp_next_scheduled( 'sofia_cache_warm' );
		$on   = 'on' === self::mode();
		if ( $on && ! $next ) { wp_schedule_event( time() + 60, 'sofia_5min', 'sofia_cache_warm' ); }
		if ( ! $on && $next ) { wp_clear_scheduled_hook( 'sofia_cache_warm' ); }
	}

	public static function warm() {
		if ( 'on' !== self::mode() ) { return 0; }
		$load = function_exists( 'sys_getloadavg' ) ? sys_getloadavg() : [ 0 ];
		if ( $load[0] > 12 ) { return 0; } // the server is busy, try again in 5 minutes
		global $wpdb;
		$t0   = microtime( true );
		$done = 0;
		$urls = $wpdb->get_col( "SELECT pm.meta_value FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_sofia_url' AND p.post_status = 'publish' AND p.post_type = 'page'" );
		$urls = array_unique( $urls );
		usort( $urls, function ( $a, $b ) { return strlen( $a ) <=> strlen( $b ); } );
		foreach ( $urls as $path ) {
			if ( self::read( self::dir() . '/' . sha1( $path ) . '.cache', $path ) ) { continue; }
			wp_remote_get( home_url( implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) ) ), [ 'timeout' => 10, 'redirection' => 0, 'sslverify' => apply_filters( 'https_local_ssl_verify', false ), 'user-agent' => 'Sofia page cache' ] );
			if ( ++$done >= 8 || microtime( true ) - $t0 > 20 ) { break; }
		}
		return $done;
	}
}

Sofia_Cache::boot();
