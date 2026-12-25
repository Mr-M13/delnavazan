<?php
if (getenv('DZN_FINANCIAL_RECONCILIATION_CONCURRENCY_TEST') !== 'start' || !defined('WP_CLI') || !WP_CLI) { fwrite(STDERR, "Financial reconciliation concurrency start refused.\n"); exit(1); }
$file = '/var/www/html/refund-results/recon-start';
if (file_put_contents($file, '1') === false) throw new RuntimeException('Financial reconciliation start barrier unavailable');
echo "Financial reconciliation concurrency barrier released\n";
