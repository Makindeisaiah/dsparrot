<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

// Only Super Admins can moderate reader comments.
$admin = requireSuperAdmin($pdo);

$success = '';
$error = '';

// Flash messages
if (isset($_SESSION['comments_flash']) && is_array($_SESSION['comments_flash'])) {
    $success = (string) ($_SESSION['comments_flash']['success'] ?? '');
    $error = (string) ($_SESSION['comments_flash']['error'] ?? '');
    unset($_SESSION['comments_flash']);
}

function commentsRedirect(): void
{
    $query = [];

    foreach (['search', 'status', 'page'] as $key) {
        if (isset($_GET[$key]) && is_scalar($_GET[$key])) {
            $query[$key] = (string) $_GET[$key];
        }
    }

    $url = 'comments.php';
    if ($query !== []) {
        $url .= '?' . http_build_query($query);
    }

    header('Location: ' . $url);
    exit;
}

function commentsPostString(string $key): string
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? trim($value) : '';
}

// Handle moderation actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? null;

    if (!is_string($csrfToken) || !verifyCsrfToken($csrfToken)) {
        $_SESSION['comments_flash'] = [
            'error' => 'Your session expired. Please refresh the page and try again.'
        ];
        commentsRedirect();
    }

    $action = commentsPostString('action');
    $commentIdRaw = $_POST['comment_id'] ?? null;
    $commentId = (is_string($commentIdRaw) && ctype_digit($commentIdRaw))
        ? (int) $commentIdRaw
        : 0;

    try {
        if ($commentId < 1) {
            throw new RuntimeException('Please select a valid comment.');
        }

        if (!in_array($action, ['approve', 'reject', 'delete'], true)) {
            throw new RuntimeException('Invalid moderation action.');
        }

        // Confirm the comment exists before attempting to moderate it.
        $existsStmt = $pdo->prepare('SELECT id FROM comments WHERE id = :id LIMIT 1');
        $existsStmt->execute([':id' => $commentId]);

        if (!$existsStmt->fetchColumn()) {
            throw new RuntimeException('The selected comment could not be found.');
        }

        if ($action === 'approve' || $action === 'reject') {
            $newStatus = $action === 'approve' ? 'approved' : 'rejected';

            $stmt = $pdo->prepare("
                UPDATE comments
                SET status = :status,
                    reviewed_by = :reviewed_by,
                    reviewed_at = NOW()
                WHERE id = :id
            ");

            $stmt->execute([
                ':status' => $newStatus,
                ':reviewed_by' => (int) $admin['id'],
                ':id' => $commentId
            ]);

            $_SESSION['comments_flash'] = [
                'success' => $action === 'approve'
                    ? 'Comment approved successfully.'
                    : 'Comment rejected successfully.'
            ];
        } else {
            $stmt = $pdo->prepare('DELETE FROM comments WHERE id = :id');
            $stmt->execute([':id' => $commentId]);

            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('The comment could not be deleted.');
            }

            $_SESSION['comments_flash'] = [
                'success' => 'Comment deleted successfully.'
            ];
        }
    } catch (RuntimeException $exception) {
        $_SESSION['comments_flash'] = [
            'error' => $exception->getMessage()
        ];
    } catch (Throwable $exception) {
        error_log('Comments moderation error: ' . $exception->getMessage());

        $_SESSION['comments_flash'] = [
            'error' => 'Something went wrong while processing this comment. Please try again.'
        ];
    }

    commentsRedirect();
}

// Search and filters
$searchRaw = $_GET['search'] ?? '';
$search = is_string($searchRaw) ? trim($searchRaw) : '';
$search = mb_substr($search, 0, 150);

$statusRaw = $_GET['status'] ?? 'all';
$statusFilter = is_string($statusRaw) ? $statusRaw : 'all';

$allowedStatuses = ['all', 'pending', 'approved', 'rejected'];
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = 'all';
}

$pageRaw = $_GET['page'] ?? '1';
$page = (is_string($pageRaw) && ctype_digit($pageRaw))
    ? max(1, (int) $pageRaw)
    : 1;

$perPage = 15;

// Statistics
$statsStmt = $pdo->query("
    SELECT
        COUNT(*) AS total,
        COALESCE(SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END), 0) AS pending,
        COALESCE(SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END), 0) AS approved,
        COALESCE(SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END), 0) AS rejected
    FROM comments
");
$stats = $statsStmt->fetch(PDO::FETCH_ASSOC) ?: [
    'total' => 0,
    'pending' => 0,
    'approved' => 0,
    'rejected' => 0
];

// Build filters
$whereConditions = [];
$params = [];

if ($search !== '') {
    $whereConditions[] = "(
        c.name LIKE :name_search
        OR c.email LIKE :email_search
        OR c.comment LIKE :comment_search
        OR a.title LIKE :article_search
    )";

    $searchValue = '%' . $search . '%';
    $params[':name_search'] = $searchValue;
    $params[':email_search'] = $searchValue;
    $params[':comment_search'] = $searchValue;
    $params[':article_search'] = $searchValue;
}

if ($statusFilter !== 'all') {
    $whereConditions[] = 'c.status = :status';
    $params[':status'] = $statusFilter;
}

$where = '';
if ($whereConditions !== []) {
    $where = 'WHERE ' . implode(' AND ', $whereConditions);
}

// Total filtered comments
$countStmt = $pdo->prepare("
    SELECT COUNT(*)
    FROM comments c
    LEFT JOIN articles a ON a.id = c.article_id
    $where
");
$countStmt->execute($params);
$totalComments = (int) $countStmt->fetchColumn();

$totalPages = max(1, (int) ceil($totalComments / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

// Fetch comments
$commentsStmt = $pdo->prepare("
    SELECT
        c.id,
        c.article_id,
        c.name,
        c.email,
        c.comment,
        c.status,
        c.reviewed_by,
        c.reviewed_at,
        c.created_at,
        a.title AS article_title,
        reviewer.full_name AS reviewer_name
    FROM comments c
    LEFT JOIN articles a ON a.id = c.article_id
    LEFT JOIN admins reviewer ON reviewer.id = c.reviewed_by
    $where
    ORDER BY
        CASE c.status
            WHEN 'pending' THEN 1
            WHEN 'approved' THEN 2
            WHEN 'rejected' THEN 3
            ELSE 4
        END,
        c.created_at DESC
    LIMIT :limit OFFSET :offset
");

foreach ($params as $key => $value) {
    $commentsStmt->bindValue($key, $value, PDO::PARAM_STR);
}

$commentsStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$commentsStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$commentsStmt->execute();
$comments = $commentsStmt->fetchAll(PDO::FETCH_ASSOC);

function commentStatusClass(string $status): string
{
    return match ($status) {
        'approved' => 'approved',
        'rejected' => 'rejected',
        default => 'pending'
    };
}

function commentDate(?string $date): string
{
    if (!$date) {
        return '—';
    }

    $timestamp = strtotime($date);
    if ($timestamp === false) {
        return '—';
    }

    return date('M j, Y · g:i A', $timestamp);
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Comments | DSPARROT Admin</title>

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
            margin-bottom: 25px;
        }

        .page-heading h1 {
            font-size: 27px;
            margin: 0 0 7px;
        }

        .page-heading p {
            font-size: 14px;
            color: #64748b;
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

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 16px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: white;
            border: 1px solid #e8edf4;
            border-radius: 11px;
            padding: 22px;
        }

        .stat-card span {
            display: block;
            color: #64748b;
            font-size: 13px;
            margin-bottom: 12px;
        }

        .stat-card strong {
            font-size: 27px;
        }

        .stat-card.pending strong {
            color: #d97706;
        }

        .stat-card.approved strong {
            color: #16a34a;
        }

        .stat-card.rejected strong {
            color: #dc2626;
        }

        .panel {
            background: white;
            border: 1px solid #e8edf4;
            border-radius: 12px;
            padding: 24px;
        }

        .toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 22px;
        }

        .toolbar h2 {
            margin: 0;
            font-size: 18px;
        }

        .filters {
            display: flex;
            flex-wrap: wrap;
            gap: 9px;
        }

        .filters input,
        .filters select {
            padding: 11px;
            border: 1px solid #dbe2ea;
            border-radius: 7px;
            font-size: 13px;
            background: white;
        }

        .filters input {
            min-width: 220px;
        }

        .btn {
            padding: 10px 13px;
            border: none;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
        }

        .btn-primary {
            background: #263b60;
            color: white;
        }

        .btn-approve {
            background: #dcfce7;
            color: #166534;
        }

        .btn-reject {
            background: #fff7ed;
            color: #c2410c;
        }

        .btn-delete {
            background: #fee2e2;
            color: #b91c1c;
        }

        .comments-list {
            display: flex;
            flex-direction: column;
            gap: 15px;
        }

        .comment-card {
            border: 1px solid #e8edf4;
            border-radius: 10px;
            padding: 19px;
        }

        .comment-top {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 15px;
            margin-bottom: 13px;
        }

        .comment-author {
            font-size: 14px;
            font-weight: 700;
            margin-bottom: 5px;
        }

        .comment-email {
            color: #64748b;
            font-size: 12px;
            overflow-wrap: anywhere;
        }

        .status {
            font-size: 11px;
            font-weight: 700;
            padding: 6px 10px;
            border-radius: 20px;
            text-transform: capitalize;
            white-space: nowrap;
        }

        .status.pending {
            color: #92400e;
            background: #fef3c7;
        }

        .status.approved {
            color: #166534;
            background: #dcfce7;
        }

        .status.rejected {
            color: #991b1b;
            background: #fee2e2;
        }

        .comment-text {
            font-size: 14px;
            line-height: 1.7;
            color: #334155;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            margin-bottom: 15px;
        }

        .comment-article {
            background: #f8fafc;
            border-radius: 7px;
            padding: 11px 13px;
            font-size: 12px;
            color: #475569;
            margin-bottom: 13px;
        }

        .comment-meta {
            font-size: 11px;
            color: #64748b;
            line-height: 1.8;
            margin-bottom: 14px;
        }

        .comment-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }

        .comment-actions form {
            margin: 0;
        }

        .empty-state {
            text-align: center;
            padding: 55px 15px;
            color: #64748b;
        }

        .empty-state h3 {
            color: #172033;
            margin-bottom: 8px;
        }

        .pagination {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 8px;
            margin-top: 25px;
            flex-wrap: wrap;
        }

        .pagination a,
        .pagination span {
            padding: 9px 13px;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            font-size: 13px;
            text-decoration: none;
            color: #263b60;
        }

        .pagination .current {
            background: #263b60;
            color: white;
            border-color: #263b60;
        }

        @media(max-width: 1100px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media(max-width: 900px) {
            .main-content {
                margin-left: 0;
                padding: 25px 18px;
            }
        }

        @media(max-width: 550px) {
            .stats-grid {
                grid-template-columns: 1fr 1fr;
            }

            .stat-card {
                padding: 16px;
            }

            .stat-card strong {
                font-size: 22px;
            }

            .filters {
                width: 100%;
            }

            .filters input,
            .filters select {
                width: 100%;
            }

            .comment-top {
                flex-direction: column;
            }

            .panel {
                padding: 16px;
            }
        }

    </style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/admin-sidebar.php'; ?>

<main class="main-content">

    <div class="page-heading">

        <h1>Comments Moderation</h1>

        <p>
            Review and manage comments submitted by your readers.
        </p>

    </div>

    <?php if ($success): ?>
        <div class="alert success"><?= e($success) ?></div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert error"><?= e($error) ?></div>
    <?php endif; ?>

    <section class="stats-grid">

        <div class="stat-card">
            <span>Total Comments</span>
            <strong><?= number_format((int) $stats['total']) ?></strong>
        </div>

        <div class="stat-card pending">
            <span>Pending Review</span>
            <strong><?= number_format((int) $stats['pending']) ?></strong>
        </div>

        <div class="stat-card approved">
            <span>Approved</span>
            <strong><?= number_format((int) $stats['approved']) ?></strong>
        </div>

        <div class="stat-card rejected">
            <span>Rejected</span>
            <strong><?= number_format((int) $stats['rejected']) ?></strong>
        </div>

    </section>

    <section class="panel">

        <div class="toolbar">

            <h2>All Comments (<?= number_format($totalComments) ?>)</h2>

            <form method="GET" class="filters">

                <input
                    type="search"
                    name="search"
                    placeholder="Search comments..."
                    value="<?= e($search) ?>"
                >

                <select name="status">

                    <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>
                        All statuses
                    </option>

                    <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>
                        Pending
                    </option>

                    <option value="approved" <?= $statusFilter === 'approved' ? 'selected' : '' ?>>
                        Approved
                    </option>

                    <option value="rejected" <?= $statusFilter === 'rejected' ? 'selected' : '' ?>>
                        Rejected
                    </option>

                </select>

                <button type="submit" class="btn btn-primary">
                    Apply Filters
                </button>

            </form>

        </div>

        <?php if (empty($comments)): ?>

            <div class="empty-state">

                <h3>No comments found</h3>

                <p>
                    Comments submitted by readers will appear here.
                </p>

            </div>

        <?php else: ?>

            <div class="comments-list">

                <?php foreach ($comments as $comment): ?>

                    <article class="comment-card">

                        <div class="comment-top">

                            <div>

                                <div class="comment-author">
                                    <?= e($comment['name']) ?>
                                </div>

                                <div class="comment-email">
                                    <?= e($comment['email']) ?>
                                </div>

                            </div>

                            <span class="status <?= e(commentStatusClass($comment['status'])) ?>">
                                <?= e($comment['status']) ?>
                            </span>

                        </div>

                        <div class="comment-text"><?= e($comment['comment']) ?></div>

                        <div class="comment-article">

                            **Article:**

                            <?= e($comment['article_title'] ?? 'Article no longer available') ?>

                        </div>

                        <div class="comment-meta">

                            Submitted: <?= e(commentDate($comment['created_at'])) ?>

                            <?php if (!empty($comment['reviewed_at'])): ?>

                                <br>

                                Reviewed: <?= e(commentDate($comment['reviewed_at'])) ?>

                                <?php if (!empty($comment['reviewer_name'])): ?>
                                    by <?= e($comment['reviewer_name']) ?>
                                <?php endif; ?>

                            <?php endif; ?>

                        </div>

                        <div class="comment-actions">

                            <?php if ($comment['status'] !== 'approved'): ?>

                                <form method="POST">

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= e(csrfToken()) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="comment_id"
                                        value="<?= (int) $comment['id'] ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="action"
                                        value="approve"
                                    >

                                    <button type="submit" class="btn btn-approve">
                                        Approve
                                    </button>

                                </form>

                            <?php endif; ?>

                            <?php if ($comment['status'] !== 'rejected'): ?>

                                <form method="POST">

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= e(csrfToken()) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="comment_id"
                                        value="<?= (int) $comment['id'] ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="action"
                                        value="reject"
                                    >

                                    <button type="submit" class="btn btn-reject">
                                        Reject
                                    </button>

                                </form>

                            <?php endif; ?>

                            <form
                                method="POST"
                                onsubmit="return confirm('Permanently delete this comment?');"
                            >

                                <input
                                    type="hidden"
                                    name="csrf_token"
                                    value="<?= e(csrfToken()) ?>"
                                >

                                <input
                                    type="hidden"
                                    name="comment_id"
                                    value="<?= (int) $comment['id'] ?>"
                                >

                                <input
                                    type="hidden"
                                    name="action"
                                    value="delete"
                                >

                                <button type="submit" class="btn btn-delete">
                                    Delete
                                </button>

                            </form>

                        </div>

                    </article>

                <?php endforeach; ?>

            </div>

            <?php if ($totalPages > 1): ?>

                <div class="pagination">

                    <?php if ($page > 1): ?>

                        <a href="?page=<?= $page - 1 ?>&search=<?= urlencode($search) ?>&status=<?= urlencode($statusFilter) ?>">
                            Previous
                        </a>

                    <?php endif; ?>

                    <span class="current">
                        Page <?= $page ?> of <?= $totalPages ?>
                    </span>

                    <?php if ($page < $totalPages): ?>

                        <a href="?page=<?= $page + 1 ?>&search=<?= urlencode($search) ?>&status=<?= urlencode($statusFilter) ?>">
                            Next
                        </a>

                    <?php endif; ?>

                </div>

            <?php endif; ?>

        <?php endif; ?>

    </section>

</main>

</body>
</html>
