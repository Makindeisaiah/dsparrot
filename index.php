<?php

require_once __DIR__ . '/includes/functions.php';

// Fetch homepage content
$featuredArticle = getFeaturedArticle($pdo);
$breakingNews = getBreakingNews($pdo, 5);
$latestArticles = getPublishedArticles($pdo, 10);
$popularArticles = getPopularArticles($pdo, 5);
$categories = getCategories($pdo);

// Load eligible direct advertisements for homepage placements.
$homeTopAd = getDirectAdvertisement($pdo, 'home_top_banner');
$homeSidebarAd = getDirectAdvertisement($pdo, 'home_sidebar');

// Always put the newest published articles first in the carousel.
$heroArticles = array_slice($latestArticles, 0, 5);

// Use the newest article as the lead story.
$featuredArticle = $heroArticles[0] ?? null;

// Keep the lead story out of the separate Latest News grid.
if ($featuredArticle) {
    $latestArticles = array_values(array_filter(
        $latestArticles,
        fn($article) => (int)$article['id'] !== (int)$featuredArticle['id']
    ));
}

// Build the homepage hero carousel from the featured story and latest articles.
$heroArticles = [];

if ($featuredArticle) {
    $heroArticles[] = $featuredArticle;
}

foreach ($latestArticles as $heroArticle) {
    if (!$featuredArticle || (int)$heroArticle['id'] !== (int)$featuredArticle['id']) {
        $heroArticles[] = $heroArticle;
    }
    if (count($heroArticles) >= 5) {
        break;
    }
}

// Keep the featured article out of the separate Latest News grid.
if ($featuredArticle) {
    $latestArticles = array_values(array_filter(
        $latestArticles,
        fn($article) => (int)$article['id'] !== (int)$featuredArticle['id']
    ));
}

// Load shared header
require_once __DIR__ . '/includes/header.php';

?>

<style>
.homepage-live-ad { display:flex; justify-content:center; align-items:center; padding:0; background:transparent; }
.homepage-ad-link { display:block; width:min(100%, 970px); line-height:0; }
.homepage-ad-link img { display:block; width:100%; height:auto; max-height:120px; object-fit:contain; }
.sidebar-live-ad { padding:0 !important; background:transparent !important; border:0 !important; }
.homepage-sidebar-ad-link { display:block; width:100%; line-height:0; }
.homepage-sidebar-ad-link img { display:block; width:100%; height:auto; aspect-ratio:300 / 250; object-fit:contain; }

/* Homepage featured-news carousel */
.home-featured-carousel { position:relative; width:100%; overflow:hidden; border-radius:8px; background:#071426; }
.home-featured-track { position:relative; min-height:clamp(360px, 48vw, 560px); }
.home-featured-slide { position:absolute; inset:0; display:flex; align-items:flex-end; opacity:0; visibility:hidden; transition:opacity .65s ease, visibility .65s ease; }
.home-featured-slide.is-active { opacity:1; visibility:visible; z-index:1; }
.home-featured-slide::before { content:""; position:absolute; inset:0; background:linear-gradient(180deg, rgba(3,12,27,.02) 18%, rgba(3,12,27,.28) 48%, rgba(3,12,27,.96) 100%); z-index:1; }
.home-featured-slide-image { position:absolute; inset:0; width:100%; height:100%; object-fit:cover; }
.home-featured-content { position:relative; z-index:2; width:min(100%, 900px); padding:clamp(24px, 5vw, 54px); color:#fff; }
.home-featured-category { display:inline-flex; align-items:center; padding:9px 18px; margin-bottom:18px; border-radius:30px; background:#356df2; color:#fff; font-size:13px; font-weight:700; letter-spacing:1.4px; text-transform:uppercase; }
.home-featured-title {
    margin: 0 0 16px;
    max-width: 850px;
    font-family: 'Playfair Display', serif;
    font-size: clamp(24px, 3.2vw, 38px);
    line-height: 1.2;
    font-weight: 800;
}
.home-featured-title a { color:#fff; text-decoration:none; }
.home-featured-title a:hover { color:#f0f3ff; }
.home-featured-meta { display:flex; flex-wrap:wrap; align-items:center; gap:10px; color:rgba(255,255,255,.88); font-size:14px; text-transform:uppercase; letter-spacing:.5px; }
.home-featured-meta .home-featured-author { font-weight:700; color:#fff; }
.home-featured-controls { position:absolute; z-index:3; right:24px; bottom:24px; display:flex; align-items:center; gap:9px; }
.home-featured-arrow { display:grid; place-items:center; width:42px; height:42px; border:1px solid rgba(255,255,255,.65); border-radius:50%; background:rgba(5,15,31,.45); color:#fff; font-size:23px; cursor:pointer; transition:background .2s ease; }
.home-featured-arrow:hover, .home-featured-arrow:focus-visible { background:#e73549; outline:none; }
.home-featured-dots { display:flex; align-items:center; gap:7px; margin-right:5px; }
.home-featured-dot { width:9px; height:9px; padding:0; border:0; border-radius:50%; background:rgba(255,255,255,.55); cursor:pointer; }
.home-featured-dot.is-active { width:24px; border-radius:10px; background:#fff; }
@media (max-width:640px) {
    .home-featured-carousel { border-radius:5px; }
    .home-featured-track { min-height:440px; }
    .home-featured-content { padding:22px 18px 82px; }
    .home-featured-title { font-size:clamp(22px, 6vw, 29px); line-height:1.2; margin-bottom:13px; }
    .home-featured-category { margin-bottom:13px; padding:8px 15px; font-size:11px; }
    .home-featured-meta { font-size:11px; gap:7px; }
    .home-featured-controls { right:15px; bottom:15px; }
    .home-featured-arrow { width:36px; height:36px; font-size:20px; }
}
@media (prefers-reduced-motion: reduce) {
    .home-featured-slide { transition:none; }
}
</style>

<main>

    
    <!-- BREAKING NEWS MARQUEE -->
    <?php if (!empty($breakingNews)): ?>
    <section class="breaking-section">
    <div class="container breaking-inner">

        <span class="breaking-label">BREAKING NEWS</span>

        <div class="breaking-marquee">
            <div class="breaking-track">

                <?php for ($copy = 0; $copy < 2; $copy++): ?>
                    <div class="breaking-group" aria-hidden="<?= $copy === 1 ? 'true' : 'false' ?>">

                        <?php foreach ($breakingNews as $breaking): ?>

                            <a href="article.php?slug=<?= urlencode($breaking['slug']) ?>">
                                <?= e($breaking['title']) ?>
                            </a>

                            <span class="breaking-separator">◆</span>

                        <?php endforeach; ?>

                    </div>
                <?php endfor; ?>

            </div>
        </div>

    </div>
    </section>
    <?php endif; ?>



    <div class="homepage-layout">
        <div class="homepage-main">

    <!-- DYNAMIC FEATURED NEWS CAROUSEL -->
    <section class="hero-section">
        <div class="container">
            <?php if (!empty($heroArticles)): ?>
                <div class="home-featured-carousel" data-home-featured-carousel aria-label="Featured news stories">
                    <div class="home-featured-track">
                        <?php foreach ($heroArticles as $slideIndex => $heroArticle): ?>
                            <article class="home-featured-slide<?= $slideIndex === 0 ? ' is-active' : '' ?>" data-home-featured-slide aria-hidden="<?= $slideIndex === 0 ? 'false' : 'true' ?>">
                                <img
                                    class="home-featured-slide-image"
                                    src="<?= e(articleImage($heroArticle['featured_image'])) ?>"
                                    alt="<?= e($heroArticle['image_alt'] ?: $heroArticle['title']) ?>"
                                    <?= $slideIndex === 0 ? 'fetchpriority="high"' : 'loading="lazy"' ?>
                                >
                                <div class="home-featured-content">
                                    <span class="home-featured-category"><?= e($heroArticle['category_name'] ?? 'News') ?></span>
                                    <h1 class="home-featured-title">
                                        <a href="article.php?slug=<?= urlencode($heroArticle['slug']) ?>"><?= e($heroArticle['title']) ?></a>
                                    </h1>
                                    <div class="home-featured-meta">
                                        <span class="home-featured-author"><?= e($heroArticle['author_name'] ?? 'DSPARROT Editorial Team') ?></span>
                                        <span aria-hidden="true">|</span>
                                        <time><?= e(formatArticleDate($heroArticle['published_at'] ?? $heroArticle['created_at'])) ?></time>
                                    </div>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>

                    <?php if (count($heroArticles) > 1): ?>
                        <div class="home-featured-controls" aria-label="Featured story controls">
                            <div class="home-featured-dots">
                                <?php foreach ($heroArticles as $dotIndex => $heroArticle): ?>
                                    <button type="button" class="home-featured-dot<?= $dotIndex === 0 ? ' is-active' : '' ?>" data-home-featured-dot="<?= $dotIndex ?>" aria-label="Show featured story <?= $dotIndex + 1 ?>" aria-current="<?= $dotIndex === 0 ? 'true' : 'false' ?>"></button>
                                <?php endforeach; ?>
                            </div>
                            <button type="button" class="home-featured-arrow" data-home-featured-prev aria-label="Previous story">&#8249;</button>
                            <button type="button" class="home-featured-arrow" data-home-featured-next aria-label="Next story">&#8250;</button>
                        </div>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="empty-news">
                    <h1>Welcome to De Saint’s Parrot</h1>
                    <p>Your trusted source for the latest news and stories.</p>
                    <p>Our latest stories will appear here once they are published.</p>
                </div>
            <?php endif; ?>
        </div>
    </section>


    <!-- HOMEPAGE HORIZONTAL ADVERTISEMENT -->
    <?php if ($homeTopAd): ?>
        <section class="homepage-horizontal-ad homepage-live-ad" aria-label="Advertisement">
            <?php renderDirectAdvertisement($homeTopAd, 'homepage-ad-link'); ?>
        </section>
    <?php else: ?>
        <section class="homepage-horizontal-ad" aria-label="Advertisement">
            <div class="homepage-horizontal-ad-inner">
                <span class="homepage-horizontal-ad-label">Advertisement</span>
                <strong>DSPARROT ADVERTISEMENT SPACE</strong>
                <span class="homepage-horizontal-ad-size">970 × 90 banner</span>
            </div>
        </section>
    <?php endif; ?>

    <!-- LATEST NEWS -->
    <section class="page-section latest-section">
        <div class="container">

            <div class="section-heading">
                <h2>Latest News</h2>
                <span>Stay updated with the latest stories</span>
            </div>

            <?php if (!empty($latestArticles)): ?>

                <div class="news-grid">

                    <?php foreach ($latestArticles as $article): ?>

                        <article class="news-card">

                            <a href="article.php?slug=<?= urlencode($article['slug']) ?>">
                                <img
                                    class="news-card-image"
                                    src="<?= e(articleImage($article['featured_image'])) ?>"
                                    alt="<?= e($article['image_alt'] ?: $article['title']) ?>"
                                    loading="lazy"
                                >
                            </a>

                            <div class="news-card-content">

                                <span class="news-category">
                                    <?= e($article['category_name'] ?? 'News') ?>
                                </span>

                                <h3>
                                    <a href="article.php?slug=<?= urlencode($article['slug']) ?>">
                                        <?= e($article['title']) ?>
                                    </a>
                                </h3>

                                <p class="news-excerpt">
                                    <?= e($article['excerpt']) ?>
                                </p>
                                <div class="news-card-footer">
                                    <div class="news-card-byline">
                                        <span class="news-author">By <?= e($article['author_name'] ?? 'DSPARROT Editorial Team') ?></span>
                                        <span><?= e(formatArticleDate($article['published_at'] ?? $article['created_at'])) ?></span>
                                    </div>
                                </div>

                            </div>

                        </article>

                    <?php endforeach; ?>

                </div>

            <?php else: ?>

                <div class="empty-news">
                    <p>No published articles available yet.</p>
                </div>

            <?php endif; ?>

        </div>
    </section>


    <!-- NEWS CATEGORIES -->
    <?php foreach ($categories as $category): ?>

        <?php
        $categoryQuery = $pdo->prepare("
            SELECT a.*, c.name AS category_name
            FROM articles a
            LEFT JOIN categories c ON a.category_id = c.id
            WHERE a.category_id = ?
              AND a.status = 'published'
              AND (a.published_at IS NULL OR a.published_at <= NOW())
            ORDER BY COALESCE(a.published_at, a.created_at) DESC
            LIMIT 3
        ");

        $categoryQuery->execute([$category['id']]);
        $categoryArticles = $categoryQuery->fetchAll();
        ?>

        <?php if (!empty($categoryArticles)): ?>

            <section class="page-section category-section">
                <div class="container">

                    <div class="section-heading">
                        <h2><?= e($category['name']) ?></h2>

                        <a href="category.php?slug=<?= urlencode($category['slug']) ?>">
                            View All →
                        </a>
                    </div>

                    <div class="news-grid">

                        <?php foreach ($categoryArticles as $article): ?>

                            <article class="news-card">

                                <a href="article.php?slug=<?= urlencode($article['slug']) ?>">
                                    <img
                                        class="news-card-image"
                                        src="<?= e(articleImage($article['featured_image'])) ?>"
                                        alt="<?= e($article['image_alt'] ?: $article['title']) ?>"
                                        loading="lazy"
                                    >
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
                                        <?= e($article['excerpt']) ?>
                                    </p>
                                    <div class="news-card-footer">
                                        <div class="news-card-byline">
                                            <span class="news-author">By <?= e($article['author_name'] ?? 'DSPARROT Editorial Team') ?></span>
                                            <span><?= e(formatArticleDate($article['published_at'] ?? $article['created_at'])) ?></span>
                                        </div>
                                    </div>

                                </div>

                            </article>

                        <?php endforeach; ?>

                    </div>

                </div>
            </section>

        <?php endif; ?>

    <?php endforeach; ?>

        </div><!-- /.homepage-main -->

        <aside class="homepage-sidebar">
            <section class="sidebar-panel">
                <h2 class="sidebar-heading">Most Popular</h2>
                <?php if (!empty($popularArticles)): ?>
                    <div class="sidebar-popular-list">
                        <?php foreach ($popularArticles as $index => $article): ?>
                            <article class="sidebar-popular-item">
                                <span class="sidebar-number"><?= str_pad($index + 1, 2, '0', STR_PAD_LEFT) ?></span>
                                <div>
                                    <span class="news-category"><?= e($article['category_name'] ?? 'News') ?></span>
                                    <h3><a href="article.php?slug=<?= urlencode($article['slug']) ?>"><?= e($article['title']) ?></a></h3>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p class="muted">Popular stories will appear here.</p>
                <?php endif; ?>
            </section>

            <section class="sidebar-panel">
                <h2 class="sidebar-heading">Recent News</h2>
                <?php if (!empty($latestArticles)): ?>
                    <div class="sidebar-recent-list">
                        <?php foreach (array_slice($latestArticles, 0, 5) as $article): ?>
                            <article class="sidebar-recent-item">
                                <a href="article.php?slug=<?= urlencode($article['slug']) ?>">
                                    <img src="<?= e(articleImage($article['featured_image'])) ?>" alt="<?= e($article['image_alt'] ?: $article['title']) ?>" loading="lazy">
                                </a>
                                <h3><a href="article.php?slug=<?= urlencode($article['slug']) ?>"><?= e($article['title']) ?></a></h3>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p class="muted">Recent stories will appear here.</p>
                <?php endif; ?>
            </section>

            <?php if ($homeSidebarAd): ?>
                <div class="sidebar-ad sidebar-live-ad" aria-label="Advertisement">
                    <?php renderDirectAdvertisement($homeSidebarAd, 'homepage-sidebar-ad-link'); ?>
                </div>
            <?php else: ?>
                <div class="sidebar-ad" aria-label="Advertisement">
                    <span>Advertisement</span>
                    <strong>300 × 250</strong>
                    <small>Ad space</small>
                </div>
            <?php endif; ?>
        </aside>
    </div><!-- /.homepage-layout -->

    <?php require_once __DIR__ . '/includes/footer.php'; ?>

</main>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const carousel = document.querySelector('[data-home-featured-carousel]');
    if (!carousel) return;

    const slides = Array.from(carousel.querySelectorAll('[data-home-featured-slide]'));
    const dots = Array.from(carousel.querySelectorAll('[data-home-featured-dot]'));
    const previousButton = carousel.querySelector('[data-home-featured-prev]');
    const nextButton = carousel.querySelector('[data-home-featured-next]');

    if (slides.length <= 1) return;

    let activeIndex = 0;
    let autoplayTimer = null;
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function showSlide(nextIndex) {
        activeIndex = (nextIndex + slides.length) % slides.length;
        slides.forEach(function (slide, index) {
            const active = index === activeIndex;
            slide.classList.toggle('is-active', active);
            slide.setAttribute('aria-hidden', active ? 'false' : 'true');
        });
        dots.forEach(function (dot, index) {
            const active = index === activeIndex;
            dot.classList.toggle('is-active', active);
            dot.setAttribute('aria-current', active ? 'true' : 'false');
        });
    }

    function stopAutoplay() {
        if (autoplayTimer) {
            window.clearInterval(autoplayTimer);
            autoplayTimer = null;
        }
    }

    function startAutoplay() {
        stopAutoplay();
        if (!reducedMotion) {
            autoplayTimer = window.setInterval(function () {
                showSlide(activeIndex + 1);
            }, 5500);
        }
    }

    if (previousButton) previousButton.addEventListener('click', function () {
        showSlide(activeIndex - 1);
        startAutoplay();
    });

    if (nextButton) nextButton.addEventListener('click', function () {
        showSlide(activeIndex + 1);
        startAutoplay();
    });

    dots.forEach(function (dot) {
        dot.addEventListener('click', function () {
            showSlide(Number(dot.getAttribute('data-home-featured-dot')));
            startAutoplay();
        });
    });

    carousel.addEventListener('mouseenter', stopAutoplay);
    carousel.addEventListener('mouseleave', startAutoplay);
    carousel.addEventListener('focusin', stopAutoplay);
    carousel.addEventListener('focusout', startAutoplay);
    startAutoplay();
});
</script>

<script src="assets/js/main.js"></script>

</body>
</html>
