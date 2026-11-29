<?php
// Lightweight health check, same contract as the Ansible-managed /healthz:
// HTTP 200 "OK", or HTTP 503 "FAIL: <names of failing checks>".
// It deliberately does NOT bootstrap Drupal and does NOT query the database, so a short
// database interruption cannot make every web container unhealthy at the same time.

$files_dir = '/var/www/drupal/web/sites/default/files';

$checks = [
    // Ansible equivalent: efs_mounted. Here: the shared volume is present and writable.
    'shared_files' => is_dir($files_dir) && is_writable($files_dir),
    // Same name as in Ansible.
    'drupal_code'  => is_file('/var/www/drupal/web/index.php'),
    // Ansible equivalent: db_credentials. Here: the database environment variables are present.
    'db_config'    => (string) getenv('DB_HOST') !== '' && (string) getenv('DB_NAME') !== '',
];

$failed = array_keys(array_filter($checks, static fn (bool $ok): bool => !$ok));

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

if ($failed === []) {
    http_response_code(200);
    echo "OK\n";
} else {
    http_response_code(503);
    echo 'FAIL: ' . implode(',', $failed) . "\n";
}
