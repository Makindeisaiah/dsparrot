<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$admin = requireAdmin($pdo);
$role = (string) ($admin['role'] ?? 'admin');
$adminId = (int) ($admin['id'] ?? 0);

// This page is exclusively for Editors. Other roles use the Article Approvals page.
if ($role !== 'editor') {
    header('Location: ' . ($role === 'admin' || $role === 'super_admin' ? 'article-approvals.php' : 'articles.php'));
    exit;
}

if ($adminId < 1) {
    http_response_code(403);
    exit('Access denied.');
}

$allowedStatuses = ['draft', 'pending', 'approved', 'rejected'];
$filterStatus = isset($_GET['status']) && is_string($_GET['status']) ? $_GET['status'] : '';
if (!in_array($filterStatus, $allowedStatuses, true)) {
    $filterStatus = '';
}

$search = isset($_GET['search']) && is_string($_GET['search']) ? trim($_GET['search']) : '';
if (function_exists('mb_substr')) {
    $search = mb_substr($search, 0, 150, 'UTF-8');
} else {
    $search = substr($search, 0, 150);
}

try {
    // Show every saved submission version so Editors can follow the review history.
    $sql = "
        SELECT
            s.id AS submission_id,
            s.article_id,
            s.title,
            s.submission_type,
            s.submission_status,
            s.rejection_reason,
            s.submitted_at,
            s.reviewed_at,
            s.previous_submission_id,
            a.status AS article_status,
            CASE WHEN s.id = latest.latest_id THEN 1 ELSE 0 END AS is_latest
        FROM article_submissions s
        LEFT JOIN articles a ON a.id = s.article_id
        LEFT JOIN (
            SELECT article_id, author_id, MAX(id) AS latest_id
            FROM article_submissions
            WHERE author_id = :latest_author_id
            GROUP BY article_id, author_id
        ) latest ON latest.article_id = s.article_id
               AND latest.author_id = s.author_id
        WHERE s.author_id = :author_id
    ";
    $params = [
        ':latest_author_id' => $adminId,
        ':author_id' => $adminId
    ];

    if ($filterStatus !== '') {
        $sql .= ' AND s.submission_status = :submission_status';
        $params[':submission_status'] = $filterStatus;
    }
    if ($search !== '') {
        $sql .= ' AND s.title LIKE :search';
        $params[':search'] = '%' . $search . '%';
    }
    $sql .= ' ORDER BY s.id DESC LIMIT 300';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $submissions = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Include Editor-created article drafts that have not yet been saved to
    // article_submissions through the edit screen.
    $draftSql = "
        SELECT
            a.id AS article_id,
            a.title,
            a.created_at
        FROM articles a
        WHERE a.author_id = :author_id
          AND a.status = 'draft'
          AND NOT EXISTS (
              SELECT 1 FROM article_submissions s
              WHERE s.article_id = a.id AND s.author_id = a.author_id
          )
    ";
    $draftParams = [':author_id' => $adminId];
    if ($search !== '') {
        $draftSql .= ' AND a.title LIKE :search';
        $draftParams[':search'] = '%' . $search . '%';
    }
    $draftSql .= ' ORDER BY a.created_at DESC LIMIT 300';
    $draftStmt = $pdo->prepare($draftSql);
    $draftStmt->execute($draftParams);
    $unsubmittedDrafts = $draftStmt->fetchAll(PDO::FETCH_ASSOC);

    $countsStmt = $pdo->prepare("SELECT
        SUM(submission_status = 'draft') AS draft_count,
        SUM(submission_status = 'pending') AS pending_count,
        SUM(submission_status = 'approved') AS approved_count,
        SUM(submission_status = 'rejected') AS rejected_count
        FROM article_submissions WHERE author_id = ?");
    $countsStmt->execute([$adminId]);
    $counts = $countsStmt->fetch(PDO::FETCH_ASSOC) ?: [];
} catch (PDOException $e) {
    error_log('DSPARROT my submissions listing error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load your submissions right now. Please try again later.');
}

$csrfToken = csrfToken();
function submissionStatusClass(string $status): string
{
    return in_array($status, ['draft', 'pending', 'approved', 'rejected'], true) ? $status : 'draft';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>My Submissions | DSPARROT</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:Arial,sans-serif;background:#f4f6fa;color:#1f2937}
.main{margin-left:250px;padding:30px;min-width:0}
.topbar{display:flex;justify-content:space-between;align-items:center;gap:15px;margin-bottom:25px}
h1{font-size:25px}.topbar p{color:#64748b;font-size:14px;margin-top:8px}
.panel{background:#fff;border:1px solid #edf0f5;border-radius:10px;padding:22px;margin-bottom:20px}
.stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:20px}
.stat{background:#fff;border:1px solid #edf0f5;border-radius:9px;padding:17px}
.stat strong{display:block;font-size:24px;margin-bottom:6px}.stat span{font-size:12px;color:#64748b}
.filters{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:18px}
.filters input,.filters select{padding:11px;border:1px solid #dce1e9;border-radius:6px;min-width:170px;background:#fff;max-width:100%}
.filters button,.btn{border:0;border-radius:6px;padding:10px 15px;background:#172033;color:#fff;font-weight:600;text-decoration:none;font-size:13px;cursor:pointer;display:inline-block}
.filters a{padding:10px;color:#64748b;text-decoration:none;font-size:13px}
.table-wrap{overflow-x:auto}table{width:100%;border-collapse:collapse;min-width:780px}th,td{text-align:left;padding:14px 11px;border-bottom:1px solid #edf0f5;font-size:13px;vertical-align:top}th{font-size:11px;color:#64748b;text-transform:uppercase;letter-spacing:.4px}
.title{font-weight:700;max-width:330px;overflow-wrap:anywhere}.muted{font-size:12px;color:#8993a4;margin-top:5px}
.status{display:inline-block;padding:5px 9px;border-radius:20px;font-size:11px;font-weight:700;text-transform:capitalize}
.draft{background:#fff3d9;color:#a66c00}.pending{background:#e9efff;color:#3158b7}.approved{background:#e5f8ed;color:#16834a}.rejected{background:#fff0f0;color:#c03939}
.reason{margin-top:8px;color:#b42318;max-width:280px;line-height:1.5;white-space:normal}
.actions{display:flex;gap:7px;flex-wrap:wrap}.actions a{padding:7px 9px;border-radius:5px;background:#eef2f7;color:#344054;text-decoration:none;font-size:11px;white-space:nowrap}
.empty{text-align:center;padding:35px;color:#8993a4}.empty a{color:#172033;font-weight:700}
.note{font-size:13px;color:#64748b;line-height:1.6;margin-bottom:16px}
@media(max-width:950px){.main{padding:22px}.stats{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:650px){.main{margin-left:0;padding:20px 14px}.topbar{align-items:flex-start;flex-direction:column}.panel{padding:15px}.stats{gap:8px}.stat{padding:13px}.stat strong{font-size:20px}.filters input,.filters select{width:100%}}
</style>
</head>
<body>
<?php require_once __DIR__ . '/../includes/admin-sidebar.php'; ?>
<main class="main">
    <div class="topbar">
        <div><h1>My Submissions</h1><p>Track your drafts, reviews and editorial feedback.</p></div>
        <a class="btn" href="article-create.php">+ Create Article</a>
    </div>

    <div class="stats">
        <div class="stat"><strong><?= number_format((int)($counts['draft_count'] ?? 0) + count($unsubmittedDrafts)) ?></strong><span>Draft submissions</span></div>
        <div class="stat"><strong><?= number_format((int)($counts['pending_count'] ?? 0)) ?></strong><span>Awaiting review</span></div>
        <div class="stat"><strong><?= number_format((int)($counts['approved_count'] ?? 0)) ?></strong><span>Approved versions</span></div>
        <div class="stat"><strong><?= number_format((int)($counts['rejected_count'] ?? 0)) ?></strong><span>Rejected versions</span></div>
    </div>

    <section class="panel">
        <p class="note">A draft is not sent to the review team until you choose <strong>Submit for Approval</strong> from the article editor. Published articles remain unchanged while a revision is being reviewed.</p>
        <form class="filters" method="GET" action="my-submissions.php">
            <input type="search" name="search" maxlength="150" placeholder="Search your headlines..." value="<?= e($search) ?>">
            <select name="status">
                <option value="">All submission statuses</option>
                <?php foreach ($allowedStatuses as $option): ?>
                    <option value="<?= e($option) ?>" <?= $filterStatus === $option ? 'selected' : '' ?>><?= e(ucfirst($option)) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit">Filter</button>
            <a href="my-submissions.php">Reset</a>
        </form>

        <div class="table-wrap">
            <table>
                <thead><tr><th>Article</th><th>Type</th><th>Status</th><th>Submitted</th><th>Review</th><th>Action</th></tr></thead>
                <tbody>
                <?php
                $visibleUnsubmittedDrafts = $filterStatus === '' || $filterStatus === 'draft';
                if ($visibleUnsubmittedDrafts) {
                    foreach ($unsubmittedDrafts as $draft) {
                        ?>
                        <tr>
                            <td><div class="title"><?= e($draft['title']) ?></div><div class="muted">Not yet submitted for review</div></td>
                            <td>New article</td>
                            <td><span class="status draft">Draft</span></td>
                            <td><?= e(date('M d, Y', strtotime((string)$draft['created_at']))) ?></td>
                            <td>—</td>
                            <td><div class="actions"><a href="article-edit.php?id=<?= (int)$draft['article_id'] ?>">Continue editing</a></div></td>
                        </tr>
                        <?php
                    }
                }
                foreach ($submissions as $submission):
                    $status = (string)$submission['submission_status'];
                    $isLatest = (int)$submission['is_latest'] === 1;
                    $canEdit = $isLatest && in_array($status, ['draft', 'rejected'], true) && !empty($submission['article_id']);
                    $submittedTimestamp = strtotime((string)$submission['submitted_at']);
                    $reviewedTimestamp = !empty($submission['reviewed_at']) ? strtotime((string)$submission['reviewed_at']) : false;
                    ?>
                    <tr>
                        <td>
                            <div class="title"><?= e($submission['title']) ?></div>
                            <?php if ($status === 'rejected' && trim((string)($submission['rejection_reason'] ?? '')) !== ''): ?>
                                <div class="reason"><strong>Reason:</strong> <?= e($submission['rejection_reason']) ?></div>
                            <?php endif; ?>
                            <?php if (!$isLatest): ?><div class="muted">Previous version</div><?php endif; ?>
                        </td>
                        <td><?= $submission['submission_type'] === 'revision' ? 'Revision' : 'New article' ?></td>
                        <td><span class="status <?= e(submissionStatusClass($status)) ?>"><?= e(ucfirst($status)) ?></span></td>
                        <td><?= $submittedTimestamp !== false ? e(date('M d, Y', $submittedTimestamp)) : '—' ?></td>
                        <td><?= $reviewedTimestamp !== false ? e(date('M d, Y', $reviewedTimestamp)) : ($status === 'pending' ? 'Awaiting review' : '—') ?></td>
                        <td>
                            <div class="actions">
                                <?php if ($canEdit): ?>
                                    <a href="article-edit.php?id=<?= (int)$submission['article_id'] ?>"><?= $status === 'rejected' ? 'Revise & resubmit' : 'Continue editing' ?></a>
                                <?php elseif ($status === 'pending'): ?>
                                    <span class="muted">Under review</span>
                                <?php elseif ($status === 'approved'): ?>
                                    <span class="muted">Approved</span>
                                <?php else: ?>
                                    <span class="muted">History</span>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$submissions && (!$visibleUnsubmittedDrafts || !$unsubmittedDrafts)): ?>
                    <tr><td colspan="6" class="empty">No submissions found. <a href="article-create.php">Create an article</a> to get started.</td></tr>
                <?php elseif ($submissions && !$visibleUnsubmittedDrafts && !$submissions): ?>
                    <tr><td colspan="6" class="empty">No submissions match this filter.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>
</body>
</html>
