<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$admin = requireAdmin($pdo);
$role = (string) ($admin['role'] ?? 'admin');
$isSuperAdmin = $role === 'super_admin';
$adminId = (int) ($admin['id'] ?? 0);

// Only Admins and Super Admins may review submissions.
if (!in_array($role, ['admin', 'super_admin'], true)) {
    header('Location: my-submissions.php');
    exit;
}
if ($adminId < 1) {
    http_response_code(403);
    exit('Access denied.');
}

if (!isset($_SESSION['article_approvals_flash']) || !is_array($_SESSION['article_approvals_flash'])) {
    $_SESSION['article_approvals_flash'] = [];
}
$message = (string) ($_SESSION['article_approvals_flash']['message'] ?? '');
$error = (string) ($_SESSION['article_approvals_flash']['error'] ?? '');
unset($_SESSION['article_approvals_flash']);

function approvalsRedirect(array $params = []): void
{
    $query = $params ? '?' . http_build_query($params) : '';
    header('Location: article-approvals.php' . $query);
    exit;
}
function approvalsPostString(string $key): string
{
    return isset($_POST[$key]) && is_string($_POST[$key]) ? trim($_POST[$key]) : '';
}
function approvalsUniqueSlug(PDO $pdo, string $slug, int $articleId): string
{
    $base = trim($slug, '-');
    if ($base === '') $base = 'news-article';
    $candidate = $base;
    for ($i = 1; $i <= 1000; $i++) {
        $stmt = $pdo->prepare('SELECT id FROM articles WHERE slug = ? AND id <> ? LIMIT 1');
        $stmt->execute([$candidate, $articleId]);
        if (!$stmt->fetchColumn()) return $candidate;
        $candidate = $base . '-' . $i;
    }
    throw new RuntimeException('Could not create a unique article URL.');
}

$filterStatus = isset($_GET['status']) && is_string($_GET['status']) ? $_GET['status'] : 'pending';
if (!in_array($filterStatus, ['pending', 'approved', 'rejected', 'all'], true)) $filterStatus = 'pending';
$search = isset($_GET['search']) && is_string($_GET['search']) ? trim($_GET['search']) : '';
$search = function_exists('mb_substr') ? mb_substr($search, 0, 150, 'UTF-8') : substr($search, 0, 150);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submissionIdRaw = $_POST['submission_id'] ?? null;
    $submissionId = (is_string($submissionIdRaw) || is_int($submissionIdRaw)) ? filter_var($submissionIdRaw, FILTER_VALIDATE_INT) : false;
    $action = approvalsPostString('action');
    $redirectParams = [];
    foreach (['status', 'search'] as $key) {
        if (isset($_POST[$key]) && is_string($_POST[$key]) && $_POST[$key] !== '') $redirectParams[$key] = $_POST[$key];
    }

    try {
        $csrf = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
        if (!verifyCsrfToken($csrf)) throw new RuntimeException('Your security token is invalid. Refresh the page and try again.');
        if (!$submissionId || $submissionId < 1) throw new RuntimeException('Invalid submission selected.');
        if (!in_array($action, ['approve_publish', 'approve_schedule', 'reject'], true)) throw new RuntimeException('Invalid review action.');

        $pdo->beginTransaction();
        $find = $pdo->prepare('SELECT * FROM article_submissions WHERE id = ? LIMIT 1 FOR UPDATE');
        $find->execute([(int) $submissionId]);
        $submission = $find->fetch(PDO::FETCH_ASSOC);
        if (!$submission) throw new RuntimeException('Submission not found.');
        if ($submission['submission_status'] !== 'pending') throw new RuntimeException('This submission has already been reviewed or is no longer pending.');

        $articleId = (int) ($submission['article_id'] ?? 0);
        if ($articleId < 1) throw new RuntimeException('The article linked to this submission no longer exists.');
        $articleStmt = $pdo->prepare('SELECT * FROM articles WHERE id = ? LIMIT 1 FOR UPDATE');
        $articleStmt->execute([$articleId]);
        $article = $articleStmt->fetch(PDO::FETCH_ASSOC);
        if (!$article) throw new RuntimeException('The original article could not be found.');

        if ($action === 'reject') {
            $reason = approvalsPostString('rejection_reason');
            if ($reason === '') throw new RuntimeException('Please provide a reason before rejecting this submission.');
            if (strlen($reason) > 5000) throw new RuntimeException('The rejection reason is too long.');
            $review = $pdo->prepare("UPDATE article_submissions SET submission_status='rejected', reviewer_id=?, rejection_reason=?, reviewed_at=NOW() WHERE id=? AND submission_status='pending'");
            $review->execute([$adminId, $reason, (int) $submissionId]);
            if ($review->rowCount() !== 1) throw new RuntimeException('This submission could not be rejected. It may already have been reviewed.');
            $pdo->commit();
            $_SESSION['article_approvals_flash'] = ['message' => 'Submission rejected. The Editor can now revise it using your feedback.'];
            approvalsRedirect($redirectParams);
        }

        $scheduledAt = null;
        $articleStatus = 'published';
        $publishedAt = date('Y-m-d H:i:s');
        if ($action === 'approve_schedule') {
            $scheduleInput = approvalsPostString('scheduled_at');
            $date = DateTime::createFromFormat('!Y-m-d\\TH:i', $scheduleInput);
            $dateErrors = DateTime::getLastErrors();
            if (!$date || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0)) || $date->format('Y-m-d\\TH:i') !== $scheduleInput) {
                throw new RuntimeException('Select a valid scheduled publication date and time.');
            }
            if ($date->getTimestamp() <= time()) throw new RuntimeException('The scheduled publication time must be in the future.');
            $scheduledAt = $date->format('Y-m-d H:i:s');
            $articleStatus = 'scheduled';
            $publishedAt = null;
        }

        $title = trim((string) $submission['title']);
        $slug = trim((string) $submission['slug']);
        if ($title === '' || $slug === '' || trim(strip_tags((string) $submission['content'])) === '') {
            throw new RuntimeException('This submission is missing required article content and cannot be approved.');
        }
        $slug = approvalsUniqueSlug($pdo, $slug, $articleId);

        // Admins preserve existing editorial flags. Only Super Admins can change them.
        $isFeatured = (int) ($article['is_featured'] ?? 0);
        $isBreaking = (int) ($article['is_breaking'] ?? 0);
        if ($isSuperAdmin) {
            $isFeatured = isset($_POST['is_featured']) ? 1 : 0;
            $isBreaking = isset($_POST['is_breaking']) ? 1 : 0;
        }

        $updateArticle = $pdo->prepare('UPDATE articles SET category_id=:category_id,title=:title,slug=:slug,excerpt=:excerpt,content=:content,featured_image=:featured_image,image_alt=:image_alt,status=:status,is_featured=:is_featured,is_breaking=:is_breaking,published_at=:published_at,scheduled_at=:scheduled_at,meta_title=:meta_title,meta_description=:meta_description,updated_at=NOW() WHERE id=:id');
        $updateArticle->execute([
            ':category_id' => $submission['category_id'] !== null ? (int) $submission['category_id'] : null,
            ':title' => $title,
            ':slug' => $slug,
            ':excerpt' => $submission['excerpt'],
            ':content' => $submission['content'],
            ':featured_image' => $submission['featured_image'],
            ':image_alt' => $submission['image_alt'],
            ':status' => $articleStatus,
            ':is_featured' => $isFeatured,
            ':is_breaking' => $isBreaking,
            ':published_at' => $publishedAt,
            ':scheduled_at' => $scheduledAt,
            ':meta_title' => $submission['meta_title'],
            ':meta_description' => $submission['meta_description'],
            ':id' => $articleId
        ]);

        $review = $pdo->prepare("UPDATE article_submissions SET submission_status='approved', reviewer_id=?, rejection_reason=NULL, reviewed_at=NOW() WHERE id=? AND submission_status='pending'");
        $review->execute([$adminId, (int) $submissionId]);
        if ($review->rowCount() !== 1) throw new RuntimeException('The review status could not be updated.');

        $pdo->commit();
        $_SESSION['article_approvals_flash'] = ['message' => $articleStatus === 'scheduled' ? 'Submission approved and scheduled successfully.' : 'Submission approved and published successfully.'];
        approvalsRedirect($redirectParams);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e instanceof PDOException) error_log('DSPARROT article approval database error: ' . $e->getMessage());
        else error_log('DSPARROT article approval error: ' . $e->getMessage());
        $_SESSION['article_approvals_flash'] = ['error' => $e instanceof PDOException ? 'The review could not be completed due to a database error.' : $e->getMessage()];
        approvalsRedirect($redirectParams);
    }
}

try {
    $where = [];
    $params = [];
    if ($filterStatus !== 'all') {
        $where[] = 's.submission_status = ?';
        $params[] = $filterStatus;
    }
    if ($search !== '') {
        $where[] = '(s.title LIKE ? OR a.title LIKE ?)';
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
    }
    $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $listSql = "SELECT s.id AS submission_id,s.article_id,s.author_id,s.submission_type,s.title,s.slug,s.submission_status,s.submitted_at,s.rejection_reason,a.status AS article_status,a.is_featured,a.is_breaking,ad.full_name AS author_name,reviewer.full_name AS reviewer_name FROM article_submissions s LEFT JOIN articles a ON a.id=s.article_id LEFT JOIN admins ad ON ad.id=s.author_id LEFT JOIN admins reviewer ON reviewer.id=s.reviewer_id {$whereSql} ORDER BY CASE WHEN s.submission_status='pending' THEN 0 ELSE 1 END,s.submitted_at DESC,s.id DESC LIMIT 300";
    $list = $pdo->prepare($listSql);
    $list->execute($params);
    $submissions = $list->fetchAll(PDO::FETCH_ASSOC);
    $stats = $pdo->query("SELECT SUM(submission_status='pending') AS pending_count,SUM(submission_status='approved') AS approved_count,SUM(submission_status='rejected') AS rejected_count FROM article_submissions")->fetch(PDO::FETCH_ASSOC) ?: [];
    $csrfToken = csrfToken();
} catch (PDOException $e) {
    error_log('DSPARROT article approvals listing error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load article submissions right now. Please try again later.');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Article Approvals | DSPARROT</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}body{font-family:Arial,sans-serif;background:#f4f6fa;color:#1f2937}.main{margin-left:250px;padding:30px;min-width:0}.topbar{display:flex;justify-content:space-between;align-items:center;gap:15px;margin-bottom:25px}h1{font-size:25px}.topbar p{color:#64748b;font-size:14px;margin-top:8px}.stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin-bottom:20px}.stat,.panel{background:#fff;border:1px solid #edf0f5;border-radius:10px}.stat{padding:17px}.stat strong{display:block;font-size:24px;margin-bottom:6px}.stat span{font-size:12px;color:#64748b}.panel{padding:22px}.filters{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:18px}.filters input,.filters select,.review-form input,.review-form textarea{padding:11px;border:1px solid #dce1e9;border-radius:6px;font:inherit;font-size:13px;max-width:100%}.filters input{min-width:220px}.filters button,.btn{border:0;border-radius:6px;padding:10px 15px;background:#172033;color:#fff;font-weight:600;text-decoration:none;font-size:13px;cursor:pointer}.filters a{padding:10px;color:#64748b;text-decoration:none;font-size:13px}.table-wrap{overflow-x:auto}table{width:100%;border-collapse:collapse;min-width:900px}th,td{text-align:left;padding:14px 11px;border-bottom:1px solid #edf0f5;font-size:13px;vertical-align:top}th{font-size:11px;color:#64748b;text-transform:uppercase;letter-spacing:.4px}.title{font-weight:700;max-width:300px;overflow-wrap:anywhere}.muted{font-size:12px;color:#8993a4;margin-top:5px}.status{display:inline-block;padding:5px 9px;border-radius:20px;font-size:11px;font-weight:700;text-transform:capitalize}.pending{background:#e9efff;color:#3158b7}.approved{background:#e5f8ed;color:#16834a}.rejected{background:#fff0f0;color:#c03939}.review-form{min-width:265px;display:grid;gap:8px}.review-form textarea{min-height:66px;resize:vertical}.review-form input[type=datetime-local]{width:100%}.review-actions{display:flex;gap:7px;flex-wrap:wrap}.approve{background:#187747}.reject{background:#b42318}.flag-options{display:flex;gap:12px;flex-wrap:wrap;font-size:12px;color:#475467}.flag-options label{display:flex;gap:5px;align-items:center}.flag-options input{padding:0}.empty{text-align:center;padding:35px;color:#8993a4}.notice{padding:13px 15px;border-radius:7px;margin-bottom:18px;font-size:14px}.success{background:#e7f8ed;color:#187747}.error{background:#fff0f0;color:#b42318}.note{font-size:13px;color:#64748b;line-height:1.6;margin-bottom:16px}@media(max-width:950px){.main{padding:22px}}@media(max-width:650px){.main{margin-left:0;padding:20px 14px}.topbar{align-items:flex-start;flex-direction:column}.panel{padding:15px}.stats{grid-template-columns:1fr}.filters input,.filters select{width:100%}}
</style>
</head>
<body>
<?php require_once __DIR__ . '/../includes/admin-sidebar.php'; ?>
<main class="main">
    <div class="topbar"><div><h1>Article Approvals</h1><p>Review submissions from Editors before publication.</p></div></div>
    <?php if ($message !== ''): ?><div class="notice success" role="status"><?= e($message) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="notice error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <div class="stats">
        <div class="stat"><strong><?= number_format((int)($stats['pending_count'] ?? 0)) ?></strong><span>Awaiting review</span></div>
        <div class="stat"><strong><?= number_format((int)($stats['approved_count'] ?? 0)) ?></strong><span>Approved submissions</span></div>
        <div class="stat"><strong><?= number_format((int)($stats['rejected_count'] ?? 0)) ?></strong><span>Rejected submissions</span></div>
    </div>
    <section class="panel">
        <p class="note">Approving a submission updates the public article. Rejecting requires a reason, which the Editor will see in My Submissions. Admins preserve existing Featured and Breaking News flags; only the Super Admin can change them.</p>
        <form class="filters" method="GET" action="article-approvals.php">
            <input type="search" name="search" maxlength="150" placeholder="Search article headlines..." value="<?= e($search) ?>">
            <select name="status"><option value="pending" <?= $filterStatus==='pending'?'selected':'' ?>>Pending</option><option value="approved" <?= $filterStatus==='approved'?'selected':'' ?>>Approved</option><option value="rejected" <?= $filterStatus==='rejected'?'selected':'' ?>>Rejected</option><option value="all" <?= $filterStatus==='all'?'selected':'' ?>>All submissions</option></select>
            <button type="submit">Filter</button><a href="article-approvals.php">Reset</a>
        </form>
        <div class="table-wrap"><table>
            <thead><tr><th>Article</th><th>Author</th><th>Type</th><th>Status</th><th>Submitted</th><th>Review action</th></tr></thead>
            <tbody>
            <?php if (!$submissions): ?><tr><td colspan="6" class="empty">No submissions found.</td></tr><?php endif; ?>
            <?php foreach ($submissions as $item): ?>
                <tr>
                    <td><div class="title"><?= e($item['title']) ?></div><div class="muted">Article #<?= (int)$item['article_id'] ?></div></td>
                    <td><?= e($item['author_name'] ?? 'Unknown Editor') ?></td>
                    <td><?= $item['submission_type']==='revision'?'Revision':'New article' ?></td>
                    <td><span class="status <?= e($item['submission_status']) ?>"><?= e(ucfirst($item['submission_status'])) ?></span></td>
                    <td><?= e(date('M d, Y H:i', strtotime((string)$item['submitted_at']))) ?></td>
                    <td>
                    <?php if ($item['submission_status'] === 'pending'): ?>
                        <form class="review-form" method="POST" action="article-approvals.php">
                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                            <input type="hidden" name="submission_id" value="<?= (int)$item['submission_id'] ?>">
                            <input type="hidden" name="status" value="<?= e($filterStatus) ?>">
                            <input type="hidden" name="search" value="<?= e($search) ?>">
                            <textarea name="rejection_reason" maxlength="5000" placeholder="Reason required if rejecting"></textarea>
                            <input type="datetime-local" name="scheduled_at" aria-label="Schedule publication date and time">
                            <?php if ($isSuperAdmin): ?><div class="flag-options"><label><input type="checkbox" name="is_featured" value="1" <?= !empty($item['is_featured'])?'checked':'' ?>> Featured</label><label><input type="checkbox" name="is_breaking" value="1" <?= !empty($item['is_breaking'])?'checked':'' ?>> Breaking</label></div><?php endif; ?>
                            <div class="review-actions">
                                <button class="btn approve" type="submit" name="action" value="approve_publish" onclick="return confirm('Approve and publish this article now?')">Approve &amp; Publish</button>
                                <button class="btn" type="submit" name="action" value="approve_schedule" onclick="return confirm('Approve and schedule this article?')">Approve &amp; Schedule</button>
                                <button class="btn reject" type="submit" name="action" value="reject" onclick="return confirm('Reject this submission and send the reason to the Editor?')">Reject</button>
                            </div>
                        </form>
                    <?php else: ?>
                        <div class="muted">Reviewed<?= !empty($item['reviewer_name']) ? ' by ' . e($item['reviewer_name']) : '' ?></div>
                        <?php if ($item['submission_status']==='rejected' && !empty($item['rejection_reason'])): ?><div class="muted">Reason: <?= e($item['rejection_reason']) ?></div><?php endif; ?>
                    <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </section>
</main>
</body>
</html>
