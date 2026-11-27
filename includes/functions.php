<?php

require_once __DIR__ . '/../config/database.php';

/** Get published articles. */
function getPublishedArticles(PDO $pdo, int $limit = 10): array
{
    $limit = max(1, min($limit, 100));
    $sql = "
        SELECT a.*, c.name AS category_name, c.slug AS category_slug,
               ad.full_name AS author_name
        FROM articles a
        LEFT JOIN categories c ON a.category_id = c.id
        LEFT JOIN admins ad ON a.author_id = ad.id
        WHERE a.status = 'published'
          AND (a.published_at IS NULL OR a.published_at <= NOW())
        ORDER BY COALESCE(a.published_at, a.created_at) DESC
        LIMIT $limit
    ";
    return $pdo->query($sql)->fetchAll();
}

/** Get featured article. */
function getFeaturedArticle(PDO $pdo): ?array
{
    $sql = "
        SELECT a.*, c.name AS category_name, c.slug AS category_slug,
               ad.full_name AS author_name
        FROM articles a
        LEFT JOIN categories c ON a.category_id = c.id
        LEFT JOIN admins ad ON a.author_id = ad.id
        WHERE a.status = 'published' AND a.is_featured = 1
          AND (a.published_at IS NULL OR a.published_at <= NOW())
        ORDER BY COALESCE(a.published_at, a.created_at) DESC LIMIT 1
    ";
    $result = $pdo->query($sql)->fetch();
    return $result ?: null;
}

/** Get breaking news. */
function getBreakingNews(PDO $pdo, int $limit = 5): array
{
    $limit = max(1, min($limit, 20));
    $sql = "SELECT id, title, slug FROM articles
            WHERE status = 'published' AND is_breaking = 1
              AND (published_at IS NULL OR published_at <= NOW())
            ORDER BY COALESCE(published_at, created_at) DESC LIMIT $limit";
    return $pdo->query($sql)->fetchAll();
}

/** Get categories. */
function getCategories(PDO $pdo): array
{
    $sql = "
        SELECT c.id, c.name, c.slug, COUNT(a.id) AS article_count
        FROM categories c
        LEFT JOIN articles a ON a.category_id = c.id
          AND a.status = 'published'
          AND (a.published_at IS NULL OR a.published_at <= NOW())
        GROUP BY c.id, c.name, c.slug ORDER BY c.name ASC
    ";
    return $pdo->query($sql)->fetchAll();
}

/** Get popular articles. */
function getPopularArticles(PDO $pdo, int $limit = 5): array
{
    $limit = max(1, min($limit, 20));
    $sql = "
        SELECT a.*, c.name AS category_name, c.slug AS category_slug
        FROM articles a LEFT JOIN categories c ON a.category_id = c.id
        WHERE a.status = 'published'
          AND (a.published_at IS NULL OR a.published_at <= NOW())
        ORDER BY a.views_count DESC, a.created_at DESC LIMIT $limit
    ";
    return $pdo->query($sql)->fetchAll();
}

/** Safely display text. */
if (!function_exists('e')) {
    function e($value) {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

/** Format article date. */
function formatArticleDate(?string $date): string
{
    if (!$date) return '';
    $timestamp = strtotime($date);
    return $timestamp === false ? '' : date('M j, Y', $timestamp);
}

/** Get article image URL. */
function articleImage(?string $image): string
{
    if (!$image) return 'assets/images/default-news.jpg';
    return $image;
}

/**
 * Retrieve one eligible direct advertisement for a configured placement.
 * A campaign must be active, fully paid, within its schedule, and assigned
 * to an enabled placement whose provider is set to direct.
 */
function getDirectAdvertisement(PDO $pdo, string $placementKey): ?array
{
    static $loaded = [];

    if (array_key_exists($placementKey, $loaded)) {
        return $loaded[$placementKey];
    }

    try {
        $stmt = $pdo->prepare("
            SELECT
                a.id,
                a.title,
                a.image_path,
                a.destination_url,
                a.alt_text,
                p.placement_key,
                p.width_px,
                p.height_px
            FROM advertisements a
            INNER JOIN ad_placements p ON p.id = a.placement_id
            WHERE p.placement_key = :placement_key
              AND p.provider = 'direct'
              AND p.is_enabled = 1
              AND a.status = 'active'
              AND a.payment_status = 'paid'
              AND a.starts_at <= NOW()
              AND a.ends_at >= NOW()
            ORDER BY a.created_at DESC
            LIMIT 1
        ");
        $stmt->execute([':placement_key' => $placementKey]);
        $ad = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($ad) {
            // Record one impression when this placement is rendered.
            $visitorHash = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? '') . '|' . (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
            $event = $pdo->prepare("
                INSERT INTO ad_events (advertisement_id, event_type, visitor_hash, page_url)
                VALUES (:advertisement_id, 'impression', :visitor_hash, :page_url)
            ");
            $event->execute([
                ':advertisement_id' => (int)$ad['id'],
                ':visitor_hash' => $visitorHash,
                ':page_url' => substr((string)($_SERVER['REQUEST_URI'] ?? ''), 0, 1000)
            ]);

            $count = $pdo->prepare("UPDATE advertisements SET impressions = impressions + 1 WHERE id = :id");
            $count->execute([':id' => (int)$ad['id']]);
        }

        $loaded[$placementKey] = $ad;
        return $ad;
    } catch (PDOException $e) {
        error_log('DSPARROT advertisement retrieval error: ' . $e->getMessage());
        $loaded[$placementKey] = null;
        return null;
    }
}

/** Build a root-relative URL for an uploaded advertisement image. */
function advertisementImageUrl(?string $imagePath): string
{
    $imagePath = trim((string)$imagePath);
    if ($imagePath === '') {
        return '';
    }

    // Uploaded campaign images are stored as root-relative paths.
    if (preg_match('~^https?://~i', $imagePath)) {
        return $imagePath;
    }

    return ltrim(str_replace('\\', '/', $imagePath), '/');
}

/** Return the tracked click URL for an advertisement. */
function advertisementClickUrl(int $advertisementId): string
{
    return 'ad-click.php?id=' . $advertisementId;
}

/** Render a direct advertisement image/link for a public placement. */
function renderDirectAdvertisement(?array $ad, string $class = 'site-ad'): void
{
    if (!$ad) {
        return;
    }

    $imageUrl = advertisementImageUrl($ad['image_path'] ?? '');
    $clickUrl = advertisementClickUrl((int)$ad['id']);
    if ($imageUrl === '') {
        return;
    }

    $alt = trim((string)($ad['alt_text'] ?? ''));
    if ($alt === '') {
        $alt = (string)($ad['title'] ?? 'Advertisement');
    }

    echo '<a class="' . e($class) . '" href="' . e($clickUrl) . '" target="_blank" rel="sponsored noopener noreferrer" aria-label="' . e($alt) . '">';
    echo '<img src="' . e($imageUrl) . '" alt="' . e($alt) . '" loading="lazy">';
    echo '</a>';
}
