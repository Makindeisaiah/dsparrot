<?php

declare(strict_types=1);

require_once __DIR__ . '/config/database.php';

header('Content-Type: application/xml; charset=utf-8');

/** Escape values for XML output. */
function newsSitemapXmlEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

/** Return a configured canonical base URL, or detect the current installation URL. */
function newsSitemapBaseUrl(PDO $pdo): string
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
        error_log('DSPARROT news sitemap canonical URL lookup failed: ' . $exception->getMessage());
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

$baseUrl = newsSitemapBaseUrl($pdo);
$publicationName = 'DSPARROT';

try {
    $settingsStmt = $pdo->prepare(
        "SELECT setting_value FROM site_settings WHERE setting_key = ? LIMIT 1"
    );
    $settingsStmt->execute(['site_name']);
    $configuredSiteName = trim((string) ($settingsStmt->fetchColumn() ?: ''));
    if ($configuredSiteName !== '') {
        $publicationName = $configuredSiteName;
    }

    $stmt = $pdo->prepare("
        SELECT title, slug, published_at
        FROM articles
        WHERE status = 'published'
          AND published_at IS NOT NULL
          AND published_at >= DATE_SUB(NOW(), INTERVAL 2 DAY)
          AND published_at <= NOW()
          AND slug IS NOT NULL
          AND slug <> ''
        ORDER BY published_at DESC
        LIMIT 1000
    ");
    $stmt->execute();
    $articles = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    error_log('DSPARROT news sitemap generation failed: ' . $exception->getMessage());
    http_response_code(500);
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:news="http://www.google.com/schemas/sitemap-news/0.9"></urlset>';
    exit;
}

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
?>
<urlset
    xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"
    xmlns:news="http://www.google.com/schemas/sitemap-news/0.9">

    <?php foreach ($articles as $article): ?>
        <?php
        $publicationTimestamp = strtotime((string) $article['published_at']);
        if ($publicationTimestamp === false) {
            continue;
        }

        $newsTitle = (string) $article['title'];
        if (function_exists('mb_substr')) {
            $newsTitle = mb_substr($newsTitle, 0, 110, 'UTF-8');
        } else {
            $newsTitle = substr($newsTitle, 0, 110);
        }
        ?>
        <url>
            <loc><?= newsSitemapXmlEscape($baseUrl . '/article.php?slug=' . rawurlencode($article['slug'])) ?></loc>
            <news:news>
                <news:publication>
                    <news:name><?= newsSitemapXmlEscape($publicationName) ?></news:name>
                    <news:language>en</news:language>
                </news:publication>
                <news:publication_date><?= date('c', $publicationTimestamp) ?></news:publication_date>
                <news:title><?= newsSitemapXmlEscape($newsTitle) ?></news:title>
            </news:news>
        </url>
    <?php endforeach; ?>
</urlset>
