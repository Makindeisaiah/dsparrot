<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

// Category management is restricted to Super Admins.
$admin = requireSuperAdmin($pdo);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

function categoryRedirect(): never
{
    header('Location: categories.php');
    exit;
}

function makeCategorySlug(string $name): string
{
    $slug = strtolower(trim($name));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    return trim($slug, '-');
}

function uniqueCategorySlug(PDO $pdo, string $name, int $excludeId = 0): string
{
    $base = makeCategorySlug($name);
    if ($base === '') {
        $base = 'category';
    }

    $candidate = $base;
    $counter = 2;
    $stmt = $pdo->prepare(
        'SELECT id FROM categories WHERE slug = :slug AND id <> :exclude_id LIMIT 1'
    );

    while (true) {
        $stmt->execute([':slug' => $candidate, ':exclude_id' => $excludeId]);
        if (!$stmt->fetchColumn()) {
            return $candidate;
        }
        $candidate = $base . '-' . $counter;
        $counter++;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !verifyCsrfToken($token)) {
        $_SESSION['category_error'] = 'Your session security token is invalid. Please refresh and try again.';
        categoryRedirect();
    }

    $action = $_POST['action'] ?? null;
    if (!is_string($action)) {
        $_SESSION['category_error'] = 'Invalid request.';
        categoryRedirect();
    }

    try {
        if ($action === 'create' || $action === 'update') {
            $name = $_POST['name'] ?? null;
            $description = $_POST['description'] ?? '';
            if (!is_string($name) || !is_string($description)) {
                throw new InvalidArgumentException('Please provide valid category details.');
            }

            $name = trim($name);
            $description = trim($description);
            if ($name === '' || mb_strlen($name, 'UTF-8') > 100) {
                throw new InvalidArgumentException('Category name is required and must not exceed 100 characters.');
            }
            if (mb_strlen($description, 'UTF-8') > 1000) {
                throw new InvalidArgumentException('Category description must not exceed 1,000 characters.');
            }

            if ($action === 'create') {
                $slug = uniqueCategorySlug($pdo, $name);
                $stmt = $pdo->prepare(
                    'INSERT INTO categories (name, slug, description) VALUES (:name, :slug, :description)'
                );
                $stmt->execute([
                    ':name' => $name,
                    ':slug' => $slug,
                    ':description' => $description !== '' ? $description : null,
                ]);
                $_SESSION['category_message'] = 'Category created successfully.';
            } else {
                $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id === false || $id === null) {
                    throw new InvalidArgumentException('Invalid category selected.');
                }

                $exists = $pdo->prepare('SELECT id FROM categories WHERE id = :id LIMIT 1');
                $exists->execute([':id' => $id]);
                if (!$exists->fetchColumn()) {
                    throw new InvalidArgumentException('The selected category could not be found.');
                }

                $slug = uniqueCategorySlug($pdo, $name, (int) $id);
                $stmt = $pdo->prepare(
                    'UPDATE categories SET name = :name, slug = :slug, description = :description WHERE id = :id'
                );
                $stmt->execute([
                    ':name' => $name,
                    ':slug' => $slug,
                    ':description' => $description !== '' ? $description : null,
                    ':id' => $id,
                ]);
                $_SESSION['category_message'] = 'Category updated successfully.';
            }
        } elseif ($action === 'delete') {
            $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false || $id === null) {
                throw new InvalidArgumentException('Invalid category selected.');
            }

            $exists = $pdo->prepare('SELECT id FROM categories WHERE id = :id LIMIT 1');
            $exists->execute([':id' => $id]);
            if (!$exists->fetchColumn()) {
                throw new InvalidArgumentException('The selected category could not be found.');
            }

            // Articles are not deleted. Their category_id may become NULL if the FK allows it.
            $stmt = $pdo->prepare('DELETE FROM categories WHERE id = :id');
            $stmt->execute([':id' => $id]);
            $_SESSION['category_message'] = 'Category deleted successfully.';
        } else {
            throw new InvalidArgumentException('Unknown category action.');
        }
    } catch (InvalidArgumentException $e) {
        $_SESSION['category_error'] = $e->getMessage();
    } catch (PDOException $e) {
        error_log('DSPARROT category management database error: ' . $e->getMessage());
        $_SESSION['category_error'] = $e->getCode() === '23000'
            ? 'This category could not be changed because it is linked to existing records or conflicts with another category.'
            : 'Something went wrong while processing the category. Please try again.';
    } catch (Throwable $e) {
        error_log('DSPARROT category management error: ' . $e->getMessage());
        $_SESSION['category_error'] = 'Something went wrong while processing the category. Please try again.';
    }

    categoryRedirect();
}

$message = $_SESSION['category_message'] ?? '';
$error = $_SESSION['category_error'] ?? '';
unset($_SESSION['category_message'], $_SESSION['category_error']);

$stmt = $pdo->query(
    'SELECT c.id, c.name, c.slug, c.description, c.created_at, COUNT(a.id) AS article_count
     FROM categories c
     LEFT JOIN articles a ON a.category_id = c.id
     GROUP BY c.id, c.name, c.slug, c.description, c.created_at
     ORDER BY c.created_at DESC, c.id DESC'
);
$categories = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Categories | DSPARROT Admin</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; font-family: Arial, sans-serif; background: #f4f6fa; color: #1f2937; }
        .main { margin-left: 250px; padding: 30px; }
        .topbar { display: flex; justify-content: space-between; align-items: center; gap: 15px; margin-bottom: 30px; }
        h1 { margin: 0; font-size: 25px; }
        .subtitle { color: #64748b; font-size: 14px; margin-top: 8px; }
        .panel { background: #fff; border: 1px solid #edf0f5; border-radius: 10px; padding: 25px; margin-bottom: 25px; }
        .panel h2 { margin: 0 0 20px; font-size: 18px; }
        label { display: block; font-size: 13px; font-weight: bold; margin-bottom: 8px; }
        input, textarea { width: 100%; padding: 12px; border: 1px solid #ddd; border-radius: 7px; font-size: 14px; margin-bottom: 18px; font-family: inherit; }
        textarea { min-height: 85px; resize: vertical; }
        input:focus, textarea:focus { outline: none; border-color: #2563eb; }
        button { border: 0; cursor: pointer; border-radius: 6px; padding: 11px 16px; font-size: 13px; font-weight: bold; }
        .primary { background: #172033; color: #fff; }
        .primary:hover { background: #263b60; }
        .edit { background: #dbeafe; color: #1d4ed8; }
        .delete { background: #fee2e2; color: #b91c1c; }
        .message { padding: 13px; border-radius: 7px; margin-bottom: 18px; font-size: 14px; }
        .success-message { background: #dcfce7; color: #166534; }
        .error-message { background: #fee2e2; color: #991b1b; }
        .table-wrapper { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; min-width: 650px; }
        th, td { padding: 15px 12px; text-align: left; border-bottom: 1px solid #edf0f5; font-size: 13px; }
        th { color: #64748b; }
        .slug { color: #64748b; font-size: 12px; }
        .actions { display: flex; gap: 7px; align-items: center; }
        .actions form { margin: 0; }
        .edit-form { min-width: 200px; }
        #editPanel[hidden] { display: none; }
        @media (max-width: 700px) {
            .main { margin-left: 0; padding: 20px 14px; }
            .topbar { align-items: flex-start; }
            h1 { font-size: 22px; }
            .panel { padding: 18px; }
        }
    </style>
</head>
<body>
<?php require_once __DIR__ . '/../includes/admin-sidebar.php'; ?>
<main class="main">
    <div class="topbar">
        <div>
            <h1>News Categories</h1>
            <div class="subtitle">Organize your news articles into categories.</div>
        </div>
    </div>

    <?php if ($message !== ''): ?><div class="message success-message" role="status"><?= e($message) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="message error-message" role="alert"><?= e($error) ?></div><?php endif; ?>

    <section class="panel">
        <h2>Add New Category</h2>
        <form method="POST" action="categories.php">
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
            <input type="hidden" name="action" value="create">
            <label for="categoryName">Category Name</label>
            <input id="categoryName" type="text" name="name" placeholder="e.g. Politics" maxlength="100" required>
            <label for="categoryDescription">Description (Optional)</label>
            <textarea id="categoryDescription" name="description" maxlength="1000" placeholder="Enter a short category description..."></textarea>
            <button type="submit" class="primary">Add Category</button>
        </form>
    </section>

    <section class="panel">
        <h2>All Categories (<?= count($categories) ?>)</h2>
        <div class="table-wrapper">
            <table>
                <thead><tr><th>Category</th><th>URL Slug</th><th>Articles</th><th>Created</th><th>Actions</th></tr></thead>
                <tbody>
                <?php if ($categories): ?>
                    <?php foreach ($categories as $category): ?>
                        <tr>
                            <td><strong><?= e($category['name']) ?></strong></td>
                            <td class="slug"><?= e($category['slug']) ?></td>
                            <td><?= (int) $category['article_count'] ?></td>
                            <td><?= !empty($category['created_at']) ? e(date('d M Y', strtotime((string) $category['created_at']))) : '—' ?></td>
                            <td>
                                <div class="actions">
                                    <button type="button" class="edit" data-id="<?= (int) $category['id'] ?>" data-name="<?= e($category['name']) ?>" data-description="<?= e($category['description'] ?? '') ?>" onclick="editCategory(this)">Edit</button>
                                    <form method="POST" action="categories.php" onsubmit="return confirm('Are you sure you want to delete this category?');">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int) $category['id'] ?>">
                                        <button type="submit" class="delete">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="5">No categories created yet.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel" id="editPanel" hidden>
        <h2>Edit Category</h2>
        <form method="POST" action="categories.php" class="edit-form">
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="id" id="editId">
            <label for="editName">Category Name</label>
            <input type="text" name="name" id="editName" maxlength="100" required>
            <label for="editDescription">Description</label>
            <textarea name="description" id="editDescription" maxlength="1000"></textarea>
            <button type="submit" class="primary">Save Changes</button>
            <button type="button" class="delete" onclick="document.getElementById('editPanel').hidden = true">Cancel</button>
        </form>
    </section>
</main>
<script>
function editCategory(button) {
    const panel = document.getElementById('editPanel');
    document.getElementById('editId').value = button.dataset.id || '';
    document.getElementById('editName').value = button.dataset.name || '';
    document.getElementById('editDescription').value = button.dataset.description || '';
    panel.hidden = false;
    panel.scrollIntoView({ behavior: 'smooth', block: 'center' });
}
</script>
</body>
</html>
