<?php

// ========================================
// APPLICATION ENVIRONMENT
// ========================================

// Keep local XAMPP development working by default.
// Set APP_ENV=production on the live server.
$appEnv = strtolower(trim((string) (getenv('APP_ENV') ?: 'development')));
$isProduction = ($appEnv === 'production');

// Use UTC consistently for database/application timestamps.
date_default_timezone_set('UTC');

// ========================================
// DATABASE CONFIGURATION
// ========================================

$host = trim((string) (getenv('DB_HOST') ?: 'localhost'));
$dbname = trim((string) (getenv('DB_NAME') ?: ($isProduction ? '' : 'dsparrot_db')));
$username = (string) (getenv('DB_USER') !== false
    ? getenv('DB_USER')
    : ($isProduction ? '' : 'root'));
$password = (string) (getenv('DB_PASS') !== false
    ? getenv('DB_PASS')
    : ($isProduction ? '' : ''));

// Production must never silently fall back to local XAMPP credentials.
if (
    $host === '' ||
    $dbname === '' ||
    $username === '' ||
    ($isProduction && $password === '')
) {
    error_log('DSPARROT Database Configuration Error: Required database environment variables are missing.');

    http_response_code(500);
    exit('The application is temporarily unavailable. Please try again later.');
}

try {

    $dsn = "mysql:host={$host};dbname={$dbname};charset=utf8mb4";

    $pdo = new PDO(
        $dsn,
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::ATTR_TIMEOUT => 5,
            PDO::ATTR_PERSISTENT => false
        ]
    );

    // Keep MySQL session time synchronized with PHP UTC.
    $pdo->exec("SET time_zone = '+00:00'");

} catch (PDOException $e) {

    // Keep technical details in server logs, never in the visitor response.
    error_log(
        'DSPARROT Database Connection Error: ' . $e->getMessage()
    );

    http_response_code(500);
    exit('A database connection error occurred. Please try again later.');
}