<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/content-sanitizer.php';
require_once __DIR__ . '/../includes/image-optimizer.php';

$admin = requireAdmin($pdo);
$role = (string) ($admin['role'] ?? 'admin');
$isSuperAdmin = $role === 'super_admin';
$isEditor = $role === 'editor';
$adminId = (int) ($admin['id'] ?? 0);

$error = '';
$success = isset($_GET['success']) && $_GET['success'] === '1';
class ArticleEditValidationException extends RuntimeException {}

function editPostString(string $key, string $default = ''): string
{
    return isset($_POST[$key]) && is_string($_POST[$key]) ? trim($_POST[$key]) : $default;
}
function editArticleSlug($value): string
{
    $value = trim((string) $value);
    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if ($converted !== false) $value = $converted;
    }
    $value = strtolower($value);
    $value = trim((string) preg_replace('/[^a-z0-9]+/', '-', $value), '-');
    return $value !== '' ? $value : 'news-article';
}
function uniqueEditArticleSlug(PDO $pdo, string $slug, int $articleId): string
{
    $original = $slug;
    for ($counter = 1; $counter <= 1000; $counter++) {
        $check = $pdo->prepare('SELECT id FROM articles WHERE slug = ? AND id <> ? LIMIT 1');
        $check->execute([$slug, $articleId]);
        if (!$check->fetchColumn()) return $slug;
        $slug = $original . '-' . $counter;
    }
    throw new ArticleEditValidationException('A unique article URL could not be generated.');
}
function formatScheduledDate($date): string
{
    if (!$date) return '';
    $timestamp = strtotime((string) $date);
    return $timestamp === false ? '' : date('Y-m-d\\TH:i', $timestamp);
}
function cleanupUnusedEditorImage(?string $relativePath, PDO $pdo): void
{
    $relativePath = trim((string) $relativePath);
    if ($relativePath === '') return;
    $check = $pdo->prepare('SELECT COUNT(*) FROM articles WHERE featured_image = ?');
    $check->execute([$relativePath]);
    $articleRefs = (int) $check->fetchColumn();
    $check = $pdo->prepare('SELECT COUNT(*) FROM article_submissions WHERE featured_image = ?');
    $check->execute([$relativePath]);
    if ($articleRefs > 0 || (int) $check->fetchColumn() > 0) return;
    $root = realpath(__DIR__ . '/../uploads/articles');
    if (!$root) return;
    $filename = basename(str_replace('\\', '/', $relativePath));
    if ($relativePath !== $filename && $relativePath !== 'uploads/articles/' . $filename) return;
    $path = realpath($root . DIRECTORY_SEPARATOR . $filename);
    if ($path && is_file($path) && strpos($path, $root . DIRECTORY_SEPARATOR) === 0) @unlink($path);
}

$articleId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$articleId || $articleId < 1) { header('Location: articles.php'); exit; }

// Admins and Super Admins can edit all articles. Editors can access only their own.
$articleSql = 'SELECT * FROM articles WHERE id = ?';
$articleParams = [(int) $articleId];
if ($isEditor) { $articleSql .= ' AND author_id = ?'; $articleParams[] = $adminId; }
$articleSql .= ' LIMIT 1';
$stmt = $pdo->prepare($articleSql);
$stmt->execute($articleParams);
$article = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$article) { http_response_code(403); exit('Article not found or you do not have permission to edit it.'); }

$isRevision = $isEditor && in_array($article['status'], ['published', 'scheduled'], true);
$editorSubmission = null;
$editorSubmissionStatus = '';
$editorRejectionReason = '';
if ($isEditor) {
    $latest = $pdo->prepare('SELECT * FROM article_submissions WHERE article_id = ? AND author_id = ? ORDER BY id DESC LIMIT 1');
    $latest->execute([(int) $articleId, $adminId]);
    $editorSubmission = $latest->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($editorSubmission) {
        $editorSubmissionStatus = (string) $editorSubmission['submission_status'];
        $editorRejectionReason = (string) ($editorSubmission['rejection_reason'] ?? '');
        // An existing draft or rejected revision is the working copy; never load a pending snapshot for editing.
        if (in_array($editorSubmissionStatus, ['draft', 'rejected'], true)) {
            foreach (['title','slug','excerpt','content','featured_image','image_alt','meta_title','meta_description','category_id'] as $field) {
                $article[$field] = $editorSubmission[$field] ?? ($field === 'content' ? '' : null);
            }
        }
    }
}

$categories = $pdo->query('SELECT id, name FROM categories ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
$title = (string) ($article['title'] ?? '');
$slug = (string) ($article['slug'] ?? '');
$excerpt = (string) ($article['excerpt'] ?? '');
$content = sanitizeArticleHtml($article['content'] ?? '');
$imageAlt = (string) ($article['image_alt'] ?? '');
$featuredImage = (string) ($article['featured_image'] ?? '');
$metaTitle = (string) ($article['meta_title'] ?? '');
$metaDescription = (string) ($article['meta_description'] ?? '');
$categoryId = $article['category_id'] ?? '';
$status = (string) ($article['status'] ?? 'draft');
$scheduledAt = formatScheduledDate($article['scheduled_at'] ?? null);
$isFeatured = (bool) ($article['is_featured'] ?? false);
$isBreaking = (bool) ($article['is_breaking'] ?? false);

if ($isEditor && $editorSubmissionStatus === 'pending') {
    $error = 'Your submission is awaiting review. You cannot edit it until an Admin or Super Admin has reviewed it.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $uploadedImage = null;
    try {
        $csrf = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
        if (!verifyCsrfToken($csrf)) throw new ArticleEditValidationException('Your session or security token has expired. Refresh and try again.');
        if ($isEditor && $editorSubmissionStatus === 'pending') throw new ArticleEditValidationException('This submission is awaiting review and cannot be changed.');

        $title = editPostString('title');
        $slugInput = editPostString('slug');
        $excerpt = editPostString('excerpt');
        $imageAlt = editPostString('image_alt');
        $metaTitle = editPostString('meta_title');
        $metaDescription = editPostString('meta_description');
        $categoryInput = editPostString('category_id');
        $rawContent = isset($_POST['content']) && is_string($_POST['content']) ? $_POST['content'] : '';
        if ($title === '') throw new ArticleEditValidationException('Article headline is required.');
        if (mb_strlen($title, 'UTF-8') > 255) throw new ArticleEditValidationException('Headline cannot exceed 255 characters.');
        if (trim($rawContent) === '') throw new ArticleEditValidationException('Article content is required.');
        $content = sanitizeArticleHtml($rawContent);
        if (trim(strip_tags($content)) === '') throw new ArticleEditValidationException('Please enter valid article content.');
        if (strlen($excerpt) > 2000) throw new ArticleEditValidationException('The article excerpt is too long.');
        if (strlen($imageAlt) > 255) throw new ArticleEditValidationException('Image alternative text cannot exceed 255 characters.');
        if (strlen($metaTitle) > 255) throw new ArticleEditValidationException('SEO title cannot exceed 255 characters.');
        if (strlen($metaDescription) > 500) throw new ArticleEditValidationException('Meta description cannot exceed 500 characters.');

        $categoryId = null;
        if ($categoryInput !== '') {
            if (!ctype_digit($categoryInput) || (int) $categoryInput < 1) throw new ArticleEditValidationException('Invalid category selected.');
            $cat = $pdo->prepare('SELECT id FROM categories WHERE id = ? LIMIT 1');
            $cat->execute([(int) $categoryInput]);
            if (!$cat->fetchColumn()) throw new ArticleEditValidationException('The selected category does not exist.');
            $categoryId = (int) $categoryInput;
        }

        $slug = uniqueEditArticleSlug($pdo, editArticleSlug($slugInput !== '' ? $slugInput : $title), (int) $articleId);
        $newFeaturedImage = $featuredImage ?: null;
        if (isset($_FILES['featured_image']) && is_array($_FILES['featured_image']) && ($_FILES['featured_image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if (($_FILES['featured_image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new ArticleEditValidationException('The image upload failed. Please choose another image.');
            $newFeaturedImage = optimizeArticleImage($_FILES['featured_image']);
            $uploadedImage = __DIR__ . '/../' . $newFeaturedImage;
        }

        if ($isEditor) {
            $editorAction = editPostString('editor_action');
            if (!in_array($editorAction, ['save_draft', 'submit_approval'], true)) throw new ArticleEditValidationException('Choose Save Draft or Submit for Approval.');
            $submissionType = $isRevision ? 'revision' : 'new';
            $pdo->beginTransaction();

            // Lock/check the latest submission to avoid changing a record already under review.
            $latestStmt = $pdo->prepare('SELECT * FROM article_submissions WHERE article_id = ? AND author_id = ? ORDER BY id DESC LIMIT 1 FOR UPDATE');
            $latestStmt->execute([(int) $articleId, $adminId]);
            $latestRow = $latestStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($latestRow && $latestRow['submission_status'] === 'pending') throw new ArticleEditValidationException('This submission is already awaiting review.');

            $previousSubmissionId = null;
            $submissionId = null;
            if ($latestRow && $latestRow['submission_status'] === 'draft') {
                $submissionId = (int) $latestRow['id'];
                $previousSubmissionId = $latestRow['previous_submission_id'] ? (int) $latestRow['previous_submission_id'] : null;
            } elseif ($latestRow) {
                // Keep the full review chain, including previously approved or rejected versions.
                $previousSubmissionId = (int) $latestRow['id'];
            }

            $newStatus = $editorAction === 'submit_approval' ? 'pending' : 'draft';
            $values = [
                ':article_id' => (int) $articleId,
                ':author_id' => $adminId,
                ':previous_submission_id' => $previousSubmissionId,
                ':submission_type' => $submissionType,
                ':category_id' => $categoryId,
                ':title' => $title,
                ':slug' => $slug,
                ':excerpt' => $excerpt,
                ':content' => $content,
                ':featured_image' => $newFeaturedImage,
                ':image_alt' => $imageAlt,
                ':meta_title' => $metaTitle,
                ':meta_description' => $metaDescription,
                ':submission_status' => $newStatus
            ];
            if ($submissionId) {
                $values[':id'] = $submissionId;
                $save = $pdo->prepare('UPDATE article_submissions SET category_id=:category_id,title=:title,slug=:slug,excerpt=:excerpt,content=:content,featured_image=:featured_image,image_alt=:image_alt,meta_title=:meta_title,meta_description=:meta_description,submission_status=:submission_status,submitted_at=NOW(), rejection_reason=NULL, reviewer_id=NULL, reviewed_at=NULL, updated_at=CURRENT_TIMESTAMP WHERE id=:id AND author_id=:author_id AND submission_status=\'draft\'');
                $save->execute($values);
            } else {
                $save = $pdo->prepare('INSERT INTO article_submissions (article_id,author_id,previous_submission_id,submission_type,category_id,title,slug,excerpt,content,featured_image,image_alt,meta_title,meta_description,submission_status,submitted_at) VALUES (:article_id,:author_id,:previous_submission_id,:submission_type,:category_id,:title,:slug,:excerpt,:content,:featured_image,:image_alt,:meta_title,:meta_description,:submission_status,NOW())');
                $save->execute($values);
            }
            $pdo->commit();
            if ($uploadedImage && $featuredImage && $featuredImage !== $newFeaturedImage) cleanupUnusedEditorImage($featuredImage, $pdo);
            header('Location: article-edit.php?id=' . (int) $articleId . ($newStatus === 'pending' ? '&submitted=1' : '&saved=1'));
            exit;
        }

        // Admin/Super Admin may update the canonical article and publication state directly.
        $status = editPostString('status', 'draft');
        if (!in_array($status, ['draft','published','scheduled'], true)) throw new ArticleEditValidationException('Invalid publication status.');
        $scheduledAt = editPostString('scheduled_at');
        $scheduledDate = null;
        if ($status === 'scheduled') {
            $date = DateTime::createFromFormat('!Y-m-d\\TH:i', $scheduledAt);
            $dateErrors = DateTime::getLastErrors();
            if (!$date || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0)) || $date->format('Y-m-d\\TH:i') !== $scheduledAt || $date->getTimestamp() <= time()) throw new ArticleEditValidationException('Please select a valid future scheduled publication date and time.');
            $scheduledDate = $date->format('Y-m-d H:i:s');
        }
        $isFeatured = $isSuperAdmin ? isset($_POST['is_featured']) : (bool) $article['is_featured'];
        $isBreaking = $isSuperAdmin ? isset($_POST['is_breaking']) : (bool) $article['is_breaking'];
        $publishedAt = $status === 'published' ? ($article['published_at'] ?: date('Y-m-d H:i:s')) : null;
        $update = $pdo->prepare('UPDATE articles SET category_id=:category_id,title=:title,slug=:slug,excerpt=:excerpt,content=:content,featured_image=:featured_image,image_alt=:image_alt,status=:status,is_featured=:is_featured,is_breaking=:is_breaking,published_at=:published_at,scheduled_at=:scheduled_at,meta_title=:meta_title,meta_description=:meta_description,updated_at=NOW() WHERE id=:id');
        $update->execute([':category_id'=>$categoryId,':title'=>$title,':slug'=>$slug,':excerpt'=>$excerpt,':content'=>$content,':featured_image'=>$newFeaturedImage,':image_alt'=>$imageAlt,':status'=>$status,':is_featured'=>$isFeatured?1:0,':is_breaking'=>$isBreaking?1:0,':published_at'=>$publishedAt,':scheduled_at'=>$scheduledDate,':meta_title'=>$metaTitle,':meta_description'=>$metaDescription,':id'=>(int)$articleId]);
        if ($uploadedImage && $featuredImage && $featuredImage !== $newFeaturedImage) cleanupUnusedEditorImage($featuredImage, $pdo);
        header('Location: article-edit.php?id=' . (int) $articleId . '&success=1');
        exit;
    } catch (ArticleEditValidationException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e->getMessage();
        if ($uploadedImage && is_file($uploadedImage)) @unlink($uploadedImage);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Article editing failure for article ' . (int)$articleId . ': ' . $e->getMessage());
        $error = 'We could not save your article due to a server error. Please try again.';
        if ($uploadedImage && is_file($uploadedImage)) @unlink($uploadedImage);
    }
}

if (isset($_GET['submitted'])) $success = true;
if (isset($_GET['saved'])) $success = true;
if (isset($_GET['submitted'])) $successMessage = 'Your article has been submitted for approval.';
elseif (isset($_GET['saved'])) $successMessage = 'Your draft has been saved.';
else $successMessage = 'Article updated successfully.';

$imageUrl = $featuredImage ? '../' . ltrim($featuredImage, '/\\') : null;
$csrfToken = csrfToken();
?>
<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Edit Article | DSPARROT</title>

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
    gap: 15px;
    margin-bottom: 28px;
}

.topbar h1 {
    font-size: 25px;
}

.topbar p {
    color: #64748b;
    font-size: 14px;
    margin-top: 8px;
}

.panel {
    background: white;
    padding: 25px;
    border-radius: 10px;
    border: 1px solid #edf0f5;
    margin-bottom: 22px;
}

.panel h2 {
    font-size: 17px;
    margin-bottom: 22px;
}

.form-group {
    margin-bottom: 20px;
}

.form-group label {
    display: block;
    font-size: 13px;
    font-weight: 700;
    margin-bottom: 9px;
}

.form-group input,
.form-group textarea,
.form-group select {
    width: 100%;
    padding: 12px;
    border: 1px solid #dce1e9;
    border-radius: 6px;
    font-family: Arial, sans-serif;
    font-size: 14px;
    outline: none;
}

.form-group input:focus,
.form-group textarea:focus,
.form-group select:focus {
    border-color: #263b60;
}

.form-group textarea {
    min-height: 130px;
    resize: vertical;
    line-height: 1.7;
}

.form-group small {
    display: block;
    color: #8993a4;
    font-size: 12px;
    margin-top: 7px;
}


/* Rich text toolbar */

.editor-toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 7px;
    padding: 12px;
    background: #f4f6fa;
    border: 1px solid #dce1e9;
    border-bottom: 0;
    border-radius: 6px 6px 0 0;
}

.editor-toolbar button,
.editor-toolbar select {
    background: white;
    border: 1px solid #dce1e9;
    border-radius: 5px;
    padding: 8px 11px;
    cursor: pointer;
    font-size: 13px;
    width: auto;
}

.editor-toolbar button:hover {
    background: #e8edf5;
}

.content-editor {
    width: 100%;
    min-height: 400px;
    padding: 20px;
    border: 1px solid #dce1e9;
    border-radius: 0 0 6px 6px;
    outline: none;
    font-size: 15px;
    line-height: 1.8;
    background: white;
    overflow-y: auto;
}

.content-editor:focus {
    border-color: #263b60;
}

.content-editor h2 {
    font-size: 25px;
    margin: 20px 0 10px;
}

.content-editor h3 {
    font-size: 21px;
    margin: 18px 0 9px;
}

.content-editor h4 {
    font-size: 18px;
    margin: 15px 0 8px;
}

.content-editor blockquote {
    border-left: 4px solid #263b60;
    padding: 12px 18px;
    margin: 15px 0;
    background: #f4f6fa;
}

.content-editor ul,
.content-editor ol {
    padding-left: 30px;
    margin: 12px 0;
}

.content-editor a {
    color: #2459a6;
    text-decoration: underline;
}


/* Image preview */

.image-preview {
    margin-top: 12px;
}

.image-preview img {
    display: block;
    width: 100%;
    max-width: 320px;
    max-height: 220px;
    object-fit: cover;
    border-radius: 8px;
    border: 1px solid #edf0f5;
}


/* Checkboxes */

.check-options {
    display: flex;
    gap: 25px;
    flex-wrap: wrap;
    margin-top: 10px;
}

.check-options label {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 13px;
    cursor: pointer;
}

.check-options input {
    width: auto;
}


/* Buttons */

.actions {
    display: flex;
    gap: 12px;
    flex-wrap: wrap;
}

.btn {
    padding: 13px 22px;
    border: none;
    border-radius: 6px;
    font-weight: 700;
    font-size: 13px;
    cursor: pointer;
    text-decoration: none;
}

.btn-primary {
    background: #172033;
    color: white;
}

.btn-primary:hover {
    background: #263b60;
}

.btn-secondary {
    background: #eef2f7;
    color: #344054;
}


/* Notifications */

.notice {
    padding: 14px;
    border-radius: 7px;
    margin-bottom: 20px;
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


/* Mobile */

@media(max-width: 650px) {

    .main {
        margin-left: 0;
        padding: 20px 14px;
    }

    .panel {
        padding: 18px;
    }

    .topbar {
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

            <h1>Edit News Article</h1>

            <p>
                Update your news story and publication details.
            </p>

        </div>

        <a href="articles.php" class="btn btn-secondary">
            Back to Articles
        </a>

    </div>


    <?php if ($success): ?>

        <div class="notice success">
            <?= e($successMessage) ?>
        </div>

    <?php endif; ?>


    <?php if ($error): ?>

        <div class="notice error">
            <?= e($error) ?>
        </div>

    <?php endif; ?>


    <!-- IMPORTANT: This form has its own unique ID. -->

    <form
        id="articleForm"
        method="POST"
        enctype="multipart/form-data"
    >

        <input
            type="hidden"
            name="csrf_token"
            value="<?= e($csrfToken) ?>"
        >


        <!-- ARTICLE INFORMATION -->

        <section class="panel">

            <h2>Article Information</h2>

            <div class="form-group">

                <label>News Headline *</label>

                <input
                    type="text"
                    name="title"
                    value="<?= e($title) ?>"
                    maxlength="255"
                    required
                >

            </div>


            <div class="form-group">

                <label>URL Slug</label>

                <input
                    type="text"
                    name="slug"
                    value="<?= e($slug) ?>"
                    placeholder="Article URL slug"
                >

                <small>
                    The slug is automatically made unique.
                </small>

            </div>


            <div class="form-group">

                <label>Short Excerpt</label>

                <textarea
                    name="excerpt"
                    placeholder="Write a short summary..."
                ><?= e($excerpt) ?></textarea>

            </div>


            <div class="form-group">

                <label>Article Content *</label>

                <div class="editor-toolbar">

                    <button type="button" data-command="bold">
                        <b>B</b>
                    </button>

                    <button type="button" data-command="italic">
                        <i>I</i>
                    </button>

                    <button type="button" data-command="underline">
                        <u>U</u>
                    </button>

                    <select id="formatBlock">

                        <option value="p">Paragraph</option>
                        <option value="h2">Heading 2</option>
                        <option value="h3">Heading 3</option>
                        <option value="h4">Heading 4</option>
                        <option value="blockquote">Quote</option>

                    </select>

                    <button type="button" data-command="insertUnorderedList">
                        • List
                    </button>

                    <button type="button" data-command="insertOrderedList">
                        1. List
                    </button>

                    <button type="button" id="insertLink">
                        Insert Link
                    </button>

                    <button type="button" data-command="undo">
                        Undo
                    </button>

                    <button type="button" data-command="redo">
                        Redo
                    </button>

                </div>


                <div
                    id="articleEditor"
                    class="content-editor"
                    contenteditable="true"
                    role="textbox"
                    aria-multiline="true"
                ><?= $content ?></div>


                <!-- No required attribute here.
                     JavaScript copies editor content before submission. -->

                <textarea
                    name="content"
                    id="articleContent"
                    hidden
                ></textarea>


                <small>
                    Update your article using the formatting toolbar.
                </small>

            </div>

        </section>


        <!-- CATEGORY AND IMAGE -->

        <section class="panel">

            <h2>Category and Featured Image</h2>

            <div class="form-group">

                <label>News Category</label>

                <select name="category_id">

                    <option value="">Select a category</option>

                    <?php foreach ($categories as $category): ?>

                        <option
                            value="<?= (int)$category['id'] ?>"
                            <?= (string)$categoryId === (string)$category['id'] ? 'selected' : '' ?>
                        >
                            <?= e($category['name']) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>


            <div class="form-group">

                <label>Current Featured Image</label>

                <?php if ($imageUrl): ?>

                    <div class="image-preview">

                        <img
                            src="<?= e($imageUrl) ?>"
                            alt="<?= e($imageAlt) ?>"
                        >

                    </div>

                <?php else: ?>

                    <small>
                        No featured image has been uploaded.
                    </small>

                <?php endif; ?>

            </div>


            <div class="form-group">

                <label>Replace Featured Image</label>

                <input
                    type="file"
                    name="featured_image"
                    accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                >

                <small>
                    Leave empty to keep the current image.
                    JPG, PNG or WEBP. Maximum 5MB.
                </small>

            </div>


            <div class="form-group">

                <label>Image Alternative Text</label>

                <input
                    type="text"
                    name="image_alt"
                    value="<?= e($imageAlt) ?>"
                    placeholder="Describe the featured image"
                >

            </div>

        </section>


        <!-- PUBLICATION SETTINGS -->

        <section class="panel">
            <h2>Publication Workflow</h2>

            <?php if ($isEditor): ?>
                <p style="color:#64748b;font-size:14px;line-height:1.7;">
                    Editors cannot publish articles directly. Save your work as a draft, then submit it to an Admin or Super Admin for review.
                    <?php if ($isRevision): ?>
                        The published version remains unchanged until your revision is approved.
                    <?php endif; ?>
                </p>
                <?php if ($editorSubmissionStatus === 'pending'): ?>
                    <div class="notice" style="margin-top:15px;background:#e9efff;color:#3158b7;">
                        This article already has a submission awaiting review. You cannot change it until it has been reviewed.
                    </div>
                <?php elseif ($editorSubmissionStatus === 'rejected'): ?>
                    <div class="notice" style="margin-top:15px;background:#fff0f0;color:#b42318;">
                        Your previous submission was rejected. You can revise it and submit it again.
                        <?php if ($editorRejectionReason !== ''): ?>
                            <p style="margin-top:8px;"><strong>Reason:</strong> <?= e($editorRejectionReason) ?></p>
                        <?php endif; ?>
                    </div>
                <?php elseif ($editorSubmissionStatus === 'draft'): ?>
                    <div class="notice" style="margin-top:15px;background:#fff3d9;color:#8a6100;">
                        You have an unsent draft revision. Save your changes or submit it for approval when ready.
                    </div>
                <?php endif; ?>
            <?php else: ?>
                <div class="form-group">
                    <label>Publication Status</label>
                    <select name="status" id="status">
                        <option value="draft" <?= $status === 'draft' ? 'selected' : '' ?>>Save as Draft</option>
                        <option value="published" <?= $status === 'published' ? 'selected' : '' ?>>Published</option>
                        <option value="scheduled" <?= $status === 'scheduled' ? 'selected' : '' ?>>Scheduled</option>
                    </select>
                </div>
                <div class="form-group" id="schedule-field" style="<?= $status === 'scheduled' ? '' : 'display:none;' ?>">
                    <label>Scheduled Publication Date and Time</label>
                    <input type="datetime-local" name="scheduled_at" value="<?= e($scheduledAt) ?>">
                </div>
                <?php if ($isSuperAdmin): ?>
                    <div class="check-options">
                        <label><input type="checkbox" name="is_featured" value="1" <?= $isFeatured ? 'checked' : '' ?>> Featured Article</label>
                        <label><input type="checkbox" name="is_breaking" value="1" <?= $isBreaking ? 'checked' : '' ?>> Breaking News</label>
                    </div>
                <?php else: ?>
                    <small>Featured and Breaking News settings are managed by the Super Admin.</small>
                <?php endif; ?>
            <?php endif; ?>
        </section>


        <!-- SEO SETTINGS -->

        <section class="panel">

            <h2>SEO Settings</h2>

            <div class="form-group">

                <label>SEO Title</label>

                <input
                    type="text"
                    name="meta_title"
                    value="<?= e($metaTitle) ?>"
                    maxlength="255"
                    placeholder="SEO title for search engines"
                >

            </div>


            <div class="form-group">

                <label>Meta Description</label>

                <textarea
                    name="meta_description"
                    placeholder="Write a description for search engines..."
                ><?= e($metaDescription) ?></textarea>

            </div>

        </section>


        <!-- SUBMIT BUTTON -->
        <div class="actions">
            <?php if ($isEditor): ?>
                <button type="submit" name="editor_action" value="save_draft" class="btn btn-secondary" <?= $editorSubmissionStatus === 'pending' ? 'disabled' : '' ?>>
                    Save Draft
                </button>
                <button type="submit" name="editor_action" value="submit_approval" class="btn btn-primary" <?= $editorSubmissionStatus === 'pending' ? 'disabled' : '' ?>>
                    Submit for Approval
                </button>
            <?php else: ?>
                <button type="submit" class="btn btn-primary" id="updateArticleButton">Update Article</button>
            <?php endif; ?>
            <a href="articles.php" class="btn btn-secondary">Cancel</a>
        </div>

    </form>

</main>


<script>

// Publication status.
const statusSelect = document.getElementById('status');
const scheduleField = document.getElementById('schedule-field');

if (statusSelect && scheduleField) {
    statusSelect.addEventListener('change', function () {
        scheduleField.style.display = this.value === 'scheduled' ? 'block' : 'none';
    });
}


// Rich-text editor.
const editor = document.getElementById('articleEditor');

const contentField = document.getElementById('articleContent');


// IMPORTANT:
// Select the article form by its unique ID.
// Do not use querySelector('form[method="POST"]').
// The shared sidebar also contains a POST form for logout.

const articleForm = document.getElementById('articleForm');


// Formatting buttons.
document.querySelectorAll('.editor-toolbar [data-command]')
    .forEach(button => {

        button.addEventListener('click', function () {

            editor.focus();

            document.execCommand(
                this.dataset.command,
                false,
                null
            );

        });

    });


// Heading formatting.
document.getElementById('formatBlock')
    .addEventListener('change', function () {

        editor.focus();

        document.execCommand(
            'formatBlock',
            false,
            this.value
        );

    });


// Insert hyperlink.
document.getElementById('insertLink')
    .addEventListener('click', function () {

        editor.focus();

        const url = prompt('Enter the link URL:');

        if (url) {

            document.execCommand(
                'createLink',
                false,
                url
            );

        }

    });


// Handle actual article form submission.
articleForm.addEventListener('submit', function (event) {

    const articleText = editor.innerText.trim();

    // Check article content.
    if (!articleText) {

        event.preventDefault();

        alert('Please enter article content.');

        editor.focus();

        return;
    }

    // Copy formatted HTML into hidden textarea.
    contentField.value = editor.innerHTML.trim();

});

</script>

</body>
</html>
