<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

// Already logged in? Go to dashboard.
if (!empty($_SESSION['admin_id'])) {
    header("Location: dashboard.php");
    exit;
}

$error = '';

// Ensure the login CSRF token exists and is a valid string.
if (
    !isset($_SESSION['login_csrf']) ||
    !is_string($_SESSION['login_csrf']) ||
    strlen($_SESSION['login_csrf']) !== 64
) {
    $_SESSION['login_csrf'] = bin2hex(random_bytes(32));
}

// Basic login throttling for this browser session.
if (!isset($_SESSION['login_failures']) || !is_int($_SESSION['login_failures'])) {
    $_SESSION['login_failures'] = 0;
}

if (!isset($_SESSION['login_locked_until']) || !is_int($_SESSION['login_locked_until'])) {
    $_SESSION['login_locked_until'] = 0;
}

// Clear an expired lock and its counter.
if ($_SESSION['login_locked_until'] > 0 && time() >= $_SESSION['login_locked_until']) {
    $_SESSION['login_locked_until'] = 0;
    $_SESSION['login_failures'] = 0;
}

// Handle login submission.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? null;

    if (
        !is_string($token) ||
        !hash_equals($_SESSION['login_csrf'], $token)
    ) {
        $error = "Invalid request. Please refresh the page.";
    } elseif (time() < $_SESSION['login_locked_until']) {
        $remainingMinutes = (int) ceil(($_SESSION['login_locked_until'] - time()) / 60);
        $error = "Too many unsuccessful attempts. Please try again in about {$remainingMinutes} minute(s).";
    } else {
        $rawEmail = $_POST['email'] ?? null;
        $password = $_POST['password'] ?? null;

        if (!is_string($rawEmail) || !is_string($password)) {
            $error = "Invalid email or password.";
        } else {
            $email = strtolower(trim($rawEmail));

            if (
                strlen($email) > 190 ||
                !filter_var($email, FILTER_VALIDATE_EMAIL) ||
                $password === '' ||
                strlen($password) > 1024
            ) {
                $error = "Invalid email or password.";
            } else {
                try {
                    // Retrieve only active administrator accounts.
                    $stmt = $pdo->prepare(
                        "SELECT id, full_name, email, password, role
                         FROM admins
                         WHERE email = :email
                           AND is_active = 1
                         LIMIT 1"
                    );

                    $stmt->execute([':email' => $email]);
                    $admin = $stmt->fetch(PDO::FETCH_ASSOC);

                    $validRole = $admin && in_array(
                        $admin['role'],
                        ['super_admin', 'admin', 'editor'],
                        true
                    );

                    // Verify a real hash where possible. A dummy verification for
                    // unknown/inactive accounts reduces obvious timing differences.
                    $dummyHash = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llJw2l4j8p2Z0Z6l6q6eK';
                    $hashToVerify = ($validRole && is_string($admin['password']))
                        ? $admin['password']
                        : $dummyHash;

                    $passwordIsValid = password_verify($password, $hashToVerify);

                    if ($validRole && $passwordIsValid) {
                        // Rehash passwords when PHP's default algorithm/cost changes.
                        if (password_needs_rehash($admin['password'], PASSWORD_DEFAULT)) {
                            $rehash = $pdo->prepare(
                                "UPDATE admins SET password = :password, updated_at = NOW() WHERE id = :id"
                            );
                            $rehash->execute([
                                ':password' => password_hash($password, PASSWORD_DEFAULT),
                                ':id' => (int) $admin['id']
                            ]);
                        }

                        // Update last login before establishing the authenticated session.
                        $update = $pdo->prepare(
                            "UPDATE admins SET last_login = NOW() WHERE id = :id AND is_active = 1"
                        );
                        $update->execute([':id' => (int) $admin['id']]);

                        // Prevent session fixation and rotate login CSRF state.
                        if (!session_regenerate_id(true)) {
                            throw new RuntimeException('Could not renew the login session.');
                        }

                        unset($_SESSION['login_csrf']);
                        $_SESSION['admin_id'] = (int) $admin['id'];
                        $_SESSION['admin_name'] = $admin['full_name'];
                        $_SESSION['admin_email'] = $admin['email'];
                        $_SESSION['admin_role'] = $admin['role'];
                        $_SESSION['login_time'] = time();
                        $_SESSION['login_failures'] = 0;
                        $_SESSION['login_locked_until'] = 0;

                        header("Location: dashboard.php");
                        exit;
                    }

                    // Do not reveal whether an email exists or an account is inactive.
                    $_SESSION['login_failures']++;

                    if ($_SESSION['login_failures'] >= 5) {
                        $_SESSION['login_locked_until'] = time() + 900;
                        $_SESSION['login_failures'] = 0;
                        $error = "Too many unsuccessful attempts. Try again in 15 minutes.";
                    } else {
                        $error = "Invalid email or password.";
                    }
                } catch (Throwable $exception) {
                    error_log('DSPARROT admin login failed: ' . $exception->getMessage());
                    $error = "We could not complete your sign-in. Please try again.";
                }
            }
        }
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Admin Login | DSPARROT</title>

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, sans-serif;
    background: #f3f5f9;
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 20px;
}

.login-container {
    background: #ffffff;
    width: 100%;
    max-width: 420px;
    padding: 40px 35px;
    border-radius: 12px;
    box-shadow: 0 8px 35px rgba(0,0,0,0.06);
}

.brand {
    color: #2563eb;
    font-size: 13px;
    font-weight: bold;
    letter-spacing: 2px;
    margin-bottom: 22px;
}

h1 {
    margin: 0 0 10px;
    color: #172033;
    font-size: 28px;
}

.subtitle {
    color: #777;
    font-size: 14px;
    margin-bottom: 30px;
}

label {
    display: block;
    font-size: 14px;
    font-weight: bold;
    margin-bottom: 8px;
    color: #333;
}

input {
    width: 100%;
    padding: 14px;
    border: 1px solid #ddd;
    border-radius: 7px;
    margin-bottom: 20px;
    font-size: 14px;
}

input:focus {
    outline: none;
    border-color: #2563eb;
}

button {
    width: 100%;
    padding: 14px;
    background: #172033;
    color: white;
    border: none;
    border-radius: 7px;
    font-size: 15px;
    font-weight: bold;
    cursor: pointer;
}

button:hover {
    background: #263b60;
}

.error {
    background: #fee2e2;
    color: #991b1b;
    padding: 13px;
    border-radius: 7px;
    font-size: 14px;
    margin-bottom: 20px;
}

.footer {
    margin-top: 25px;
    text-align: center;
    font-size: 12px;
    color: #999;
}

</style>

</head>

<body>

<div class="login-container">

    <div class="brand">DSPARROT NEWS</div>

    <h1>Welcome Back</h1>

    <p class="subtitle">
        Sign in to manage your news publication.
    </p>

    <?php if (isset($_GET['setup']) && is_string($_GET['setup']) && $_GET['setup'] === 'success'): ?>

        <div style="background:#ecfdf5;color:#166534;padding:13px;border-radius:7px;margin-bottom:20px;font-size:14px;">
            Super Admin account created successfully. Please log in.
        </div>

    <?php endif; ?>

    <?php if ($error !== ''): ?>

        <div class="error">
            <?= e($error) ?>
        </div>

    <?php endif; ?>

    <form method="POST" action="">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= e($_SESSION['login_csrf']) ?>"
        >

        <label for="email">Email Address</label>

        <input
            id="email"
            type="email"
            name="email"
            placeholder="Enter your email"
            autocomplete="username"
            maxlength="190"
            required
        >

        <label for="password">Password</label>

        <input
            id="password"
            type="password"
            name="password"
            placeholder="Enter your password"
            autocomplete="current-password"
            maxlength="1024"
            required
        >

        <button type="submit">
            Sign In to Dashboard
        </button>

    </form>

    <div class="footer">
        &copy; <?= date('Y') ?> DSPARROT. All rights reserved.
    </div>

</div>

</body>

</html>
