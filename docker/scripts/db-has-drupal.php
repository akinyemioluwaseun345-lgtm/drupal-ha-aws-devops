<?php
// Exit codes: 0 = Drupal tables exist, 1 = database reachable but no Drupal tables, 2 = cannot connect.
// Used by drupal-init so an existing site can never be re-installed over by mistake.
try {
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s',
        getenv('DB_HOST'),
        getenv('DB_PORT') ?: '3306',
        getenv('DB_NAME')
    );
    $pdo = new PDO($dsn, (string) getenv('DB_USER'), (string) getenv('DB_PASSWORD'), [PDO::ATTR_TIMEOUT => 5]);
    $found = $pdo->query("SHOW TABLES LIKE 'users_field_data'")->fetchColumn();
    exit($found ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, 'Database not reachable yet: ' . $e->getMessage() . PHP_EOL);
    exit(2);
}
