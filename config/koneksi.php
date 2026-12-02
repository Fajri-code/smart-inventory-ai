<?php
/**
 * Konfigurasi koneksi database MySQLi.
 * Membaca dari file .env jika tersedia, atau menggunakan default lokal XAMPP.
 */

if (!function_exists('loadEnvFile')) {
    function loadEnvFile(string $path): void
    {
        if (!is_readable($path)) {
            return;
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value, " \t\n\r\0\x0B\"'");
            if ($key !== '' && getenv($key) === false) {
                putenv("$key=$value");
                $_ENV[$key] = $value;
            }
        }
    }
}

loadEnvFile(dirname(__DIR__) . '/.env');

$dbHost = getenv('DB_HOST') ?: '127.0.0.1';
$dbUser = getenv('DB_USER') ?: 'root';
$dbPass = getenv('DB_PASS') !== false ? getenv('DB_PASS') : '';
$dbName = getenv('DB_NAME') ?: 'inventory_ai';
$dbPort = (int)(getenv('DB_PORT') ?: 3308);

mysqli_report(MYSQLI_REPORT_OFF);
$conn = @new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);

if ($conn->connect_error) {
    error_log('[SmartInventory DB Error] ' . $conn->connect_error);
    http_response_code(500);
    die('Terjadi gangguan koneksi ke server database. Silakan coba beberapa saat lagi atau hubungi administrator.');
}

$conn->set_charset('utf8mb4');
