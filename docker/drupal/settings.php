<?php

// phpcs:ignoreFile
// Drupal settings for the LOCAL Docker environment.
// This file contains NO credentials. Everything environment-specific is read from environment
// variables that docker-compose.yml passes in from docker/.env (see .env.example).

use Drupal\Core\Installer\InstallerKernel;
use Symfony\Component\HttpFoundation\Request;

// Fail loudly (instead of connecting with empty values) if configuration is missing.
foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DRUPAL_HASH_SALT'] as $required_env) {
  if ((string) getenv($required_env) === '') {
    throw new \RuntimeException("Missing required environment variable: $required_env (see docker/.env.example)");
  }
}
unset($required_env);

// --- Database (MariaDB container; stands in for the managed database in AWS) -------------------
$databases['default']['default'] = [
  'driver' => 'mysql',
  'database' => getenv('DB_NAME'),
  'username' => getenv('DB_USER'),
  'password' => getenv('DB_PASSWORD'),
  'host' => getenv('DB_HOST'),
  'port' => getenv('DB_PORT') ?: '3306',
  'prefix' => '',
  'collation' => 'utf8mb4_general_ci',
  'namespace' => 'Drupal\\mysql\\Driver\\Database\\mysql',
  'autoload' => 'core/modules/mysql/src/Driver/Database/mysql/',
];

// --- Values that MUST be identical in every web container --------------------------------------
$settings['hash_salt'] = getenv('DRUPAL_HASH_SALT');
$settings['config_sync_directory'] = '/var/www/private/config/sync';
$settings['file_private_path'] = '/var/www/private/files';
$settings['update_free_access'] = FALSE;
$settings['entity_update_batch_size'] = 50;

// --- Reverse proxy (Nginx) ---------------------------------------------------------------------
// The web containers are not published to the host: only Nginx can reach them. So the address
// that connects to Apache is the trusted proxy, and its forwarded headers can be believed.
if (PHP_SAPI !== 'cli' && !empty($_SERVER['REMOTE_ADDR'])) {
  $settings['reverse_proxy'] = TRUE;
  $settings['reverse_proxy_addresses'] = [$_SERVER['REMOTE_ADDR']];
  $settings['reverse_proxy_trusted_headers'] = Request::HEADER_X_FORWARDED_FOR
    | Request::HEADER_X_FORWARDED_HOST
    | Request::HEADER_X_FORWARDED_PROTO;
}

// Optional: comma-separated regular expressions of allowed host names (empty = not enforced).
$trusted_hosts = array_filter(array_map('trim', explode(',', (string) getenv('DRUPAL_TRUSTED_HOSTS'))));
if ($trusted_hosts) {
  $settings['trusted_host_patterns'] = array_values($trusted_hosts);
}
unset($trusted_hosts);

// --- Redis cache (skipped during installation; the init script enables the module afterwards) --
$redis_host = (string) getenv('REDIS_HOST');
$redis_services = $app_root . '/modules/contrib/redis/redis.services.yml';
if ($redis_host !== '' && extension_loaded('redis') && !InstallerKernel::installationAttempted() && file_exists($redis_services)) {
  $settings['redis.connection']['interface'] = 'PhpRedis';
  $settings['redis.connection']['host'] = $redis_host;
  $settings['redis.connection']['port'] = (int) (getenv('REDIS_PORT') ?: 6379);
  $settings['cache']['default'] = 'cache.backend.redis';
  $settings['cache_prefix'] = 'drupal_local_';
  // Lets the Redis services work even before the module is enabled.
  $settings['container_yamls'][] = 'modules/contrib/redis/redis.services.yml';
  $class_loader->addPsr4('Drupal\\redis\\', $app_root . '/modules/contrib/redis/src');
}
unset($redis_host, $redis_services);
