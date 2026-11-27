<?php



require_once __DIR__ . '/config/database.php';

require_once __DIR__ . '/includes/content-sanitizer.php';



// Start a hardened anonymous session for public comment CSRF protection.
if (session_status() === PHP_SESSION_NONE) {

    ini_set('session.use_strict_mode', '1');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax'
    ]);

    session_start();
}

// Generate a CSRF token for public comments.
if (
    !isset($_SESSION['public_comment_csrf']) ||
    !is_string($_SESSION['public_comment_csrf']) ||
    strlen($_SESSION['public_comment_csrf']) !== 64
) {
    $_SESSION['public_comment_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['public_comment_csrf'];



$error = '';

$commentSuccess = false;



// ========================================

// GET ARTICLE

// ========================================



$slugInput = $_GET['slug'] ?? '';
$slug = is_string($slugInput) ? trim($slugInput) : '';



if ($slug === '') {

    http_response_code(404);

    $article = null;

} else {

    $stmt = $pdo->prepare("

        SELECT

            a.*,

            c.name AS category_name,

            c.slug AS category_slug,

            ad.full_name AS author_name

        FROM articles a

        LEFT JOIN categories c ON a.category_id = c.id

        LEFT JOIN admins ad ON a.author_id = ad.id

        WHERE a.slug = ?

          AND a.status = 'published'

          AND (a.published_at IS NULL OR a.published_at <= NOW())

        LIMIT 1

    ");



    $stmt->execute([$slug]);

    $article = $stmt->fetch();



    if (!$article) {

        http_response_code(404);

    }

}



// ========================================

// PROCESS COMMENT SUBMISSION

// ========================================



if ($article && $_SERVER['REQUEST_METHOD'] === 'POST') {

    $nameInput = $_POST['name'] ?? '';
    $emailInput = $_POST['email'] ?? '';
    $commentInput = $_POST['comment'] ?? '';
    $submittedToken = $_POST['csrf_token'] ?? '';

    try {

        // Reject malformed input types before processing.
        if (
            !is_string($nameInput) ||
            !is_string($emailInput) ||
            !is_string($commentInput) ||
            !is_string($submittedToken)
        ) {
            throw new RuntimeException('Invalid submission. Please try again.');
        }

        // Validate CSRF token.
        if (
            !isset($_SESSION['public_comment_csrf']) ||
            !is_string($_SESSION['public_comment_csrf']) ||
            !hash_equals($_SESSION['public_comment_csrf'], $submittedToken)
        ) {
            throw new RuntimeException(
                'Your session has expired. Refresh the page and try again.'
            );
        }

        $name = trim($nameInput);
        $email = strtolower(trim($emailInput));
        $comment = trim($commentInput);

        if ($name === '' || mb_strlen($name, 'UTF-8') > 100) {
            throw new RuntimeException(
                'Please enter your name (maximum 100 characters).'
            );
        }

        if (
            preg_match('/[\x00-\x1F\x7F]/u', $name) ||
            preg_match('/[\x00-\x1F\x7F]/u', $email)
        ) {
            throw new RuntimeException('Please remove invalid characters from your details.');
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Please enter a valid email address.');
        }

        if (strlen($email) > 190) {
            throw new RuntimeException('Email address is too long.');
        }

        if (
            $comment === '' ||
            mb_strlen($comment, 'UTF-8') > 5000 ||
            strlen($comment) > 20000
        ) {
            throw new RuntimeException(
                'Your comment must contain between 1 and 5,000 characters.'
            );
        }

        // Session-based cooldown helps reduce repeated submissions.
        $lastCommentAt = (int) ($_SESSION['last_public_comment_at'] ?? 0);
        if ($lastCommentAt > 0 && (time() - $lastCommentAt) < 30) {
            throw new RuntimeException(
                'Please wait a little before submitting another comment.'
            );
        }

        // Additional per-email limit: no more than 3 comments in 15 minutes.
        $rateCheck = $pdo->prepare(
            "SELECT COUNT(*) FROM comments
             WHERE email = ?
               AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
        );
        $rateCheck->execute([$email]);

        if ((int) $rateCheck->fetchColumn() >= 3) {
            throw new RuntimeException(
                'You have submitted several comments recently. Please try again later.'
            );
        }

        // Store comments as plain text. Escape them when displaying publicly.
        $commentStmt = $pdo->prepare(
            "INSERT INTO comments (
                article_id, name, email, comment, status, created_at
             ) VALUES (?, ?, ?, ?, 'pending', NOW())"
        );

        $commentStmt->execute([
            $article['id'],
            $name,
            $email,
            $comment
        ]);

        $_SESSION['last_public_comment_at'] = time();
        $_SESSION['public_comment_csrf'] = bin2hex(random_bytes(32));

        // Post/Redirect/Get prevents resubmission on page refresh.
        header(
            'Location: article.php?slug=' . rawurlencode($article['slug']) .
            '&comment=success#comments'
        );
        exit;

    } catch (RuntimeException $e) {

        $error = $e->getMessage();

    } catch (PDOException $e) {

        error_log('Comment submission error: ' . $e->getMessage());
        $error = 'We could not submit your comment. Please try again.';

    } catch (Throwable $e) {

        error_log('Unexpected comment processing error: ' . $e->getMessage());
        $error = 'We could not submit your comment. Please try again.';
    }
}


// ========================================

// COMMENT SUCCESS MESSAGE

// ========================================



$commentSuccess = isset($_GET['comment'])

    && $_GET['comment'] === 'success';



// ========================================

// TRACK ARTICLE VIEWS

// Once per visitor every 24 hours

// ========================================



if ($article) {



    $visitorHash = hash(

        'sha256',

        session_id() . '|' .

        ($_SERVER['REMOTE_ADDR'] ?? '') . '|' .

        ($_SERVER['HTTP_USER_AGENT'] ?? '')

    );



    $viewCheck = $pdo->prepare("

        SELECT id

        FROM article_views

        WHERE article_id = ?

          AND visitor_hash = ?

          AND viewed_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)

        LIMIT 1

    ");



    $viewCheck->execute([

        $article['id'],

        $visitorHash

    ]);



    if (!$viewCheck->fetch()) {



        $viewInsert = $pdo->prepare("

            INSERT INTO article_views (

                article_id,

                visitor_hash,

                viewed_at

            )

            VALUES (?, ?, NOW())

        ");



        $viewInsert->execute([

            $article['id'],

            $visitorHash

        ]);



        $updateViews = $pdo->prepare("

            UPDATE articles

            SET views_count = views_count + 1

            WHERE id = ?

        ");



        $updateViews->execute([$article['id']]);



        $article['views_count']++;

    }

}



// ========================================

// LOAD RELATED AND POPULAR ARTICLES

// ========================================



$relatedArticles = [];

$popularArticles = [];

$approvedComments = [];



if ($article) {



    // Related articles.

    if (!empty($article['category_id'])) {



        $relatedStmt = $pdo->prepare("

            SELECT

                id,

                title,

                slug,

                excerpt,

                featured_image,

                image_alt,

                published_at,

                created_at

            FROM articles

            WHERE category_id = ?

              AND id != ?

              AND status = 'published'

              AND (published_at IS NULL OR published_at <= NOW())

            ORDER BY COALESCE(published_at, created_at) DESC

            LIMIT 4

        ");



        $relatedStmt->execute([

            $article['category_id'],

            $article['id']

        ]);



        $relatedArticles = $relatedStmt->fetchAll();

    }



    // Popular articles.

    $popularStmt = $pdo->prepare("

        SELECT title, slug, views_count

        FROM articles

        WHERE status = 'published'

          AND id != ?

          AND (published_at IS NULL OR published_at <= NOW())

        ORDER BY views_count DESC, published_at DESC

        LIMIT 5

    ");



    $popularStmt->execute([$article['id']]);



    $popularArticles = $popularStmt->fetchAll();



    // Only approved comments are visible publicly.

    $commentsStmt = $pdo->prepare("

        SELECT name, comment, created_at

        FROM comments

        WHERE article_id = ?

          AND status = 'approved'

        ORDER BY created_at DESC

    ");



    $commentsStmt->execute([$article['id']]);



    $approvedComments = $commentsStmt->fetchAll();

}



// ========================================

// PAGE METADATA

// ========================================



if ($article) {



    $pageTitle = !empty($article['meta_title'])

        ? $article['meta_title']

        : $article['title'];



    $pageDescription = !empty($article['meta_description'])

        ? $article['meta_description']

        : $article['excerpt'];



} else {



    $pageTitle = 'Article Not Found | DSPARROT';



    $pageDescription = 'The requested news article could not be found.';

}



// ========================================

// SOCIAL MEDIA PREVIEW METADATA

// ========================================



// Detect HTTPS.

$isHttps = (

    (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')

    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')

);



$protocol = $isHttps ? 'https' : 'http';



// Get and sanitize hostname.

$host = preg_replace(

    '/[^a-zA-Z0-9.\\-:]/',

    '',

    $_SERVER['HTTP_HOST'] ?? 'localhost'

);



// Get website installation directory.

$basePath = str_replace(

    '\\\\',

    '/',

    dirname($_SERVER['SCRIPT_NAME'] ?? '/')

);



$basePath = rtrim($basePath, '/');



$baseUrl = $protocol . '://' . $host . $basePath;



// Default social metadata.

$ogTitle = $pageTitle;

$ogDescription = $pageDescription;

$ogType = 'website';

$ogImage = '';

$articleShareUrl = '';



// Article-specific social metadata.

if ($article) {



    $ogTitle = !empty($article['meta_title'])

        ? $article['meta_title']

        : $article['title'];



    $ogDescription = !empty($article['meta_description'])

        ? $article['meta_description']

        : (

            !empty($article['excerpt'])

                ? $article['excerpt']

                : $article['title']

        );



    $ogType = 'article';



    // Canonical article URL.

    $articleShareUrl = $baseUrl . '/article.php?slug='

        . rawurlencode($article['slug']);



    // Featured image for social previews.

    if (!empty($article['featured_image'])) {



        $imagePath = trim($article['featured_image']);



        if (preg_match('~^https?://~i', $imagePath)) {



            // Already an absolute URL.

            $ogImage = $imagePath;



        } elseif (strpos($imagePath, '//') === 0) {



            // Protocol-relative URL.

            $ogImage = $protocol . ':' . $imagePath;



        } elseif (strpos($imagePath, '/') === 0) {



            // Root-relative URL.

            $ogImage = $protocol . '://' . $host . $imagePath;



        } else {



            // Relative URL.

            $ogImage = $baseUrl . '/' . ltrim($imagePath, '/');

        }

    }

}



// ========================================

// SHARING URLS

// ========================================



$shareUrl = $article

    ? $articleShareUrl

    : '';



$encodedUrl = urlencode($shareUrl);



$encodedTitle = $article

    ? urlencode($article['title'])

    : '';



// ========================================

// LOAD SHARED FUNCTIONS AND HEADER

// ========================================



require_once __DIR__ . '/includes/functions.php';

// Load the three direct-ad campaigns assigned to this article page.
$articleTopAd = getDirectAdvertisement($pdo, 'article_top_banner');
$articleSidebarPrimaryAd = getDirectAdvertisement($pdo, 'article_sidebar_primary');
$articleSidebarSecondaryAd = getDirectAdvertisement($pdo, 'article_sidebar_secondary');




require_once __DIR__ . '/includes/header.php';



?>



<?php if (!$article): ?>



    <!-- ========================================

         ARTICLE NOT FOUND

    ========================================= -->



    <main class="article-not-found">



        <div class="container">



            <h1>Article Not Found</h1>



            <p>

                Sorry, this news article is unavailable

                or may have been removed.

            </p>



            <a href="index.php" class="article-back-button">

                Return to Homepage

            </a>



        </div>



    </main>



<?php else: ?>



<main class="article-page">



    <div class="container">



        <!-- BREADCRUMB -->



        <div class="article-breadcrumb">



            <a href="index.php">Home</a>



            <span>/</span>



            <?php if ($article['category_name']): ?>



                <a href="category.php?slug=<?= urlencode($article['category_slug']) ?>">



                    <?= e($article['category_name']) ?>



                </a>



                <span>/</span>



            <?php endif; ?>



            <span class="breadcrumb-current">

                <?= e($article['title']) ?>

            </span>



        </div>





        <!-- ARTICLE LAYOUT -->



        <div class="article-layout">



            <article class="article-main">





                <!-- ARTICLE HEADER -->



                <header class="article-header">



                    <?php if ($article['category_name']): ?>



                        <a

                            class="article-category"

                            href="category.php?slug=<?= urlencode($article['category_slug']) ?>"

                        >

                            <?= e($article['category_name']) ?>

                        </a>



                    <?php endif; ?>



                    <h1><?= e($article['title']) ?></h1>



                    <?php if (!empty($article['excerpt'])): ?>



                        <p class="article-subtitle">

                            <?= e($article['excerpt']) ?>

                        </p>



                    <?php endif; ?>



                    <div class="article-byline">



                        <div class="article-author">



                            <div>



                                <strong>

                                    <?= e($article['author_name'] ?: 'DSPARROT Editorial Team') ?>

                                </strong>



                                <span>Author</span>



                            </div>



                        </div>



                        <div class="article-date">



                            <span>

                                <?= e(formatArticleDate(

                                    $article['published_at'] ?: $article['created_at']

                                )) ?>

                            </span>





                        </div>



                    </div>



                </header>





                <!-- FEATURED IMAGE -->



                <?php if (!empty($article['featured_image'])): ?>



                    <figure class="article-featured-image">



                        <img

                            src="<?= e($article['featured_image']) ?>"

                            alt="<?= e($article['image_alt'] ?: $article['title']) ?>"

                        >



                        <?php if (!empty($article['image_alt'])): ?>



                            <figcaption>

                                <?= e($article['image_alt']) ?>

                            </figcaption>



                        <?php endif; ?>



                    </figure>



                <?php endif; ?>





                <!-- SOCIAL SHARING -->



                <div class="article-share">



                    <strong>Share this story</strong>



                    <a

                        href="https://wa.me/?text=<?= $encodedTitle ?>%20<?= $encodedUrl ?>"

                        target="_blank"

                        rel="noopener noreferrer"

                        class="share-whatsapp"

                    >

                        WhatsApp

                    </a>



                    <a

                        href="https://www.facebook.com/sharer/sharer.php?u=<?= $encodedUrl ?>"

                        target="_blank"

                        rel="noopener noreferrer"

                        class="share-facebook"

                    >

                        Facebook

                    </a>



                    <a

                        href="https://twitter.com/intent/tweet?text=<?= $encodedTitle ?>&url=<?= $encodedUrl ?>"

                        target="_blank"

                        rel="noopener noreferrer"

                        class="share-x"

                    >

                        X

                    </a>



                </div>





                <!-- ARTICLE CONTENT ADVERTISEMENT -->

                <?php if ($articleTopAd): ?>
                    <?php renderDirectAdvertisement($articleTopAd, 'article-ad-slot article-ad-banner'); ?>
                <?php else: ?>
                    <div class="article-ad-slot article-ad-banner" aria-label="Advertisement">
                        <span class="article-ad-label">ADVERTISEMENT</span>
                        <div class="article-ad-placeholder">
                            <strong>Advertisement Space</strong>
                            <span>Horizontal banner placement</span>
                            <small>970 × 90</small>
                        </div>
                    </div>
                <?php endif; ?>


                <!-- ARTICLE BODY -->



                <div class="article-content">



                    <?= sanitizeArticleHtml($article['content']) ?>



                </div>





                <!-- ARTICLE FOOTER SHARE -->



                <div class="article-footer-share">



                    <span>

                        Enjoyed this story? Share it with others.

                    </span>



                    <a

                        href="https://wa.me/?text=<?= $encodedTitle ?>%20<?= $encodedUrl ?>"

                        target="_blank"

                        rel="noopener noreferrer"

                    >

                        Share on WhatsApp →

                    </a>



                </div>





                <!-- RELATED ARTICLES -->



                <?php if (!empty($relatedArticles)): ?>



                    <section class="related-section">



                        <div class="article-section-heading">

                            <h2>Related Stories</h2>

                        </div>



                        <div class="related-grid">



                            <?php foreach ($relatedArticles as $related): ?>



                                <article class="related-card">



                                    <a href="article.php?slug=<?= urlencode($related['slug']) ?>">



                                        <?php if (!empty($related['featured_image'])): ?>



                                            <img

                                                src="<?= e($related['featured_image']) ?>"

                                                alt="<?= e($related['image_alt'] ?: $related['title']) ?>"

                                                loading="lazy"

                                            >



                                        <?php endif; ?>



                                        <h3>

                                            <?= e($related['title']) ?>

                                        </h3>



                                    </a>



                                    <span>

                                        <?= e(formatArticleDate(

                                            $related['published_at'] ?: $related['created_at']

                                        )) ?>

                                    </span>



                                </article>



                            <?php endforeach; ?>



                        </div>



                    </section>



                <?php endif; ?>





                <!-- COMMENTS -->



                <section class="comments-section" id="comments">



                    <div class="article-section-heading">



                        <h2>

                            Comments (<?= count($approvedComments) ?>)

                        </h2>



                    </div>



                    <p class="comments-intro">

                        Share your thoughts about this story.

                        Comments are reviewed before appearing publicly.

                    </p>





                    <?php if ($commentSuccess): ?>



                        <div class="comment-notice comment-success">



                            Thank you! Your comment has been submitted

                            and is awaiting admin approval.



                        </div>



                    <?php endif; ?>





                    <?php if ($error): ?>



                        <div class="comment-notice comment-error">

                            <?= e($error) ?>

                        </div>



                    <?php endif; ?>





                    <!-- COMMENT FORM -->



                    <form method="POST" action="#comments" class="comment-form">


                        <input

                            type="hidden"

                            name="csrf_token"

                            value="<?= e($csrfToken) ?>"

                        >



                        <div class="comment-form-row">



                            <div class="comment-field">



                                <label for="commentName">

                                    Your Name

                                </label>



                                <input

                                    type="text"

                                    id="commentName"

                                    name="name"

                                    maxlength="100"

                                    required

                                >



                            </div>



                            <div class="comment-field">



                                <label for="commentEmail">

                                    Email Address

                                </label>



                                <input

                                    type="email"

                                    id="commentEmail"

                                    name="email"

                                    maxlength="190"

                                    required

                                >



                            </div>



                        </div>





                        <div class="comment-field">



                            <label for="commentText">

                                Your Comment

                            </label>



                            <textarea

                                id="commentText"

                                name="comment"

                                rows="6"

                                maxlength="5000"

                                placeholder="Write your thoughts..."

                                required

                            ></textarea>



                        </div>





                        <button type="submit" class="comment-submit">

                            Submit Comment

                        </button>



                        <small>

                            Your email address will not be displayed publicly.

                        </small>



                    </form>





                    <!-- APPROVED COMMENTS -->



                    <div class="approved-comments">



                        <?php if (!empty($approvedComments)): ?>



                            <?php foreach ($approvedComments as $approved): ?>



                                <div class="approved-comment">



                                    <div class="comment-avatar">



                                        <?= e(strtoupper(substr($approved['name'], 0, 1))) ?>



                                    </div>



                                    <div class="comment-details">



                                        <strong>

                                            <?= e($approved['name']) ?>

                                        </strong>



                                        <span>

                                            <?= e(formatArticleDate($approved['created_at'])) ?>

                                        </span>



                                        <p>

                                            <?= nl2br(e($approved['comment'])) ?>

                                        </p>



                                    </div>



                                </div>



                            <?php endforeach; ?>



                        <?php else: ?>



                            <p class="no-comments">

                                No comments yet. Be the first to share your thoughts.

                            </p>



                        <?php endif; ?>



                    </div>



                </section>



            </article>





            <!-- SIDEBAR -->



            <aside class="article-sidebar">

                <!-- SIDEBAR ADVERTISEMENT -->
                <?php if ($articleSidebarPrimaryAd): ?>
                    <?php renderDirectAdvertisement($articleSidebarPrimaryAd, 'article-ad-slot article-sidebar-ad'); ?>
                <?php else: ?>
                    <div class="article-ad-slot article-sidebar-ad" aria-label="Advertisement">
                        <span class="article-ad-label">ADVERTISEMENT</span>
                        <div class="article-ad-placeholder">
                            <strong>Advertisement Space</strong>
                            <span>Sidebar banner placement</span>
                            <small>300 × 250</small>
                        </div>
                    </div>
                <?php endif; ?>


                <section class="sidebar-panel">



                    <div class="sidebar-heading">

                        <h2>Popular News</h2>

                    </div>



                    <?php if (!empty($popularArticles)): ?>



                        <?php foreach ($popularArticles as $index => $popular): ?>



                            <article class="sidebar-popular">



                                <span class="sidebar-number">



                                    <?= str_pad(

                                        $index + 1,

                                        2,

                                        '0',

                                        STR_PAD_LEFT

                                    ) ?>



                                </span>



                                <div>



                                    <h3>



                                        <a href="article.php?slug=<?= urlencode($popular['slug']) ?>">



                                            <?= e($popular['title']) ?>



                                        </a>



                                    </h3>





                                </div>



                            </article>



                        <?php endforeach; ?>



                    <?php else: ?>



                        <p class="sidebar-empty">

                            No popular articles yet.

                        </p>



                    <?php endif; ?>



                </section>





                <!-- SECOND SIDEBAR ADVERTISEMENT -->
                <?php if ($articleSidebarSecondaryAd): ?>
                    <?php renderDirectAdvertisement($articleSidebarSecondaryAd, 'article-ad-slot article-sidebar-ad'); ?>
                <?php else: ?>
                    <div class="article-ad-slot article-sidebar-ad" aria-label="Advertisement">
                        <span class="article-ad-label">ADVERTISEMENT</span>
                        <div class="article-ad-placeholder">
                            <strong>Advertisement Space</strong>
                            <span>Sidebar banner placement</span>
                            <small>300 × 250</small>
                        </div>
                    </div>
                <?php endif; ?>


                <section class="sidebar-promo">



                    <h2>Stay Informed</h2>



                    <p>

                        Keep up with the latest stories and developments on DSPARROT.

                    </p>



                    <a href="index.php">

                        Explore Latest News →

                    </a>



                </section>



            </aside>



        </div>



    </div>



</main>



<?php endif; ?>





<!-- MAIN JAVASCRIPT -->



<script src="assets/js/main.js"></script>





<!-- WEBSITE FOOTER -->



<?php require_once __DIR__ . '/includes/footer.php'; ?>
