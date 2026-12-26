<?php
if (getenv('DZN_FINANCIAL_RECONCILIATION_CONCURRENCY_TEST') !== 'prepare' || !defined('WP_CLI') || !WP_CLI) { fwrite(STDERR, "Financial reconciliation concurrency prepare refused.\n"); exit(1); }
$dir = '/var/www/html/refund-results';
if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) throw new RuntimeException('Financial reconciliation result directory unavailable');
@unlink($dir . '/recon-start');
echo "Financial reconciliation concurrency barrier ready\n";
