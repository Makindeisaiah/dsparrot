<?php

/**
 * DSPARROT Article Content Sanitizer
 *
 * Sanitizes article HTML before saving it to the database.
 * Only the explicitly allowed formatting tags and anchor attributes survive.
 */

function sanitizeArticleHtml($html): string
{
    if (!is_string($html)) {
        return '';
    }

    if (!class_exists('DOMDocument')) {
        throw new RuntimeException(
            'PHP DOM extension is required to sanitize article content.'
        );
    }

    // Limit input size before parsing to reduce resource-exhaustion risk.
    if (strlen($html) > 5 * 1024 * 1024) {
        throw new RuntimeException(
            'Article content is too large to process.'
        );
    }

    $allowedTags = [
        'p', 'br', 'strong', 'b', 'em', 'i', 'u',
        'h2', 'h3', 'h4', 'ul', 'ol', 'li',
        'blockquote', 'a'
    ];

    // Remove these elements together with all their contents.
    $removeEntirely = [
        'script', 'style', 'iframe', 'frame', 'frameset',
        'object', 'embed', 'applet', 'svg', 'math',
        'form', 'input', 'button', 'textarea', 'select',
        'option', 'template', 'noscript', 'meta', 'link',
        'base', 'video', 'audio', 'source', 'canvas'
    ];

    $dom = new DOMDocument('1.0', 'UTF-8');
    $previousSetting = libxml_use_internal_errors(true);

    $htmlDocument =
        '<?xml encoding="UTF-8">' .
        '<div id="article-root">' .
        $html .
        '</div>';

    try {
        $loaded = $dom->loadHTML(
            $htmlDocument,
            LIBXML_HTML_NOIMPLIED |
            LIBXML_HTML_NODEFDTD |
            LIBXML_NONET
        );
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previousSetting);
    }

    if (!$loaded) {
        throw new RuntimeException(
            'Unable to process article content.'
        );
    }

    $root = $dom->getElementById('article-root');

    if (!$root) {
        return '';
    }

    /**
     * Accept only safe HTTP(S), mailto, fragment and relative URLs.
     */
    $isSafeArticleUrl = static function ($url): bool {
        if (!is_string($url)) {
            return false;
        }

        $url = trim($url);

        if (
            $url === '' ||
            strlen($url) > 2048 ||
            preg_match('/[\x00-\x20\x7F]/', $url) ||
            strpos($url, '\\') !== false ||
            strpos($url, '//') === 0
        ) {
            return false;
        }

        // Fragment-only links.
        if (strpos($url, '#') === 0) {
            return true;
        }

        $parsed = parse_url($url);

        if ($parsed === false) {
            return false;
        }

        $scheme = strtolower($parsed['scheme'] ?? '');

        if ($scheme === 'http' || $scheme === 'https') {
            if (
                empty($parsed['host']) ||
                isset($parsed['user']) ||
                isset($parsed['pass'])
            ) {
                return false;
            }

            return true;
        }

        if ($scheme === 'mailto') {
            $email = substr($url, 7);

            // Do not permit mailto query/header injection.
            if (
                $email === '' ||
                strpos($email, '?') !== false ||
                strpos($email, '#') !== false
            ) {
                return false;
            }

            return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
        }

        // Reject javascript:, data:, vbscript: and all other schemes.
        if ($scheme !== '') {
            return false;
        }

        // No explicit scheme: treat as a relative URL.
        return true;
    };

    /**
     * Recursively sanitize the DOM tree.
     */
    $cleanNode = function ($parent) use (
        &$cleanNode,
        $allowedTags,
        $removeEntirely,
        $isSafeArticleUrl
    ) {
        // Snapshot children because the DOM is modified during traversal.
        $children = [];

        foreach ($parent->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            // Remove comments, processing instructions and doctypes.
            if (
                $child->nodeType === XML_COMMENT_NODE ||
                $child->nodeType === XML_PI_NODE ||
                $child->nodeType === XML_DOCUMENT_TYPE_NODE
            ) {
                $parent->removeChild($child);
                continue;
            }

            // Preserve text nodes.
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }

            $tag = strtolower($child->nodeName);

            // Remove dangerous elements and all nested content.
            if (in_array($tag, $removeEntirely, true)) {
                $parent->removeChild($child);
                continue;
            }

            // Sanitize descendants before handling this element.
            $cleanNode($child);

            // Unwrap unsupported tags while retaining sanitized text/content.
            if (!in_array($tag, $allowedTags, true)) {
                while ($child->firstChild) {
                    $parent->insertBefore($child->firstChild, $child);
                }

                $parent->removeChild($child);
                continue;
            }

            // Remove all attributes except explicitly approved anchor fields.
            $attributes = [];

            foreach ($child->attributes as $attribute) {
                $attributes[] = $attribute->name;
            }

            foreach ($attributes as $attributeName) {
                $attributeName = strtolower($attributeName);

                if (
                    $tag === 'a' &&
                    in_array($attributeName, ['href', 'title'], true)
                ) {
                    continue;
                }

                $child->removeAttribute($attributeName);
            }

            if ($tag === 'a') {
                if ($child->hasAttribute('href')) {
                    $href = $child->getAttribute('href');

                    if (!$isSafeArticleUrl($href)) {
                        $child->removeAttribute('href');
                    } else {
                        $child->setAttribute('href', trim($href));
                    }
                }

                if ($child->hasAttribute('title')) {
                    $title = trim($child->getAttribute('title'));

                    if (
                        $title === '' ||
                        strlen($title) > 250 ||
                        preg_match('/[\x00-\x1F\x7F]/', $title)
                    ) {
                        $child->removeAttribute('title');
                    } else {
                        $child->setAttribute('title', $title);
                    }
                }
            }
        }
    };

    $cleanNode($root);

    // Serialize only the sanitized contents of the wrapper.
    $output = '';

    foreach ($root->childNodes as $child) {
        $output .= $dom->saveHTML($child);
    }

    return $output;
}
