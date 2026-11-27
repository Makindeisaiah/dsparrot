<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$admin = requireAdmin($pdo);
$role = (string) ($admin['role'] ?? '');
$isSuperAdmin = ($role === 'super_admin');
$isEditor = ($role === 'editor');
$canManageAllArticles = in_array($role, ['super_admin', 'admin'], true);
$adminId = (int) ($admin['id'] ?? 0);

if (!$canManageAllArticles && !$isEditor) {
    http_response_code(403);
    exit('Access denied.');
}

if ($adminId < 1) {
    http_response_code(403);
    exit('Access denied.');
}

// Use session flash messages so POST requests cannot be repeated on refresh.
if (!isset($_SESSION['articles_flash']) || !is_array($_SESSION['articles_flash'])) {
    $_SESSION['articles_flash'] = [];
}

$message = (string) ($_SESSION['articles_flash']['message'] ?? '');
$error = (string) ($_SESSION['articles_flash']['error'] ?? '');
unset($_SESSION['articles_flash']);

function articlesRedirect(): void
{
    $query = $_SERVER['QUERY_STRING'] ?? '';
    header('Location: articles.php' . ($query !== '' ? '?' . $query : ''));
    exit;
}

function safeDeleteArticleImage(?string $relativePath, PDO $pdo): void
{
    $relativePath = trim((string) $relativePath);

    if ($relativePath === '') {
        return;
    }

    // Keep images used by either a live article or an approval snapshot.
    $referenceCheck = $pdo->prepare(
        'SELECT
            (SELECT COUNT(*) FROM articles WHERE featured_image = ?)
            +
            (SELECT COUNT(*) FROM article_submissions WHERE featured_image = ?)'
    );
    $referenceCheck->execute([$relativePath, $relativePath]);

    if ((int) $referenceCheck->fetchColumn() > 0) {
        return;
    }

    $uploadRoot = realpath(__DIR__ . '/../uploads/articles');
    if ($uploadRoot === false) {
        return;
    }

    // Only allow a filename directly inside uploads/articles.
    $filename = basename(str_replace('\\', '/', $relativePath));
    if ($filename === '' || $filename !== $relativePath && $relativePath !== 'uploads/articles/' . $filename) {
        // Accept the project's normal relative path, but reject traversal and other folders.
        if ($relativePath !== 'uploads/articles/' . $filename) {
            return;
        }
    }

    $candidate = realpath($uploadRoot . DIRECTORY_SEPARATOR . $filename);
    if (
        $candidate === false ||
        !is_file($candidate) ||
        strpos($candidate, $uploadRoot . DIRECTORY_SEPARATOR) !== 0
    ) {
        return;
    }

    if (!@unlink($candidate)) {
        error_log('DSPARROT: Could not delete unused article image: ' . $candidate);
    }
}

// Handle article actions.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? null;
    $action = $_POST['action'] ?? null;
    $rawArticleId = $_POST['article_id'] ?? null;

    if (!is_string($csrfToken) || !verifyCsrfToken($csrfToken)) {
        $_SESSION['articles_flash'] = [
            'error' => 'Your session security token is invalid. Refresh the page and try again.'
        ];
        articlesRedirect();
    }

    if (!is_string($action) || !in_array(
        $action,
        ['delete', 'toggle_featured', 'toggle_breaking'],
        true
    )) {
        $_SESSION['articles_flash'] = ['error' => 'Invalid article action.'];
        articlesRedirect();
    }

    $articleId = (is_string($rawArticleId) || is_int($rawArticleId))
        ? filter_var($rawArticleId, FILTER_VALIDATE_INT)
        : false;

    if ($articleId === false || $articleId < 1) {
        $_SESSION['articles_flash'] = ['error' => 'Invalid article selected.'];
        articlesRedirect();
    }

    try {
        // Fetch the article and enforce ownership before performing any action.
        $ownershipSql = 'SELECT id, featured_image FROM articles WHERE id = ?';
        $ownershipParams = [$articleId];

        if ($isEditor) {
            $ownershipSql .= ' AND author_id = ?';
            $ownershipParams[] = $adminId;
        }

        $ownershipSql .= ' LIMIT 1';
        $ownershipCheck = $pdo->prepare($ownershipSql);
        $ownershipCheck->execute($ownershipParams);
        $targetArticle = $ownershipCheck->fetch(PDO::FETCH_ASSOC);

        if (!$targetArticle) {
            $_SESSION['articles_flash'] = [
                'error' => 'Article not found or you do not have permission to manage it.'
            ];
            articlesRedirect();
        }

        if ($action === 'delete') {
            $deleteSql = 'DELETE FROM articles WHERE id = ?';
            $deleteParams = [$articleId];

            if ($isEditor) {
                $deleteSql .= ' AND author_id = ?';
                $deleteParams[] = $adminId;
            }

            $deleteStmt = $pdo->prepare($deleteSql);
            $deleteStmt->execute($deleteParams);

            if ($deleteStmt->rowCount() === 1) {
                // Delete the image only after the database deletion succeeds.
                safeDeleteArticleImage($targetArticle['featured_image'] ?? null, $pdo);
                $_SESSION['articles_flash'] = ['message' => 'Article deleted successfully.'];
            } else {
                $_SESSION['articles_flash'] = ['error' => 'The article could not be deleted.'];
            }

            articlesRedirect();
        }

        if (!$isSuperAdmin) {
            $_SESSION['articles_flash'] = [
                'error' => 'Only a Super Admin can change Featured or Breaking News settings.'
            ];
            articlesRedirect();
        }

        // Column names are selected from a strict allowlist, never from user input.
        $column = $action === 'toggle_featured' ? 'is_featured' : 'is_breaking';
        $toggleStmt = $pdo->prepare(
            "UPDATE articles SET {$column} = CASE WHEN {$column} = 1 THEN 0 ELSE 1 END WHERE id = ?"
        );
        $toggleStmt->execute([$articleId]);

        $_SESSION['articles_flash'] = [
            'message' => 'Article settings updated successfully.'
        ];
        articlesRedirect();

    } catch (PDOException $e) {
        error_log('DSPARROT articles action database error: ' . $e->getMessage());
        $_SESSION['articles_flash'] = [
            'error' => 'The article action could not be completed. Please try again.'
        ];
        articlesRedirect();
    } catch (Throwable $e) {
        error_log('DSPARROT articles action error: ' . $e->getMessage());
        $_SESSION['articles_flash'] = [
            'error' => 'Something went wrong while processing the article.'
        ];
        articlesRedirect();
    }
}

// Validate and normalize GET filters.
$rawSearch = $_GET['search'] ?? '';
$search = is_string($rawSearch) ? trim($rawSearch) : '';
$search = mb_substr($search, 0, 150);

$rawStatus = $_GET['status'] ?? '';
$status = is_string($rawStatus) ? $rawStatus : '';
$allowedStatuses = ['draft', 'published', 'scheduled'];
if (!in_array($status, $allowedStatuses, true)) {
    $status = '';
}

$rawCategory = $_GET['category'] ?? '';
$categoryId = null;
if (is_string($rawCategory) || is_int($rawCategory)) {
    $validatedCategory = filter_var($rawCategory, FILTER_VALIDATE_INT);
    if ($validatedCategory !== false && $validatedCategory > 0) {
        $categoryId = (int) $validatedCategory;
    }
}

$rawPage = $_GET['page'] ?? '1';
$page = 1;
if (is_string($rawPage) || is_int($rawPage)) {
    $validatedPage = filter_var($rawPage, FILTER_VALIDATE_INT);
    if ($validatedPage !== false && $validatedPage > 0) {
        $page = min((int) $validatedPage, 1000000);
    }
}

$perPage = 20;
$where = [];
$params = [];

if ($isEditor) {
    $where[] = 'a.author_id = ?';
    $params[] = $adminId;
}

if ($search !== '') {
    $where[] = 'a.title LIKE ?';
    $params[] = '%' . $search . '%';
}

if ($status !== '') {
    $where[] = 'a.status = ?';
    $params[] = $status;
}

if ($categoryId !== null) {
    $where[] = 'a.category_id = ?';
    $params[] = $categoryId;
}

$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

try {
    // Count matching records for pagination.
    $countSql = 'SELECT COUNT(*) FROM articles a' . $whereSql;
    $countStmt = $pdo->prepare($countSql);
    $countStmt->execute($params);
    $totalArticles = (int) $countStmt->fetchColumn();

    $totalPages = max(1, (int) ceil($totalArticles / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    // Fetch only the current page.
    $sql = "
        SELECT
            a.id,
            a.title,
            a.slug,
            a.status,
            a.is_featured,
            a.is_breaking,
            a.views_count,
            a.published_at,
            a.created_at,
            a.author_id,
            c.name AS category_name,
            ad.full_name AS author_name
        FROM articles a
        LEFT JOIN categories c ON c.id = a.category_id
        LEFT JOIN admins ad ON ad.id = a.author_id
        {$whereSql}
        ORDER BY a.created_at DESC, a.id DESC
        LIMIT ? OFFSET ?
    ";

    $stmt = $pdo->prepare($sql);

    // Bind ownership and filter parameters first.
    foreach ($params as $index => $value) {
        $stmt->bindValue($index + 1, $value);
    }

    // Bind pagination parameters after the existing positional parameters.
    $limitPosition = count($params) + 1;
    $offsetPosition = count($params) + 2;

    $stmt->bindValue($limitPosition, $perPage, PDO::PARAM_INT);
    $stmt->bindValue($offsetPosition, $offset, PDO::PARAM_INT);
    $stmt->execute();
    $articles = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $categories = $pdo->query(
        'SELECT id, name FROM categories ORDER BY name ASC'
    )->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    error_log('DSPARROT articles listing database error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load articles right now. Please try again later.');
}

$csrfToken = csrfToken();

// Preserve active filters when moving between pages.
$paginationParams = [];
if ($search !== '') {
    $paginationParams['search'] = $search;
}
if ($categoryId !== null) {
    $paginationParams['category'] = $categoryId;
}
if ($status !== '') {
    $paginationParams['status'] = $status;
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Manage Articles | DSPARROT</title>

<style>
* {
    box-sizing: border-box;
    margin: 0;
    padding: 0;
}

body {
    font-family: Arial, sans-serif;
    background: #f4f6fa;
    color: #1f2937;
}

.main {
    margin-left: 250px;
    padding: 30px;
    min-width: 0;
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

.topbar p {
    color: #64748b;
    font-size: 14px;
    margin-top: 8px;
}

.primary {
    display: inline-block;
    background: #172033;
    color: #fff;
    text-decoration: none;
    padding: 12px 18px;
    border-radius: 7px;
    font-size: 14px;
    font-weight: 600;
    white-space: nowrap;
}

.primary:hover {
    background: #263b60;
}

.panel {
    background: white;
    border-radius: 10px;
    padding: 24px;
    border: 1px solid #edf0f5;
}

.filters {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    margin-bottom: 22px;
}

.filters input,
.filters select {
    padding: 11px;
    border: 1px solid #dce1e9;
    border-radius: 6px;
    min-width: 160px;
    background: white;
    max-width: 100%;
}

.filters button {
    padding: 11px 18px;
    background: #172033;
    color: white;
    border: 0;
    border-radius: 6px;
    cursor: pointer;
}

.filters button:hover {
    background: #263b60;
}

.reset-link {
    display: inline-flex;
    align-items: center;
    padding: 11px;
    color: #667085;
    text-decoration: none;
}

.table-wrap {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 850px;
}

th,
td {
    text-align: left;
    padding: 15px 12px;
    border-bottom: 1px solid #edf0f5;
    font-size: 13px;
    vertical-align: middle;
}

th {
    color: #64748b;
    font-size: 12px;
    text-transform: uppercase;
    letter-spacing: .5px;
}

.article-title {
    font-weight: 700;
    color: #202534;
    max-width: 300px;
    overflow-wrap: anywhere;
}

.muted {
    color: #8993a4;
    margin-top: 5px;
    font-size: 12px;
}

.status {
    display: inline-block;
    padding: 5px 9px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 700;
    text-transform: capitalize;
}

.published {
    background: #e5f8ed;
    color: #16834a;
}

.draft {
    background: #fff3d9;
    color: #a66c00;
}

.scheduled {
    background: #e9efff;
    color: #3158b7;
}

.actions {
    display: flex;
    gap: 7px;
    align-items: center;
    flex-wrap: wrap;
}

.actions a,
.actions button {
    border: 0;
    background: #eef2f7;
    color: #344054;
    padding: 7px 9px;
    border-radius: 5px;
    text-decoration: none;
    font-size: 11px;
    cursor: pointer;
}

.actions .delete {
    background: #fff0f0;
    color: #c03939;
}

.actions form {
    display: inline;
}

.flag {
    font-size: 11px;
    color: #687386;
    margin-top: 5px;
}

.notice {
    padding: 13px 15px;
    border-radius: 7px;
    margin-bottom: 18px;
    font-size: 14px;
}

.success {
    background: #e7f8ed;
    color: #187747;
}

.error {
    background: #fff0f0;
    color: #b42318;
}

.empty {
    text-align: center;
    padding: 45px 15px;
    color: #8993a4;
}

.empty a {
    color: #172033;
    font-weight: 700;
}

.pagination {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    margin-top: 22px;
    color: #64748b;
    font-size: 13px;
}

.pagination-links {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
}

.pagination a,
.pagination span.current {
    display: inline-block;
    padding: 8px 11px;
    border: 1px solid #dce1e9;
    border-radius: 6px;
    color: #344054;
    text-decoration: none;
    background: #fff;
}

.pagination span.current {
    background: #172033;
    border-color: #172033;
    color: #fff;
}

.pagination .disabled {
    opacity: .45;
    pointer-events: none;
}

@media(max-width: 950px) {
    .main {
        padding: 22px;
    }
}

@media(max-width: 650px) {
    .main {
        margin-left: 0;
        padding: 20px 14px;
    }

    .topbar {
        align-items: flex-start;
        flex-direction: column;
    }

    .panel {
        padding: 16px;
    }

    .filters input,
    .filters select {
        width: 100%;
    }

    .filters button,
    .reset-link {
        justify-content: center;
    }

    .pagination {
        align-items: flex-start;
        flex-direction: column;
    }
}
</style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/admin-sidebar.php'; ?>

<main class="main">

    <div class="topbar">

        <div>
            <h1>Articles</h1>
            <p><?= $isEditor ? 'Manage only the articles you created.' : 'Manage news stories and publications across the website.' ?></p>
        </div>

        <a class="primary" href="article-create.php">
            + Create Article
        </a>

    </div>

    <?php if ($message !== ''): ?>
        <div class="notice success" role="status">
            <?= e($message) ?>
        </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="notice error" role="alert">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <section class="panel">

        <form class="filters" method="GET" action="articles.php">

            <input
                type="search"
                name="search"
                placeholder="Search article headline..."
                value="<?= e($search) ?>"
                maxlength="150"
            >

            <select name="category">
                <option value="">All Categories</option>

                <?php foreach ($categories as $category): ?>
                    <option
                        value="<?= (int) $category['id'] ?>"
                        <?= $categoryId === (int) $category['id'] ? 'selected' : '' ?>
                    >
                        <?= e($category['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <select name="status">
                <option value="">All Statuses</option>
                <option value="published" <?= $status === 'published' ? 'selected' : '' ?>>
                    Published
                </option>
                <option value="draft" <?= $status === 'draft' ? 'selected' : '' ?>>
                    Draft
                </option>
                <option value="scheduled" <?= $status === 'scheduled' ? 'selected' : '' ?>>
                    Scheduled
                </option>
            </select>

            <button type="submit">Filter</button>

            <a href="articles.php" class="reset-link">Reset</a>

        </form>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>Article</th>
                        <th>Category</th>
                        <th>Status</th>
                        <th>Views</th>
                        <th>Date</th>
                        <th>Actions</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (!$articles): ?>

                    <tr>
                        <td colspan="6" class="empty">
                            No articles found.
                            <a href="article-create.php">Create your first article</a>.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($articles as $article): ?>

                        <?php
                        $articleStatus = (string) ($article['status'] ?? '');
                        $statusClass = in_array(
                            $articleStatus,
                            ['published', 'draft', 'scheduled'],
                            true
                        ) ? $articleStatus : '';
                        $createdTimestamp = strtotime((string) ($article['created_at'] ?? ''));
                        ?>

                        <tr>

                            <td>
                                <div class="article-title">
                                    <?= e($article['title']) ?>
                                </div>

                                <?php if (!$isEditor): ?>
                                    <div class="muted">
                                        By <?= e($article['author_name'] ?? 'Admin') ?>
                                    </div>
                                <?php endif; ?>

                                <?php if ($isSuperAdmin && ($article['is_featured'] || $article['is_breaking'])): ?>
                                    <div class="flag">
                                        <?= $article['is_featured'] ? '★ Featured' : '' ?>
                                        <?= ($article['is_featured'] && $article['is_breaking']) ? ' · ' : '' ?>
                                        <?= $article['is_breaking'] ? 'Breaking News' : '' ?>
                                    </div>
                                <?php endif; ?>
                            </td>

                            <td>
                                <?= e($article['category_name'] ?? 'Uncategorized') ?>
                            </td>

                            <td>
                                <span class="status <?= e($statusClass) ?>">
                                    <?= e(ucfirst($articleStatus)) ?>
                                </span>
                            </td>

                            <td>
                                <?= number_format((int) $article['views_count']) ?>
                            </td>

                            <td>
                                <?= $createdTimestamp !== false
                                    ? e(date('M d, Y', $createdTimestamp))
                                    : '—' ?>
                            </td>

                            <td>
                                <div class="actions">

                                    <a href="article-edit.php?id=<?= (int) $article['id'] ?>">
                                        Edit
                                    </a>

                                    <?php if ($isSuperAdmin): ?>

                                        <form method="POST" action="articles.php<?= $paginationParams ? '?' . e(http_build_query($paginationParams + ['page' => $page])) : '' ?>">
                                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                            <input type="hidden" name="article_id" value="<?= (int) $article['id'] ?>">
                                            <input type="hidden" name="action" value="toggle_featured">
                                            <button type="submit">
                                                <?= $article['is_featured'] ? 'Unfeature' : 'Feature' ?>
                                            </button>
                                        </form>

                                        <form method="POST" action="articles.php<?= $paginationParams ? '?' . e(http_build_query($paginationParams + ['page' => $page])) : '' ?>">
                                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                            <input type="hidden" name="article_id" value="<?= (int) $article['id'] ?>">
                                            <input type="hidden" name="action" value="toggle_breaking">
                                            <button type="submit">
                                                <?= $article['is_breaking'] ? 'Unmark Breaking' : 'Breaking' ?>
                                            </button>
                                        </form>

                                    <?php endif; ?>

                                    <form
                                        method="POST"
                                        action="articles.php<?= $paginationParams ? '?' . e(http_build_query($paginationParams + ['page' => $page])) : '' ?>"
                                        onsubmit="return confirm('Are you sure you want to permanently delete this article?')"
                                    >
                                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                        <input type="hidden" name="article_id" value="<?= (int) $article['id'] ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <button type="submit" class="delete">Delete</button>
                                    </form>

                                </div>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

        <?php if ($totalArticles > 0): ?>

            <div class="pagination">

                <div>
                    Showing <?= number_format($offset + 1) ?>
                    to <?= number_format(min($offset + count($articles), $totalArticles)) ?>
                    of <?= number_format($totalArticles) ?> articles
                </div>

                <div class="pagination-links">

                    <?php
                    $previousUrl = 'articles.php?' . http_build_query($paginationParams + ['page' => max(1, $page - 1)]);
                    $nextUrl = 'articles.php?' . http_build_query($paginationParams + ['page' => min($totalPages, $page + 1)]);
                    ?>

                    <a class="<?= $page <= 1 ? 'disabled' : '' ?>" href="<?= e($previousUrl) ?>">
                        Previous
                    </a>

                    <span class="current">
                        <?= $page ?> / <?= $totalPages ?>
                    </span>

                    <a class="<?= $page >= $totalPages ? 'disabled' : '' ?>" href="<?= e($nextUrl) ?>">
                        Next
                    </a>

                </div>

            </div>

        <?php endif; ?>

    </section>

</main>

</body>
</html>
