<?php

/** Only this dedicated test runner creates a schema; it never selects an application database. */
require dirname(__DIR__, 2).'/vendor/autoload.php';

$database = getenv('DB_DATABASE');
if ($database === false || $database === '') {
    $database = 'codex_public_ids_test_purchasing_'.getmypid().'_'.bin2hex(random_bytes(4));
}
if (! preg_match('/^codex_public_ids_test_purchasing_[a-zA-Z0-9_]+$/D', $database)) {
    throw new LogicException('Refusing a database outside the isolated purchasing test prefix.');
}
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => $database, 'DB_URL' => '',
    'APP_CONFIG_CACHE' => dirname(__DIR__, 2).'/storage/framework/phase3-no-config-cache.php'] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}
$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = getenv('DB_PORT') ?: '33316';
if (! in_array($host, ['127.0.0.1', 'localhost', '::1'], true) || ! ctype_digit((string) $port)) {
    throw new LogicException('Purchasing tests require a local isolated MariaDB server.');
}
$username = getenv('DB_USERNAME');
$password = getenv('DB_PASSWORD');
if (! is_string($username) || $username === '' || $username === 'root') {
    throw new LogicException('Purchasing tests require a dedicated isolated MariaDB account, not root.');
}
$pdo = new PDO('mysql:host='.$host.';port='.$port,
    $username, is_string($password) ? $password : '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if (! str_contains((string) $pdo->query('SELECT VERSION()')->fetchColumn(), 'MariaDB')) {
    throw new LogicException('The purchasing integration runner requires MariaDB.');
}
$pdo->exec('CREATE DATABASE IF NOT EXISTS `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
register_shutdown_function(static function () use ($pdo, $database): void {
    $pdo->exec('DROP DATABASE IF EXISTS `'.$database.'`');
});
echo 'Isolated MariaDB test schema: '.$database.PHP_EOL;
