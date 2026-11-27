<?php

session_set_cookie_params([
    'httponly' => true,
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'samesite' => 'Strict'
]);

session_start();

require_once __DIR__ . '/../config/database.php';

$error = '';
$success = '';

function escapeOutput($value) {
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

// Check whether a Super Admin already exists
$adminCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM admins"
)->fetchColumn();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $adminCount === 0) {

    if (
        !isset($_POST['csrf_token'], $_SESSION['setup_csrf']) ||
        !hash_equals($_SESSION['setup_csrf'], $_POST['csrf_token'])
    ) {
        $error = "Invalid request. Please refresh the page.";
    } else {

        $full_name = trim($_POST['full_name'] ?? '');
        $email = strtolower(trim($_POST['email'] ?? ''));
        $password = $_POST['password'] ?? '';
        $confirm_password = $_POST['confirm_password'] ?? '';

        if ($full_name === '' || strlen($full_name) > 150) {
            $error = "Please enter a valid full name.";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
            $error = "Please enter a valid email address.";
        } elseif (strlen($password) < 12) {
            $error = "Password must contain at least 12 characters.";
        } elseif ($password !== $confirm_password) {
            $error = "Passwords do not match.";
        } else {

            try {

                $adminCount = (int) $pdo->query(
                    "SELECT COUNT(*) FROM admins"
                )->fetchColumn();

                if ($adminCount > 0) {
                    $error = "Super Admin setup has already been completed.";
                } else {

                    $hashed_password = password_hash(
                        $password,
                        PASSWORD_DEFAULT
                    );

                    $stmt = $pdo->prepare(
                        "INSERT INTO admins (full_name, email, password)
                         VALUES (:full_name, :email, :password)"
                    );

                    $stmt->execute([
                        ':full_name' => $full_name,
                        ':email' => $email,
                        ':password' => $hashed_password
                    ]);

                    unset($_SESSION['setup_csrf']);

                    header("Location: login.php?setup=success");
                    exit;
                }

            } catch (PDOException $e) {

                error_log("Admin setup error: " . $e->getMessage());

                $error = "Unable to create the account. Please try again.";
            }
        }
    }
}

if (empty($_SESSION['setup_csrf'])) {
    $_SESSION['setup_csrf'] = bin2hex(random_bytes(32));
}

$adminCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM admins"
)->fetchColumn();

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>DSPARROT - Super Admin Setup</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f4f6fa;
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 20px;
        }

        .setup-container {
            width: 100%;
            max-width: 440px;
            background: #fff;
            padding: 35px;
            border-radius: 12px;
            box-shadow: 0 8px 35px rgba(0,0,0,0.07);
        }

        h1 {
            margin: 0 0 8px;
            color: #172033;
            font-size: 27px;
        }

        .subtitle {
            color: #777;
            font-size: 14px;
            margin-bottom: 28px;
        }

        label {
            display: block;
            margin-bottom: 8px;
            font-size: 14px;
            font-weight: bold;
            color: #333;
        }

        input {
            width: 100%;
            padding: 13px;
            border: 1px solid #ddd;
            border-radius: 7px;
            margin-bottom: 19px;
            font-size: 14px;
        }

        input:focus {
            outline: none;
            border-color: #1d4ed8;
        }

        button {
            width: 100%;
            padding: 14px;
            border: none;
            border-radius: 7px;
            background: #172033;
            color: white;
            font-size: 15px;
            font-weight: bold;
            cursor: pointer;
        }

        button:hover {
            background: #263b60;
        }

        .message {
            padding: 12px;
            border-radius: 7px;
            margin-bottom: 20px;
            font-size: 14px;
        }

        .error {
            background: #fee2e2;
            color: #991b1b;
        }

        .disabled {
            background: #ecfdf5;
            color: #166534;
            padding: 18px;
            border-radius: 8px;
            line-height: 1.6;
        }

        .brand {
            color: #1d4ed8;
            font-weight: bold;
            letter-spacing: 2px;
            font-size: 12px;
            margin-bottom: 15px;
        }
    </style>
</head>

<body>

<div class="setup-container">

    <div class="brand">DSPARROT NEWS</div>

    <h1>Super Admin Setup</h1>

    <p class="subtitle">
        Create the primary administrator account for DSPARROT.
    </p>

    <?php if ($adminCount > 0): ?>

        <div class="disabled">
            <strong>Setup already completed.</strong>
            <p>
                A Super Admin account already exists.
                New administrator registration is disabled.
            </p>
            <a href="login.php">Go to Admin Login</a>
        </div>

    <?php else: ?>

        <?php if ($error !== ''): ?>
            <div class="message error">
                <?= escapeOutput($error) ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= escapeOutput($_SESSION['setup_csrf']) ?>"
            >

            <label>Full Name</label>
            <input
                type="text"
                name="full_name"
                maxlength="150"
                autocomplete="name"
                required
            >

            <label>Email Address</label>
            <input
                type="email"
                name="email"
                maxlength="190"
                autocomplete="email"
                required
            >

            <label>Password</label>
            <input
                type="password"
                name="password"
                minlength="12"
                autocomplete="new-password"
                required
            >

            <label>Confirm Password</label>
            <input
                type="password"
                name="confirm_password"
                minlength="12"
                autocomplete="new-password"
                required
            >

            <button type="submit">
                Create Super Admin Account
            </button>

        </form>

    <?php endif; ?>

</div>

</body>
</html>
