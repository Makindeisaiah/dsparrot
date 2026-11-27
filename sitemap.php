<?php

declare(strict_types=1);

require_once __DIR__ . '/config/database.php';

header('Content-Type: application/xml; charset=utf-8');

/** Escape values for XML output. */
function sitemapXmlEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

/** Return a configured canonical base URL, or detect the current installation URL. */
function sitemapBaseUrl(PDO $pdo): string
{
    try {
        $stmt = $pdo->prepare(
            "SELECT setting_value FROM site_settings WHERE setting_key = ? LIMIT 1"
        );
        $stmt->execute(['seo_canonical_url']);
        $configuredUrl = trim((string) ($stmt->fetchColumn() ?: ''));

        if ($configuredUrl !== '') {
            $parts = parse_url($configuredUrl);
            if (
                is_array($parts) &&
                isset($parts['scheme'], $parts['host']) &&
                in_array(strtolower($parts['scheme']), ['http', 'https'], true) &&
                !isset($parts['user']) &&
                !isset($parts['pass'])
            ) {
                $path = isset($parts['path']) ? rtrim($parts['path'], '/') : '';
                return strtolower($parts['scheme']) . '://' . $parts['host'] . $path;
            }
        }
    } catch (Throwable $exception) {
        error_log('DSPARROT sitemap canonical URL lookup failed: ' . $exception->getMessage());
    }

    $isHttps = (
        (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
        (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ||
        ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443)
    );

    $protocol = $isHttps ? 'https' : 'http';
    $host = preg_replace('/[^a-zA-Z0-9.\-:]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $basePath = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/')));
    $basePath = rtrim($basePath, '/');

    return $protocol . '://' . $host . $basePath;
}

$baseUrl = sitemapBaseUrl($pdo);

try {
    $categoryQuery = $pdo->query("
        SELECT slug
        FROM categories
        WHERE slug IS NOT NULL
          AND slug <> ''
        ORDER BY name ASC
    ");
    $categories = $categoryQuery->fetchAll(PDO::FETCH_ASSOC);

    $articleQuery = $pdo->query("
        SELECT slug, published_at, updated_at, created_at
        FROM articles
        WHERE status = 'published'
          AND (published_at IS NULL OR published_at <= NOW())
          AND slug IS NOT NULL
          AND slug <> ''
        ORDER BY COALESCE(published_at, created_at) DESC
    ");
    $articles = $articleQuery->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    error_log('DSPARROT sitemap generation failed: ' . $exception->getMessage());
    http_response_code(500);
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"></urlset>';
    exit;
}

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
    <url>
        <loc><?= sitemapXmlEscape($baseUrl . '/') ?></loc>
        <changefreq>daily</changefreq>
        <priority>1.0</priority>
    </url>

    <url>
        <loc><?= sitemapXmlEscape($baseUrl . '/about.php') ?></loc>
        <changefreq>monthly</changefreq>
        <priority>0.6</priority>
    </url>

    <url>
        <loc><?= sitemapXmlEscape($baseUrl . '/contact.php') ?></loc>
        <changefreq>monthly</changefreq>
        <priority>0.5</priority>
    </url>

    <?php foreach ($categories as $category): ?>
        <url>
            <loc><?= sitemapXmlEscape($baseUrl . '/category.php?slug=' . rawurlencode($category['slug'])) ?></loc>
            <changefreq>weekly</changefreq>
            <priority>0.7</priority>
        </url>
    <?php endforeach; ?>

    <?php foreach ($articles as $article): ?>
        <?php
        $lastModified = $article['updated_at'] ?: ($article['published_at'] ?: $article['created_at']);
        $lastModifiedTimestamp = $lastModified ? strtotime((string) $lastModified) : false;
        ?>
        <url>
            <loc><?= sitemapXmlEscape($baseUrl . '/article.php?slug=' . rawurlencode($article['slug'])) ?></loc>
            <?php if ($lastModifiedTimestamp !== false): ?>
                <lastmod><?= sitemapXmlEscape(date('c', $lastModifiedTimestamp)) ?></lastmod>
            <?php endif; ?>
            <changefreq>weekly</changefreq>
            <priority>0.8</priority>
        </url>
    <?php endforeach; ?>
</urlset>
