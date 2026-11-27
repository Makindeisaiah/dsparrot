
<?php

// ========================================
// SECURE SESSION CONFIGURATION
// ========================================

if (session_status() === PHP_SESSION_NONE) {

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    $isHttps = (
        isset($_SERVER['HTTPS']) &&
        $_SERVER['HTTPS'] !== '' &&
        strtolower((string) $_SERVER['HTTPS']) !== 'off'
    );

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'secure' => $isHttps,
        'samesite' => 'Strict'
    ]);

    session_start();
}

// ========================================
// SAFE HTML OUTPUT
// ========================================

function e($value)
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

// ========================================
// CSRF TOKEN GENERATION
// ========================================

function csrfToken()
{
    if (
        !isset($_SESSION['csrf_token']) ||
        !is_string($_SESSION['csrf_token']) ||
        !preg_match('/\A[a-f0-9]{64}\z/D', $_SESSION['csrf_token'])
    ) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

// ========================================
// CSRF TOKEN VERIFICATION
// ========================================

function verifyCsrfToken($token)
{
    if (
        !is_string($token) ||
        !isset($_SESSION['csrf_token']) ||
        !is_string($_SESSION['csrf_token']) ||
        !preg_match('/\A[a-f0-9]{64}\z/D', $_SESSION['csrf_token'])
    ) {
        return false;
    }

    return hash_equals($_SESSION['csrf_token'], $token);
}

// ========================================
// SECURE ADMIN SESSION DESTRUCTION
// ========================================

function clearAdminSession()
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();

        setcookie(
            session_name(),
            '',
            [
                'expires' => time() - 42000,
                'path' => $params['path'] ?: '/',
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Strict'
            ]
        );
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

// ========================================
// REQUIRE AUTHENTICATED USER
// Supports all three roles
// ========================================

function requireAdmin($pdo)
{
    $rawAdminId = $_SESSION['admin_id'] ?? null;

    if (
        !(is_int($rawAdminId) || (is_string($rawAdminId) && ctype_digit($rawAdminId))) ||
        (int) $rawAdminId <= 0
    ) {
        clearAdminSession();
        header('Location: login.php');
        exit;
    }

    $adminId = (int) $rawAdminId;

    $stmt = $pdo->prepare(
        "SELECT id, full_name, email, role
         FROM admins
         WHERE id = :id
           AND is_active = 1
         LIMIT 1"
    );

    $stmt->execute([
        ':id' => $adminId
    ]);

    $admin = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$admin) {
        clearAdminSession();
        header('Location: login.php');
        exit;
    }

    // The three supported roles.
    $allowedRoles = [
        'super_admin',
        'admin',
        'editor'
    ];

    if (!in_array($admin['role'], $allowedRoles, true)) {
        clearAdminSession();

        http_response_code(403);
        exit('Access denied. Invalid account role.');
    }

    return $admin;
}

// ========================================
// ROLE CHECKS
// ========================================

function isSuperAdmin($admin)
{
    return is_array($admin) &&
        ($admin['role'] ?? null) === 'super_admin';
}

function isAdmin($admin)
{
    return is_array($admin) &&
        ($admin['role'] ?? null) === 'admin';
}

function isEditor($admin)
{
    return is_array($admin) &&
        ($admin['role'] ?? null) === 'editor';
}

// Super Admin and Admin can approve articles.
function canApproveArticles($admin)
{
    return is_array($admin) &&
        in_array(
            $admin['role'] ?? null,
            ['super_admin', 'admin'],
            true
        );
}

// Only Super Admin and Admin can manage all articles.
function canManageAllArticles($admin)
{
    return canApproveArticles($admin);
}

// ========================================
// REQUIRE A SPECIFIC ROLE
// ========================================

function requireRole($pdo, $roles)
{
    $admin = requireAdmin($pdo);

    if (!is_array($roles)) {
        $roles = [$roles];
    }

    if (!in_array($admin['role'], $roles, true)) {
        http_response_code(403);
        exit('Access denied. You do not have permission to access this page.');
    }

    return $admin;
}

// ========================================
// REQUIRE SUPER ADMIN ACCESS
// ========================================

function requireSuperAdmin($pdo)
{
    return requireRole($pdo, ['super_admin']);
}

// ========================================
// REQUIRE ADMIN OR SUPER ADMIN
// For approval and administrative tasks
// ========================================

function requireArticleApprover($pdo)
{
    return requireRole($pdo, ['super_admin', 'admin']);
}
