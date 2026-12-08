<?php
declare(strict_types=1);

$host    = getenv('DB_HOST') ?: 'localhost';
$port    = getenv('DB_PORT') ?: '4000';
$dbname  = getenv('DB_NAME') ?: 'seeds_labo';
$dbuser  = getenv('DB_USER') ?: 'root';
$dbpass  = getenv('DB_PASS') ?: '';
$charset = 'utf8mb4';

$dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset={$charset}";

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
	
		// Enable SSL/TLS for TiDB Cloud
    PDO::MYSQL_ATTR_SSL_CA => getenv('DB_SSL_CA') ?: '/etc/ssl/certs/ca-certificates.crt',
];

try {
    $pdo = new PDO($dsn, $dbuser, $dbpass, $options);
} catch (PDOException $e) {
    error_log('Database connection failed: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to connect to the database. Please contact the system administrator.');
}