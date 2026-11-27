<?php

// ========================================
// LOAD FOOTER SETTINGS
// ========================================

$footerSettingsQuery = $pdo->query("
    SELECT setting_key, setting_value
    FROM site_settings
");

$footerSettings = [];

foreach ($footerSettingsQuery->fetchAll(PDO::FETCH_ASSOC) as $setting) {
    $footerSettings[$setting['setting_key']] = $setting['setting_value'];
}

$footerSiteName = $footerSettings['site_name'] ?? 'DSPARROT';
$footerLogo = $footerSettings['footer_logo'] ?? '';

$footerTagline = $footerSettings['site_tagline']
    ?? $footerSettings['tagline']
    ?? 'Your trusted source for the latest news';

$footerText = $footerSettings['footer_text']
    ?? 'Your trusted source for the latest news and updates.';

$footerEmail = $footerSettings['site_email'] ?? '';
$footerPhone = $footerSettings['site_phone'] ?? '';

$footerSocialLinks = [
    'Facebook' => $footerSettings['social_facebook'] ?? '',
    'Instagram' => $footerSettings['social_instagram'] ?? '',
    'X' => $footerSettings['social_x'] ?? '',
    'YouTube' => $footerSettings['social_youtube'] ?? ''
];

$footerCategories = getCategories($pdo);

?>

<!-- ========================================
     DSPARROT FOOTER
======================================== -->

<footer class="site-footer">

    <div class="container">

        <div class="footer-main">

            <!-- BRAND -->

<div class="footer-brand">

    <a href="index.php" class="footer-logo-link">

        <?php if (!empty($footerLogo)): ?>

            <img
                src="<?= e($footerLogo) ?>"
                alt="<?= e($footerSiteName) ?>"
                class="footer-logo-image"
            >

        <?php else: ?>

            <span class="footer-brand-name">
                <?= e($footerSiteName) ?>
            </span>

        <?php endif; ?>

    </a>

    <p class="footer-tagline">
        <?= e($footerTagline) ?>
    </p>

    <p class="footer-description">
        <?= e($footerText) ?>
    </p>

    <div class="footer-social">

        <?php foreach ($footerSocialLinks as $platform => $url): ?>

            <?php if (!empty($url)): ?>

                <a
                    href="<?= e($url) ?>"
                    target="_blank"
                    rel="noopener noreferrer"
                    aria-label="<?= e($platform) ?>"
                >
                    <?= e($platform) ?>
                </a>

            <?php endif; ?>

        <?php endforeach; ?>

    </div>

</div>



            <!-- QUICK LINKS -->

            <div class="footer-column">

                <h3>Quick Links</h3>

                <ul>
                    <li><a href="index.php">Home</a></li>
                    <li><a href="about.php">About Us</a></li>
                    <li><a href="contact.php">Contact Us</a></li>
                </ul>

            </div>

            <!-- CATEGORIES -->

            <div class="footer-column">

                <h3>Categories</h3>

                <ul>

                    <?php foreach ($footerCategories as $footerCategory): ?>

                        <li>
                            <a href="category.php?slug=<?= urlencode($footerCategory['slug']) ?>">
                                <?= e($footerCategory['name']) ?>
                            </a>
                        </li>

                    <?php endforeach; ?>

                </ul>

            </div>

            <!-- CONTACT -->

            <div class="footer-column">

                <h3>Contact Us</h3>

                <ul>

                    <?php if (!empty($footerEmail)): ?>

                        <li>
                            <a href="mailto:<?= e($footerEmail) ?>">
                                <?= e($footerEmail) ?>
                            </a>
                        </li>

                    <?php endif; ?>

                    <?php if (!empty($footerPhone)): ?>

                        <li>
                            <a href="tel:<?= e($footerPhone) ?>">
                                <?= e($footerPhone) ?>
                            </a>
                        </li>

                    <?php endif; ?>

                    <?php if (empty($footerEmail) && empty($footerPhone)): ?>

                        <li>
                            <a href="contact.php">Get in touch with us</a>
                        </li>

                    <?php endif; ?>

                </ul>

            </div>

        </div>

        <!-- FOOTER BOTTOM -->

        <div class="footer-bottom">

            <p>
                &copy; <?= date('Y') ?>
                <?= e($footerSiteName) ?>.
                All rights reserved.
            </p>

            <a href="index.php">Back to Home</a>

        </div>

    </div>

</footer>

</body>
</html>
