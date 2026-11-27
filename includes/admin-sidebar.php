
<?php

// Identify the current admin page.
$currentPage = basename($_SERVER['PHP_SELF'], '.php');

// Identify the current user's role.
$currentRole = isset($admin['role']) ? $admin['role'] : '';

$isSuperAdmin = $currentRole === 'super_admin';
$isAdmin = $currentRole === 'admin';
$isEditor = $currentRole === 'editor';

// Keep the Editor's Create Article page separate.
// Admin and Super Admin use News Articles as the parent page.
if ($currentPage === 'article-create' && !$isEditor) {
    $currentPage = 'articles';
}

// Article edit pages belong under News Articles / My Articles.
if ($currentPage === 'article-edit') {
    $currentPage = 'articles';
}

// Group advertisement management pages under Advertisements.
$advertisementPages = [
    'advertisements',
    'advertisement-create',
    'advertisement-edit',
    'advertisement-settings',
    'advertisers',
    'advertisement-analytics',
];

if (in_array($currentPage, $advertisementPages, true)) {
    $currentPage = 'advertisements';
}

// Fetch the existing website logo from site settings.
$sidebarLogo = '';

try {
    $logoQuery = $pdo->prepare("
        SELECT setting_value
        FROM site_settings
        WHERE setting_key = 'site_logo'
        LIMIT 1
    ");

    $logoQuery->execute();

    $sidebarLogo = trim((string) ($logoQuery->fetchColumn() ?: ''));

} catch (PDOException $e) {
    error_log('Sidebar logo error: ' . $e->getMessage());
}

// Resolve relative logo paths.
if ($sidebarLogo !== '') {
    if (
        !preg_match('/^https?:\/\//i', $sidebarLogo) &&
        strpos($sidebarLogo, '//') !== 0 &&
        strpos($sidebarLogo, '/') !== 0
    ) {
        $sidebarLogo = '../' . ltrim($sidebarLogo, '/');
    }
}

// Super Admin: full access navigation.
$superAdminNavigation = [
    ['page' => 'dashboard', 'label' => 'Overview', 'url' => 'dashboard.php'],
    ['page' => 'articles', 'label' => 'News Articles', 'url' => 'articles.php'],
    ['page' => 'article-approvals', 'label' => 'Article Approvals', 'url' => 'article-approvals.php'],
    ['page' => 'categories', 'label' => 'Categories', 'url' => 'categories.php'],
    ['page' => 'media', 'label' => 'Media Library', 'url' => 'media.php'],
    ['page' => 'comments', 'label' => 'Comments', 'url' => 'comments.php'],
    ['page' => 'messages', 'label' => 'Messages', 'url' => 'messages.php'],
    ['page' => 'advertisements', 'label' => 'Advertisements', 'url' => 'advertisements.php'],
    ['page' => 'seo', 'label' => 'SEO Management', 'url' => 'seo.php'],
    ['page' => 'settings', 'label' => 'Website Settings', 'url' => 'settings.php'],
    ['page' => 'admins', 'label' => 'Admin Management', 'url' => 'admins.php'],
    ['page' => 'profile', 'label' => 'Admin Profile', 'url' => 'profile.php'],
];

// Admin: manage all articles and review Editor submissions.
$adminNavigation = [
    ['page' => 'dashboard', 'label' => 'Overview', 'url' => 'dashboard.php'],
    ['page' => 'articles', 'label' => 'News Articles', 'url' => 'articles.php'],
    ['page' => 'article-approvals', 'label' => 'Article Approvals', 'url' => 'article-approvals.php'],
    ['page' => 'profile', 'label' => 'Admin Profile', 'url' => 'profile.php'],
];

// Editor: work only with their own articles and submissions.
$editorNavigation = [
    ['page' => 'dashboard', 'label' => 'Overview', 'url' => 'dashboard.php'],
    ['page' => 'articles', 'label' => 'My Articles', 'url' => 'articles.php'],
    ['page' => 'article-create', 'label' => 'Create Article', 'url' => 'article-create.php'],
    ['page' => 'my-submissions', 'label' => 'My Submissions', 'url' => 'my-submissions.php'],
    ['page' => 'profile', 'label' => 'My Profile', 'url' => 'profile.php'],
];

// Select navigation based on role.
if ($isSuperAdmin) {

    $navigation = $superAdminNavigation;
    $roleLabel = 'Super Admin';

} elseif ($isAdmin) {

    $navigation = $adminNavigation;
    $roleLabel = 'Admin';

} elseif ($isEditor) {

    $navigation = $editorNavigation;
    $roleLabel = 'Editor';

} else {

    http_response_code(403);
    exit('Access denied.');

}

?>

<style>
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
    z-index: 1000;
}

.sidebar .logo {
    display: flex;
    align-items: center;
    justify-content: flex-start;
    min-height: 65px;
    padding: 5px 12px 20px;
    margin-bottom: 5px;
}

.sidebar .logo img {
    display: block;
    max-width: 190px;
    max-height: 55px;
    width: auto;
    height: auto;
    object-fit: contain;
    object-position: left center;
}

.sidebar .logo .logo-fallback {
    font-size: 22px;
    font-weight: bold;
    letter-spacing: 2px;
    color: white;
}

.sidebar .role-label {
    display: inline-block;
    margin: 0 12px 25px;
    padding: 6px 10px;
    background: #263b60;
    color: #cbd5e1;
    border-radius: 5px;
    font-size: 10px;
    font-weight: bold;
    letter-spacing: 1px;
    text-transform: uppercase;
}

.sidebar a,
.sidebar .sidebar-logout {
    display: block;
    width: 100%;
    text-align: left;
    text-decoration: none;
    color: #cbd5e1;
    padding: 13px 14px;
    border-radius: 7px;
    margin-bottom: 7px;
    font-size: 14px;
    font-family: Arial, sans-serif;
    background: transparent;
    border: none;
    cursor: pointer;
}

.sidebar a.active,
.sidebar a:hover,
.sidebar .sidebar-logout:hover {
    background: #263b60;
    color: white;
}

.sidebar .sidebar-logout {
    color: #fca5a5;
}

.sidebar .sidebar-logout:hover {
    background: #472b38;
    color: #fff;
}

.sidebar .sidebar-divider {
    border: 0;
    border-top: 1px solid #344056;
    margin: 15px 5px;
}

.sidebar .sidebar-bottom {
    margin-top: 15px;
}

@media(max-width: 650px) {

    .sidebar {
        position: relative;
        width: 100%;
        padding: 15px;
        bottom: auto;
        overflow: visible;
    }

    .sidebar .logo {
        min-height: 50px;
        padding: 5px 10px 12px;
    }

    .sidebar .logo img {
        max-height: 45px;
        max-width: 170px;
    }

    .sidebar .role-label {
        margin: 0 10px 15px;
    }

    .sidebar nav {
        display: flex;
        flex-wrap: wrap;
        gap: 3px;
    }

    .sidebar a,
    .sidebar .sidebar-logout {
        display: inline-block;
        width: auto;
        margin: 3px;
        padding: 10px;
        white-space: nowrap;
    }

    .sidebar .sidebar-divider {
        display: none;
    }

    .sidebar .sidebar-bottom {
        margin-top: 10px;
    }
}
</style>

<aside class="sidebar">

    <div class="logo">

        <?php if ($sidebarLogo !== ''): ?>

            <img src="<?= e($sidebarLogo) ?>" alt="DSPARROT">

        <?php else: ?>

            <span class="logo-fallback">DSPARROT</span>

        <?php endif; ?>

    </div>

    <div class="role-label">
        <?= e($roleLabel) ?>
    </div>

    <nav>

        <?php foreach ($navigation as $item): ?>

            <a
                href="<?= e($item['url']) ?>"
                class="<?= $currentPage === $item['page'] ? 'active' : '' ?>"
                <?= $currentPage === $item['page'] ? 'aria-current="page"' : '' ?>
            >
                <?= e($item['label']) ?>
            </a>

        <?php endforeach; ?>

        <div class="sidebar-bottom">

            <hr class="sidebar-divider">

            <a
                href="../index.php"
                target="_blank"
                rel="noopener noreferrer"
            >
                View Website
            </a>

            <form method="POST" action="logout.php">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e(csrfToken()) ?>"
                >

                <button type="submit" class="sidebar-logout">
                    Logout
                </button>

            </form>

        </div>

    </nav>

</aside>
