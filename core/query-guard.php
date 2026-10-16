<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Query guard: reject bot/scanner queries before they reach the API or analytics.
 * Evaluation runs only on the WordPress server; matched junk is not sent to the SearchUs API
 * or any third-party service. Patterns target vulnerability scanners probing file paths
 * (wp-content/, wp-admin/, .php, etc.) and common injection attempts. Real user searches
 * rarely contain these patterns.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Check whether a search query looks like a bot/scanner probe rather than a real user search.
 *
 * @param string $query Raw search query.
 * @return bool True if the query should be silently rejected (no API call, no analytics).
 */
function fw_si_is_junk_query( $query ) {
	$q = trim( (string) $query );
	if ( $q === '' ) {
		return false;
	}

	$lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( $q, 'UTF-8' ) : strtolower( $q );

	$path_fragments = array(
		'wp-content/',
		'wp-admin/',
		'wp-includes/',
		'wp-json/',
		'wp-login',
		'wp-config',
		'xmlrpc.php',
		'/etc/passwd',
		'../',
		'.env',
		'cgi-bin/',
	);
	foreach ( $path_fragments as $frag ) {
		if ( strpos( $lower, $frag ) !== false ) {
			return true;
		}
	}

	$file_extensions = array(
		'.php', '.js', '.css', '.sql', '.bak', '.old', '.zip',
		'.tar', '.gz', '.rar', '.7z', '.log', '.ini',
		'.htaccess', '.htpasswd', '.xml', '.json', '.yml', '.yaml',
		'.sh', '.py', '.rb', '.pl', '.cgi', '.asp', '.aspx',
		'.jsp', '.config', '.conf', '.save', '.swp', '.dist',
		'.txt', '.html', '.toml', '.mjs', '.cjs', '.ts',
		'.pem', '.key', '.map', '.crt', '.pwd',
	);
	foreach ( $file_extensions as $ext ) {
		if ( substr( $lower, -strlen( $ext ) ) === $ext ) {
			return true;
		}
	}

	// e.g. wp-config.php.old, config.php.bak
	if ( preg_match( '/\.php\.(?:old|bak|txt|swp|dist|save|orig|~)\b/i', $lower ) ) {
		return true;
	}

	// Scanner queries that paste CDN / API hostnames (maps.googleapis.com, gstatic, GTM, etc.)
	if ( preg_match( '/\.(?:googleapis|gstatic|google-analytics|googletagmanager)\.com\b/i', $lower ) ) {
		return true;
	}

	// URL-as-query (bots searching for full URLs)
	if ( preg_match( '#^https?://#i', $q ) ) {
		return true;
	}

	// Directory traversal or absolute path
	if ( isset( $q[0] ) && ( $q[0] === '/' || $q[0] === '\\' ) ) {
		if ( preg_match( '#^[/\\\\][\w./-]+\.\w{1,5}$#', $q ) ) {
			return true;
		}
	}

	// Null byte injection
	if ( strpos( $q, "\0" ) !== false || strpos( $lower, '%00' ) !== false ) {
		return true;
	}

	// XSS probing
	if ( strpos( $lower, '<script' ) !== false || strpos( $lower, 'javascript:' ) !== false ) {
		return true;
	}

	// SQL injection fragments
	if ( preg_match( '/\bunion\s+select\b/i', $q ) || preg_match( '/\bor\s+1\s*=\s*1\b/i', $q ) ) {
		return true;
	}

	// ThinkPHP RCE probes hit WordPress search as ?s=index/think/app/invokefunction.
	if ( strpos( $lower, 'invokefunction' ) !== false ) {
		return true;
	}

	// Yoast/schema SearchAction placeholder requested literally.
	$collapsed = strtolower( trim( preg_replace( '/\s+/', ' ', $q ) ) );
	if ( in_array( $collapsed, array( '{search_term_string}', 'search_term_string', '%7bsearch_term_string%7d' ), true ) ) {
		return true;
	}

	// Same scanner list seen on miracleslab, funnelwon.com, and roadrunner208.
	// .php7 slips past an end-of-string ".php" check.
	if ( strpos( $lower, '.php' ) !== false ) {
		return true;
	}
	if ( strpos( $lower, 'debug' ) !== false ) {
		return true;
	}
	foreach ( array( 'graphql', 'actuator', 'telescope', 'ignition', 'pprof', 'heapdump', 'configprops', 'phpinfo', '_profiler', 'well-known', 'well known', 'serviceaccount', 'kubernetes', 'cgi bin', '_vti_pvt', 'master.key', 'application properties', 'session properties', 'server status' ) as $word ) {
		if ( strpos( $lower, $word ) !== false ) {
			return true;
		}
	}

	return false;
}

/**
 * True when the current request comes from a crawler, monitor or script rather than a visitor's browser.
 * Such requests never reach the API, so they are not counted toward the plan or recorded in Analytics.
 * Logged-in users, WP-CLI and cron are never treated as bots.
 *
 * @return bool
 */
function fw_si_is_bot_request(): bool {
	static $is_bot = null;
	if ( $is_bot !== null ) {
		return $is_bot;
	}
	if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() || is_user_logged_in() ) {
		$is_bot = false;
		return $is_bot;
	}
	$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) ) ) : '';
	// Every browser sends a user agent; an empty one is a script.
	// Brand names alone are not listed: DuckDuckGo, Telegram, Baidu, Sogou and Yandex also ship browsers or in-app
	// browsers that name themselves. Their crawlers end in "bot" or "spider". "Cubot" is an Android phone brand.
	$is_bot = $ua === '' || (bool) preg_match(
		'/(?<!cu)bot\b|bot\/|crawl|spider|slurp|scrap|fetch|curl|wget|python|java\/|go-http|okhttp|axios|node-fetch|libwww|httpclient|http_request|guzzle|postman|insomnia|headless|phantomjs|puppeteer|playwright|selenium|lighthouse|pagespeed|gtmetrix|pingdom|uptime|monitor|statuscake|facebookexternalhit|embedly|^whatsapp\/|preview|ahrefs|semrush|mj12|bytespider|archive\.org|ia_archiver|claude|perplexity|chatgpt|anthropic|ccbot|cohere|diffbot/',
		$ua
	);
	/**
	 * Override bot detection for the current request.
	 *
	 * @param bool   $is_bot True when the request is treated as a bot.
	 * @param string $ua     Lowercased user agent.
	 */
	$is_bot = (bool) apply_filters( 'fw_si_is_bot_request', $is_bot, $ua );
	return $is_bot;
}

/**
 * True when every word in the query is a stop word (e.g. "and", "the of").
 * The API drops stop words, so such a search can never match anything; callers skip the API call.
 *
 * @param string $query Search query.
 * @return bool
 */
function fw_si_is_stop_words_only_query( $query ): bool {
	static $stop = null;
	if ( $stop === null ) {
		$stop = function_exists( 'fw_si_live_stop_words' ) ? array_flip( fw_si_live_stop_words() ) : [];
	}
	if ( ! $stop ) {
		return false;
	}
	$lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( (string) $query ), 'UTF-8' ) : strtolower( trim( (string) $query ) );
	$words = preg_split( '/[^\p{L}\p{N}]+/u', $lower, -1, PREG_SPLIT_NO_EMPTY );
	if ( ! is_array( $words ) || ! $words ) {
		return false;
	}
	foreach ( $words as $w ) {
		if ( ! isset( $stop[ $w ] ) ) {
			return false;
		}
	}
	return true;
}
