<?php

require_once __DIR__ . '/../includes/auth.php';

// Logout must only happen through POST.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method not allowed.');
}

// Validate CSRF token safely.
$csrfToken = $_POST['csrf_token'] ?? null;

if (!is_string($csrfToken) || !verifyCsrfToken($csrfToken)) {
    http_response_code(403);
    exit('Invalid security token. Please refresh and try again.');
}

// Destroy the admin session and session cookie.
clearAdminSession();

// Redirect to the admin login page.
header('Location: login.php');
exit;
