<?php



require_once __DIR__ . '/functions.php';



// ========================================

// LOAD WEBSITE SETTINGS

// ========================================



$settingsQuery = $pdo->query("

    SELECT setting_key, setting_value

    FROM site_settings

");



$siteSettings = [];



foreach ($settingsQuery->fetchAll(PDO::FETCH_ASSOC) as $setting) {

    $siteSettings[$setting['setting_key']] = $setting['setting_value'];

}



$siteName = $siteSettings['site_name'] ?? 'DSPARROT';

$siteTagline = ($siteSettings['site_tagline'] ?? '')
    ?: ($siteSettings['tagline'] ?? 'Your trusted source for the latest news');

$siteLogo = $siteSettings['site_logo'] ?? '';
$siteFavicon = $siteSettings['site_favicon'] ?? '';

// SEO Management settings saved from admin/seo.php.
$seoTitle = trim($siteSettings['seo_title'] ?? '');
$seoDescription = trim($siteSettings['seo_default_description'] ?? '');
$seoCanonicalBase = trim($siteSettings['seo_canonical_url'] ?? '');
$seoOgTitle = trim($siteSettings['seo_og_title'] ?? '');
$seoOgDescription = trim($siteSettings['seo_og_description'] ?? '');
$seoOgImage = trim($siteSettings['seo_og_image'] ?? '');
$seoAllowIndexing = ($siteSettings['seo_allow_indexing'] ?? '1') === '1';
$googleVerification = trim($siteSettings['google_site_verification'] ?? '');
$bingVerification = trim($siteSettings['bing_site_verification'] ?? '');



// ========================================

// LOAD CATEGORIES FOR NAVIGATION

// ========================================



$headerCategories = getCategories($pdo);



// ========================================

// DETECT CURRENT PAGE

// ========================================



$currentPageFile = basename($_SERVER['PHP_SELF'] ?? '');



$isHomePage = (

    $currentPageFile === 'index.php' ||

    $currentPageFile === ''

);



$currentNavCategorySlug = '';



if ($currentPageFile === 'category.php') {

    $currentNavCategorySlug = trim($_GET['slug'] ?? '');

}



// ========================================

// PAGE METADATA

// ========================================



$documentTitle = $pageTitle
    ?? ($seoTitle !== '' ? $seoTitle : ($siteName . ' - ' . $siteTagline));

$legacyDefaultDescription = $siteSettings['default_meta_description']
    ?? $siteSettings['meta_description']
    ?? $siteTagline;

$documentDescription = $pageDescription
    ?? ($seoDescription !== '' ? $seoDescription : $legacyDefaultDescription);



// ========================================

// CANONICAL URL CONFIGURATION

// ========================================



$isHttps = (

    (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')

    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')

);



$protocol = $isHttps ? 'https' : 'http';



$host = $_SERVER['HTTP_HOST'] ?? 'localhost';



// Sanitize hostname.

$host = preg_replace('/[^a-zA-Z0-9.\\-:]/', '', $host);



// Get website installation directory.

$basePath = str_replace(

    '\\\\',

    '/',

    dirname($_SERVER['SCRIPT_NAME'] ?? '/')

);



$basePath = rtrim($basePath, '/');



// Use the configured production canonical domain when one is available.
// Leave this setting blank during localhost development.
$baseUrl = $seoCanonicalBase !== ''
    ? rtrim($seoCanonicalBase, '/') . $basePath
    : $protocol . '://' . $host . $basePath;



// Helper to convert relative image paths into absolute URLs.

$toAbsoluteUrl = function ($path) use ($baseUrl, $protocol, $host) {



    $path = trim((string) $path);



    if ($path === '') {

        return '';

    }



    if (preg_match('/^https?:\\/\\//i', $path)) {

        return $path;

    }



    if (strpos($path, '//') === 0) {

        return $protocol . ':' . $path;

    }



    if (strpos($path, '/') === 0) {

        return $protocol . '://' . $host . $path;

    }



    return $baseUrl . '/' . ltrim($path, '/');

};



// Default canonical URL.

$canonicalUrl = null;



// Homepage.

if ($isHomePage) {



    $canonicalUrl = $baseUrl . '/';



}



// Article page.

elseif ($currentPageFile === 'article.php') {



    $articleSlug = trim($_GET['slug'] ?? '');



    if ($articleSlug !== '') {



        $canonicalUrl = $baseUrl . '/article.php?slug='

            . rawurlencode($articleSlug);



    }



}



// Category page.

elseif ($currentPageFile === 'category.php') {



    $categorySlug = trim($_GET['slug'] ?? '');



    if ($categorySlug !== '') {



        $canonicalUrl = $baseUrl . '/category.php?slug='

            . rawurlencode($categorySlug);



    }



}



// About page.

elseif ($currentPageFile === 'about.php') {



    $canonicalUrl = $baseUrl . '/about.php';



}



// Contact page.

elseif ($currentPageFile === 'contact.php') {



    $canonicalUrl = $baseUrl . '/contact.php';



}



// ========================================

// SEARCH PAGE INDEXING

// ========================================



$isSearchPage = ($currentPageFile === 'search.php');



// ========================================

// OPEN GRAPH IMAGE

// ========================================



// Use the configured default social image when this page has no image of its own.
if (empty($ogImage) && $seoOgImage !== '') {
    $ogImage = $toAbsoluteUrl($seoOgImage);
}

$schemaLogoUrl = $toAbsoluteUrl($siteLogo);



// ========================================

// ORGANIZATION STRUCTURED DATA

// ========================================



$organizationSchema = [



    '@context' => 'https://schema.org',



    '@type' => 'Organization',



    'name' => $siteName,



    'url' => $baseUrl . '/',



    'description' => $siteTagline



];



// Add publisher logo if configured.

if ($schemaLogoUrl !== '') {



    $organizationSchema['logo'] = [



        '@type' => 'ImageObject',



        'url' => $schemaLogoUrl



    ];



}



// Add social media profiles only when configured.

$socialProfiles = [];



foreach ([

    'social_facebook',

    'social_instagram',

    'social_x',

    'social_youtube'

] as $socialKey) {



    if (!empty($siteSettings[$socialKey])) {



        $socialProfiles[] = $siteSettings[$socialKey];



    }

}



if (!empty($socialProfiles)) {



    $organizationSchema['sameAs'] = $socialProfiles;



}



// ========================================

// NEWS ARTICLE STRUCTURED DATA

// ========================================



$newsArticleSchema = null;



if (

    $currentPageFile === 'article.php' &&

    !empty($article) &&

    is_array($article)

) {



    $articlePublishedDate = !empty($article['published_at'])

        ? $article['published_at']

        : ($article['created_at'] ?? null);



    $articleModifiedDate = !empty($article['updated_at'])

        ? $article['updated_at']

        : $articlePublishedDate;



    $authorName = !empty($article['author_name'])

        ? $article['author_name']

        : 'DSPARROT Editorial Team';



    $articleDescription = !empty($article['meta_description'])

        ? $article['meta_description']

        : (

            !empty($article['excerpt'])

                ? $article['excerpt']

                : $article['title']

        );



    $newsArticleSchema = [



        '@context' => 'https://schema.org',



        '@type' => 'NewsArticle',



        'mainEntityOfPage' => [



            '@type' => 'WebPage',



            '@id' => $canonicalUrl

                ?? ($baseUrl . '/article.php?slug=' . rawurlencode($article['slug']))



        ],



        'headline' => $article['title'],



        'description' => $articleDescription,



        'author' => [



            '@type' => 'Person',



            'name' => $authorName



        ],



        'publisher' => [



            '@type' => 'Organization',



            'name' => $siteName,



            'url' => $baseUrl . '/'



        ]



    ];



    // Add publisher logo.

    if ($schemaLogoUrl !== '') {



        $newsArticleSchema['publisher']['logo'] = [



            '@type' => 'ImageObject',



            'url' => $schemaLogoUrl



        ];



    }



    // Add featured article image.

    if (!empty($ogImage)) {



        $newsArticleSchema['image'] = [



            $ogImage



        ];



    } elseif (!empty($article['featured_image'])) {



        $newsArticleSchema['image'] = [



            $toAbsoluteUrl($article['featured_image'])



        ];



    }



    // Add article category.

    if (!empty($article['category_name'])) {



        $newsArticleSchema['articleSection'] =

            $article['category_name'];



    }



    // Add publication date.

    if (!empty($articlePublishedDate)) {



        $publishedTimestamp = strtotime($articlePublishedDate);



        if ($publishedTimestamp !== false) {



            $newsArticleSchema['datePublished'] =

                date('c', $publishedTimestamp);



        }



    }



    // Add modification date.

    if (!empty($articleModifiedDate)) {



        $modifiedTimestamp = strtotime($articleModifiedDate);



        if ($modifiedTimestamp !== false) {



            $newsArticleSchema['dateModified'] =

                date('c', $modifiedTimestamp);



        }



    }



}



// ========================================

// JSON-LD OUTPUT OPTIONS

// ========================================



$jsonLdOptions = (

    JSON_UNESCAPED_SLASHES |

    JSON_UNESCAPED_UNICODE |

    JSON_HEX_TAG |

    JSON_HEX_AMP |

    JSON_HEX_APOS |

    JSON_HEX_QUOT

);



?>



<!DOCTYPE html>

<html lang="en">



<head>



    <meta charset="UTF-8">



    <meta name="viewport" content="width=device-width, initial-scale=1.0">



    <title><?= e($documentTitle) ?></title>



    <meta

        name="description"

        content="<?= e($documentDescription) ?>"

    >



    <!-- ========================================

         OPEN GRAPH SOCIAL MEDIA METADATA

    ========================================= -->



    <meta property="og:site_name" content="<?= e($siteName) ?>">



    <meta property="og:locale" content="en_US">



    <meta property="og:type" content="<?= e($ogType ?? 'website') ?>">



    <meta property="og:title" content="<?= e(!empty($ogTitle) ? $ogTitle : ($seoOgTitle ?: $documentTitle)) ?>">



    <meta property="og:description" content="<?= e(!empty($ogDescription) ? $ogDescription : ($seoOgDescription ?: $documentDescription)) ?>">



    <meta property="og:url" content="<?= e($canonicalUrl ?? ($baseUrl . '/')) ?>">



    <?php if (!empty($ogImage)): ?>



        <meta property="og:image" content="<?= e($ogImage) ?>">



        <meta

            property="og:image:alt"

            content="<?= e($article['image_alt'] ?? $documentTitle) ?>"

        >



    <?php endif; ?>



    <!-- ========================================

         TWITTER / X SOCIAL MEDIA METADATA

    ========================================= -->



    <meta

        name="twitter:card"

        content="<?= !empty($ogImage) ? 'summary_large_image' : 'summary' ?>"

    >



    <meta name="twitter:title" content="<?= e(!empty($ogTitle) ? $ogTitle : ($seoOgTitle ?: $documentTitle)) ?>">



    <meta

        name="twitter:description"

        content="<?= e(!empty($ogDescription) ? $ogDescription : ($seoOgDescription ?: $documentDescription)) ?>"

    >



    <?php if (!empty($ogImage)): ?>



        <meta name="twitter:image" content="<?= e($ogImage) ?>">



    <?php endif; ?>



    <!-- ========================================

         ROBOTS INDEXING

    ========================================= -->



    <?php if ($isSearchPage || !$seoAllowIndexing): ?>

        <meta name="robots" content="noindex, follow">

    <?php else: ?>

        <meta name="robots" content="index, follow">

    <?php endif; ?>

    <?php if ($googleVerification !== ''): ?>
        <meta name="google-site-verification" content="<?= e($googleVerification) ?>">
    <?php endif; ?>

    <?php if ($bingVerification !== ''): ?>
        <meta name="msvalidate.01" content="<?= e($bingVerification) ?>">
    <?php endif; ?>



    <!-- ========================================

         CANONICAL URL

    ========================================= -->



    <?php if (!empty($canonicalUrl)): ?>



        <link

            rel="canonical"

            href="<?= e($canonicalUrl) ?>"

        >



    <?php endif; ?>



    <!-- ========================================

         ORGANIZATION STRUCTURED DATA

    ========================================= -->



    <script type="application/ld+json"><?=

        json_encode($organizationSchema, $jsonLdOptions)

    ?></script>



    <!-- ========================================

         NEWS ARTICLE STRUCTURED DATA

    ========================================= -->



    <?php if (!empty($newsArticleSchema)): ?>



        <script type="application/ld+json"><?=

            json_encode($newsArticleSchema, $jsonLdOptions)

        ?></script>



    <?php endif; ?>



    <!-- FAVICON -->



    <?php if (!empty($siteFavicon)): ?>

        <?php
        $faviconExtension = strtolower(pathinfo($siteFavicon, PATHINFO_EXTENSION));
        $faviconMime = 'image/png';

        if ($faviconExtension === 'ico') {
            $faviconMime = 'image/x-icon';
        } elseif ($faviconExtension === 'webp') {
            $faviconMime = 'image/webp';
        } elseif (in_array($faviconExtension, ['jpg', 'jpeg'], true)) {
            $faviconMime = 'image/jpeg';
        }
        ?>

        <link
            rel="icon"
            href="<?= e($toAbsoluteUrl($siteFavicon)) ?>"
            type="<?= e($faviconMime) ?>"
        >

    <?php endif; ?>



    <!-- MAIN STYLESHEET -->



    <link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>">



</head>



<body>



<header class="site-header">



    <!-- TOP HEADER -->



    <div class="header-top">



        <div class="container header-top-inner">



            <!-- WEBSITE LOGO -->



            <a

                href="index.php"

                class="site-logo"

                aria-label="<?= e($siteName) ?> Homepage"

            >



                <?php if (!empty($siteLogo)): ?>



                    <img

                        src="<?= e($siteLogo) ?>"

                        alt="<?= e($siteName) ?>"

                        class="site-logo-image"

                    >



                <?php else: ?>



                    <span class="logo-name">

                        <?= e($siteName) ?>

                    </span>



                    <span class="logo-tagline">

                        <?= e($siteTagline) ?>

                    </span>



                <?php endif; ?>



            </a>



            <!-- SEARCH -->



            <div class="header-search">



                <form action="search.php" method="GET">



                    <input

                        type="search"

                        name="q"

                        placeholder="Search news..."

                        aria-label="Search news"

                        required

                    >



                    <button type="submit" aria-label="Search">

                        <span>Search</span>

                    </button>



                </form>



            </div>



            <!-- MOBILE MENU BUTTON -->



            <button

                class="mobile-menu-toggle"

                id="mobileMenuToggle"

                type="button"

                aria-label="Toggle navigation"

                aria-expanded="false"

                aria-controls="mainNavigation"

            >



                <span></span>

                <span></span>

                <span></span>



            </button>



        </div>



    </div>



    <!-- MAIN NAVIGATION -->



    <nav class="main-navigation" id="mainNavigation">



        <div class="container navigation-inner">

            <!-- MOBILE SEARCH -->
            <div class="mobile-navigation-search">
                <form action="search.php" method="GET" role="search">
                    <input
                        type="search"
                        name="q"
                        placeholder="Search news..."
                        aria-label="Search news"
                        required
                    >
                    <button type="submit">Search</button>
                </form>
            </div>



            <!-- HOME -->



            <a

                href="index.php"

                class="nav-home <?= $isHomePage ? 'active' : '' ?>"

                <?= $isHomePage ? 'aria-current="page"' : '' ?>

            >

                Home

            </a>



            <!-- DYNAMIC CATEGORY LINKS -->



            <?php foreach ($headerCategories as $navCategory): ?>



                <?php



                $isActiveCategory = (

                    $currentPageFile === 'category.php' &&

                    $currentNavCategorySlug === $navCategory['slug']

                );



                ?>



                <a

                    href="category.php?slug=<?= urlencode($navCategory['slug']) ?>"

                    class="nav-link <?= $isActiveCategory ? 'active' : '' ?>"

                    <?= $isActiveCategory ? 'aria-current="page"' : '' ?>

                >



                    <?= e($navCategory['name']) ?>



                </a>



            <?php endforeach; ?>



        </div>



    </nav>



</header>