<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Natural-language price constraints from free-text search queries
 * (e.g. "red shoes under $100", "laptop between 200 and 500").
 *
 * Used to: (1) strip constraint phrases from the API keyword query so noise
 * tokens like "under" do not pollute ranking, and (2) hard-filter WooCommerce
 * products by effective price after results return.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * @return array{
 *   min: ?float,
 *   max: ?float,
 *   active: bool,
 *   label: string,
 *   search_query: string,
 *   raw_query: string
 * }
 */
function fw_si_empty_price_constraints( string $query = '' ): array {
	$q = trim( $query );
	return [
		'min'          => null,
		'max'          => null,
		'active'       => false,
		'label'        => '',
		'search_query' => $q,
		'raw_query'    => $q,
	];
}

/**
 * Normalize a money amount token (e.g. "1,200.50", "99") to float or null.
 *
 * @param string $raw Amount token.
 * @return float|null
 */
function fw_si_parse_money_amount( string $raw ): ?float {
	$raw = trim( $raw );
	if ( $raw === '' ) {
		return null;
	}
	// Strip currency words / symbols that may linger on the token edges.
	$raw = preg_replace( '/^(?:usd|eur|gbp|cad|aud|jpy)\s*/i', '', $raw );
	$raw = preg_replace( '/\s*(?:usd|eur|gbp|cad|aud|jpy)$/i', '', (string) $raw );
	$raw = str_replace( [ '$', '€', '£', '¥', '₽', '₹' ], '', (string) $raw );
	$raw = trim( (string) $raw );
	// Keep digits, comma, dot, space.
	$raw = preg_replace( '/[^\d.,\s]/', '', $raw );
	$raw = trim( (string) $raw );
	if ( $raw === '' || ! preg_match( '/\d/', $raw ) ) {
		return null;
	}
	// European "1.234,56" vs US "1,234.56" — prefer last separator as decimal when both present.
	if ( strpos( $raw, ',' ) !== false && strpos( $raw, '.' ) !== false ) {
		if ( strrpos( $raw, ',' ) > strrpos( $raw, '.' ) ) {
			$raw = str_replace( '.', '', $raw );
			$raw = str_replace( ',', '.', $raw );
		} else {
			$raw = str_replace( ',', '', $raw );
		}
	} elseif ( strpos( $raw, ',' ) !== false ) {
		// "1,234" thousands or "9,99" decimal — if exactly one comma and 1–2 digits after, treat as decimal.
		if ( preg_match( '/^\d{1,3}(,\d{3})+$/', $raw ) ) {
			$raw = str_replace( ',', '', $raw );
		} elseif ( preg_match( '/^\d+,\d{1,2}$/', $raw ) ) {
			$raw = str_replace( ',', '.', $raw );
		} else {
			$raw = str_replace( ',', '', $raw );
		}
	}
	$raw = preg_replace( '/\s+/', '', $raw );
	if ( $raw === '' || ! is_numeric( $raw ) ) {
		return null;
	}
	$n = (float) $raw;
	if ( ! is_finite( $n ) || $n < 0 ) {
		return null;
	}
	return $n;
}

/**
 * Whether this store treats the word "pound(s)" as money (GBP).
 *
 * Woo currency GBP → yes. Otherwise no (US/outdoor "under 5 pounds" is mass).
 * `lb` / `oz` are never money regardless of currency.
 *
 * @return bool
 */
function fw_si_price_constraints_pounds_means_money(): bool {
	$currency = function_exists( 'get_woocommerce_currency' )
		? strtoupper( (string) get_woocommerce_currency() )
		: '';
	/**
	 * Override whether bare "pound(s)" in NL price phrases means GBP.
	 *
	 * @param bool   $means_money Default: Woo currency is GBP.
	 * @param string $currency    Uppercase Woo currency code, or ''.
	 */
	return (bool) apply_filters( 'fw_si_price_constraints_pounds_means_money', $currency === 'GBP', $currency );
}

/**
 * Amount pattern fragment for regex (currency optional around number).
 *
 * @param bool $pounds_as_money When true (GBP stores), allow bare "pound(s)" as a currency word.
 * @return string
 */
function fw_si_price_amount_regex_fragment( bool $pounds_as_money = false ): string {
	$cur = '\$|€|£|¥|₽|₹';
	$words = 'usd|eur|gbp|cad|aud|dollars?|bucks?|euros?';
	if ( $pounds_as_money ) {
		$words .= '|pounds?';
	}
	// Optional currency prefix/suffix and optional "usd"/etc.; number with , . spaces.
	return '(?:(?:' . $cur . ')\s*)?(?:\d{1,3}(?:[,\s]\d{3})*(?:[.,]\d{1,2})?|\d+(?:[.,]\d{1,2})?)(?:\s*(?:' . $cur . '|' . $words . '))?';
}

/**
 * Mask typed mass constraints so NL price parsing does not treat them as money.
 *
 * Always masks lb/lbs/oz/ounce/ounces. Masks pound/pounds only when the store
 * does not use GBP (on GBP sites "under 5 pounds" is money; "under 5 lb" is mass).
 *
 * @param string $query            Raw query.
 * @param bool   $pounds_as_money  When true, leave "pound(s)" phrases for the price parser.
 * @return string Query with mass phrases replaced by spaces.
 */
function fw_si_price_constraints_mask_weight_phrases( string $query, bool $pounds_as_money = false ): string {
	$op = 'under|below|less\s+than|at\s+most|no\s+more\s+than|up\s+to|over|above|more\s+than|at\s+least';
	// Mass abbreviations are never money — including on UK/GBP stores ("under 5 lb").
	$unit = 'lb|lbs|oz|ounce|ounces';
	if ( ! $pounds_as_money ) {
		$unit .= '|pound|pounds';
	}
	$masked = preg_replace(
		'/\b(?:' . $op . ')\s*\d+(?:\.\d+)?\s*(?:' . $unit . ')\b/iu',
		' ',
		$query
	);
	return is_string( $masked ) ? $masked : $query;
}

/**
 * Format a number for SERP chip labels using store currency when available.
 *
 * @param float $amount Amount.
 * @return string
 */
function fw_si_format_price_constraint_amount( float $amount ): string {
	if ( function_exists( 'wc_price' ) ) {
		// wc_price returns HTML; strip tags for chip text.
		$html = wc_price( $amount );
		$text = trim( wp_strip_all_tags( (string) $html ) );
		// Collapse spaces WC may inject around symbol.
		$text = preg_replace( '/\s+/u', ' ', $text );
		return is_string( $text ) && $text !== '' ? $text : (string) $amount;
	}
	$symbol = function_exists( 'get_woocommerce_currency_symbol' )
		? (string) get_woocommerce_currency_symbol()
		: '$';
	if ( abs( $amount - round( $amount ) ) < 0.001 ) {
		return $symbol . number_format_i18n( $amount, 0 );
	}
	return $symbol . number_format_i18n( $amount, 2 );
}

/**
 * Human label for active constraints (chip / banner).
 *
 * @param float|null $min Min price or null.
 * @param float|null $max Max price or null.
 * @return string
 */
function fw_si_price_constraint_label( ?float $min, ?float $max ): string {
	if ( $min !== null && $max !== null ) {
		return sprintf(
			/* translators: 1: min formatted price, 2: max formatted price */
			__( '%1$s – %2$s', 'searchus' ),
			fw_si_format_price_constraint_amount( $min ),
			fw_si_format_price_constraint_amount( $max )
		);
	}
	if ( $max !== null ) {
		/* translators: %s: formatted max price e.g. $100 */
		return sprintf( __( 'Under %s', 'searchus' ), fw_si_format_price_constraint_amount( $max ) );
	}
	if ( $min !== null ) {
		/* translators: %s: formatted min price e.g. $50 */
		return sprintf( __( 'Over %s', 'searchus' ), fw_si_format_price_constraint_amount( $min ) );
	}
	return '';
}

/**
 * Parse NL price constraints from a search query and return residual keyword query.
 *
 * Supports phrases like:
 * - under $100 / below 100 / less than $50 / max $80 / up to 200 / cheaper than $40
 * - over $50 / above 100 / more than $20 / at least $15 / min $10
 * - between $50 and $100 / $50-$100 / from 50 to 100
 *
 * @param string $query Original search string.
 * @return array{min:?float,max:?float,active:bool,label:string,search_query:string,raw_query:string}
 */
function fw_si_parse_query_price_constraints( string $query ): array {
	$raw = trim( $query );
	if ( $raw === '' ) {
		return fw_si_empty_price_constraints( '' );
	}

	/**
	 * Disable NL price parsing (e.g. custom catalog without WC).
	 *
	 * @param bool   $enabled Default true.
	 * @param string $query   Query.
	 */
	if ( ! apply_filters( 'fw_si_query_price_constraints_enabled', true, $raw ) ) {
		return fw_si_empty_price_constraints( $raw );
	}

	$pounds_money = fw_si_price_constraints_pounds_means_money();
	$amt          = fw_si_price_amount_regex_fragment( $pounds_money );
	// Mass phrases ("over 40 oz", non-GBP "under 5 pounds") are not money. On GBP stores,
	// "under 5 pounds" stays for price; "under 5 lb" is still masked as mass.
	$work = fw_si_price_constraints_mask_weight_phrases( $raw, $pounds_money );
	$min  = null;
	$max  = null;
	$hits = 0;

	// Helper: record a match strip and optional min/max.
	$apply = static function ( string $pattern, string $mode ) use ( &$work, &$min, &$max, &$hits ): void {
		if ( ! preg_match( $pattern, $work, $m ) ) {
			return;
		}
		$full = $m[0];
		if ( $mode === 'between' && isset( $m[1], $m[2] ) ) {
			$a = fw_si_parse_money_amount( (string) $m[1] );
			$b = fw_si_parse_money_amount( (string) $m[2] );
			if ( $a === null || $b === null ) {
				return;
			}
			$lo = min( $a, $b );
			$hi = max( $a, $b );
			$min = $min === null ? $lo : max( $min, $lo );
			$max = $max === null ? $hi : min( $max, $hi );
		} elseif ( $mode === 'max' && isset( $m[1] ) ) {
			$v = fw_si_parse_money_amount( (string) $m[1] );
			if ( $v === null ) {
				return;
			}
			$max = $max === null ? $v : min( $max, $v );
		} elseif ( $mode === 'min' && isset( $m[1] ) ) {
			$v = fw_si_parse_money_amount( (string) $m[1] );
			if ( $v === null ) {
				return;
			}
			$min = $min === null ? $v : max( $min, $v );
		} else {
			return;
		}
		$work = preg_replace( $pattern, ' ', $work, 1 );
		$work = is_string( $work ) ? $work : '';
		$hits++;
	};

	// between A and B / from A to B
	$apply(
		'/\b(?:between|from)\s+(' . $amt . ')\s+(?:and|to|–|—|-)\s+(' . $amt . ')\b/iu',
		'between'
	);
	// A to B (word) — currency optional on both sides.
	$apply(
		'/(?<![\w.])(' . $amt . ')\s+to\s+(' . $amt . ')(?![\w.])/iu',
		'between'
	);
	// A-B / A–B only with currency cue on at least one side (avoids "Galaxy 12-13").
	$cur = '\$|€|£|¥|₽|₹|usd|eur|gbp|cad|aud|dollars?|bucks?|euros?';
	if ( $pounds_money ) {
		$cur .= '|pounds?';
	}
	$num = '(?:\d{1,3}(?:[,\s]\d{3})*(?:[.,]\d{1,2})?|\d+(?:[.,]\d{1,2})?)';
	$money_left  = '(?:(?:' . $cur . ')\s*)' . $num . '(?:\s*(?:' . $cur . '))?';
	$money_right = '(?:(?:' . $cur . ')\s*)?' . $num . '(?:\s*(?:' . $cur . '))';
	$money_any   = '(?:(?:' . $cur . ')\s*)?' . $num . '(?:\s*(?:' . $cur . '))?';
	// left has currency, right any money-ish number
	$apply(
		'/(?<![\w.])(' . $money_left . ')\s*(?:–|—|-)\s*(' . $money_any . ')(?![\w.])/iu',
		'between'
	);
	// right has currency (if left pattern did not already match)
	$apply(
		'/(?<![\w.])(' . $money_any . ')\s*(?:–|—|-)\s*(' . $money_right . ')(?![\w.])/iu',
		'between'
	);

	// Max-style.
	$max_words = 'under|below|less\s+than|cheaper\s+than|upto|up\s+to|max(?:imum)?|at\s+most|no\s+more\s+than|not\s+more\s+than|≤|<=';
	$apply(
		'/\b(?:' . $max_words . ')\s*:?\s*(' . $amt . ')\b/iu',
		'max'
	);
	// "cheaper|under $100" already covered; also "$100 or less" / "100 or under".
	$apply(
		'/\b(' . $amt . ')\s+or\s+(?:less|under|below|cheaper)\b/iu',
		'max'
	);

	// Min-style.
	$min_words = 'over|above|more\s+than|greater\s+than|at\s+least|min(?:imum)?|starting\s+at|from|≥|>=';
	// "from $X" alone is min; "from X to Y" already consumed above when "to" present.
	$apply(
		'/\b(?:' . $min_words . ')\s*:?\s*(' . $amt . ')\b/iu',
		'min'
	);
	$apply(
		'/\b(' . $amt . ')\s+or\s+(?:more|over|above)\b/iu',
		'min'
	);

	// Collapse residue.
	$residue = trim( preg_replace( '/\s+/u', ' ', (string) $work ) );
	// Drop lone residual currency tokens.
	$residue = trim( preg_replace( '/(?:^|\s)(?:\$|€|£|¥)(?=\s|$)/u', ' ', $residue ) );
	$residue = trim( preg_replace( '/\s+/u', ' ', (string) $residue ) );

	if ( $hits === 0 || ( $min === null && $max === null ) ) {
		return fw_si_empty_price_constraints( $raw );
	}

	// Invalid range (min > max after merges) — drop constraints.
	if ( $min !== null && $max !== null && $min > $max ) {
		return fw_si_empty_price_constraints( $raw );
	}

	$label = fw_si_price_constraint_label( $min, $max );

	$out = [
		'min'          => $min,
		'max'          => $max,
		'active'       => true,
		'label'        => $label,
		'search_query' => $residue,
		'raw_query'    => $raw,
	];

	/**
	 * Filter parsed price constraints for a query.
	 *
	 * @param array  $out   Constraint bag.
	 * @param string $query Original query.
	 */
	$filtered = apply_filters( 'fw_si_parse_query_price_constraints', $out, $raw );
	return is_array( $filtered ) ? $filtered : $out;
}

/**
 * Whether constraints have a min and/or max to apply.
 *
 * @param array<string,mixed> $constraints Constraints bag.
 * @return bool
 */
function fw_si_price_constraints_active( array $constraints ): bool {
	if ( empty( $constraints['active'] ) ) {
		return false;
	}
	return ( isset( $constraints['min'] ) && $constraints['min'] !== null )
		|| ( isset( $constraints['max'] ) && $constraints['max'] !== null );
}

/**
 * Keyword query to send to the Search API after stripping price phrases.
 *
 * Empty residue uses wildcard so pure price intent still returns a catalog pool to filter.
 *
 * @param array<string,mixed> $constraints Constraints from parser.
 * @return string
 */
function fw_si_price_constraints_api_query( array $constraints ): string {
	$raw = isset( $constraints['raw_query'] ) ? (string) $constraints['raw_query'] : '';
	if ( ! fw_si_price_constraints_active( $constraints ) ) {
		return $raw;
	}
	$q = isset( $constraints['search_query'] ) ? trim( (string) $constraints['search_query'] ) : '';
	if ( $q === '' ) {
		return '*';
	}
	return $q;
}

/**
 * Effective unit price for filter checks (WooCommerce live price).
 *
 * Uses the same "from"/min semantics as WC shop price filters for variables.
 *
 * @param mixed $product WC_Product or null.
 * @return float|null Null when unknown / free empty.
 */
function fw_si_wc_product_effective_filter_price( $product ): ?float {
	if ( ! is_object( $product ) || ! method_exists( $product, 'get_price' ) ) {
		return null;
	}
	$price = $product->get_price();
	if ( ( $price === '' || $price === null ) && method_exists( $product, 'is_type' ) && $product->is_type( 'variable' )
		&& method_exists( $product, 'get_variation_price' ) ) {
		$min = $product->get_variation_price( 'min', true );
		if ( $min !== '' && $min !== null && is_numeric( $min ) ) {
			return (float) $min;
		}
	}
	if ( $price === '' || $price === null || ! is_numeric( $price ) ) {
		// Some catalogs only have regular price set.
		if ( method_exists( $product, 'get_regular_price' ) ) {
			$reg = $product->get_regular_price();
			if ( $reg !== '' && $reg !== null && is_numeric( $reg ) ) {
				return (float) $reg;
			}
		}
		return null;
	}
	return (float) $price;
}

/**
 * Whether a WC product matches min/max constraints.
 *
 * @param mixed      $product      WC product.
 * @param float|null $min          Inclusive min (null = no floor).
 * @param float|null $max          Inclusive max (null = no ceiling).
 * @return bool
 */
function fw_si_wc_product_matches_price_constraints( $product, ?float $min, ?float $max ): bool {
	$price = fw_si_wc_product_effective_filter_price( $product );
	if ( $price === null ) {
		return false;
	}
	if ( $min !== null && $price < $min ) {
		return false;
	}
	if ( $max !== null && $price > $max ) {
		return false;
	}
	return true;
}

/**
 * Resolve a payload result id to a product post ID, or 0.
 *
 * @param mixed $id Result id.
 * @return int
 */
function fw_si_result_id_to_product_post_id( $id ): int {
	if ( is_int( $id ) ) {
		$pid = $id;
	} elseif ( is_string( $id ) && ctype_digit( $id ) ) {
		$pid = (int) $id;
	} elseif ( is_string( $id ) && preg_match( '/^(?:product:)?(\d+)$/', $id, $m ) ) {
		$pid = (int) $m[1];
	} else {
		return 0;
	}
	if ( $pid <= 0 ) {
		return 0;
	}
	if ( get_post_type( $pid ) !== 'product' ) {
		return 0;
	}
	return $pid;
}

/**
 * Whether a result id is a product present in the payload products list (or post_type product).
 *
 * @param mixed               $id      Result id.
 * @param array<string,mixed> $payload Payload.
 * @return bool
 */
function fw_si_payload_result_is_product( $id, array $payload ): bool {
	if ( fw_si_result_id_to_product_post_id( $id ) > 0 ) {
		return true;
	}
	$products = isset( $payload['products'] ) && is_array( $payload['products'] ) ? $payload['products'] : [];
	foreach ( $products as $pid ) {
		// loose compare so "12" === 12.
		// phpcs:ignore WordPress.PHP.StrictComparisons.LooseComparison -- payload id types vary (int|string).
		if ( $pid == $id ) {
			return true;
		}
	}
	return false;
}

/**
 * Leftover words that mean "browse by price only" (parity with SearchSaaS _PRICE_BROWSE_FILLERS).
 *
 * @return array<int,string>
 */
function fw_si_price_browse_filler_words(): array {
	return [
		'everything',
		'anything',
		'all',
		'stuff',
		'things',
		'items',
		'products',
		'product',
		'gear',
		'whatever',
		'something',
	];
}

/**
 * True when residual keywords are empty or only browse fillers ("everything under $100").
 *
 * @param string $leftover Residual after stripping the money phrase.
 * @return bool
 */
function fw_si_is_price_browse_leftover( string $leftover ): bool {
	$leftover = strtolower( trim( $leftover ) );
	if ( $leftover === '' || $leftover === '*' ) {
		return true;
	}
	$words = preg_split( '/\s+/', $leftover, -1, PREG_SPLIT_NO_EMPTY );
	if ( ! is_array( $words ) || $words === [] ) {
		return true;
	}
	$fillers = array_fill_keys( fw_si_price_browse_filler_words(), true );
	foreach ( $words as $w ) {
		if ( ! isset( $fillers[ $w ] ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Hard-filter payload product hits by NL price constraints (live WC prices).
 *
 * Buying-intent browse (empty leftover / fillers) is products-by-price on the API;
 * non-product filler is not kept for that path (POOL-21). Keyword+price misses still wipe.
 * ("everything under $100", bare "under $100"). When the leftover names a
 * product type/keyword ("shoes under $100", "poop under $100") and no products
 * pass the price filter, the whole payload is emptied — content must not fill
 * in (and spell rewrites like poop→pool must not leave a lone page).
 *
 * @param array               $payload     Search payload.
 * @param array<string,mixed> $constraints Constraints bag.
 * @return array
 */
function fw_si_apply_price_constraints_to_payload( array $payload, array $constraints ): array {
	if ( ! fw_si_price_constraints_active( $constraints ) ) {
		return $payload;
	}
	if ( ! function_exists( 'wc_get_product' ) ) {
		// No WooCommerce: cannot live-price filter; leave payload as-is but note constraints.
		$payload['price_constraints'] = [
			'min'    => $constraints['min'] ?? null,
			'max'    => $constraints['max'] ?? null,
			'label'  => (string) ( $constraints['label'] ?? '' ),
			'active' => true,
			'applied'=> false,
		];
		return $payload;
	}

	$min = isset( $constraints['min'] ) && $constraints['min'] !== null ? (float) $constraints['min'] : null;
	$max = isset( $constraints['max'] ) && $constraints['max'] !== null ? (float) $constraints['max'] : null;

	$price_ok_cache = [];

	$product_allowed = static function ( $id ) use ( &$price_ok_cache, $min, $max, $payload ): bool {
		if ( ! fw_si_payload_result_is_product( $id, $payload ) ) {
			// Non-products pass through lists that mix types; product-only lists never include them.
			return true;
		}
		$key = is_scalar( $id ) ? (string) $id : '';
		if ( $key !== '' && array_key_exists( $key, $price_ok_cache ) ) {
			return $price_ok_cache[ $key ];
		}
		$post_id = fw_si_result_id_to_product_post_id( $id );
		if ( $post_id <= 0 ) {
			$price_ok_cache[ $key ] = false;
			return false;
		}
		$product = wc_get_product( $post_id );
		$ok      = fw_si_wc_product_matches_price_constraints( $product, $min, $max );
		/**
		 * Filter whether a product ID passes NL price constraints.
		 *
		 * @param bool       $ok      Match.
		 * @param int        $post_id Product ID.
		 * @param float|null $min     Min.
		 * @param float|null $max     Max.
		 * @param mixed      $product WC product.
		 */
		$ok = (bool) apply_filters( 'fw_si_wc_product_matches_price_constraints', $ok, $post_id, $min, $max, $product );
		$price_ok_cache[ $key ] = $ok;
		return $ok;
	};

	$filter_list = static function ( array $ids ) use ( $product_allowed ): array {
		$out = [];
		foreach ( $ids as $id ) {
			if ( $product_allowed( $id ) ) {
				$out[] = $id;
			}
		}
		return $out;
	};

	// products list: only keep matching products.
	if ( isset( $payload['products'] ) && is_array( $payload['products'] ) ) {
		$payload['products'] = $filter_list( $payload['products'] );
	}

	// Mixed lists: drop failing products only.
	foreach ( [ 'all', 'content' ] as $key ) {
		if ( isset( $payload[ $key ] ) && is_array( $payload[ $key ] ) ) {
			$payload[ $key ] = $filter_list( $payload[ $key ] );
		}
	}

	$prod_n = isset( $payload['products'] ) && is_array( $payload['products'] ) ? count( $payload['products'] ) : 0;
	$leftover = isset( $constraints['search_query'] ) ? trim( (string) $constraints['search_query'] ) : '';
	// Keyword + price with no matching products → empty SERP (not a guide/page filler).
	if ( $prod_n === 0 && ! fw_si_is_price_browse_leftover( $leftover ) ) {
		foreach ( [ 'all', 'content', 'media', 'images', 'videos', 'documents', 'audio', 'products' ] as $key ) {
			if ( isset( $payload[ $key ] ) && is_array( $payload[ $key ] ) ) {
				$payload[ $key ] = [];
			}
		}
		$payload['result_count'] = 0;
		if ( isset( $payload['tab_visibility'] ) && is_array( $payload['tab_visibility'] ) ) {
			foreach ( array_keys( $payload['tab_visibility'] ) as $tab ) {
				$payload['tab_visibility'][ $tab ] = false;
			}
		}
		// Drop inventing spell banners (poop → pool) but keep the failed keyword crossed out.
		$payload['spell_suggestion']   = '';
		$payload['spell_applied']      = false;
		$payload['spell_original']     = '';
		$payload['spell_alternatives'] = [];
		$drop_words                    = preg_split( '/\s+/', $leftover, -1, PREG_SPLIT_NO_EMPTY );
		$drop_words                    = is_array( $drop_words ) ? array_values( array_filter( array_map( 'strval', $drop_words ) ) ) : [];
		if ( $drop_words !== [] ) {
			$payload['spell_kind']    = 'dropped';
			$payload['spell_dropped'] = $drop_words;
		} else {
			$payload['spell_kind']    = '';
			$payload['spell_dropped'] = [];
		}
	} else {
		$all = isset( $payload['all'] ) && is_array( $payload['all'] ) ? $payload['all'] : [];
		$payload['result_count'] = count( $all );

		// Tab visibility: drop products tab when empty after filter.
		if ( isset( $payload['tab_visibility'] ) && is_array( $payload['tab_visibility'] ) ) {
			if ( $prod_n === 0 ) {
				$payload['tab_visibility']['products'] = false;
			}
		}
	}

	$payload['price_constraints'] = [
		'min'     => $min,
		'max'     => $max,
		'label'   => (string) ( $constraints['label'] ?? fw_si_price_constraint_label( $min, $max ) ),
		'active'  => true,
		'applied' => true,
		'search_query' => (string) ( $constraints['search_query'] ?? '' ),
	];

	return $payload;
}

/**
 * One-line SERP banner copy for an active price constraint.
 *
 * @param array<string,mixed> $constraints Constraints bag or payload price_constraints.
 * @return string
 */
function fw_si_price_constraints_serp_limit_copy( array $constraints ): string {
	$label = isset( $constraints['label'] ) ? trim( (string) $constraints['label'] ) : '';
	if ( $label === '' ) {
		$min = isset( $constraints['min'] ) && $constraints['min'] !== null ? (float) $constraints['min'] : null;
		$max = isset( $constraints['max'] ) && $constraints['max'] !== null ? (float) $constraints['max'] : null;
		$label = fw_si_price_constraint_label( $min, $max );
	}
	if ( $label === '' ) {
		return '';
	}
	/* translators: %s: price label e.g. Under $100 */
	return sprintf( __( 'Showing products priced %s', 'searchus' ), $label );
}
