<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

// Only Super Admins may access administrator management.
$admin = requireSuperAdmin($pdo);

$message = '';
$error = '';
$csrfToken = csrfToken();

/**
 * Read a scalar form value safely. Reject arrays and unexpected types.
 */
function adminFormString(array $source, string $key, string $default = ''): string
{
    if (!array_key_exists($key, $source) || !is_string($source[$key])) {
        return $default;
    }

    return $source[$key];
}

/**
 * Count active Super Admins from rows locked inside the current transaction.
 */
function countActiveSuperAdmins(array $rows): int
{
    $count = 0;

    foreach ($rows as $row) {
        if (($row['role'] ?? '') === 'super_admin' && (int)($row['is_active'] ?? 0) === 1) {
            $count++;
        }
    }

    return $count;
}

/**
 * Lock administrator rows in a consistent order before role/status changes.
 */
function lockAdminAccounts(PDO $pdo): array
{
    $stmt = $pdo->query(
        "SELECT id, role, is_active FROM admins ORDER BY id ASC FOR UPDATE"
    );

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Find one administrator in the locked result.
 */
function findLockedAdmin(array $rows, int $targetId): ?array
{
    foreach ($rows as $row) {
        if ((int)$row['id'] === $targetId) {
            return $row;
        }
    }

    return null;
}

// Handle create, update and activation changes.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = adminFormString($_POST, 'csrf_token');

    if ($submittedToken === '' || !verifyCsrfToken($submittedToken)) {
        $error = 'Invalid request. Please refresh the page and try again.';
    } else {
        $action = adminFormString($_POST, 'action');

        try {
            if ($action === 'create') {
                $fullName = trim(adminFormString($_POST, 'full_name'));
                $email = strtolower(trim(adminFormString($_POST, 'email')));
                $password = adminFormString($_POST, 'password');
                $role = adminFormString($_POST, 'role', 'admin');

                if ($fullName === '' || (function_exists('mb_strlen') ? mb_strlen($fullName) : strlen($fullName)) > 150) {
                    throw new RuntimeException('Please enter a valid full name (maximum 150 characters).');
                }

                if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
                    throw new RuntimeException('Please enter a valid email address.');
                }

                if (strlen($password) < 12 || strlen($password) > 1024) {
                    throw new RuntimeException('The password must contain at least 12 characters.');
                }

                if (!in_array($role, ['super_admin', 'admin', 'editor'], true)) {
                    throw new RuntimeException('Please select a valid administrator role.');
                }

                $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                if (!is_string($hashedPassword) || $hashedPassword === '') {
                    throw new RuntimeException('The password could not be secured. Please try again.');
                }

                $insert = $pdo->prepare(
                    "INSERT INTO admins (full_name, email, password, role, is_active, created_at, updated_at)
                     VALUES (:full_name, :email, :password, :role, 1, NOW(), NOW())"
                );

                $insert->execute([
                    ':full_name' => $fullName,
                    ':email' => $email,
                    ':password' => $hashedPassword,
                    ':role' => $role
                ]);

                $message = 'Administrator account created successfully.';

            } elseif ($action === 'update') {
                $targetIdRaw = adminFormString($_POST, 'admin_id');
                $targetId = filter_var($targetIdRaw, FILTER_VALIDATE_INT);
                $fullName = trim(adminFormString($_POST, 'full_name'));
                $email = strtolower(trim(adminFormString($_POST, 'email')));
                $role = adminFormString($_POST, 'role');
                $password = adminFormString($_POST, 'password');

                if ($targetId === false || $targetId < 1) {
                    throw new RuntimeException('Invalid administrator selected.');
                }

                if ($fullName === '' || (function_exists('mb_strlen') ? mb_strlen($fullName) : strlen($fullName)) > 150) {
                    throw new RuntimeException('Please enter a valid full name (maximum 150 characters).');
                }

                if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
                    throw new RuntimeException('Please enter a valid email address.');
                }

                if (!in_array($role, ['super_admin', 'admin', 'editor'], true)) {
                    throw new RuntimeException('Please select a valid administrator role.');
                }

                if ($password !== '' && (strlen($password) < 12 || strlen($password) > 1024)) {
                    throw new RuntimeException('A new password must contain at least 12 characters.');
                }

                $pdo->beginTransaction();
                $lockedAdmins = lockAdminAccounts($pdo);
                $target = findLockedAdmin($lockedAdmins, (int)$targetId);

                if (!$target) {
                    throw new RuntimeException('Administrator account not found.');
                }

                // Do not allow the currently signed-in Super Admin to demote themselves.
                if ((int)$targetId === (int)$admin['id'] && $role !== 'super_admin') {
                    throw new RuntimeException('You cannot remove Super Admin privileges from your own account.');
                }

                $wouldRemoveActiveSuperAdmin =
                    $target['role'] === 'super_admin' &&
                    (int)$target['is_active'] === 1 &&
                    $role !== 'super_admin';

                if ($wouldRemoveActiveSuperAdmin && countActiveSuperAdmins($lockedAdmins) <= 1) {
                    throw new RuntimeException('You cannot demote the last active Super Admin. Assign another active Super Admin first.');
                }

                if ($password !== '') {
                    $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                    if (!is_string($hashedPassword) || $hashedPassword === '') {
                        throw new RuntimeException('The password could not be secured. Please try again.');
                    }

                    $update = $pdo->prepare(
                        "UPDATE admins
                         SET full_name = :full_name,
                             email = :email,
                             role = :role,
                             password = :password,
                             updated_at = NOW()
                         WHERE id = :id"
                    );

                    $update->execute([
                        ':full_name' => $fullName,
                        ':email' => $email,
                        ':role' => $role,
                        ':password' => $hashedPassword,
                        ':id' => (int)$targetId
                    ]);
                } else {
                    $update = $pdo->prepare(
                        "UPDATE admins
                         SET full_name = :full_name,
                             email = :email,
                             role = :role,
                             updated_at = NOW()
                         WHERE id = :id"
                    );

                    $update->execute([
                        ':full_name' => $fullName,
                        ':email' => $email,
                        ':role' => $role,
                        ':id' => (int)$targetId
                    ]);
                }

                $pdo->commit();
                $message = 'Administrator details updated successfully.';

            } elseif ($action === 'toggle_status') {
                $targetIdRaw = adminFormString($_POST, 'admin_id');
                $targetId = filter_var($targetIdRaw, FILTER_VALIDATE_INT);

                if ($targetId === false || $targetId < 1) {
                    throw new RuntimeException('Invalid administrator selected.');
                }

                if ((int)$targetId === (int)$admin['id']) {
                    throw new RuntimeException('You cannot deactivate your own account.');
                }

                $pdo->beginTransaction();
                $lockedAdmins = lockAdminAccounts($pdo);
                $target = findLockedAdmin($lockedAdmins, (int)$targetId);

                if (!$target) {
                    throw new RuntimeException('Administrator account not found.');
                }

                $newStatus = (int)$target['is_active'] === 1 ? 0 : 1;

                if (
                    $newStatus === 0 &&
                    $target['role'] === 'super_admin' &&
                    countActiveSuperAdmins($lockedAdmins) <= 1
                ) {
                    throw new RuntimeException('You cannot deactivate the last active Super Admin.');
                }

                $updateStatus = $pdo->prepare(
                    "UPDATE admins SET is_active = ?, updated_at = NOW() WHERE id = ?"
                );
                $updateStatus->execute([$newStatus, (int)$targetId]);

                $pdo->commit();
                $message = $newStatus === 1
                    ? 'Administrator account activated successfully.'
                    : 'Administrator account deactivated successfully.';

            } else {
                throw new RuntimeException('Invalid administrator action.');
            }

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            if ($e instanceof PDOException && $e->getCode() === '23000') {
                $error = 'That email address is already assigned to an administrator.';
            } elseif ($e instanceof RuntimeException) {
                $error = $e->getMessage();
            } else {
                error_log('Admin management error: ' . $e->getMessage());
                $error = 'Something went wrong. Please try again.';
            }
        }
    }
}

// Fetch administrator accounts. Ignore non-scalar search parameters.
$search = trim(adminFormString($_GET, 'search'));
if (strlen($search) > 150) {
    $search = substr($search, 0, 150);
}

$sql = "SELECT id, full_name, email, role, is_active, last_login, created_at
        FROM admins";
$params = [];

if ($search !== '') {
    $sql .= " WHERE full_name LIKE ? OR email LIKE ?";
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
}

$sql .= " ORDER BY
            CASE
                WHEN role = 'super_admin' THEN 0
                WHEN role = 'admin' THEN 1
                WHEN role = 'editor' THEN 2
                ELSE 3
            END,
            created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$admins = $stmt->fetchAll(PDO::FETCH_ASSOC);

$totalAdmins = count($admins);
$activeAdmins = 0;
$superAdmins = 0;

foreach ($admins as $row) {
    if ((int)$row['is_active'] === 1) {
        $activeAdmins++;
        if ($row['role'] === 'super_admin') {
            $superAdmins++;
        }
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Admin Management | DSPARROT</title>
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: Arial, sans-serif; background: #f4f6fa; color: #1f2937; }
.main { margin-left: 250px; padding: 30px; min-width: 0; }
.topbar { display: flex; justify-content: space-between; align-items: center; gap: 15px; margin-bottom: 25px; }
.topbar h1 { font-size: 25px; }
.topbar p { color: #64748b; font-size: 14px; margin-top: 8px; }
.panel { background: #fff; border: 1px solid #edf0f5; border-radius: 10px; padding: 24px; margin-bottom: 22px; }
.panel h2 { font-size: 17px; margin-bottom: 18px; }
.stats { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 15px; margin-bottom: 22px; }
.stat { background: #fff; border: 1px solid #edf0f5; border-radius: 9px; padding: 18px; }
.stat span { display: block; color: #64748b; font-size: 12px; margin-bottom: 9px; }
.stat strong { font-size: 25px; color: #172033; }
.form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
.form-group { margin-bottom: 15px; }
.form-group label { display: block; font-size: 13px; font-weight: 700; margin-bottom: 8px; }
.form-group input, .form-group select { width: 100%; padding: 12px; border: 1px solid #dce1e9; border-radius: 6px; font-size: 14px; background: #fff; }
.form-group input:focus, .form-group select:focus { outline: none; border-color: #263b60; }
.form-group small { display: block; margin-top: 6px; color: #8993a4; font-size: 11px; line-height: 1.5; }
.btn { display: inline-block; border: 0; border-radius: 6px; padding: 11px 16px; font-size: 13px; font-weight: 700; cursor: pointer; text-decoration: none; }
.btn-primary { background: #172033; color: #fff; }
.btn-primary:hover { background: #263b60; }
.btn-secondary { background: #eef2f7; color: #344054; }
.btn-danger { background: #fff0f0; color: #b42318; }
.btn-success { background: #e7f8ed; color: #187747; }
.notice { padding: 13px 15px; border-radius: 7px; margin-bottom: 18px; font-size: 14px; }
.notice.success { background: #e7f8ed; color: #187747; }
.notice.error { background: #fff0f0; color: #b42318; }
.toolbar { display: flex; justify-content: space-between; gap: 12px; align-items: center; flex-wrap: wrap; margin-bottom: 18px; }
.search { display: flex; gap: 8px; flex: 1; max-width: 460px; }
.search input { flex: 1; min-width: 0; padding: 11px; border: 1px solid #dce1e9; border-radius: 6px; }
.table-wrap { overflow-x: auto; }
table { width: 100%; border-collapse: collapse; min-width: 850px; }
th, td { padding: 14px 12px; text-align: left; border-bottom: 1px solid #edf0f5; font-size: 13px; vertical-align: middle; }
th { color: #64748b; font-size: 11px; text-transform: uppercase; letter-spacing: .5px; }
.person-name { font-weight: 700; color: #202534; }
.muted { color: #8993a4; font-size: 11px; margin-top: 5px; }
.pill { display: inline-block; padding: 5px 9px; border-radius: 20px; font-size: 10px; font-weight: 700; white-space: nowrap; }
.role-super { background: #e9efff; color: #3158b7; }
.role-admin { background: #eef2f7; color: #475467; }
.role-editor { background: #fff4e5; color: #9a5b00; }
.status-active { background: #e5f8ed; color: #16834a; }
.status-inactive { background: #fff0f0; color: #b42318; }
.row-actions { display: flex; gap: 7px; align-items: center; flex-wrap: wrap; }
.row-actions form { display: inline; }
.empty { text-align: center; color: #8993a4; padding: 35px 12px; }
.helper { color: #64748b; font-size: 12px; line-height: 1.6; margin-top: 12px; }
@media(max-width: 950px) { .main { padding: 22px; } }
@media(max-width: 700px) { .main { margin-left: 0; padding: 20px 14px; } .topbar { align-items: flex-start; flex-direction: column; } .stats { grid-template-columns: 1fr; } .form-grid { grid-template-columns: 1fr; gap: 0; } .panel { padding: 17px; } }
</style>
</head>
<body>

<?php require_once __DIR__ . '/../includes/admin-sidebar.php'; ?>

<main class="main">

    <div class="topbar">
        <div>
            <h1>Admin Management</h1>
            <p>Create administrator accounts and manage roles and access.</p>
        </div>
    </div>

    <?php if ($message !== ''): ?>
        <div class="notice success"><?= e($message) ?></div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="notice error"><?= e($error) ?></div>
    <?php endif; ?>

    <section class="stats">
        <div class="stat"><span>Administrators shown</span><strong><?= number_format($totalAdmins) ?></strong></div>
        <div class="stat"><span>Active accounts shown</span><strong><?= number_format($activeAdmins) ?></strong></div>
        <div class="stat"><span>Active Super Admins shown</span><strong><?= number_format($superAdmins) ?></strong></div>
    </section>

    <section class="panel">
        <h2>Create Administrator</h2>

        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="create">

            <div class="form-grid">
                <div class="form-group">
                    <label for="new_full_name">Full Name</label>
                    <input id="new_full_name" type="text" name="full_name" maxlength="150" autocomplete="name" required>
                </div>

                <div class="form-group">
                    <label for="new_email">Email Address</label>
                    <input id="new_email" type="email" name="email" maxlength="190" autocomplete="email" required>
                </div>

                <div class="form-group">
                    <label for="new_password">Temporary Password</label>
                    <input id="new_password" type="password" name="password" minlength="12" maxlength="1024" autocomplete="new-password" required>
                    <small>Use at least 12 characters. Share the password securely with the new administrator.</small>
                </div>

                <div class="form-group">
                    <label for="new_role">Administrator Role</label>
                    <select id="new_role" name="role" required>
                        <option value="editor">Editor</option>
                        <option value="admin">Admin</option>
                        <option value="super_admin">Super Admin</option>
                    </select>
                </div>
            </div>

            <button type="submit" class="btn btn-primary">Create Administrator</button>
        </form>
    </section>

    <section class="panel">
        <div class="toolbar">
            <div>
                <h2>All Administrators</h2>
                <p class="helper">Deactivating an account prevents it from logging in. Its articles and author history remain in the database.</p>
            </div>

            <form class="search" method="GET" action="">
                <input type="search" name="search" placeholder="Search name or email..." value="<?= e($search) ?>">
                <button type="submit" class="btn btn-primary">Search</button>
                <?php if ($search !== ''): ?>
                    <a class="btn btn-secondary" href="admins.php">Reset</a>
                <?php endif; ?>
            </form>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Administrator</th>
                        <th>Role</th>
                        <th>Status</th>
                        <th>Last Login</th>
                        <th>Created</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$admins): ?>
                    <tr><td colspan="6" class="empty">No administrator accounts found.</td></tr>
                <?php else: ?>
                    <?php foreach ($admins as $row): ?>
                        <tr>
                            <td>
                                <div class="person-name"><?= e($row['full_name']) ?></div>
                                <div class="muted"><?= e($row['email']) ?></div>
                                <?php if ((int)$row['id'] === (int)$admin['id']): ?>
                                    <div class="muted">Your account</div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="pill <?= $row['role'] === 'super_admin' ? 'role-super' : ($row['role'] === 'editor' ? 'role-editor' : 'role-admin') ?>">
                                    <?= $row['role'] === 'super_admin' ? 'Super Admin' : ($row['role'] === 'editor' ? 'Editor' : 'Admin') ?>
                                </span>
                            </td>
                            <td>
                                <span class="pill <?= (int)$row['is_active'] === 1 ? 'status-active' : 'status-inactive' ?>">
                                    <?= (int)$row['is_active'] === 1 ? 'Active' : 'Inactive' ?>
                                </span>
                            </td>
                            <td><?= !empty($row['last_login']) ? e(date('M d, Y H:i', strtotime($row['last_login']))) : 'Never' ?></td>
                            <td><?= !empty($row['created_at']) ? e(date('M d, Y', strtotime($row['created_at']))) : '—' ?></td>
                            <td>
                                <div class="row-actions">
                                    <button
                                        type="button"
                                        class="btn btn-secondary"
                                        onclick="openEditModal(<?= (int)$row['id'] ?>, <?= e(json_encode($row['full_name'], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>, <?= e(json_encode($row['email'], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>, <?= e(json_encode($row['role'])) ?>)">
                                        Edit
                                    </button>

                                    <?php if ((int)$row['id'] !== (int)$admin['id']): ?>
                                        <form method="POST" action="" onsubmit="return confirm('Are you sure you want to <?= (int)$row['is_active'] === 1 ? 'deactivate' : 'activate' ?> this administrator?');">
                                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                            <input type="hidden" name="action" value="toggle_status">
                                            <input type="hidden" name="admin_id" value="<?= (int)$row['id'] ?>">
                                            <button type="submit" class="btn <?= (int)$row['is_active'] === 1 ? 'btn-danger' : 'btn-success' ?>">
                                                <?= (int)$row['is_active'] === 1 ? 'Deactivate' : 'Activate' ?>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

</main>

<!-- Edit administrator modal -->
<div id="editModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,.58);z-index:2000;align-items:center;justify-content:center;padding:18px;">
    <div style="background:#fff;width:100%;max-width:520px;border-radius:12px;padding:25px;max-height:90vh;overflow-y:auto;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:20px;">
            <h2 style="font-size:19px;">Edit Administrator</h2>
            <button type="button" class="btn btn-secondary" onclick="closeEditModal()">Close</button>
        </div>

        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="admin_id" id="edit_admin_id">

            <div class="form-group">
                <label for="edit_full_name">Full Name</label>
                <input type="text" name="full_name" id="edit_full_name" maxlength="150" required>
            </div>

            <div class="form-group">
                <label for="edit_email">Email Address</label>
                <input type="email" name="email" id="edit_email" maxlength="190" required>
            </div>

            <div class="form-group">
                <label for="edit_role">Administrator Role</label>
                <select name="role" id="edit_role" required>
                    <option value="editor">Editor</option>
                    <option value="admin">Admin</option>
                    <option value="super_admin">Super Admin</option>
                </select>
            </div>

            <div class="form-group">
                <label for="edit_password">Reset Password (Optional)</label>
                <input type="password" name="password" id="edit_password" minlength="12" maxlength="1024" autocomplete="new-password" placeholder="Leave blank to keep current password">
                <small>If entered, the new password must contain at least 12 characters.</small>
            </div>

            <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:20px;">
                <button type="submit" class="btn btn-primary">Save Changes</button>
                <button type="button" class="btn btn-secondary" onclick="closeEditModal()">Cancel</button>
            </div>
        </form>
    </div>
</div>

<script>
function openEditModal(id, fullName, email, role) {
    document.getElementById('edit_admin_id').value = id;
    document.getElementById('edit_full_name').value = fullName;
    document.getElementById('edit_email').value = email;
    document.getElementById('edit_role').value = role;
    document.getElementById('edit_password').value = '';
    document.getElementById('editModal').style.display = 'flex';
}

function closeEditModal() {
    document.getElementById('editModal').style.display = 'none';
}

document.getElementById('editModal').addEventListener('click', function(event) {
    if (event.target === this) {
        closeEditModal();
    }
});

document.addEventListener('keydown', function(event) {
    if (event.key === 'Escape') {
        closeEditModal();
    }
});
</script>

</body>
</html>
