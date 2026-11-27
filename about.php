<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';

// ========================================
// PAGE METADATA
// ========================================

$pageTitle = 'About Us | DSPARROT';

$pageDescription = 'Learn about DSPARROT, our mission, vision and commitment to delivering accurate, reliable and timely news.';

// Load the About page advertisement.
$aboutBottomAd = getDirectAdvertisement($pdo, 'about_bottom_banner');

// ========================================
// LOAD SHARED HEADER
// ========================================

require_once __DIR__ . '/includes/header.php';

?>

<main class="about-page">

    <div class="container">

        <!-- BREADCRUMB -->

        <div class="category-breadcrumb">
            <a href="index.php">Home</a>
            <span>/</span>
            <span>About Us</span>
        </div>


        <!-- HERO SECTION -->

        <section class="about-hero">

            <span class="about-kicker">ABOUT DSPARROT</span>

            <h1>
                Bringing You the Stories
                That Matter.
            </h1>

            <p>
                DSPARROT is a digital news platform committed to keeping
                readers informed about the stories, developments and
                conversations shaping our world.
            </p>

        </section>


        <!-- WHO WE ARE -->

        <section class="about-section">

            <div class="about-section-heading">
                <span>01 — WHO WE ARE</span>
                <h2>Your Source for the Latest News</h2>
            </div>

            <div class="about-section-content">

                <p>
                    DSPARROT is an independent digital news publication
                    focused on delivering news, information and stories
                    across different areas of public interest.
                </p>

                <p>
                    From politics and business to sports, technology,
                    entertainment and international developments, we
                    aim to make important stories accessible to our
                    readers.
                </p>

                <p>
                    Our goal is to provide a platform where readers can
                    discover current events, explore different
                    perspectives and stay connected to what is happening
                    around them.
                </p>

            </div>

        </section>


        <!-- MISSION AND VISION -->

        <section class="about-values">

            <div class="about-value-card">

                <span>02 — OUR MISSION</span>

                <h2>Informing With Purpose</h2>

                <p>
                    Our mission is to deliver timely, accessible and
                    informative news that helps readers understand
                    important events and developments.
                </p>

            </div>


            <div class="about-value-card">

                <span>03 — OUR VISION</span>

                <h2>A Better-Informed World</h2>

                <p>
                    Our vision is to build a trusted digital news
                    destination where people can access relevant
                    information and stay informed about the world.
                </p>

            </div>

        </section>


        <!-- EDITORIAL VALUES -->

        <section class="about-editorial">

            <div class="about-section-heading">

                <span>04 — OUR EDITORIAL VALUES</span>

                <h2>What Guides Our Work</h2>

                <p>
                    The principles we aim to uphold in our approach
                    to news and information.
                </p>

            </div>


            <div class="about-editorial-grid">

                <article>
                    <span>01</span>
                    <h3>Accuracy</h3>
                    <p>
                        We value factual reporting and the importance
                        of checking information before publication.
                    </p>
                </article>


                <article>
                    <span>02</span>
                    <h3>Integrity</h3>
                    <p>
                        We aim to approach stories responsibly,
                        honestly and transparently.
                    </p>
                </article>


                <article>
                    <span>03</span>
                    <h3>Fairness</h3>
                    <p>
                        We recognise the importance of balanced
                        reporting and diverse perspectives.
                    </p>
                </article>


                <article>
                    <span>04</span>
                    <h3>Relevance</h3>
                    <p>
                        We focus on stories and developments that
                        matter to our readers.
                    </p>
                </article>

            </div>

        </section>


        <!-- OUR COVERAGE -->

        <section class="about-coverage">

            <div class="about-section-heading">

                <span>05 — WHAT WE COVER</span>

                <h2>Stories Across Every Interest</h2>

                <p>
                    Explore the topics and categories covered
                    by DSPARROT.
                </p>

            </div>


            <div class="about-coverage-links">

                <?php

                $coverageStmt = $pdo->query("
                    SELECT name, slug
                    FROM categories
                    ORDER BY name ASC
                ");

                $coverageCategories = $coverageStmt->fetchAll(
                    PDO::FETCH_ASSOC
                );

                ?>

                <?php foreach ($coverageCategories as $coverageCategory): ?>

                    <a href="category.php?slug=<?= urlencode($coverageCategory['slug']) ?>">

                        <?= e($coverageCategory['name']) ?>

                        <span>→</span>

                    </a>

                <?php endforeach; ?>

            </div>

        </section>


        <!-- FINAL CTA -->

        <section class="about-cta">

            <span>STAY INFORMED</span>

            <h2>
                The Stories Don't Stop.
                Neither Should Your Curiosity.
            </h2>

            <p>
                Discover the latest stories and stay connected
                with the developments that matter.
            </p>

            <a href="index.php">
                Explore Latest News →
            </a>

        </section>


        <!-- ABOUT PAGE ADVERTISEMENT -->

        <?php if ($aboutBottomAd): ?>
            <?php renderDirectAdvertisement($aboutBottomAd, 'about-ad-slot'); ?>
        <?php else: ?>
            <section class="about-ad-slot" aria-label="Advertisement">
                <span class="about-ad-label">ADVERTISEMENT</span>
                <div class="about-ad-placeholder">
                    <span>AD SPACE</span>
                    <small>970 × 90</small>
                </div>
            </section>
        <?php endif; ?>

    </div>

</main>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

<script src="assets/js/main.js"></script>

</body>
</html>
