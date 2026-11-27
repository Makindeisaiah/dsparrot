<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$admin = requireAdmin($pdo);

$role = (string) ($admin['role'] ?? '');
$isSuperAdmin = $role === 'super_admin';
$isAdmin = $role === 'admin';
$isEditor = $role === 'editor';
$adminId = (int) ($admin['id'] ?? 0);

if (!$isSuperAdmin && !$isAdmin && !$isEditor) {
    http_response_code(403);
    exit('Access denied.');
}

if ($adminId < 1) {
    http_response_code(403);
    exit('Access denied.');
}

// Admin and Super Admin see newsroom-wide article statistics.
// Editors see only their own articles.
$articleFilter = $isEditor ? ' WHERE author_id = :admin_id' : '';

function getDashboardCount(PDO $pdo, string $sql, bool $isEditor, int $adminId): int
{
    $query = $pdo->prepare($sql);

    if ($isEditor) {
        $query->bindValue(':admin_id', $adminId, PDO::PARAM_INT);
    }

    $query->execute();
    return (int) $query->fetchColumn();
}

// Article statistics.
$totalArticles = getDashboardCount(
    $pdo,
    'SELECT COUNT(*) FROM articles' . $articleFilter,
    $isEditor,
    $adminId
);

$publishedArticles = getDashboardCount(
    $pdo,
    "SELECT COUNT(*) FROM articles
     WHERE status = 'published'" . ($isEditor ? ' AND author_id = :admin_id' : ''),
    $isEditor,
    $adminId
);

$draftArticles = getDashboardCount(
    $pdo,
    "SELECT COUNT(*) FROM articles
     WHERE status = 'draft'" . ($isEditor ? ' AND author_id = :admin_id' : ''),
    $isEditor,
    $adminId
);

$totalViews = getDashboardCount(
    $pdo,
    'SELECT COALESCE(SUM(views_count), 0) FROM articles' . $articleFilter,
    $isEditor,
    $adminId
);

// Editorial workflow statistics.
$pendingSubmissions = 0;
$rejectedSubmissions = 0;
$approvedSubmissions = 0;

if ($isEditor) {
    $pendingSubmissions = getDashboardCount(
        $pdo,
        "SELECT COUNT(*) FROM article_submissions
         WHERE author_id = :admin_id AND submission_status = 'pending'",
        true,
        $adminId
    );

    $rejectedSubmissions = getDashboardCount(
        $pdo,
        "SELECT COUNT(*) FROM article_submissions
         WHERE author_id = :admin_id AND submission_status = 'rejected'",
        true,
        $adminId
    );

    $approvedSubmissions = getDashboardCount(
        $pdo,
        "SELECT COUNT(*) FROM article_submissions
         WHERE author_id = :admin_id AND submission_status = 'approved'",
        true,
        $adminId
    );
} else {
    $pendingSubmissions = (int) $pdo->query(
        "SELECT COUNT(*) FROM article_submissions WHERE submission_status = 'pending'"
    )->fetchColumn();
}

// Pending comments remain Super Admin-only.
$pendingComments = 0;
if ($isSuperAdmin) {
    $pendingComments = (int) $pdo->query(
        "SELECT COUNT(*) FROM comments WHERE status = 'pending'"
    )->fetchColumn();
}

// Recent articles: newsroom-wide for Admin/Super Admin, own only for Editors.
$recentSql = "
    SELECT
        articles.id,
        articles.title,
        articles.status,
        articles.created_at,
        categories.name AS category_name
    FROM articles
    LEFT JOIN categories ON articles.category_id = categories.id
";

if ($isEditor) {
    $recentSql .= ' WHERE articles.author_id = :admin_id';
}

$recentSql .= '
    ORDER BY articles.created_at DESC, articles.id DESC
    LIMIT 5
';

$recentQuery = $pdo->prepare($recentSql);

if ($isEditor) {
    $recentQuery->bindValue(':admin_id', $adminId, PDO::PARAM_INT);
}

$recentQuery->execute();
$recentArticles = $recentQuery->fetchAll(PDO::FETCH_ASSOC);

$roleLabel = $isSuperAdmin ? 'Super Admin' : ($isAdmin ? 'Admin' : 'Editor');

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard | DSPARROT</title>

    <style>
        * { box-sizing: border-box; }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f4f6fa;
            color: #1f2937;
        }

        .main {
            margin-left: 250px;
            padding: 30px;
            min-height: 100vh;
        }

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 30px;
            gap: 15px;
        }

        .topbar h1 {
            margin: 0;
            font-size: 25px;
        }

        .welcome {
            color: #64748b;
            font-size: 14px;
            margin-top: 8px;
        }

        .role-label {
            display: inline-block;
            margin-top: 10px;
            padding: 5px 10px;
            border-radius: 20px;
            background: #e9efff;
            color: #3158b7;
            font-size: 11px;
            font-weight: 700;
        }

        .stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 18px;
            margin-bottom: 30px;
        }

        .stat-card {
            background: white;
            padding: 23px;
            border-radius: 10px;
            border: 1px solid #edf0f5;
        }

        .stat-card p {
            color: #64748b;
            font-size: 13px;
            margin: 0 0 14px;
        }

        .stat-card h2 {
            font-size: 28px;
            margin: 0;
            color: #172033;
        }

        .section {
            background: white;
            padding: 24px;
            border-radius: 10px;
            border: 1px solid #edf0f5;
            overflow-x: auto;
        }

        .section h2 {
            font-size: 18px;
            margin: 0 0 22px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 500px;
        }

        th, td {
            text-align: left;
            padding: 14px 12px;
            border-bottom: 1px solid #edf0f5;
            font-size: 13px;
        }

        th { color: #64748b; }

        .status {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 600;
        }

        .status-published, .status-approved {
            background: #dcfce7;
            color: #166534;
        }

        .status-draft {
            background: #fef3c7;
            color: #92400e;
        }

        .status-scheduled {
            background: #dbeafe;
            color: #1e40af;
        }

        .status-pending {
            background: #fff3d9;
            color: #a66c00;
        }

        .status-rejected {
            background: #fff0f0;
            color: #b42318;
        }

        .empty {
            color: #94a3b8;
            padding: 20px 0;
            font-size: 14px;
        }

        .quick-link {
            display: inline-block;
            margin: 0 8px 18px 0;
            padding: 10px 14px;
            border-radius: 6px;
            background: #172033;
            color: #fff;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
        }

        .quick-link.secondary { background: #e9eef5; color: #344054; }

        @media(max-width: 1100px) {
            .stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }

        @media(max-width: 650px) {
            .main { margin-left: 0; padding: 20px 14px; }
            .stats { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
            .stat-card { padding: 16px; }
            .stat-card h2 { font-size: 23px; }
            .topbar h1 { font-size: 21px; }
            .section { padding: 18px; }
        }
    </style>
</head>

<body>

    <?php require_once __DIR__ . '/../includes/admin-sidebar.php'; ?>

    <main class="main">
        <div class="topbar">
            <div>
                <h1>Dashboard Overview</h1>
                <div class="welcome">
                    Welcome back, <?= e($admin['full_name'] ?? 'Administrator') ?>
                </div>
                <span class="role-label"><?= e($roleLabel) ?></span>
            </div>
        </div>

        <div class="stats">
            <div class="stat-card">
                <p><?= $isEditor ? 'My Articles' : 'Total Articles' ?></p>
                <h2><?= number_format($totalArticles) ?></h2>
            </div>

            <div class="stat-card">
                <p>Published News</p>
                <h2><?= number_format($publishedArticles) ?></h2>
            </div>

            <div class="stat-card">
                <p>Draft Articles</p>
                <h2><?= number_format($draftArticles) ?></h2>
            </div>

            <div class="stat-card">
                <p><?= $isEditor ? 'My Article Views' : 'Total Article Views' ?></p>
                <h2><?= number_format($totalViews) ?></h2>
            </div>

            <?php if ($isEditor): ?>
                <div class="stat-card">
                    <p>Awaiting Review</p>
                    <h2><?= number_format($pendingSubmissions) ?></h2>
                </div>

                <div class="stat-card">
                    <p>Rejected Submissions</p>
                    <h2><?= number_format($rejectedSubmissions) ?></h2>
                </div>

                <div class="stat-card">
                    <p>Approved Submissions</p>
                    <h2><?= number_format($approvedSubmissions) ?></h2>
                </div>
            <?php else: ?>
                <div class="stat-card">
                    <p>Pending Article Approvals</p>
                    <h2><?= number_format($pendingSubmissions) ?></h2>
                </div>

                <?php if ($isSuperAdmin): ?>
                    <div class="stat-card">
                        <p>Pending Comments</p>
                        <h2><?= number_format($pendingComments) ?></h2>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <?php if ($isEditor): ?>
            <a class="quick-link" href="article-create.php">+ Create Article</a>
            <a class="quick-link secondary" href="my-submissions.php">View My Submissions</a>
        <?php else: ?>
            <a class="quick-link" href="article-approvals.php">Review Article Submissions</a>
            <a class="quick-link secondary" href="articles.php">Manage Articles</a>
        <?php endif; ?>

        <div class="section">
            <h2><?= $isEditor ? 'My Recent Articles' : 'Recent Articles' ?></h2>

            <?php if (!empty($recentArticles)): ?>
                <table>
                    <thead>
                        <tr>
                            <th>Headline</th>
                            <th>Category</th>
                            <th>Status</th>
                            <th>Date Created</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recentArticles as $article): ?>
                            <?php
                            $articleStatus = strtolower((string) ($article['status'] ?? ''));
                            $allowedStatuses = ['published', 'draft', 'scheduled'];

                            if (!in_array($articleStatus, $allowedStatuses, true)) {
                                $articleStatus = '';
                            }

                            $createdTimestamp = strtotime((string) ($article['created_at'] ?? ''));
                            ?>
                            <tr>
                                <td><?= e($article['title'] ?? '') ?></td>
                                <td><?= e($article['category_name'] ?? 'Uncategorized') ?></td>
                                <td>
                                    <span class="status <?= e('status-' . ($articleStatus ?: 'unknown')) ?>">
                                        <?= e(ucfirst($articleStatus ?: 'Unknown')) ?>
                                    </span>
                                </td>
                                <td>
                                    <?= $createdTimestamp !== false
                                        ? e(date('d M Y', $createdTimestamp))
                                        : '—' ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <div class="empty">
                    <?= $isEditor
                        ? 'You have not created any articles yet. Your articles will appear here.'
                        : 'No articles have been created yet.' ?>
                </div>
            <?php endif; ?>
        </div>
    </main>

</body>
</html>
