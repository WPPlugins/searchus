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

	// Spaced WordPress path probes (scanners turn wp-content/... into "wp content ...").
	// Do not match lone words like "uploads", "themes", or "login".
	if ( str_starts_with( $collapsed, 'wp content' )
		|| strpos( $collapsed, 'wordpress wp admin' ) !== false
		|| strpos( $collapsed, 'tinymce plugins' ) !== false ) {
		return true;
	}
	// Default-theme asset path probes once spaces replace slashes (not bare "twentytwentyfour").
	if ( preg_match( '/\btwentytwenty(?:one|two|three|four|five)?\b.*\b(?:assets|patterns|fonts|styles|templates|parts|theme\.json)\b/i', $collapsed )
		|| preg_match( '/\b(?:assets|patterns|fonts|styles|templates|parts|theme\.json)\b.*\btwentytwenty/i', $collapsed ) ) {
		return true;
	}
	// Hex / octal XSS escape probes (\x27, \047, URL-encoded \x…).
	if ( preg_match( '/\\\\x[0-9a-f]{2}|\\\\0[0-7]{2}/i', $q ) || preg_match( '/%5cx[0-9a-f]{2}/i', $lower ) ) {
		return true;
	}

	// Scanner signatures that reach search as words once "/" and "-" become spaces (Smart 404),
	// and torrent listings pasted as searches. Same rules as the SearchUs API.
	if ( preg_match( '/\bproc\s+self\b|(?:^|\s)@fs(?:\s|$)|\btfvars\b|\btfstate\b|\bapi_server\b|\bbafk[a-z2-7]{20,}|\bz9x8c7v6b5\b/i', $lower ) ) {
		return true;
	}
	if ( preg_match( '/\b[0-9a-f]{32,40}\b|&tr=|magnet:|urn:btih/i', $lower ) ) {
		return true;
	}
	if ( preg_match( '/[\'"]\s*>|>\s*[\'"]/', $q ) ) {
		return true;
	}
	// Only symbols ("**", "'>\""). A lone "*" is the browse-all query.
	if ( $q !== '*' && ! preg_match( '/[\p{L}\p{N}]/u', $q ) ) {
		return true;
	}

	return false;
}

/**
 * True when a Smart 404 search (words from a missing URL) is only scanner path words and numbers,
 * e.g. /admin/login/ or /api/v1/config/. Not used for typed searches: a visitor may search "login" on purpose.
 *
 * @param string $query Query derived from the missing URL.
 * @return bool
 */
function fw_si_is_smart404_probe_query( $query ): bool {
	static $probe = null;
	if ( $probe === null ) {
		$probe = array_flip(
			preg_split(
				'/\s+/',
				'admin administrator login logout signin signup register auth oauth sso user users account accounts profile '
				. 'api apis rest graphql v1 v2 v3 v4 config configs configuration settings env environment environ secret secrets '
				. 'token tokens key keys credential credentials private public backup backups bak old new test tests tmp temp dev '
				. 'staging stage prod production debug console server status health healthz metrics actuator ui uploads upload '
				. 'wp wordpress includes content ajax json xmlrpc cgi bin vendor plugin plugins theme themes assets core js css '
				. 'jquery min map maint maintenance install setup shell cmd db database sql dump git svn docs doc cron log logs '
				. 'phpmyadmin adminer dashboard panel cpanel manager portal internal system root home swagger openapi schema'
			)
		);
	}
	$words = preg_split( '/[^a-z0-9]+/', strtolower( (string) $query ), -1, PREG_SPLIT_NO_EMPTY );
	if ( ! is_array( $words ) || ! $words ) {
		return false;
	}
	$has_probe_word = false;
	foreach ( $words as $w ) {
		if ( isset( $probe[ $w ] ) ) {
			$has_probe_word = true;
		} elseif ( ! ctype_digit( $w ) ) {
			return false;
		}
	}
	return $has_probe_word;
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
	$is_bot = fw_si_is_bot_user_agent_request();
	return $is_bot;
}

/**
 * Same test as fw_si_is_bot_request() for use before `init`: a login cookie stands in for is_user_logged_in(),
 * because asking for the current user that early can run before plugins add their login handlers.
 *
 * @return bool
 */
function fw_si_is_bot_request_early(): bool {
	if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ) {
		return false;
	}
	if ( defined( 'LOGGED_IN_COOKIE' ) && isset( $_COOKIE[ LOGGED_IN_COOKIE ] ) ) {
		return false;
	}
	return fw_si_is_bot_user_agent_request();
}

/**
 * Search engine or AI crawler named by the user agent, as the short name the SearchUs service verifies
 * ('google', 'bing', 'openai', …), or ''. Anyone can send these user agents: the service checks the
 * request's address, and shows results only to the real crawler. Crawler searches are never counted.
 *
 * @return string
 */
function fw_si_search_crawler_name(): string {
	static $name = null;
	if ( $name !== null ) {
		return $name;
	}
	$ua    = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) ) ) : '';
	$found = '';
	if ( $ua !== '' ) {
		$crawlers = array(
			'google'     => 'googlebot|google-inspectiontool',
			'bing'       => 'bingbot|adidxbot',
			'duckduckgo' => 'duckduckbot|duckassistbot',
			'yandex'     => 'yandexbot',
			'baidu'      => 'baiduspider',
			'apple'      => 'applebot',
			'yahoo'      => 'slurp',
			'naver'      => 'yeti\/',
			'seznam'     => 'seznambot',
			'qwant'      => 'qwantbot|qwantify',
			'openai'     => 'gptbot|oai-searchbot|chatgpt-user',
			'anthropic'  => 'claudebot|claude-user|claude-searchbot',
			'perplexity' => 'perplexitybot|perplexity-user',
		);
		foreach ( $crawlers as $short => $pattern ) {
			if ( preg_match( '/' . $pattern . '/', $ua ) ) {
				$found = $short;
				break;
			}
		}
	}
	/**
	 * Search engine or AI crawler for the current request ('' for none). Smart 404 pages, and results pages
	 * on the Free plan, show such crawlers real results and the attribution; other bots get the theme's 404
	 * or the short results page.
	 *
	 * @param string $found Short crawler name, or ''.
	 * @param string $ua    Lowercased user agent.
	 */
	$name = (string) apply_filters( 'fw_si_search_crawler', $found, $ua );
	return $name;
}

/**
 * True on the Free plan, where results pages carry the SearchUs attribution and search engines are
 * welcome to crawl them. On paid plans results pages are kept away from crawlers.
 *
 * @return bool
 */
function fw_si_crawlers_read_results_pages(): bool {
	$free = function_exists( 'fw_si_tier' ) && fw_si_tier() === 'free';
	/**
	 * Whether search engine and AI crawlers get full results pages (and robots.txt does not block them).
	 *
	 * @param bool $allow Default: true on the Free plan, false on paid plans.
	 */
	return (bool) apply_filters( 'fw_si_crawlers_read_results_pages', $free );
}

/**
 * User agent half of bot detection (no login check).
 *
 * @return bool
 */
function fw_si_is_bot_user_agent_request(): bool {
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
	return (bool) apply_filters( 'fw_si_is_bot_request', $is_bot, $ua );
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
	// Short words on Keep (or auto list) are searchable; do not treat them as stop-only.
	$keep = function_exists( 'fw_si_short_words_keep_map' ) ? fw_si_short_words_keep_map() : [];
	$lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( (string) $query ), 'UTF-8' ) : strtolower( trim( (string) $query ) );
	$words = preg_split( '/[^\p{L}\p{N}]+/u', $lower, -1, PREG_SPLIT_NO_EMPTY );
	if ( ! is_array( $words ) || ! $words ) {
		return false;
	}
	foreach ( $words as $w ) {
		if ( isset( $keep[ $w ] ) ) {
			return false;
		}
		if ( ! isset( $stop[ $w ] ) ) {
			return false;
		}
	}
	return true;
}
