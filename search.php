<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';

// ========================================
// GET SEARCH QUERY
// ========================================

$searchQuery = trim($_GET['q'] ?? '');

$articles = [];
$totalArticles = 0;
$totalPages = 0;

$perPage = 9;
$currentPage = max(1, (int)($_GET['page'] ?? 1));

$offset = ($currentPage - 1) * $perPage;

// ========================================
// PAGE METADATA
// ========================================

$pageTitle = $searchQuery !== ''
    ? 'Search Results for "' . $searchQuery . '" | DSPARROT'
    : 'Search News | DSPARROT';

$pageDescription = $searchQuery !== ''
    ? 'Search results for ' . $searchQuery . ' on DSPARROT.'
    : 'Search the latest news and reports on DSPARROT.';

// ========================================
// SEARCH PUBLISHED ARTICLES
// ========================================

if ($searchQuery !== '') {

    $searchTerm = '%' . $searchQuery . '%';

    // ========================================
    // COUNT MATCHING ARTICLES
    // ========================================

    $countStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM articles a

        WHERE a.status = 'published'
          AND a.published_at IS NOT NULL
          AND a.published_at <= NOW()

          AND (
              a.title LIKE :title_term
              OR a.excerpt LIKE :excerpt_term
              OR a.content LIKE :content_term
          )
    ");

    $countStmt->execute([
        ':title_term' => $searchTerm,
        ':excerpt_term' => $searchTerm,
        ':content_term' => $searchTerm
    ]);

    $totalArticles = (int)$countStmt->fetchColumn();

    $totalPages = (int)ceil($totalArticles / $perPage);

    if ($totalPages > 0 && $currentPage > $totalPages) {
        $currentPage = $totalPages;
    }

    $offset = ($currentPage - 1) * $perPage;

    // ========================================
    // FETCH SEARCH RESULTS
    // ========================================

    $articlesStmt = $pdo->prepare("
        SELECT
            a.id,
            a.category_id,
            a.title,
            a.slug,
            a.excerpt,
            a.content,
            a.featured_image,
            a.image_alt,
            a.views_count,
            a.published_at,
            a.created_at,

            c.name AS category_name,

            ad.full_name AS author_name

        FROM articles a

        LEFT JOIN categories c
            ON a.category_id = c.id

        LEFT JOIN admins ad
            ON a.author_id = ad.id

        WHERE a.status = 'published'
          AND a.published_at IS NOT NULL
          AND a.published_at <= NOW()

          AND (
              a.title LIKE :title_term
              OR a.excerpt LIKE :excerpt_term
              OR a.content LIKE :content_term
          )

        ORDER BY
            a.published_at DESC

        LIMIT :limit OFFSET :offset
    ");

    $articlesStmt->bindValue(
        ':title_term',
        $searchTerm,
        PDO::PARAM_STR
    );

    $articlesStmt->bindValue(
        ':excerpt_term',
        $searchTerm,
        PDO::PARAM_STR
    );

    $articlesStmt->bindValue(
        ':content_term',
        $searchTerm,
        PDO::PARAM_STR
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
// LOAD SHARED HEADER
// ========================================

require_once __DIR__ . '/includes/header.php';

?>

<main class="category-page search-page">

    <div class="container">

        <!-- BREADCRUMB -->

        <div class="category-breadcrumb">

            <a href="index.php">Home</a>

            <span>/</span>

            <span>Search</span>

        </div>

        <!-- SEARCH INTRODUCTION -->

        <section class="category-intro">

            <span class="category-kicker">
                DSPARROT SEARCH
            </span>

            <h1>Search News</h1>

            <p>
                Find the latest headlines, reports and stories
                from DSPARROT.
            </p>

            <!-- SEARCH FORM -->

            <form
                action="search.php"
                method="GET"
                class="search-page-form"
            >

                <input
                    type="search"
                    name="q"
                    placeholder="Enter a keyword or article title..."
                    value="<?= e($searchQuery) ?>"
                    aria-label="Search articles"
                    required
                >

                <button type="submit">
                    Search
                </button>

            </form>

            <?php if ($searchQuery !== ''): ?>

                <div class="category-article-count">

                    <?= number_format($totalArticles) ?>

                    <?= $totalArticles === 1
                        ? 'RESULT FOUND'
                        : 'RESULTS FOUND'
                    ?>

                </div>

            <?php endif; ?>

        </section>

        <?php if ($searchQuery === ''): ?>

            <!-- EMPTY SEARCH -->

            <section class="category-empty">

                <h2>What are you looking for?</h2>

                <p>
                    Enter a keyword, topic or article title
                    to discover stories on DSPARROT.
                </p>

            </section>

        <?php elseif (!empty($articles)): ?>

            <!-- SEARCH RESULTS -->

            <section class="category-all-news">

                <div class="category-section-title">

                    <h2>
                        Search Results for
                        "<?= e($searchQuery) ?>"
                    </h2>

                    <span>
                        Page <?= $currentPage ?>
                        of <?= max(1, $totalPages) ?>
                    </span>

                </div>

                

                <!-- SEARCH RESULTS HORIZONTAL ADVERTISEMENT -->
                <?php
                    $searchTopAd = getDirectAdvertisement($pdo, 'search_top_banner');
                    if ($searchTopAd):
                        renderDirectAdvertisement($searchTopAd, 'search-ad-slot search-ad-banner');
                    else:
                ?>
                    <div class="search-ad-slot search-ad-banner" aria-label="Advertisement">
                        <span class="search-ad-label">ADVERTISEMENT</span>
                        <div class="search-ad-placeholder search-ad-placeholder-wide">
                            <span>ADVERTISEMENT SPACE</span>
                            <small>970 × 90 banner placement</small>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="news-grid">

                    <?php $articleIndex = 0; ?>
                    <?php foreach ($articles as $article): ?>

                        <article class="news-card">

                            <a
                                href="article.php?slug=<?= urlencode($article['slug']) ?>"
                            >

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

                                    <?= e(
                                        $article['category_name']
                                        ?: 'News'
                                    ) ?>

                                </span>

                                <h3>

                                    <a href="article.php?slug=<?= urlencode($article['slug']) ?>">

                                        <?= e($article['title']) ?>

                                    </a>

                                </h3>

                                <p class="news-excerpt">

                                    <?= e(
                                        $article['excerpt']
                                        ?: mb_substr(
                                            trim(strip_tags($article['content'])),
                                            0,
                                            160
                                        ) . '...'
                                    ) ?>

                                </p>

                                <div class="news-meta">

                                    By <?= e(
                                        $article['author_name']
                                        ?: 'DSPARROT Editorial Team'
                                    ) ?>

                                    &nbsp; | &nbsp;

                                    <?= e(formatArticleDate(
                                        $article['published_at']
                                    )) ?>

                                </div>

                                <a
                                    href="article.php?slug=<?= urlencode($article['slug']) ?>"
                                    class="category-read-more"
                                >
                                    Read Full Story →
                                </a>

                            </div>

                        </article>


                        <?php
                        $articleIndex++;
                        if ($articleIndex === 3 && count($articles) > 3):
                        ?>
                            <!-- IN-FEED SEARCH ADVERTISEMENT -->
                            <?php
                                $searchFeedAd = getDirectAdvertisement($pdo, 'search_in_feed');
                                if ($searchFeedAd):
                            ?>
                                <div class="search-ad-grid-item">
                                    <?php renderDirectAdvertisement($searchFeedAd, 'search-ad-slot search-ad-inline'); ?>
                                </div>
                            <?php else: ?>
                                <div class="search-ad-grid-item">
                                    <div class="search-ad-slot search-ad-inline" aria-label="Advertisement">
                                        <span class="search-ad-label">ADVERTISEMENT</span>
                                        <div class="search-ad-placeholder search-ad-placeholder-rectangle">
                                            <span>ADVERTISEMENT SPACE</span>
                                            <small>300 × 250 placement</small>
                                        </div>
                                    </div>
                                </div>
                            <?php endif; ?>
                        <?php endif; ?>

                    <?php endforeach; ?>

                </div>

            </section>

            <!-- PAGINATION -->

            <?php if ($totalPages > 1): ?>

                <nav
                    class="category-pagination"
                    aria-label="Search result pages"
                >

                    <?php if ($currentPage > 1): ?>

                        <a href="?q=<?= urlencode($searchQuery) ?>&page=<?= $currentPage - 1 ?>">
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
                            href="?q=<?= urlencode($searchQuery) ?>&page=<?= $page ?>"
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

                        <a href="?q=<?= urlencode($searchQuery) ?>&page=<?= $currentPage + 1 ?>">
                            Next →
                        </a>

                    <?php endif; ?>

                </nav>

            <?php endif; ?>

        <?php else: ?>

            <!-- NO SEARCH RESULTS -->

            <section class="category-empty">

                <h2>No articles found</h2>

                <p>

                    We couldn't find any articles matching

                    <strong>"<?= e($searchQuery) ?>"</strong>.

                </p>

                <p>
                    Try another keyword or a different search phrase.
                </p>

                <a href="index.php">
                    Explore Latest News →
                </a>

            </section>

        <?php endif; ?>

    </div>

</main>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

<script src="assets/js/main.js"></script>

</body>
</html>