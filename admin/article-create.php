<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/content-sanitizer.php';
require_once __DIR__ . '/../includes/image-optimizer.php';

$admin = requireAdmin($pdo);

$adminRole = (string) ($admin['role'] ?? 'admin');
$isSuperAdmin = $adminRole === 'super_admin';
$isEditor = $adminRole === 'editor';

$error = '';
$success = isset($_GET['success']);

$title = '';
$slug = '';
$excerpt = '';
$content = '';
$imageAlt = '';
$metaTitle = '';
$metaDescription = '';
$categoryId = '';
$status = 'draft';
$scheduledAt = '';

$isFeatured = false;
$isBreaking = false;


// Generate a clean URL slug.
function createArticleSlug($value)
{
    $value = trim($value);

    if (function_exists('iconv')) {

        $converted = iconv(
            'UTF-8',
            'ASCII//TRANSLIT//IGNORE',
            $value
        );

        if ($converted !== false) {
            $value = $converted;
        }
    }

    $value = strtolower($value);
    $value = preg_replace('/[^a-z0-9]+/', '-', $value);
    $value = trim($value, '-');

    return $value ?: 'news-article';
}


// Generate a unique slug.
function getUniqueArticleSlug($pdo, $slug)
{
    $original = $slug;
    $counter = 1;

    while (true) {

        $stmt = $pdo->prepare(
            "SELECT id FROM articles WHERE slug = ? LIMIT 1"
        );

        $stmt->execute([$slug]);

        if (!$stmt->fetch()) {
            return $slug;
        }

        $slug = $original . '-' . $counter;
        $counter++;
    }
}


// Load categories.
$categories = $pdo->query(
    "SELECT id, name FROM categories ORDER BY name ASC"
)->fetchAll();


// Process article submission.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $title = trim($_POST['title'] ?? '');
    $slugInput = trim($_POST['slug'] ?? '');
    $excerpt = trim($_POST['excerpt'] ?? '');

    $content = $_POST['content'] ?? '';
    $imageAlt = trim($_POST['image_alt'] ?? '');
    $metaTitle = trim($_POST['meta_title'] ?? '');
    $metaDescription = trim($_POST['meta_description'] ?? '');

    $categoryId = $_POST['category_id'] ?? '';
    // Editors can save a draft or submit a new article for approval.
    // Publication status is always controlled by the server for Editors.
    $editorAction = $isEditor ? ($_POST['editor_action'] ?? '') : '';
    if ($isEditor && !in_array($editorAction, ['save_draft', 'submit_approval'], true)) {
        $editorAction = 'submit_approval';
    }
    $status = $isEditor ? 'draft' : ($_POST['status'] ?? 'draft');
    $scheduledAt = $isEditor ? '' : ($_POST['scheduled_at'] ?? '');

    // Featured and Breaking News are Super Admin-only.
    $isFeatured = $isSuperAdmin && isset($_POST['is_featured']);
    $isBreaking = $isSuperAdmin && isset($_POST['is_breaking']);

    try {

        if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
            throw new RuntimeException(
                'Invalid request. Please refresh and try again.'
            );
        }

        if ($title === '') {
            throw new RuntimeException(
                'Article headline is required.'
            );
        }

        if (mb_strlen($title) > 255) {
            throw new RuntimeException(
                'Headline cannot exceed 255 characters.'
            );
        }

        if (!isset($_POST['content']) || trim($_POST['content']) === '') {
            throw new RuntimeException(
                'Article content is required.'
            );
        }

        if (!in_array($status, ['draft', 'published', 'scheduled'], true)) {
            throw new RuntimeException(
                'Invalid publication status.'
            );
        }

        // Sanitize article HTML.
        $content = sanitizeArticleHtml($_POST['content']);

        if (trim(strip_tags($content)) === '') {
            throw new RuntimeException(
                'Please write some article content.'
            );
        }

        // Validate category.
        if ($categoryId !== '') {

            if (!ctype_digit((string)$categoryId)) {
                throw new RuntimeException(
                    'Invalid category selected.'
                );
            }

            $categoryCheck = $pdo->prepare(
                "SELECT id FROM categories WHERE id = ?"
            );

            $categoryCheck->execute([$categoryId]);

            if (!$categoryCheck->fetch()) {
                throw new RuntimeException(
                    'Please select a valid category.'
                );
            }
        }

        // Validate scheduled date.
        $scheduledDate = null;

        if ($status === 'scheduled') {

            $dateObject = DateTime::createFromFormat(
                'Y-m-d\TH:i',
                $scheduledAt
            );

            $dateErrors = DateTime::getLastErrors();

            if (
                !$dateObject ||
                (
                    $dateErrors !== false &&
                    (
                        $dateErrors['warning_count'] > 0 ||
                        $dateErrors['error_count'] > 0
                    )
                )
            ) {
                throw new RuntimeException(
                    'Please select a valid scheduled date.'
                );
            }

            if ($dateObject->getTimestamp() <= time()) {
                throw new RuntimeException(
                    'Scheduled publication must be in the future.'
                );
            }

            $scheduledDate = $dateObject->format('Y-m-d H:i:s');
        }

        // Generate unique slug.
        $slug = createArticleSlug(
            $slugInput !== '' ? $slugInput : $title
        );

        $slug = getUniqueArticleSlug($pdo, $slug);

        $categoryId = $categoryId !== ''
            ? (int)$categoryId
            : null;

        $publishedAt = $status === 'published'
            ? date('Y-m-d H:i:s')
            : null;

        $featuredImage = null;

        // Image upload with automatic WebP conversion and resizing.
        if (
            isset($_FILES['featured_image']) &&
            $_FILES['featured_image']['error'] !== UPLOAD_ERR_NO_FILE
        ) {
            $featuredImage = optimizeArticleImage($_FILES['featured_image']);
        }

        // Create the article and (for Editors) its submission record together.
        // This guarantees every Editor submission is linked to its article.
        $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare("
                INSERT INTO articles (
                    category_id,
                    author_id,
                    title,
                    slug,
                    excerpt,
                    content,
                    featured_image,
                    image_alt,
                    status,
                    is_featured,
                    is_breaking,
                    published_at,
                    scheduled_at,
                    meta_title,
                    meta_description,
                    created_at,
                    updated_at
                ) VALUES (
                    :category_id,
                    :author_id,
                    :title,
                    :slug,
                    :excerpt,
                    :content,
                    :featured_image,
                    :image_alt,
                    :status,
                    :is_featured,
                    :is_breaking,
                    :published_at,
                    :scheduled_at,
                    :meta_title,
                    :meta_description,
                    NOW(),
                    NOW()
                )
            ");

            $stmt->execute([
                ':category_id' => $categoryId,
                ':author_id' => $admin['id'],
                ':title' => $title,
                ':slug' => $slug,
                ':excerpt' => $excerpt,
                ':content' => $content,
                ':featured_image' => $featuredImage,
                ':image_alt' => $imageAlt,
                ':status' => $status,
                ':is_featured' => $isFeatured ? 1 : 0,
                ':is_breaking' => $isBreaking ? 1 : 0,
                ':published_at' => $publishedAt,
                ':scheduled_at' => $scheduledDate,
                ':meta_title' => $metaTitle,
                ':meta_description' => $metaDescription
            ]);

            $articleId = (int) $pdo->lastInsertId();

            if ($isEditor) {
                $submissionStatus = $editorAction === 'submit_approval'
                    ? 'pending'
                    : 'draft';

                $submissionStmt = $pdo->prepare("
                    INSERT INTO article_submissions (
                        article_id,
                        author_id,
                        reviewer_id,
                        previous_submission_id,
                        submission_type,
                        category_id,
                        title,
                        slug,
                        excerpt,
                        content,
                        featured_image,
                        image_alt,
                        meta_title,
                        meta_description,
                        submission_status
                    ) VALUES (
                        :article_id,
                        :author_id,
                        NULL,
                        NULL,
                        'new',
                        :category_id,
                        :title,
                        :slug,
                        :excerpt,
                        :content,
                        :featured_image,
                        :image_alt,
                        :meta_title,
                        :meta_description,
                        :submission_status
                    )
                ");

                $submissionStmt->execute([
                    ':article_id' => $articleId,
                    ':author_id' => (int) $admin['id'],
                    ':category_id' => $categoryId,
                    ':title' => $title,
                    ':slug' => $slug,
                    ':excerpt' => $excerpt,
                    ':content' => $content,
                    ':featured_image' => $featuredImage,
                    ':image_alt' => $imageAlt,
                    ':meta_title' => $metaTitle,
                    ':meta_description' => $metaDescription,
                    ':submission_status' => $submissionStatus
                ]);
            }

            $pdo->commit();

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            // Remove the uploaded image if the database operation failed.
            if ($featuredImage) {
                $savedFile = __DIR__ . '/../' . $featuredImage;
                if (is_file($savedFile)) {
                    @unlink($savedFile);
                }
            }

            throw $e;
        }

        if ($isEditor) {
            $destination = $editorAction === 'submit_approval'
                ? 'my-submissions.php?submitted=1'
                : 'my-submissions.php?saved=1';
            header('Location: ' . $destination);
        } else {
            header('Location: article-create.php?success=1');
        }
        exit;

    } catch (Throwable $e) {

        error_log('Article creation error: ' . $e->getMessage());

        $error = $e->getMessage();
    }
}

$csrfToken = csrfToken();

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Create Article | DSPARROT</title>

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

/* Editor toolbar */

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

.form-row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 18px;
}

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

@media(max-width: 650px) {

    .main {
        margin-left: 0;
        padding: 20px 14px;
    }

    .panel {
        padding: 18px;
    }

    .form-row {
        grid-template-columns: 1fr;
        gap: 0;
    }

}

</style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/admin-sidebar.php'; ?>

<main class="main">

    <div class="topbar">

        <h1>Create News Article</h1>

        <p>
            <?= $isEditor
                ? 'Create your article and either save it as a draft or send it directly for approval.'
                : 'Write, prepare and publish news stories on DSPARROT.' ?>
        </p>

    </div>

    <?php if ($success): ?>

        <div class="notice success">
            Your article has been saved successfully.
        </div>

    <?php endif; ?>

    <?php if ($error): ?>

        <div class="notice error">
            <?= e($error) ?>
        </div>

    <?php endif; ?>


    <form id="articleForm" method="POST" enctype="multipart/form-data">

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
                    placeholder="Enter your news headline"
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
                    placeholder="Leave blank to generate from headline"
                >

                <small>
                    This will be used in the article URL.
                </small>

            </div>


            <div class="form-group">

                <label>Short Excerpt</label>

                <textarea
                    name="excerpt"
                    placeholder="Write a short summary of this news story..."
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

                    <select id="formatBlock" aria-label="Text format">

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


                <textarea
                    name="content"
                    id="articleContent"
                    hidden
                ></textarea>


                <small>
                    Use the toolbar to format your news story.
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
                            <?= $categoryId == $category['id'] ? 'selected' : '' ?>
                        >
                            <?= e($category['name']) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>


            <div class="form-group">

                <label>Featured Image</label>

                <input
                    type="file"
                    name="featured_image"
                    accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                >

                <small>
                    JPG, PNG or WEBP. Maximum file size: 5MB.
                </small>

            </div>


            <div class="form-group">

                <label>Image Alternative Text</label>

                <input
                    type="text"
                    name="image_alt"
                    value="<?= e($imageAlt) ?>"
                    placeholder="Describe the image for accessibility and SEO"
                >

            </div>

        </section>


        <!-- PUBLICATION SETTINGS -->

        <section class="panel">

            <h2>Publication Settings</h2>

            <?php if ($isEditor): ?>

                <input type="hidden" name="status" value="draft">

                <div class="notice" style="background:#eef4ff;color:#3158a5;margin-top:10px;">
                    You can submit this article directly for Admin/Super Admin approval, or save
                    it as a draft and finish it later. Editors cannot publish or schedule articles directly.
                </div>

            <?php else: ?>

                <div class="form-group">

                    <label>Publication Status</label>

                    <select name="status" id="status">

                        <option
                            value="draft"
                            <?= $status === 'draft' ? 'selected' : '' ?>
                        >
                            Save as Draft
                        </option>

                        <option
                            value="published"
                            <?= $status === 'published' ? 'selected' : '' ?>
                        >
                            Publish Now
                        </option>

                        <option
                            value="scheduled"
                            <?= $status === 'scheduled' ? 'selected' : '' ?>
                        >
                            Schedule Publication
                        </option>

                    </select>

                </div>

                <div
                    class="form-group"
                    id="schedule-field"
                    style="<?= $status === 'scheduled' ? '' : 'display:none;' ?>"
                >

                    <label>Scheduled Publication Date and Time</label>

                    <input
                        type="datetime-local"
                        name="scheduled_at"
                        value="<?= e($scheduledAt) ?>"
                    >

                </div>

            <?php endif; ?>

            <?php if ($isSuperAdmin): ?>

                <div class="check-options">

                    <label>
                        <input
                            type="checkbox"
                            name="is_featured"
                            value="1"
                            <?= $isFeatured ? 'checked' : '' ?>
                        >
                        Featured Article
                    </label>

                    <label>
                        <input
                            type="checkbox"
                            name="is_breaking"
                            value="1"
                            <?= $isBreaking ? 'checked' : '' ?>
                        >
                        Breaking News
                    </label>

                </div>

            <?php else: ?>

                <small style="display:block;color:#8993a4;margin-top:12px;">
                    Featured Article and Breaking News settings are managed by a Super Admin.
                </small>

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
                    placeholder="Write a description for search engine results..."
                ><?= e($metaDescription) ?></textarea>

            </div>

        </section>


        <div class="actions">

            <?php if ($isEditor): ?>

                <button
                    type="submit"
                    name="editor_action"
                    value="submit_approval"
                    class="btn btn-primary"
                >
                    Submit for Approval
                </button>

                <button
                    type="submit"
                    name="editor_action"
                    value="save_draft"
                    class="btn btn-secondary"
                >
                    Save Draft
                </button>

                <a href="articles.php" class="btn btn-secondary">
                    Cancel
                </a>

            <?php else: ?>

                <button type="submit" class="btn btn-primary">
                    Save Article
                </button>

                <a href="articles.php" class="btn btn-secondary">
                    Cancel
                </a>

            <?php endif; ?>

        </div>

    </form>

</main>


<script>

// Publication status.
const statusSelect = document.getElementById('status');
const scheduleField = document.getElementById('schedule-field');

if (statusSelect && scheduleField) {
    statusSelect.addEventListener('change', function () {
        scheduleField.style.display =
            this.value === 'scheduled' ? 'block' : 'none';
    });
}


// Rich-text editor.
const editor = document.getElementById('articleEditor');

const contentField = document.getElementById('articleContent');

const articleForm = document.getElementById('articleForm');


// Formatting toolbar.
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


// Heading and paragraph formatting.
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


// Transfer editor content before submission.
articleForm.addEventListener('submit', function (event) {

    contentField.value = editor.innerHTML.trim();

    if (!editor.innerText.trim()) {

        event.preventDefault();

        alert('Please write your article content.');

    }

});

</script>

</body>
</html>
