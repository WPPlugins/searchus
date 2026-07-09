<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Legacy stubs (F1.1g, F1.1h). Monthly query usage is authoritative on the API
 * (license_usage + billing_month) and in GET /v1/usage. Do not maintain a parallel
 * plugin-side daily counter.
 */

/**
 * @deprecated Always 0. Use GET /v1/usage (query_usage / query_cap) for counts.
 */
function fw_si_get_query_count_today(): int {
  return 0;
}

/**
 * @deprecated No-op. Usage is recorded when POST /v1/query succeeds.
 */
function fw_si_increment_query_count(): void {
}

/**
 * @deprecated Always false. API enforces caps.
 */
function fw_si_has_hit_query_limit(): bool {
  return false;
}

/**
 * @deprecated Always false. Use admin usage UI or GET /v1/usage for warnings.
 */
function fw_si_is_near_query_limit(): bool {
  return false;
}
