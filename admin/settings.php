<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$admin = requireSuperAdmin($pdo);

// ========================================
// HELPERS
// ========================================

function settingsEscape($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function getSiteSetting(PDO $pdo, string $key, string $default = ''): string {
    $stmt = $pdo->prepare("
        SELECT setting_value
        FROM site_settings
        WHERE setting_key = :setting_key
        LIMIT 1
    ");

    $stmt->execute([':setting_key' => $key]);

    $value = $stmt->fetchColumn();

    return $value !== false ? (string) $value : $default;
}

function saveSiteSetting(PDO $pdo, string $key, ?string $value): void {
    $stmt = $pdo->prepare("
        INSERT INTO site_settings (setting_key, setting_value)
        VALUES (:setting_key, :setting_value)
        ON DUPLICATE KEY UPDATE
            setting_value = VALUES(setting_value)
    ");

    $stmt->execute([
        ':setting_key' => $key,
        ':setting_value' => $value
    ]);
}

// ========================================
// IMAGE UPLOAD HELPER
// ========================================

function uploadSiteImage(
    string $field,
    string $prefix,
    array $allowedTypes,
    int $maxSize
): ?string {

    if (
        !isset($_FILES[$field]) ||
        $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE
    ) {
        return null;
    }

    $file = $_FILES[$field];

    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('The image upload failed. Please try again.');
    }

    if ($file['size'] > $maxSize) {
        throw new RuntimeException('The uploaded image is too large.');
    }

    if (!is_uploaded_file($file['tmp_name'])) {
        throw new RuntimeException('Invalid uploaded file.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);

    $extensions = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/x-icon' => 'ico',
        'image/vnd.microsoft.icon' => 'ico'
    ];

    if (
        !isset($extensions[$mime]) ||
        !in_array($mime, $allowedTypes, true)
    ) {
        throw new RuntimeException('Unsupported image format.');
    }

    $extension = $extensions[$mime];

    $uploadDirectory = __DIR__ . '/../uploads/site-settings/';

    if (
        !is_dir($uploadDirectory) &&
        !mkdir($uploadDirectory, 0755, true)
    ) {
        throw new RuntimeException('Could not create the image upload directory.');
    }

    $filename = $prefix . '-' .
        bin2hex(random_bytes(12)) . '.' . $extension;

    $destination = $uploadDirectory . $filename;

    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        throw new RuntimeException('Could not save the uploaded image.');
    }

    return 'uploads/site-settings/' . $filename;
}

// ========================================
// DEFAULT SETTINGS
// ========================================

$defaults = [

    'site_name' => 'DSPARROT',

    'site_tagline' => 'Your trusted source for the latest news and updates.',

    'site_email' => '',

    'site_phone' => '',

    'site_logo' => '',

    'footer_logo' => '',

    'site_favicon' => '',

    'default_meta_description' => '',

    'social_facebook' => '',

    'social_instagram' => '',

    'social_x' => '',

    'social_youtube' => '',

    'footer_text' => 'All rights reserved.'

];

// ========================================
// LOAD EXISTING SETTINGS
// ========================================

$settings = [];

foreach ($defaults as $key => $default) {
    $settings[$key] = getSiteSetting($pdo, $key, $default);
}

// Support legacy settings.

if ($settings['site_tagline'] === '') {
    $settings['site_tagline'] = getSiteSetting(
        $pdo,
        'tagline',
        $defaults['site_tagline']
    );
}

if ($settings['default_meta_description'] === '') {
    $settings['default_meta_description'] = getSiteSetting(
        $pdo,
        'meta_description',
        ''
    );
}

// ========================================
// FORM NOTIFICATIONS
// ========================================

$successMessage = '';
$errorMessage = '';

// ========================================
// SAVE SETTINGS
// ========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {

        $errorMessage = 'Your session has expired. Please refresh the page and try again.';

    } else {

        $submitted = [];

        foreach ($defaults as $key => $default) {

            if (in_array($key, [
                'site_logo',
                'footer_logo',
                'site_favicon'
            ], true)) {
                continue;
            }

            $submitted[$key] = trim($_POST[$key] ?? '');
        }

        // Basic validation.

        if ($submitted['site_name'] === '') {

            $errorMessage = 'Website name is required.';

        } elseif (mb_strlen($submitted['site_name']) > 150) {

            $errorMessage = 'Website name is too long.';

        } elseif (
            $submitted['site_email'] !== '' &&
            !filter_var($submitted['site_email'], FILTER_VALIDATE_EMAIL)
        ) {

            $errorMessage = 'Please enter a valid contact email address.';

        } elseif (mb_strlen($submitted['site_phone']) > 50) {

            $errorMessage = 'Phone number is too long.';
        }

        // Validate social media URLs.

        $socialFields = [
            'social_facebook',
            'social_instagram',
            'social_x',
            'social_youtube'
        ];

        if ($errorMessage === '') {

            foreach ($socialFields as $field) {

                if (
                    $submitted[$field] !== '' &&
                    !filter_var($submitted[$field], FILTER_VALIDATE_URL)
                ) {
                    $errorMessage = 'Please enter valid social media URLs.';
                    break;
                }
            }
        }

        // Process uploads and save settings.

        if ($errorMessage === '') {

            try {

                // Main coloured website logo.

                $newLogo = uploadSiteImage(
                    'site_logo',
                    'logo',
                    ['image/jpeg', 'image/png', 'image/webp'],
                    5 * 1024 * 1024
                );

                // Separate white footer logo.

                $newFooterLogo = uploadSiteImage(
                    'footer_logo',
                    'footer-logo',
                    ['image/jpeg', 'image/png', 'image/webp'],
                    5 * 1024 * 1024
                );

                // Website favicon.

                $newFavicon = uploadSiteImage(
                    'site_favicon',
                    'favicon',
                    [
                        'image/png',
                        'image/jpeg',
                        'image/webp',
                        'image/x-icon',
                        'image/vnd.microsoft.icon'
                    ],
                    2 * 1024 * 1024
                );

                // Preserve existing images if no new upload is selected.

                $submitted['site_logo'] =
                    $newLogo ?? $settings['site_logo'];

                $submitted['footer_logo'] =
                    $newFooterLogo ?? $settings['footer_logo'];

                $submitted['site_favicon'] =
                    $newFavicon ?? $settings['site_favicon'];

                $pdo->beginTransaction();

                foreach ($submitted as $key => $value) {
                    saveSiteSetting($pdo, $key, $value);
                }

                // Save legacy aliases used by the public header.

                saveSiteSetting(
                    $pdo,
                    'tagline',
                    $submitted['site_tagline']
                );

                saveSiteSetting(
                    $pdo,
                    'meta_description',
                    $submitted['default_meta_description']
                );

                $pdo->commit();

                $successMessage = 'Website settings saved successfully.';

                // Reload settings after saving.

                foreach ($defaults as $key => $default) {
                    $settings[$key] = getSiteSetting(
                        $pdo,
                        $key,
                        $default
                    );
                }

            } catch (Throwable $exception) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log(
                    'DSPARROT settings error: ' .
                    $exception->getMessage()
                );

                $errorMessage = $exception instanceof RuntimeException
                    ? $exception->getMessage()
                    : 'Unable to save settings. Please check your database and upload permissions.';
            }
        }
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Website Settings | DSPARROT Admin</title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f4f6fa;
            color: #1f2937;
        }

        .sidebar {
            width: 250px;
            background: #172033;
            color: white;
            position: fixed;
            top: 0;
            left: 0;
            bottom: 0;
            padding: 25px 18px;
            overflow-y: auto;
        }

        .logo {
            font-size: 22px;
            font-weight: bold;
            letter-spacing: 2px;
            padding: 10px 12px 35px;
        }

        .sidebar a {
            display: block;
            text-decoration: none;
            color: #cbd5e1;
            padding: 13px 14px;
            border-radius: 7px;
            margin-bottom: 7px;
            font-size: 14px;
        }

        .sidebar a.active,
        .sidebar a:hover {
            background: #263b60;
            color: white;
        }

        .main {
            margin-left: 250px;
            padding: 30px;
        }

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-bottom: 30px;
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

        .logout {
            color: #dc2626;
            text-decoration: none;
            font-size: 14px;
            font-weight: bold;
            background: none;
            border: 0;
            cursor: pointer;
        }

        .settings-section {
            background: white;
            padding: 25px;
            border-radius: 10px;
            border: 1px solid #edf0f5;
            margin-bottom: 22px;
        }

        .settings-heading {
            margin-bottom: 22px;
        }

        .settings-heading h2 {
            font-size: 18px;
            margin: 0 0 8px;
        }

        .settings-heading p {
            color: #64748b;
            font-size: 13px;
            margin: 0;
            line-height: 1.6;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 20px;
        }

        .form-group {
            margin-bottom: 20px;
        }

        .form-group.full {
            grid-column: 1 / -1;
        }

        .form-group label {
            display: block;
            font-size: 13px;
            font-weight: bold;
            margin-bottom: 9px;
            color: #334155;
        }

        .form-group input,
        .form-group textarea {
            width: 100%;
            padding: 13px 14px;
            border: 1px solid #dbe1ea;
            border-radius: 7px;
            font-size: 13px;
            font-family: Arial, sans-serif;
            outline: none;
        }

        .form-group input:focus,
        .form-group textarea:focus {
            border-color: #2563eb;
        }

        .form-group textarea {
            min-height: 100px;
            resize: vertical;
            line-height: 1.6;
        }

        .form-group input[type="file"] {
            background: #f8fafc;
        }

        .help-text {
            color: #94a3b8;
            font-size: 11px;
            margin-top: 7px;
            line-height: 1.5;
        }

        .image-preview {
            margin-top: 12px;
            padding: 12px;
            background: #f8fafc;
            border: 1px solid #edf0f5;
            border-radius: 7px;
        }

        .image-preview img {
            max-width: 180px;
            max-height: 75px;
            object-fit: contain;
        }

        .image-preview.favicon img {
            max-width: 40px;
            max-height: 40px;
        }

        .image-preview.dark-preview {
            background: #172033;
            border-color: #263b60;
        }

        .image-preview.dark-preview .help-text {
            color: #cbd5e1;
        }

        .alert {
            padding: 14px 16px;
            border-radius: 7px;
            margin-bottom: 20px;
            font-size: 13px;
        }

        .alert.success {
            background: #dcfce7;
            color: #166534;
        }

        .alert.error {
            background: #fee2e2;
            color: #991b1b;
        }

        .save-button {
            background: #172033;
            color: white;
            border: 0;
            border-radius: 7px;
            padding: 14px 24px;
            font-size: 13px;
            font-weight: bold;
            cursor: pointer;
        }

        .save-button:hover {
            background: #263b60;
        }

        .settings-actions {
            display: flex;
            justify-content: flex-end;
            margin-bottom: 30px;
        }

        @media(max-width: 900px) {
            .form-grid {
                grid-template-columns: 1fr;
            }
        }

        @media(max-width: 650px) {

            .sidebar {
                position: relative;
                width: 100%;
                padding: 15px;
            }

            .logo {
                padding: 5px 10px 15px;
            }

            .sidebar a {
                display: inline-block;
                margin: 3px;
                padding: 10px;
            }

            .main {
                margin-left: 0;
                padding: 20px 14px;
            }

            .topbar h1 {
                font-size: 21px;
            }

            .settings-section {
                padding: 18px;
            }
        }

    </style>

</head>

<body>

    <?php require_once __DIR__ . '/../includes/admin-sidebar.php'; ?>

    <main class="main">

        <div class="topbar">

            <div>

                <h1>Website Settings</h1>

                <div class="welcome">
                    Welcome back, <?= settingsEscape($admin['full_name']) ?>
                </div>

            </div>

            <form method="POST" action="logout.php">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e(csrfToken()) ?>"
                >

                <button type="submit" class="logout">
                    Logout
                </button>

            </form>

        </div>

        <?php if ($successMessage !== ''): ?>

            <div class="alert success">
                <?= settingsEscape($successMessage) ?>
            </div>

        <?php endif; ?>

        <?php if ($errorMessage !== ''): ?>

            <div class="alert error">
                <?= settingsEscape($errorMessage) ?>
            </div>

        <?php endif; ?>

        <form method="POST" enctype="multipart/form-data">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e(csrfToken()) ?>"
            >

            <!-- GENERAL SETTINGS -->

            <section class="settings-section">

                <div class="settings-heading">

                    <h2>General Website Information</h2>

                    <p>
                        Manage your website name, tagline and contact information.
                    </p>

                </div>

                <div class="form-grid">

                    <div class="form-group">

                        <label for="site_name">Website Name</label>

                        <input
                            type="text"
                            id="site_name"
                            name="site_name"
                            value="<?= settingsEscape($settings['site_name']) ?>"
                            maxlength="150"
                            required
                        >

                    </div>

                    <div class="form-group">

                        <label for="site_tagline">Website Tagline</label>

                        <input
                            type="text"
                            id="site_tagline"
                            name="site_tagline"
                            value="<?= settingsEscape($settings['site_tagline']) ?>"
                        >

                    </div>

                    <div class="form-group">

                        <label for="site_email">Contact Email</label>

                        <input
                            type="email"
                            id="site_email"
                            name="site_email"
                            value="<?= settingsEscape($settings['site_email']) ?>"
                            placeholder="contact@example.com"
                        >

                    </div>

                    <div class="form-group">

                        <label for="site_phone">Contact Phone</label>

                        <input
                            type="text"
                            id="site_phone"
                            name="site_phone"
                            value="<?= settingsEscape($settings['site_phone']) ?>"
                            placeholder="Enter contact phone number"
                        >

                    </div>

                </div>

            </section>

            <!-- BRANDING SETTINGS -->

            <section class="settings-section">

                <div class="settings-heading">

                    <h2>Website Branding</h2>

                    <p>
                        Manage your main website logo, separate footer logo and browser favicon.
                    </p>

                </div>

                <div class="form-grid">

                    <!-- MAIN WEBSITE LOGO -->

                    <div class="form-group">

                        <label for="site_logo">Website Logo (Header)</label>

                        <input
                            type="file"
                            id="site_logo"
                            name="site_logo"
                            accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                        >

                        <div class="help-text">
                            Upload your coloured DSPARROT logo for the website header.
                            JPG, PNG or WEBP. Maximum size: 5MB.
                        </div>

                        <?php if ($settings['site_logo'] !== ''): ?>

                            <div class="image-preview">

                                <img
                                    src="../<?= settingsEscape($settings['site_logo']) ?>"
                                    alt="Current website logo"
                                >

                                <div class="help-text">
                                    Current header logo
                                </div>

                            </div>

                        <?php endif; ?>

                    </div>

                    <!-- FOOTER LOGO -->

                    <div class="form-group">

                        <label for="footer_logo">Footer Logo (White Version)</label>

                        <input
                            type="file"
                            id="footer_logo"
                            name="footer_logo"
                            accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                        >

                        <div class="help-text">
                            Upload your white DSPARROT logo for the dark footer.
                            Transparent PNG is recommended. Maximum size: 5MB.
                        </div>

                        <?php if ($settings['footer_logo'] !== ''): ?>

                            <div class="image-preview dark-preview">

                                <img
                                    src="../<?= settingsEscape($settings['footer_logo']) ?>"
                                    alt="Current footer logo"
                                >

                                <div class="help-text">
                                    Current footer logo
                                </div>

                            </div>

                        <?php endif; ?>

                    </div>

                    <!-- FAVICON -->

                    <div class="form-group">

                        <label for="site_favicon">Website Favicon</label>

                        <input
                            type="file"
                            id="site_favicon"
                            name="site_favicon"
                            accept=".png,.jpg,.jpeg,.webp,.ico,image/png,image/jpeg,image/webp,image/x-icon"
                        >

                        <div class="help-text">
                            PNG, ICO, JPG or WEBP. Maximum size: 2MB.
                        </div>

                        <?php if ($settings['site_favicon'] !== ''): ?>

                            <div class="image-preview favicon">

                                <img
                                    src="../<?= settingsEscape($settings['site_favicon']) ?>"
                                    alt="Current website favicon"
                                >

                                <div class="help-text">
                                    Current favicon
                                </div>

                            </div>

                        <?php endif; ?>

                    </div>

                </div>

            </section>

            <!-- SEO SETTINGS -->

            <section class="settings-section">

                <div class="settings-heading">

                    <h2>Search Engine Optimization (SEO)</h2>

                    <p>
                        Set the default metadata used by search engines
                        when individual pages do not provide their own metadata.
                    </p>

                </div>

                <div class="form-grid">

                    <div class="form-group full">

                        <label for="default_meta_description">
                            Default Meta Description
                        </label>

                        <textarea
                            id="default_meta_description"
                            name="default_meta_description"
                            maxlength="320"
                            placeholder="Describe DSPARROT for search engines..."
                        ><?= settingsEscape($settings['default_meta_description']) ?></textarea>

                        <div class="help-text">
                            Recommended length: approximately 150–160 characters.
                        </div>

                    </div>

                </div>

            </section>

            <!-- SOCIAL MEDIA SETTINGS -->

            <section class="settings-section">

                <div class="settings-heading">

                    <h2>Social Media Links</h2>

                    <p>
                        Add your official social media profile URLs.
                        Leave any field empty if you do not use that platform.
                    </p>

                </div>

                <div class="form-grid">

                    <div class="form-group">

                        <label for="social_facebook">Facebook URL</label>

                        <input
                            type="url"
                            id="social_facebook"
                            name="social_facebook"
                            value="<?= settingsEscape($settings['social_facebook']) ?>"
                            placeholder="https://facebook.com/yourpage"
                        >

                    </div>

                    <div class="form-group">

                        <label for="social_instagram">Instagram URL</label>

                        <input
                            type="url"
                            id="social_instagram"
                            name="social_instagram"
                            value="<?= settingsEscape($settings['social_instagram']) ?>"
                            placeholder="https://instagram.com/yourpage"
                        >

                    </div>

                    <div class="form-group">

                        <label for="social_x">X (Twitter) URL</label>

                        <input
                            type="url"
                            id="social_x"
                            name="social_x"
                            value="<?= settingsEscape($settings['social_x']) ?>"
                            placeholder="https://x.com/yourpage"
                        >

                    </div>

                    <div class="form-group">

                        <label for="social_youtube">YouTube URL</label>

                        <input
                            type="url"
                            id="social_youtube"
                            name="social_youtube"
                            value="<?= settingsEscape($settings['social_youtube']) ?>"
                            placeholder="https://youtube.com/@yourchannel"
                        >

                    </div>

                </div>

            </section>

            <!-- FOOTER SETTINGS -->

            <section class="settings-section">

                <div class="settings-heading">

                    <h2>Footer Settings</h2>

                    <p>
                        Manage the copyright text displayed in your website footer.
                    </p>

                </div>

                <div class="form-grid">

                    <div class="form-group full">

                        <label for="footer_text">Footer Copyright Text</label>

                        <input
                            type="text"
                            id="footer_text"
                            name="footer_text"
                            value="<?= settingsEscape($settings['footer_text']) ?>"
                            placeholder="All rights reserved."
                        >

                    </div>

                </div>

            </section>

            <!-- SAVE BUTTON -->

            <div class="settings-actions">

                <button type="submit" class="save-button">
                    Save Website Settings
                </button>

            </div>

        </form>

    </main>

</body>
</html>
