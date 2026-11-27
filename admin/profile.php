<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$admin = requireAdmin($pdo);

$success = '';
$error = '';

// Load updated profile details
$profileStmt = $pdo->prepare("
    SELECT id, full_name, email
    FROM admins
    WHERE id = :id
    LIMIT 1
");

$profileStmt->execute([':id' => $admin['id']]);
$profile = $profileStmt->fetch(PDO::FETCH_ASSOC);

if (!$profile) {
    header('Location: logout.php');
    exit;
}

// Handle profile updates
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $error = 'Your session expired. Please refresh the page and try again.';
    } else {

        $action = $_POST['action'] ?? '';

        // Update name and email
        if ($action === 'update_profile') {

            $fullName = trim($_POST['full_name'] ?? '');
            $email = trim($_POST['email'] ?? '');

            if ($fullName === '' || mb_strlen($fullName) > 150) {
                $error = 'Please enter a valid full name (maximum 150 characters).';

            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = 'Please enter a valid email address.';

            } elseif (mb_strlen($email) > 190) {
                $error = 'Email address is too long.';

            } else {

                // Check whether another admin uses this email.
                $checkStmt = $pdo->prepare("
                    SELECT id
                    FROM admins
                    WHERE email = :email
                      AND id != :id
                    LIMIT 1
                ");

                $checkStmt->execute([
                    ':email' => $email,
                    ':id' => $profile['id']
                ]);

                if ($checkStmt->fetch()) {

                    $error = 'This email address is already being used by another admin.';

                } else {

                    $updateStmt = $pdo->prepare("
                        UPDATE admins
                        SET full_name = :full_name,
                            email = :email
                        WHERE id = :id
                    ");

                    $updateStmt->execute([
                        ':full_name' => $fullName,
                        ':email' => $email,
                        ':id' => $profile['id']
                    ]);

                    $success = 'Your profile information has been updated successfully.';

                    $profile['full_name'] = $fullName;
                    $profile['email'] = $email;
                }
            }
        }

        // Change password
        elseif ($action === 'change_password') {

            $currentPassword = $_POST['current_password'] ?? '';
            $newPassword = $_POST['new_password'] ?? '';
            $confirmPassword = $_POST['confirm_password'] ?? '';

            $passwordStmt = $pdo->prepare("
                SELECT password
                FROM admins
                WHERE id = :id
                LIMIT 1
            ");

            $passwordStmt->execute([':id' => $profile['id']]);
            $passwordHash = $passwordStmt->fetchColumn();

            if (
                !is_string($passwordHash) ||
                !password_verify($currentPassword, $passwordHash)
            ) {

                $error = 'Your current password is incorrect.';

            } elseif (strlen($newPassword) < 10) {

                $error = 'Your new password must contain at least 10 characters.';

            } elseif (strlen($newPassword) > 4096) {

                $error = 'Your new password is too long.';

            } elseif ($newPassword !== $confirmPassword) {

                $error = 'Your new passwords do not match.';

            } elseif (password_verify($newPassword, $passwordHash)) {

                $error = 'Choose a new password different from your current password.';

            } else {

                $newPasswordHash = password_hash(
                    $newPassword,
                    PASSWORD_DEFAULT
                );

                $updatePasswordStmt = $pdo->prepare("
                    UPDATE admins
                    SET password = :password_hash
                    WHERE id = :id
                ");

                $updatePasswordStmt->execute([
                    ':password_hash' => $newPasswordHash,
                    ':id' => $profile['id']
                ]);

                $success = 'Your password has been changed successfully.';
            }
        }

        else {
            $error = 'Invalid request.';
        }
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Admin Profile | DSPARROT</title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: #f5f7fb;
            color: #172033;
            font-family: Arial, sans-serif;
        }

        .main-content {
            margin-left: 250px;
            padding: 35px;
            min-height: 100vh;
        }

        .page-heading {
            margin-bottom: 28px;
        }

        .page-heading h1 {
            font-size: 27px;
            margin: 0 0 8px;
        }

        .page-heading p {
            color: #64748b;
            font-size: 14px;
            margin: 0;
        }

        .alert {
            padding: 14px 16px;
            border-radius: 8px;
            margin-bottom: 20px;
            font-size: 14px;
        }

        .alert.success {
            background: #dcfce7;
            color: #166534;
        }

        .alert.error {
            background: #fee2e2;
            color: #991b1b;
        }

        .profile-layout {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 22px;
            align-items: start;
        }

        .panel {
            background: white;
            border: 1px solid #e8edf4;
            border-radius: 12px;
            padding: 25px;
        }

        .panel h2 {
            font-size: 18px;
            margin: 0 0 8px;
        }

        .panel-description {
            color: #64748b;
            font-size: 13px;
            line-height: 1.6;
            margin: 0 0 24px;
        }

        .form-group {
            margin-bottom: 19px;
        }

        .form-group label {
            display: block;
            font-size: 13px;
            font-weight: 600;
            margin-bottom: 8px;
        }

        .form-group input {
            width: 100%;
            padding: 13px;
            border: 1px solid #dbe2ea;
            border-radius: 7px;
            font-size: 14px;
            outline: none;
        }

        .form-group input:focus {
            border-color: #263b60;
        }

        .form-group small {
            display: block;
            color: #64748b;
            font-size: 11px;
            margin-top: 7px;
        }

        .btn {
            border: none;
            background: #263b60;
            color: white;
            padding: 13px 18px;
            border-radius: 7px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
        }

        .btn:hover {
            background: #172033;
        }

        .account-summary {
            background: #f8fafc;
            border: 1px solid #e8edf4;
            border-radius: 9px;
            padding: 17px;
            margin-bottom: 22px;
        }

        .account-summary span {
            display: block;
            font-size: 11px;
            color: #64748b;
            margin-bottom: 6px;
        }

        .account-summary strong {
            font-size: 14px;
            overflow-wrap: anywhere;
        }

        .account-summary .account-email {
            margin-top: 14px;
        }

        @media(max-width: 1050px) {
            .profile-layout {
                grid-template-columns: 1fr;
            }
        }

        @media(max-width: 900px) {
            .main-content {
                margin-left: 0;
                padding: 25px 18px;
            }
        }

        @media(max-width: 500px) {
            .panel {
                padding: 18px;
            }
        }

    </style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/admin-sidebar.php'; ?>

<main class="main-content">

    <div class="page-heading">

        <h1>Admin Profile</h1>

        <p>
            Manage your account information and security.
        </p>

    </div>

    <?php if ($success): ?>
        <div class="alert success"><?= e($success) ?></div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert error"><?= e($error) ?></div>
    <?php endif; ?>

    <div class="profile-layout">

        <!-- Profile information -->

        <section class="panel">

            <h2>Profile Information</h2>

            <p class="panel-description">
                Update your administrator name and email address.
            </p>

            <div class="account-summary">

                <span>Administrator account</span>

                <strong><?= e($profile['full_name']) ?></strong>

                <div class="account-email">

                    <span>Email address</span>

                    <strong><?= e($profile['email']) ?></strong>

                </div>

            </div>

            <form method="POST">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e(csrfToken()) ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="update_profile"
                >

                <div class="form-group">

                    <label for="full_name">Full Name</label>

                    <input
                        type="text"
                        id="full_name"
                        name="full_name"
                        maxlength="150"
                        value="<?= e($profile['full_name']) ?>"
                        required
                    >

                </div>

                <div class="form-group">

                    <label for="email">Email Address</label>

                    <input
                        type="email"
                        id="email"
                        name="email"
                        maxlength="190"
                        value="<?= e($profile['email']) ?>"
                        required
                    >

                </div>

                <button type="submit" class="btn">
                    Save Profile Changes
                </button>

            </form>

        </section>

        <!-- Password management -->

        <section class="panel">

            <h2>Change Password</h2>

            <p class="panel-description">
                Update your password regularly to help keep your administrator account secure.
            </p>

            <form method="POST">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e(csrfToken()) ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="change_password"
                >

                <div class="form-group">

                    <label for="current_password">
                        Current Password
                    </label>

                    <input
                        type="password"
                        id="current_password"
                        name="current_password"
                        autocomplete="current-password"
                        required
                    >

                </div>

                <div class="form-group">

                    <label for="new_password">
                        New Password
                    </label>

                    <input
                        type="password"
                        id="new_password"
                        name="new_password"
                        minlength="10"
                        maxlength="4096"
                        autocomplete="new-password"
                        required
                    >

                    <small>
                        Use at least 10 characters.
                    </small>

                </div>

                <div class="form-group">

                    <label for="confirm_password">
                        Confirm New Password
                    </label>

                    <input
                        type="password"
                        id="confirm_password"
                        name="confirm_password"
                        minlength="10"
                        maxlength="4096"
                        autocomplete="new-password"
                        required
                    >

                </div>

                <button type="submit" class="btn">
                    Update Password
                </button>

            </form>

        </section>

    </div>

</main>

</body>
</html>
