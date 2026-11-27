<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$admin = requireSuperAdmin($pdo);

$errors = [];
$successMessages = [
    'created' => 'Advertiser added successfully.',
    'updated' => 'Advertiser details updated successfully.',
    'activated' => 'Advertiser activated successfully.',
    'deactivated' => 'Advertiser deactivated successfully.',
];
$success = $successMessages[$_GET['success'] ?? ''] ?? '';

$form = [
    'company_name' => '',
    'contact_name' => '',
    'email' => '',
    'phone' => '',
    'website_url' => '',
    'notes' => '',
    'status' => 'active',
];

$editingId = 0;
$editingAdvertiser = false;

// Load an advertiser for editing when an ID is supplied.
if (isset($_GET['edit'])) {
    if (!ctype_digit((string) $_GET['edit']) || (int) $_GET['edit'] < 1) {
        http_response_code(400);
        exit('Invalid advertiser ID.');
    }

    $editingId = (int) $_GET['edit'];
    $editQuery = $pdo->prepare(
        "SELECT id, company_name, contact_name, email, phone, website_url, notes, status
         FROM advertisers
         WHERE id = :id
         LIMIT 1"
    );
    $editQuery->execute([':id' => $editingId]);
    $editingAdvertiser = $editQuery->fetch(PDO::FETCH_ASSOC);

    if (!$editingAdvertiser) {
        http_response_code(404);
        exit('Advertiser not found.');
    }

    $form = array_merge($form, $editingAdvertiser);
}

// Handle create, update and status changes.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session security token has expired. Refresh the page and try again.';
    }

    $action = (string) ($_POST['action'] ?? 'save');

    if ($action === 'toggle_status') {
        $targetId = $_POST['advertiser_id'] ?? '';

        if (!ctype_digit((string) $targetId) || (int) $targetId < 1) {
            $errors[] = 'Invalid advertiser selected.';
        }

        if (!$errors) {
            try {
                $statusQuery = $pdo->prepare(
                    "UPDATE advertisers
                     SET status = IF(status = 'active', 'inactive', 'active')
                     WHERE id = :id"
                );
                $statusQuery->execute([':id' => (int) $targetId]);

                if ($statusQuery->rowCount() > 0) {
                    $newStatusQuery = $pdo->prepare('SELECT status FROM advertisers WHERE id = :id');
                    $newStatusQuery->execute([':id' => (int) $targetId]);
                    $newStatus = $newStatusQuery->fetchColumn();
                    $flashKey = $newStatus === 'active' ? 'activated' : 'deactivated';
                    header('Location: advertisers.php?success=' . $flashKey);
                    exit;
                }

                $errors[] = 'No advertiser was updated. It may no longer exist.';
            } catch (PDOException $e) {
                error_log('DSPARROT advertiser status update error: ' . $e->getMessage());
                $errors[] = 'The advertiser status could not be changed. Please try again.';
            }
        }
    } else {
        $form = [
            'company_name' => trim((string) ($_POST['company_name'] ?? '')),
            'contact_name' => trim((string) ($_POST['contact_name'] ?? '')),
            'email' => trim((string) ($_POST['email'] ?? '')),
            'phone' => trim((string) ($_POST['phone'] ?? '')),
            'website_url' => trim((string) ($_POST['website_url'] ?? '')),
            'notes' => trim((string) ($_POST['notes'] ?? '')),
            'status' => (string) ($_POST['status'] ?? 'active'),
        ];

        $postedId = $_POST['advertiser_id'] ?? '';
        $editingId = ctype_digit((string) $postedId) ? (int) $postedId : 0;

        if ($form['company_name'] === '') {
            $errors[] = 'Company name is required.';
        } elseif (mb_strlen($form['company_name']) > 190) {
            $errors[] = 'Company name must not exceed 190 characters.';
        }

        if ($form['contact_name'] !== '' && mb_strlen($form['contact_name']) > 150) {
            $errors[] = 'Contact name must not exceed 150 characters.';
        }

        if ($form['email'] !== '' && (!filter_var($form['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($form['email']) > 190)) {
            $errors[] = 'Enter a valid email address (maximum 190 characters).';
        }

        if ($form['phone'] !== '' && mb_strlen($form['phone']) > 50) {
            $errors[] = 'Phone number must not exceed 50 characters.';
        }

        if ($form['website_url'] !== '') {
            if (!filter_var($form['website_url'], FILTER_VALIDATE_URL) || !in_array(strtolower((string) parse_url($form['website_url'], PHP_URL_SCHEME)), ['http', 'https'], true)) {
                $errors[] = 'Enter a valid website URL beginning with http:// or https://.';
            } elseif (mb_strlen($form['website_url']) > 500) {
                $errors[] = 'Website URL must not exceed 500 characters.';
            }
        }

        if (!in_array($form['status'], ['active', 'inactive'], true)) {
            $errors[] = 'Select a valid advertiser status.';
        }

        if (!$errors) {
            try {
                if ($editingId > 0) {
                    $existsQuery = $pdo->prepare('SELECT id FROM advertisers WHERE id = :id LIMIT 1');
                    $existsQuery->execute([':id' => $editingId]);
                    if (!$existsQuery->fetchColumn()) {
                        throw new RuntimeException('The advertiser you are editing could not be found.');
                    }

                    $saveQuery = $pdo->prepare(
                        "UPDATE advertisers SET
                            company_name = :company_name,
                            contact_name = :contact_name,
                            email = :email,
                            phone = :phone,
                            website_url = :website_url,
                            notes = :notes,
                            status = :status
                         WHERE id = :id"
                    );
                    $saveQuery->execute([
                        ':company_name' => $form['company_name'],
                        ':contact_name' => $form['contact_name'] !== '' ? $form['contact_name'] : null,
                        ':email' => $form['email'] !== '' ? $form['email'] : null,
                        ':phone' => $form['phone'] !== '' ? $form['phone'] : null,
                        ':website_url' => $form['website_url'] !== '' ? $form['website_url'] : null,
                        ':notes' => $form['notes'] !== '' ? $form['notes'] : null,
                        ':status' => $form['status'],
                        ':id' => $editingId,
                    ]);

                    header('Location: advertisers.php?success=updated');
                    exit;
                }

                $saveQuery = $pdo->prepare(
                    "INSERT INTO advertisers
                        (company_name, contact_name, email, phone, website_url, notes, status)
                     VALUES
                        (:company_name, :contact_name, :email, :phone, :website_url, :notes, :status)"
                );
                $saveQuery->execute([
                    ':company_name' => $form['company_name'],
                    ':contact_name' => $form['contact_name'] !== '' ? $form['contact_name'] : null,
                    ':email' => $form['email'] !== '' ? $form['email'] : null,
                    ':phone' => $form['phone'] !== '' ? $form['phone'] : null,
                    ':website_url' => $form['website_url'] !== '' ? $form['website_url'] : null,
                    ':notes' => $form['notes'] !== '' ? $form['notes'] : null,
                    ':status' => $form['status'],
                ]);

                header('Location: advertisers.php?success=created');
                exit;
            } catch (RuntimeException $e) {
                $errors[] = $e->getMessage();
            } catch (PDOException $e) {
                error_log('DSPARROT advertiser save error: ' . $e->getMessage());
                $errors[] = 'The advertiser could not be saved. Please check the information and try again.';
            }
        }

        if ($editingId > 0) {
            $editingAdvertiser = ['id' => $editingId];
        }
    }
}

// Search and filter the advertiser directory.
$search = trim((string) ($_GET['q'] ?? ''));
$statusFilter = (string) ($_GET['status'] ?? 'all');
if (!in_array($statusFilter, ['all', 'active', 'inactive'], true)) {
    $statusFilter = 'all';
}

$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(company_name LIKE :search_company OR contact_name LIKE :search_contact OR email LIKE :search_email)';
    $searchTerm = '%' . $search . '%';
    $params[':search_company'] = $searchTerm;
    $params[':search_contact'] = $searchTerm;
    $params[':search_email'] = $searchTerm;
}
if ($statusFilter !== 'all') {
    $where[] = 'status = :status';
    $params[':status'] = $statusFilter;
}

$listSql = "SELECT
                a.id,
                a.company_name,
                a.contact_name,
                a.email,
                a.phone,
                a.website_url,
                a.status,
                a.created_at,
                COUNT(DISTINCT ad.id) AS campaign_count,
                COALESCE(SUM(DISTINCT ad.price_amount), 0) AS campaign_value
            FROM advertisers a
            LEFT JOIN advertisements ad ON ad.advertiser_id = a.id";
if ($where) {
    $listSql .= ' WHERE ' . implode(' AND ', $where);
}
$listSql .= ' GROUP BY a.id ORDER BY a.created_at DESC';

try {
    $listQuery = $pdo->prepare($listSql);
    $listQuery->execute($params);
    $advertisers = $listQuery->fetchAll(PDO::FETCH_ASSOC);

    $summary = $pdo->query(
        "SELECT
            COUNT(*) AS total,
            SUM(status = 'active') AS active,
            SUM(status = 'inactive') AS inactive
         FROM advertisers"
    )->fetch(PDO::FETCH_ASSOC) ?: ['total' => 0, 'active' => 0, 'inactive' => 0];
} catch (PDOException $e) {
    error_log('DSPARROT advertiser directory error: ' . $e->getMessage());
    http_response_code(500);
    exit('The advertiser directory could not be loaded. Confirm that the advertising database schema has been imported.');
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Advertisers | DSPARROT Admin</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; font-family: Arial, sans-serif; background: #f4f6fa; color: #1f2937; }
        .main { margin-left: 250px; padding: 30px; min-height: 100vh; }
        .topbar { display: flex; justify-content: space-between; align-items: center; gap: 16px; margin-bottom: 26px; }
        .topbar h1 { margin: 0; color: #172033; font-size: 25px; }
        .welcome { margin-top: 8px; color: #64748b; font-size: 14px; }
        .btn { display: inline-flex; align-items: center; justify-content: center; min-height: 39px; padding: 10px 15px; border: 1px solid #dbe2ea; border-radius: 7px; background: #fff; color: #26364f; text-decoration: none; font-size: 13px; font-weight: 600; cursor: pointer; }
        .btn-primary { border-color: #263b60; background: #263b60; color: #fff; }
        .btn-small { min-height: 32px; padding: 7px 10px; font-size: 12px; }
        .btn:hover { opacity: .9; }
        .stats { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; margin-bottom: 23px; }
        .stat-card { padding: 20px 22px; background: #fff; border: 1px solid #edf0f5; border-radius: 10px; }
        .stat-card p { margin: 0 0 12px; color: #64748b; font-size: 13px; }
        .stat-card h2 { margin: 0; color: #172033; font-size: 27px; }
        .layout { display: grid; grid-template-columns: minmax(290px, 350px) minmax(0, 1fr); align-items: start; gap: 20px; }
        .panel { min-width: 0; padding: 22px; background: #fff; border: 1px solid #edf0f5; border-radius: 10px; }
        .panel h2 { margin: 0 0 7px; color: #172033; font-size: 18px; }
        .panel-subtitle { margin: 0 0 20px; color: #94a3b8; font-size: 12px; line-height: 1.5; }
        .field { margin-bottom: 15px; }
        .field label { display: block; margin-bottom: 7px; color: #334155; font-size: 12px; font-weight: 600; }
        .field input, .field select, .field textarea { display: block; width: 100%; min-height: 41px; padding: 10px 11px; border: 1px solid #dbe2ea; border-radius: 6px; background: #fff; color: #1f2937; font: inherit; font-size: 13px; outline: none; }
        .field textarea { min-height: 88px; resize: vertical; }
        .field input:focus, .field select:focus, .field textarea:focus { border-color: #647da6; box-shadow: 0 0 0 3px rgba(38,59,96,.08); }
        .field-hint { display: block; margin-top: 5px; color: #94a3b8; font-size: 11px; line-height: 1.4; }
        .form-actions { display: flex; flex-wrap: wrap; gap: 9px; margin-top: 19px; }
        .alert { margin-bottom: 18px; padding: 13px 15px; border-radius: 7px; font-size: 13px; line-height: 1.55; }
        .alert-success { border: 1px solid #bbf7d0; background: #f0fdf4; color: #166534; }
        .alert-error { border: 1px solid #fecaca; background: #fef2f2; color: #991b1b; }
        .alert-error ul { margin: 7px 0 0; padding-left: 19px; }
        .filters { display: flex; flex-wrap: wrap; align-items: center; gap: 9px; margin-bottom: 17px; }
        .filters input, .filters select { min-height: 38px; padding: 8px 10px; border: 1px solid #dbe2ea; border-radius: 6px; background: #fff; color: #334155; font-size: 12px; }
        .filters input { flex: 1; min-width: 160px; }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; min-width: 690px; border-collapse: collapse; }
        th, td { padding: 13px 10px; border-bottom: 1px solid #edf0f5; text-align: left; vertical-align: middle; font-size: 12px; }
        th { color: #64748b; font-size: 11px; font-weight: 600; white-space: nowrap; }
        td strong { display: block; color: #172033; font-size: 12px; }
        .muted { display: block; margin-top: 4px; color: #94a3b8; font-size: 11px; overflow-wrap: anywhere; }
        .status { display: inline-block; padding: 5px 9px; border-radius: 20px; font-size: 10px; font-weight: 700; text-transform: capitalize; }
        .status-active { background: #dcfce7; color: #166534; }
        .status-inactive { background: #f1f5f9; color: #475569; }
        .actions { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
        .inline-form { display: inline; margin: 0; }
        .link { color: #31527f; text-decoration: none; font-weight: 600; }
        .link:hover { text-decoration: underline; }
        .empty { padding: 28px 12px; color: #94a3b8; text-align: center; font-size: 13px; }
        .section-heading { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-bottom: 17px; }
        .section-heading h2 { margin: 0; }
        .count { color: #94a3b8; font-size: 11px; white-space: nowrap; }
        @media (max-width: 1150px) { .layout { grid-template-columns: 1fr; } }
        @media (max-width: 900px) { .main { padding: 22px; } }
        @media (max-width: 650px) {
            .main { margin-left: 0; padding: 20px 14px; }
            .topbar { align-items: flex-start; flex-direction: column; }
            .topbar h1 { font-size: 21px; }
            .stats { gap: 10px; }
            .stat-card { padding: 15px; }
            .stat-card h2 { font-size: 23px; }
            .panel { padding: 17px; }
            .filters { align-items: stretch; }
            .filters input, .filters select { width: 100%; }
        }
    </style>
</head>
<body>

<?php require_once __DIR__ . '/../includes/admin-sidebar.php'; ?>

<main class="main">
    <header class="topbar">
        <div>
            <h1>Advertisers</h1>
            <div class="welcome">Manage companies and contacts advertising on DSPARROT.</div>
        </div>
        <a class="btn" href="advertisements.php">Back to Advertisements</a>
    </header>

    <?php if ($success !== ''): ?>
        <div class="alert alert-success"><?= e($success) ?></div>
    <?php endif; ?>

    <?php if ($errors): ?>
        <div class="alert alert-error">
            <strong>Please review the following:</strong>
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= e($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <section class="stats">
        <div class="stat-card"><p>Total Advertisers</p><h2><?= number_format((int) $summary['total']) ?></h2></div>
        <div class="stat-card"><p>Active Advertisers</p><h2><?= number_format((int) $summary['active']) ?></h2></div>
        <div class="stat-card"><p>Inactive Advertisers</p><h2><?= number_format((int) $summary['inactive']) ?></h2></div>
    </section>

    <div class="layout">
        <section class="panel" id="advertiser-form">
            <h2><?= $editingId > 0 ? 'Edit Advertiser' : 'Add Advertiser' ?></h2>
            <p class="panel-subtitle">Save company details here so they can be selected when creating an advertising campaign.</p>

            <form method="POST" action="advertisers.php<?= $editingId > 0 ? '?edit=' . (int) $editingId : '' ?>">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <input type="hidden" name="action" value="save">
                <?php if ($editingId > 0): ?>
                    <input type="hidden" name="advertiser_id" value="<?= (int) $editingId ?>">
                <?php endif; ?>

                <div class="field">
                    <label for="company_name">Company Name *</label>
                    <input id="company_name" name="company_name" type="text" maxlength="190" required value="<?= e($form['company_name']) ?>" placeholder="e.g. Acme Nigeria Ltd">
                </div>
                <div class="field">
                    <label for="contact_name">Contact Person</label>
                    <input id="contact_name" name="contact_name" type="text" maxlength="150" value="<?= e($form['contact_name']) ?>" placeholder="Full name">
                </div>
                <div class="field">
                    <label for="email">Email Address</label>
                    <input id="email" name="email" type="email" maxlength="190" value="<?= e($form['email']) ?>" placeholder="contact@company.com">
                </div>
                <div class="field">
                    <label for="phone">Phone Number</label>
                    <input id="phone" name="phone" type="text" maxlength="50" value="<?= e($form['phone']) ?>" placeholder="Company phone number">
                </div>
                <div class="field">
                    <label for="website_url">Company Website</label>
                    <input id="website_url" name="website_url" type="url" maxlength="500" value="<?= e($form['website_url']) ?>" placeholder="https://example.com">
                </div>
                <div class="field">
                    <label for="notes">Internal Notes</label>
                    <textarea id="notes" name="notes" placeholder="Optional notes about this advertiser"><?= e($form['notes']) ?></textarea>
                </div>
                <div class="field">
                    <label for="status">Account Status</label>
                    <select id="status" name="status">
                        <option value="active" <?= $form['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                        <option value="inactive" <?= $form['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                    </select>
                    <span class="field-hint">Inactive advertisers cannot be selected for new campaigns.</span>
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit"><?= $editingId > 0 ? 'Save Changes' : 'Add Advertiser' ?></button>
                    <?php if ($editingId > 0): ?>
                        <a class="btn" href="advertisers.php">Cancel</a>
                    <?php else: ?>
                        <button class="btn" type="reset">Clear Form</button>
                    <?php endif; ?>
                </div>
            </form>
        </section>

        <section class="panel">
            <div class="section-heading">
                <h2>Advertiser Directory</h2>
                <span class="count"><?= number_format(count($advertisers)) ?> result(s)</span>
            </div>

            <form class="filters" method="GET" action="advertisers.php">
                <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search company, contact or email">
                <select name="status" aria-label="Filter by status">
                    <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All statuses</option>
                    <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                <?php if ($search !== '' || $statusFilter !== 'all'): ?>
                    <a class="btn" href="advertisers.php">Reset</a>
                <?php endif; ?>
            </form>

            <?php if ($advertisers): ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Company</th>
                                <th>Contact</th>
                                <th>Campaigns</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($advertisers as $advertiser): ?>
                            <tr>
                                <td>
                                    <strong><?= e($advertiser['company_name']) ?></strong>
                                    <?php if (!empty($advertiser['website_url'])): ?>
                                        <a class="muted link" href="<?= e($advertiser['website_url']) ?>" target="_blank" rel="noopener noreferrer">Visit website</a>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <strong><?= e($advertiser['contact_name'] ?: '—') ?></strong>
                                    <span class="muted"><?= e($advertiser['email'] ?: $advertiser['phone'] ?: 'No contact details') ?></span>
                                </td>
                                <td><?= number_format((int) $advertiser['campaign_count']) ?></td>
                                <td><span class="status status-<?= e($advertiser['status']) ?>"><?= e($advertiser['status']) ?></span></td>
                                <td>
                                    <div class="actions">
                                        <a class="btn btn-small" href="advertisers.php?edit=<?= (int) $advertiser['id'] ?>#advertiser-form">Edit</a>
                                        <form class="inline-form" method="POST" action="advertisers.php" onsubmit="return confirm('Are you sure you want to change this advertiser account status?');">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                            <input type="hidden" name="action" value="toggle_status">
                                            <input type="hidden" name="advertiser_id" value="<?= (int) $advertiser['id'] ?>">
                                            <button class="btn btn-small" type="submit"><?= $advertiser['status'] === 'active' ? 'Deactivate' : 'Activate' ?></button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="empty">No advertisers found. Add a company using the form, or adjust your search filters.</div>
            <?php endif; ?>
        </section>
    </div>
</main>

</body>
</html>
