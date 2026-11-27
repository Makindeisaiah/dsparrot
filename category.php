<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';

// ========================================
// GET SELECTED CATEGORY
// ========================================

$slug = trim($_GET['slug'] ?? '');

$category = null;
$articles = [];
$totalArticles = 0;
$totalPages = 0;

$perPage = 9;
$currentPage = max(1, (int)($_GET['page'] ?? 1));

if ($slug !== '') {

    $categoryStmt = $pdo->prepare("
        SELECT id, name, slug, description
        FROM categories
        WHERE slug = :slug
        LIMIT 1
    ");

    $categoryStmt->execute([
        ':slug' => $slug
    ]);

    $category = $categoryStmt->fetch(PDO::FETCH_ASSOC);
}

// ========================================
// CATEGORY NOT FOUND
// ========================================

if (!$category) {

    http_response_code(404);

} else {

    // ========================================
    // COUNT PUBLISHED ARTICLES
    // ========================================

    $countStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM articles
        WHERE category_id = :category_id
          AND status = 'published'
          AND (
              published_at IS NULL
              OR published_at <= NOW()
          )
    ");

    $countStmt->execute([
        ':category_id' => (int)$category['id']
    ]);

    $totalArticles = (int)$countStmt->fetchColumn();

    $totalPages = (int)ceil($totalArticles / $perPage);

    if ($totalPages > 0 && $currentPage > $totalPages) {
        $currentPage = $totalPages;
    }

    $offset = ($currentPage - 1) * $perPage;

    // ========================================
    // FETCH ARTICLES FOR SELECTED CATEGORY
    // ========================================

    $articlesStmt = $pdo->prepare("
        SELECT
            a.id,
            a.category_id,
            a.title,
            a.slug,
            a.excerpt,
            a.featured_image,
            a.image_alt,
            a.published_at,
            a.created_at,
            ad.full_name AS author_name

        FROM articles a

        LEFT JOIN admins ad
            ON a.author_id = ad.id

        WHERE a.category_id = :category_id
          AND a.status = 'published'
          AND (
              a.published_at IS NULL
              OR a.published_at <= NOW()
          )

        ORDER BY
            COALESCE(a.published_at, a.created_at) DESC

        LIMIT :limit OFFSET :offset
    ");

    $articlesStmt->bindValue(
        ':category_id',
        (int)$category['id'],
        PDO::PARAM_INT
    );

    $articlesStmt->bindValue(
        ':limit',
        $perPage,
        PDO::PARAM_INT
    );

    $articlesStmt->bindValue(
        ':offset',
        $offset,
        PDO::PARAM_INT
    );

    $articlesStmt->execute();

    $articles = $articlesStmt->fetchAll(PDO::FETCH_ASSOC);
}

// ========================================
// CURRENT CATEGORY FOR HEADER NAVIGATION
// ========================================

$currentCategorySlug = $category
    ? $category['slug']
    : '';

// ========================================
// PAGE METADATA
// ========================================

$categoryDescription = trim($category['description'] ?? '');

$pageTitle = $category
    ? (
        $category['name'] === 'News'
            ? 'News | DSPARROT'
            : $category['name'] . ' News | DSPARROT'
    )
    : 'Category Not Found | DSPARROT';

$pageDescription = $category
    ? (
        $categoryDescription !== ''
            ? $categoryDescription
            : (
                strtolower($category['name']) === 'news'
                    ? 'Latest headlines, reports and developments on DSPARROT.'
                    : 'Latest ' . $category['name'] . ' news and updates on DSPARROT.'
            )
    )
    : 'The requested news category could not be found.';

// Load shared header.
require_once __DIR__ . '/includes/header.php';

?>

<main class="category-page">

    <div class="container">

        <?php if (!$category): ?>

            <!-- CATEGORY NOT FOUND -->

            <section class="category-not-found">

                <h1>Category Not Found</h1>

                <p>
                    The category you're looking for does not exist
                    or may have been removed.
                </p>

                <a href="index.php">
                    Return to Homepage →
                </a>

            </section>

        <?php else: ?>

            <!-- BREADCRUMB -->

            <div class="category-breadcrumb">

                <a href="index.php">Home</a>

                <span>/</span>

                <span><?= e($category['name']) ?></span>

            </div>


            <!-- CATEGORY INTRODUCTION -->

            <section class="category-intro">

                <span class="category-kicker">
                    DSPARROT NEWS
                </span>

                <h1>
                    <?= e(
                        strtolower($category['name']) === 'news'
                            ? 'News'
                            : $category['name'] . ' News'
                    ) ?>
                </h1>

                <p>
                    <?= e(
                        $categoryDescription !== ''
                            ? $categoryDescription
                            : (
                                strtolower($category['name']) === 'news'
                                    ? 'Stay updated with the latest headlines, reports and developments.'
                                    : 'Stay updated with the latest ' .
                                      $category['name'] .
                                      ' news, reports and developments.'
                            )
                    ) ?>
                </p>

                <div class="category-article-count">

                    <?= number_format($totalArticles) ?>

                    <?= $totalArticles === 1 ? 'ARTICLE' : 'ARTICLES' ?>

                </div>

            </section>


            <?php if (!empty($articles)): ?>

                <?php

                // First article on page one is the featured story.
                $featured = $currentPage === 1
                    ? $articles[0]
                    : null;

                // Do not display the featured story twice.
                $displayArticles = $currentPage === 1
                    ? array_slice($articles, 1)
                    : $articles;

                ?>


                <!-- FEATURED CATEGORY STORY -->

                <?php if ($featured): ?>

                    <section class="category-featured">

                        <div class="category-section-title">

                            <h2>Latest Story</h2>

                        </div>

                        <div class="category-featured-grid">

                            <a
                                href="article.php?slug=<?= urlencode($featured['slug']) ?>"
                                class="category-featured-image"
                            >

                                <?php if (!empty($featured['featured_image'])): ?>

                                    <img
                                        src="<?= e(articleImage($featured['featured_image'])) ?>"
                                        alt="<?= e(
                                            $featured['image_alt']
                                            ?: $featured['title']
                                        ) ?>"
                                    >

                                <?php else: ?>

                                    <div class="category-image-placeholder">
                                        DSPARROT
                                    </div>

                                <?php endif; ?>

                            </a>


                            <div class="category-featured-content">

                                <span class="news-category">
                                    <?= e($category['name']) ?>
                                </span>

                                <h2>
                                    <a href="article.php?slug=<?= urlencode($featured['slug']) ?>">
                                        <?= e($featured['title']) ?>
                                    </a>
                                </h2>

                                <p>
                                    <?= e($featured['excerpt'] ?? '') ?>
                                </p>

                                <div class="news-meta">

                                    By <?= e(
                                        $featured['author_name']
                                        ?: 'DSPARROT Editorial Team'
                                    ) ?>

                                    &nbsp; | &nbsp;

                                    <?= e(formatArticleDate(
                                        $featured['published_at']
                                        ?: $featured['created_at']
                                    )) ?>

                                </div>

                                <a
                                    href="article.php?slug=<?= urlencode($featured['slug']) ?>"
                                    class="category-read-more"
                                >
                                    Read Full Story →
                                </a>

                            </div>

                        </div>

                    </section>

                <?php endif; ?>


                <!-- CATEGORY PAGE HORIZONTAL ADVERTISEMENT -->
                <?php
                    $categoryTopAd = getDirectAdvertisement($pdo, 'category_top_banner');
                    if ($categoryTopAd):
                        renderDirectAdvertisement($categoryTopAd, 'category-ad-slot category-ad-banner');
                    else:
                ?>
                    <div class="category-ad-slot category-ad-banner" aria-label="Advertisement">
                        <span class="category-ad-label">ADVERTISEMENT</span>
                        <div class="category-ad-placeholder category-ad-placeholder-wide">
                            <strong>Advertisement Space</strong>
                            <span>Category page banner placement</span>
                            <small>970 × 90</small>
                        </div>
                    </div>
                <?php endif; ?>


                <!-- CATEGORY ARTICLE GRID -->

                <section class="category-all-news">

                    <div class="category-section-title">

                        <h2>
                            <?= $currentPage === 1
                                ? 'More ' . e($category['name']) . ' Stories'
                                : e($category['name']) . ' Stories'
                            ?>
                        </h2>

                        <span>
                            Page <?= $currentPage ?>
                            of <?= max(1, $totalPages) ?>
                        </span>

                    </div>


                    <?php if (!empty($displayArticles)): ?>

                        <div class="news-grid">

                            <?php foreach ($displayArticles as $articleIndex => $article): ?>

                                <article class="news-card">

                                    <a href="article.php?slug=<?= urlencode($article['slug']) ?>">

                                        <?php if (!empty($article['featured_image'])): ?>

                                            <img
                                                class="news-card-image"
                                                src="<?= e(articleImage($article['featured_image'])) ?>"
                                                alt="<?= e(
                                                    $article['image_alt']
                                                    ?: $article['title']
                                                ) ?>"
                                                loading="lazy"
                                            >

                                        <?php else: ?>

                                            <div class="category-card-placeholder">
                                                DSPARROT
                                            </div>

                                        <?php endif; ?>

                                    </a>


                                    <div class="news-card-content">

                                        <span class="news-category">
                                            <?= e($category['name']) ?>
                                        </span>

                                        <h3>
                                            <a href="article.php?slug=<?= urlencode($article['slug']) ?>">
                                                <?= e($article['title']) ?>
                                            </a>
                                        </h3>

                                        <p class="news-excerpt">
                                            <?= e($article['excerpt'] ?? '') ?>
                                        </p>

                                        <div class="news-meta">

                                            By <?= e(
                                                $article['author_name']
                                                ?: 'DSPARROT Editorial Team'
                                            ) ?>

                                            &nbsp; | &nbsp;

                                            <?= e(formatArticleDate(
                                                $article['published_at']
                                                ?: $article['created_at']
                                            )) ?>

                                        </div>

                                    </div>

                                </article>

                                <?php if ($articleIndex === 2): ?>
                                    <?php
                                        $categoryFeedAd = getDirectAdvertisement($pdo, 'category_in_feed');
                                        if ($categoryFeedAd):
                                            renderDirectAdvertisement($categoryFeedAd, 'category-ad-slot category-feed-ad');
                                        else:
                                    ?>
                                        <div class="category-ad-slot category-feed-ad" aria-label="Advertisement">
                                            <span class="category-ad-label">ADVERTISEMENT</span>
                                            <div class="category-ad-placeholder category-ad-placeholder-rectangle">
                                                <strong>Advertisement Space</strong>
                                                <span>In-feed category advertisement</span>
                                                <small>300 × 250</small>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                <?php endif; ?>

                            <?php endforeach; ?>

                        </div>

                    <?php elseif (!$featured): ?>

                        <p class="category-no-more">
                            No more articles available on this page.
                        </p>

                    <?php endif; ?>

                </section>


                <!-- PAGINATION -->

                <?php if ($totalPages > 1): ?>

                    <nav
                        class="category-pagination"
                        aria-label="Category pages"
                    >

                        <?php if ($currentPage > 1): ?>

                            <a href="?slug=<?= urlencode($slug) ?>&page=<?= $currentPage - 1 ?>">
                                ← Previous
                            </a>

                        <?php endif; ?>


                        <?php

                        $startPage = max(1, $currentPage - 2);

                        $endPage = min(
                            $totalPages,
                            $currentPage + 2
                        );

                        ?>


                        <?php for (
                            $page = $startPage;
                            $page <= $endPage;
                            $page++
                        ): ?>

                            <a
                                href="?slug=<?= urlencode($slug) ?>&page=<?= $page ?>"
                                class="<?= $page === $currentPage ? 'active' : '' ?>"
                                <?= $page === $currentPage
                                    ? 'aria-current="page"'
                                    : ''
                                ?>
                            >
                                <?= $page ?>
                            </a>

                        <?php endfor; ?>


                        <?php if ($currentPage < $totalPages): ?>

                            <a href="?slug=<?= urlencode($slug) ?>&page=<?= $currentPage + 1 ?>">
                                Next →
                            </a>

                        <?php endif; ?>

                    </nav>

                <?php endif; ?>


            <?php else: ?>

                <!-- EMPTY CATEGORY -->

                <section class="category-empty">

                    <h2>
                        No articles in this category yet
                    </h2>

                    <p>
                        New stories will appear here when they are published.
                    </p>

                    <a href="index.php">
                        Explore Other News →
                    </a>

                </section>

            <?php endif; ?>

        <?php endif; ?>

    </div>

</main>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

<script src="assets/js/main.js"></script>

</body>
</html>
