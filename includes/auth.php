<?php
/**
 * Helper autentikasi, keamanan session, CSRF, escaping, dan status stok.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

/**
 * Pastikan pengguna sudah login.
 */
function require_login(bool $isApi = false): void
{
    if (empty($_SESSION['login']) || $_SESSION['login'] !== true) {
        if ($isApi) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'Unauthorized']);
            exit;
        }
        header('Location: login.php');
        exit;
    }
}

/**
 * Pastikan pengguna memiliki role tertentu (jika role diset).
 */
function require_role(array $allowedRoles, bool $isApi = false): void
{
    require_login($isApi);
    $role = $_SESSION['role'] ?? 'admin';
    if (!in_array($role, $allowedRoles, true)) {
        if ($isApi) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'Forbidden']);
            exit;
        }
        http_response_code(403);
        die('Akses ditolak: Anda tidak memiliki izin untuk mengakses halaman ini.');
    }
}

/**
 * Ambil atau buat CSRF token untuk session aktif.
 */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Render input hidden CSRF token untuk form HTML.
 */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

/**
 * Verifikasi CSRF token dari request POST.
 */
function verify_csrf(?string $token = null): bool
{
    $submitted = $token ?? ($_POST['csrf_token'] ?? '');
    if (!is_string($submitted) || empty($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $submitted);
}

/**
 * Helper escaping HTML untuk mencegah XSS.
 */
function e(?string $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/**
 * Hitung status database yang konsisten berdasarkan jumlah stok dan status sebelumnya.
 * Nilai tetap kompatibel dengan skema eksisting: Available, On Hold, Habis, Reject.
 */
function resolve_db_stock_status(int $jumlah, string $currentStatus = 'Available'): string
{
    if ($currentStatus === 'Reject') {
        return 'Reject';
    }
    if ($jumlah <= 0) {
        return 'Habis';
    }
    if ($currentStatus === 'On Hold') {
        return 'On Hold';
    }
    return 'Available';
}

/**
 * Kembalikan label tampilan dan class CSS status stok secara konsisten di seluruh halaman.
 */
function get_stock_display(int $jumlah, string $dbStatus = 'Available', int $minStok = 5): array
{
    if ($dbStatus === 'Reject') {
        return ['label' => 'Reject', 'class' => 'status-red', 'key' => 'reject'];
    }
    if ($jumlah <= 0 || $dbStatus === 'Habis') {
        return ['label' => 'Out of Stock', 'class' => 'status-red', 'key' => 'habis'];
    }
    if ($dbStatus === 'On Hold') {
        return ['label' => 'On Hold', 'class' => 'status-amber', 'key' => 'on_hold'];
    }
    if ($jumlah <= $minStok) {
        return ['label' => 'Low Stock', 'class' => 'status-amber', 'key' => 'low_stock'];
    }
    return ['label' => 'Available', 'class' => 'status-green', 'key' => 'available'];
}
