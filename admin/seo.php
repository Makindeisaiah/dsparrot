<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$admin = requireSuperAdmin($pdo);

/** Read one SEO setting, returning a default when it does not exist. */
function seoGetSetting(PDO $pdo, string $key, string $default = ''): string
{
    $stmt = $pdo->prepare('SELECT setting_value FROM site_settings WHERE setting_key = :setting_key LIMIT 1');
    $stmt->execute([':setting_key' => $key]);
    $value = $stmt->fetchColumn();
    return $value !== false ? (string) $value : $default;
}

/** Save one SEO setting. site_settings.setting_key must have a UNIQUE index. */
function seoSaveSetting(PDO $pdo, string $key, string $value): void
{
    $stmt = $pdo->prepare('
        INSERT INTO site_settings (setting_key, setting_value)
        VALUES (:setting_key, :setting_value)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
    ');
    $stmt->execute([
        ':setting_key' => $key,
        ':setting_value' => $value,
    ]);
}

function seoEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/** Upload the fallback Open Graph image and return its website-relative path. */
function seoUploadSocialImage(): ?string
{
    if (!isset($_FILES['seo_og_image']) || $_FILES['seo_og_image']['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    $file = $_FILES['seo_og_image'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('The social sharing image upload failed. Please try again.');
    }
    if ((int) $file['size'] > 5 * 1024 * 1024) {
        throw new RuntimeException('The social sharing image must not exceed 5MB.');
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        throw new RuntimeException('The uploaded image is invalid.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    $extensions = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    if (!isset($extensions[$mime])) {
        throw new RuntimeException('Please upload a JPG, PNG or WEBP image.');
    }

    $uploadDirectory = __DIR__ . '/../uploads/site-settings/';
    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
        throw new RuntimeException('Could not create the image upload directory.');
    }

    $filename = 'seo-social-' . bin2hex(random_bytes(12)) . '.' . $extensions[$mime];
    if (!move_uploaded_file($file['tmp_name'], $uploadDirectory . $filename)) {
        throw new RuntimeException('Could not save the social sharing image.');
    }

    return 'uploads/site-settings/' . $filename;
}

$defaults = [
    'seo_title' => '',
    'seo_canonical_url' => '',
    'seo_default_description' => '',
    'seo_og_title' => '',
    'seo_og_description' => '',
    'seo_og_image' => '',
    'seo_allow_indexing' => '1',
    'google_site_verification' => '',
    'bing_site_verification' => '',
];

$settings = [];
foreach ($defaults as $key => $default) {
    $settings[$key] = seoGetSetting($pdo, $key, $default);
}

$successMessage = '';
$errorMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errorMessage = 'Your session has expired. Please refresh the page and try again.';
    } else {
        $submitted = [];
        foreach ($defaults as $key => $default) {
            if ($key === 'seo_og_image') {
                continue;
            }
            $submitted[$key] = trim((string) ($_POST[$key] ?? ''));
        }

        if ($submitted['seo_allow_indexing'] !== '0' && $submitted['seo_allow_indexing'] !== '1') {
            $errorMessage = 'Please choose a valid search indexing option.';
        } elseif (mb_strlen($submitted['seo_title']) > 200) {
            $errorMessage = 'The SEO title must not exceed 200 characters.';
        } elseif (mb_strlen($submitted['seo_default_description']) > 320) {
            $errorMessage = 'The default meta description must not exceed 320 characters.';
        } elseif (mb_strlen($submitted['seo_og_title']) > 200) {
            $errorMessage = 'The social sharing title must not exceed 200 characters.';
        } elseif (mb_strlen($submitted['seo_og_description']) > 320) {
            $errorMessage = 'The social sharing description must not exceed 320 characters.';
        } elseif (mb_strlen($submitted['google_site_verification']) > 500 || mb_strlen($submitted['bing_site_verification']) > 500) {
            $errorMessage = 'A search engine verification value is too long.';
        }

        // Canonical URL must be a clean absolute HTTP(S) website URL.
        if ($errorMessage === '' && $submitted['seo_canonical_url'] !== '') {
            $canonical = filter_var($submitted['seo_canonical_url'], FILTER_VALIDATE_URL);
            $parts = $canonical ? parse_url($canonical) : false;
            if (
                !$parts ||
                !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) ||
                empty($parts['host']) ||
                isset($parts['user']) || isset($parts['pass']) ||
                isset($parts['query']) || isset($parts['fragment'])
            ) {
                $errorMessage = 'Enter a valid canonical website URL, such as https://www.example.com/';
            } else {
                $submitted['seo_canonical_url'] = rtrim($submitted['seo_canonical_url'], '/') . '/';
            }
        }

        if ($errorMessage === '') {
            try {
                $newSocialImage = seoUploadSocialImage();
                $submitted['seo_og_image'] = $newSocialImage ?? $settings['seo_og_image'];

                $pdo->beginTransaction();
                foreach ($submitted as $key => $value) {
                    seoSaveSetting($pdo, $key, $value);
                }
                $pdo->commit();

                $settings = $submitted;
                $successMessage = 'SEO settings saved successfully.';
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('DSPARROT SEO settings error: ' . $exception->getMessage());
                $errorMessage = $exception instanceof RuntimeException
                    ? $exception->getMessage()
                    : 'Unable to save SEO settings. Please check your database and upload permissions.';
            }
        }
    }
}

$previewTitle = $settings['seo_title'] !== '' ? $settings['seo_title'] : 'DSPARROT | Latest News and Updates';
$previewDescription = $settings['seo_default_description'] !== ''
    ? $settings['seo_default_description']
    : 'Your trusted source for the latest news and updates.';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SEO Management | DSPARROT Admin</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; font-family: Arial, sans-serif; background: #f4f6fa; color: #1f2937; }
        .seo-main { margin-left: 250px; padding: 30px; min-height: 100vh; }
        .seo-topbar { display: flex; justify-content: space-between; align-items: center; gap: 16px; margin-bottom: 26px; }
        .seo-topbar h1 { margin: 0; font-size: 25px; }
        .seo-welcome { color: #64748b; font-size: 14px; margin-top: 8px; }
        .seo-section { background: #fff; border: 1px solid #edf0f5; border-radius: 10px; padding: 25px; margin-bottom: 22px; }
        .seo-section h2 { margin: 0 0 8px; font-size: 18px; }
        .seo-section-intro { margin: 0 0 22px; color: #64748b; font-size: 13px; line-height: 1.6; }
        .seo-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 18px 20px; }
        .seo-field { min-width: 0; }
        .seo-field.full { grid-column: 1 / -1; }
        .seo-field label { display: block; margin-bottom: 8px; color: #334155; font-size: 13px; font-weight: 700; }
        .seo-field input, .seo-field textarea, .seo-field select { width: 100%; padding: 12px 13px; border: 1px solid #dbe1ea; border-radius: 7px; font: 13px Arial, sans-serif; color: #1f2937; background: #fff; }
        .seo-field textarea { min-height: 95px; resize: vertical; line-height: 1.5; }
        .seo-help { margin-top: 7px; color: #94a3b8; font-size: 11px; line-height: 1.5; }
        .seo-image-preview { margin-top: 12px; padding: 12px; border: 1px solid #edf0f5; border-radius: 8px; background: #f8fafc; }
        .seo-image-preview img { display: block; max-width: 100%; width: 360px; aspect-ratio: 1.91 / 1; object-fit: cover; border-radius: 5px; }
        .seo-alert { padding: 14px 16px; border-radius: 7px; margin-bottom: 18px; font-size: 13px; }
        .seo-alert.success { background: #dcfce7; color: #166534; }
        .seo-alert.error { background: #fee2e2; color: #991b1b; }
        .seo-preview { max-width: 650px; padding: 18px; border: 1px solid #e2e8f0; border-radius: 8px; background: #fff; }
        .seo-preview-site { color: #475569; font-size: 12px; margin-bottom: 7px; }
        .seo-preview-title { color: #1a0dab; font-size: 19px; line-height: 1.35; margin-bottom: 6px; overflow-wrap: anywhere; }
        .seo-preview-description { color: #4b5563; font-size: 13px; line-height: 1.5; }
        .seo-actions { display: flex; justify-content: flex-end; margin: 4px 0 30px; }
        .seo-save { border: 0; border-radius: 7px; background: #172033; color: #fff; padding: 14px 24px; font-weight: 700; cursor: pointer; }
        .seo-save:hover { background: #263b60; }
        @media (max-width: 900px) { .seo-grid { grid-template-columns: 1fr; } .seo-field.full { grid-column: auto; } }
        @media (max-width: 650px) { .seo-main { margin-left: 0; padding: 20px 14px; } .seo-topbar h1 { font-size: 21px; } .seo-section { padding: 18px; } }
    </style>
</head>
<body>
    <?php require_once __DIR__ . '/../includes/admin-sidebar.php'; ?>

    <main class="seo-main">
        <div class="seo-topbar">
            <div>
                <h1>SEO Management</h1>
                <div class="seo-welcome">Manage how DSPARROT appears in search engines and social platforms.</div>
            </div>
        </div>

        <?php if ($successMessage !== ''): ?>
            <div class="seo-alert success"><?= seoEscape($successMessage) ?></div>
        <?php endif; ?>
        <?php if ($errorMessage !== ''): ?>
            <div class="seo-alert error"><?= seoEscape($errorMessage) ?></div>
        <?php endif; ?>

        <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">

            <section class="seo-section">
                <h2>General SEO</h2>
                <p class="seo-section-intro">Set the default search appearance and preferred website address. Individual article SEO settings will continue to take priority.</p>
                <div class="seo-grid">
                    <div class="seo-field full">
                        <label for="seo_title">Default SEO Title</label>
                        <input type="text" id="seo_title" name="seo_title" maxlength="200" value="<?= seoEscape($settings['seo_title']) ?>" placeholder="DSPARROT | Latest News and Updates">
                        <div class="seo-help">Used as the default website title when a page does not define its own title.</div>
                    </div>
                    <div class="seo-field full">
                        <label for="seo_default_description">Default Meta Description</label>
                        <textarea id="seo_default_description" name="seo_default_description" maxlength="320" placeholder="Describe DSPARROT for search engines..."><?= seoEscape($settings['seo_default_description']) ?></textarea>
                        <div class="seo-help">Aim for approximately 150–160 characters. Search engines may choose a different snippet.</div>
                    </div>
                    <div class="seo-field full">
                        <label for="seo_canonical_url">Canonical Website URL</label>
                        <input type="url" id="seo_canonical_url" name="seo_canonical_url" maxlength="500" value="<?= seoEscape($settings['seo_canonical_url']) ?>" placeholder="https://www.yourdomain.com/">
                        <div class="seo-help">Use your final public domain, not localhost. Leave blank until your production domain is ready. Do not include a page path, query string or fragment.</div>
                    </div>
                </div>
            </section>

            <section class="seo-section">
                <h2>Social Sharing Defaults</h2>
                <p class="seo-section-intro">These defaults are used when a page or article does not provide its own social sharing metadata or image.</p>
                <div class="seo-grid">
                    <div class="seo-field full">
                        <label for="seo_og_title">Default Social Sharing Title</label>
                        <input type="text" id="seo_og_title" name="seo_og_title" maxlength="200" value="<?= seoEscape($settings['seo_og_title']) ?>" placeholder="DSPARROT — News that matters">
                    </div>
                    <div class="seo-field full">
                        <label for="seo_og_description">Default Social Sharing Description</label>
                        <textarea id="seo_og_description" name="seo_og_description" maxlength="320" placeholder="A short description shown when your website is shared..."><?= seoEscape($settings['seo_og_description']) ?></textarea>
                    </div>
                    <div class="seo-field full">
                        <label for="seo_og_image">Default Social Sharing Image</label>
                        <input type="file" id="seo_og_image" name="seo_og_image" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                        <div class="seo-help">JPG, PNG or WEBP; maximum 5MB. A 1200 × 630 pixel image is recommended.</div>
                        <?php if ($settings['seo_og_image'] !== ''): ?>
                            <div class="seo-image-preview">
                                <img src="../<?= seoEscape($settings['seo_og_image']) ?>" alt="Current default social sharing image">
                                <div class="seo-help">Current default social sharing image. Upload another image to replace it.</div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </section>

            <section class="seo-section">
                <h2>Search Engine Indexing</h2>
                <p class="seo-section-intro">Control the global indexing directive. When indexing is disabled, the public website header should output a noindex directive. This does not remove pages already indexed by search engines.</p>
                <div class="seo-grid">
                    <div class="seo-field">
                        <label for="seo_allow_indexing">Allow search engines to index the website</label>
                        <select id="seo_allow_indexing" name="seo_allow_indexing">
                            <option value="1" <?= $settings['seo_allow_indexing'] === '1' ? 'selected' : '' ?>>Yes — index the website</option>
                            <option value="0" <?= $settings['seo_allow_indexing'] === '0' ? 'selected' : '' ?>>No — request no indexing</option>
                        </select>
                        <div class="seo-help">Keep this enabled for a public production news website. We will connect this setting to the public header in the next step.</div>
                    </div>
                </div>
            </section>

            <section class="seo-section">
                <h2>Search Engine Verification</h2>
                <p class="seo-section-intro">Paste the verification content values supplied by the search engine webmaster tools. Do not paste the full HTML meta tag.</p>
                <div class="seo-grid">
                    <div class="seo-field full">
                        <label for="google_site_verification">Google Search Console Verification</label>
                        <input type="text" id="google_site_verification" name="google_site_verification" maxlength="500" value="<?= seoEscape($settings['google_site_verification']) ?>" placeholder="Verification content value">
                    </div>
                    <div class="seo-field full">
                        <label for="bing_site_verification">Bing Webmaster Verification</label>
                        <input type="text" id="bing_site_verification" name="bing_site_verification" maxlength="500" value="<?= seoEscape($settings['bing_site_verification']) ?>" placeholder="Verification content value">
                    </div>
                </div>
            </section>

            <section class="seo-section">
                <h2>Search Result Preview</h2>
                <p class="seo-section-intro">A simple preview of the default title and description. Actual search result snippets may vary.</p>
                <div class="seo-preview">
                    <div class="seo-preview-site">DSPARROT</div>
                    <div class="seo-preview-title"><?= seoEscape($previewTitle) ?></div>
                    <div class="seo-preview-description"><?= seoEscape($previewDescription) ?></div>
                </div>
            </section>

            <div class="seo-actions">
                <button type="submit" class="seo-save">Save SEO Settings</button>
            </div>
        </form>
    </main>
</body>
</html>
