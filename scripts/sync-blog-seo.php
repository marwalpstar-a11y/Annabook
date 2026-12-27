<?php
/**
 * AnnaBook Static Blog SEO Synchronizer & Automatic XML Sitemap Generator
 * CLI-only utility: enriches standalone blog/*.html pages with Multiple Tags
 * (<meta property="article:tag">, BlogPosting JSON-LD keywords/articleSection/about,
 * visible Focus Topic & Tags strip), og:image:alt, blog.html card data-tags & chips,
 * and regenerates sitemap.xml automatically for https://annabook.org/.
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

$root = dirname(__DIR__);
$blogDir = "$root/blog";
$blogHtmlPath = "$root/blog.html";
$sitemapPath = "$root/sitemap.xml";

$blogFiles = glob("$blogDir/*.html");
sort($blogFiles);

$articlesMeta = [];

foreach ($blogFiles as $file) {
    $slug = basename($file, '.html');
    $html = file_get_contents($file);

    // Fix malformed comma-inside-keyword for Art 8 if present
    $html = str_replace(
        'content="Cricket, Football and Casino IDs, Football and Casino IDs,',
        'content="Cricket Football and Casino IDs,',
        $html
    );

    preg_match('/<title>(.*?)<\/title>/s', $html, $mTitle);
    preg_match('/<meta name="description" content="([^"]*)"/s', $html, $mDesc);
    preg_match('/<meta name="keywords" content="([^"]*)"/s', $html, $mKw);
    preg_match('/<meta property="article:published_time" content="([^"]*)"/s', $html, $mPub);
    preg_match('/<meta property="article:section" content="([^"]*)"/s', $html, $mSec);
    preg_match('/<meta property="og:image" content="([^"]*)"/s', $html, $mOgImg);
    preg_match('/<figure class="article-section-figure">\s*<img[^>]+alt="([^"]*)"/s', $html, $mFigAlt);

    $seoTitle = html_entity_decode(trim($mTitle[1] ?? ''), ENT_QUOTES, 'UTF-8');
    $metaDesc = html_entity_decode(trim($mDesc[1] ?? ''), ENT_QUOTES, 'UTF-8');
    $category = html_entity_decode(trim($mSec[1] ?? 'Sports Editorial'), ENT_QUOTES, 'UTF-8');
    $pubTime  = trim($mPub[1] ?? '2026-12-27T00:00:00+05:30');
    $lastmod  = substr($pubTime, 0, 10) ?: date('Y-m-d');
    $ogImg    = trim($mOgImg[1] ?? "https://annabook.org/assets/images/logo-base-clean.webp");
    $featAlt  = html_entity_decode(trim($mFigAlt[1] ?? $seoTitle), ENT_QUOTES, 'UTF-8');

    $rawKeywords = html_entity_decode(trim($mKw[1] ?? ''), ENT_QUOTES, 'UTF-8');
    $kwList = array_values(array_unique(array_filter(array_map('trim', explode(',', $rawKeywords)))));
    if ($slug === 'cricket-football-and-casino-ids' && !empty($kwList) && $kwList[0] === 'Cricket Football and Casino IDs') {
        $kwList[0] = 'Cricket, Football and Casino IDs';
    }
    $focusKeyword = $kwList[0] ?? $category;
    $tags = array_slice($kwList, 1);
    if (empty($tags)) {
        $tags = [$category];
    }

    // 1. Add / update og:image:alt and article:tag meta tags cleanly in <head>
    $html = preg_replace('/\r?\n\s*<meta property="og:image:alt" content="[^"]*">/', '', $html);
    $html = preg_replace('/\r?\n\s*<meta property="article:tag" content="[^"]*">/', '', $html);
    $html = preg_replace('/\r?\n\s*<meta name="twitter:image:alt" content="[^"]*">/', '', $html);

    $featAltEsc = htmlspecialchars($featAlt, ENT_QUOTES, 'UTF-8');
    $tagMetaLines = "";
    foreach ($kwList as $tagItem) {
        $tagMetaLines .= "\r\n  <meta property=\"article:tag\" content=\"" . htmlspecialchars($tagItem, ENT_QUOTES, 'UTF-8') . "\">";
    }

    $html = preg_replace(
        '/(<meta property="og:image" content="[^"]*">)/',
        "$1\r\n  <meta property=\"og:image:alt\" content=\"{$featAltEsc}\">",
        $html,
        1
    );
    $html = preg_replace(
        '/(<meta property="article:section" content="[^"]*">)/',
        "$1" . $tagMetaLines,
        $html,
        1
    );
    $html = preg_replace(
        '/(<meta name="twitter:image" content="[^"]*">)/',
        "$1\r\n  <meta name=\"twitter:image:alt\" content=\"{$featAltEsc}\">",
        $html,
        1
    );

    // 2. Enrich BlogPosting JSON-LD with articleSection, keywords, and about (Focus Keyword)
    if (preg_match('/<script type="application\/ld\+json">\s*(.*?)\s*<\/script>/s', $html, $mJson)) {
        $json = json_decode($mJson[1], true);
        if (is_array($json) && isset($json['@graph'][0]['@type']) && $json['@graph'][0]['@type'] === 'BlogPosting') {
            $json['@graph'][0]['articleSection'] = $category;
            $json['@graph'][0]['keywords'] = implode(', ', $kwList);
            $json['@graph'][0]['about'] = [
                '@type' => 'Thing',
                'name' => $focusKeyword
            ];
            $newJson = json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            $newJson = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $newJson));
            $html = preg_replace(
                '/(<script type="application\/ld\+json">\s*).*?(\s*<\/script>)/s',
                '${1}' . str_replace('$', '\$', $newJson) . '${2}',
                $html,
                1
            );
        }
    }

    // 3. Inject CSS for .article-tags-bar if missing
    if (strpos($html, '.article-tags-bar') === false) {
        $tagCss = <<<CSS
    .article-tags-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 14px; padding-top: 14px; border-top: 1px solid rgba(255, 255, 255, 0.08); }
    .article-focus-chip { display: inline-flex; align-items: center; gap: 6px; padding: 4px 12px; border-radius: 999px; background: rgba(245, 166, 35, 0.16); border: 1px solid rgba(245, 166, 35, 0.45); color: var(--gold-light); font-size: 0.78rem; font-weight: 700; }
    .article-tag-chip { display: inline-flex; align-items: center; padding: 4px 11px; border-radius: 999px; background: rgba(255, 255, 255, 0.05); border: 1px solid rgba(255, 255, 255, 0.14); color: #cbd5e1; font-size: 0.76rem; font-weight: 600; text-decoration: none; transition: all 0.2s ease; }
    .article-tag-chip:hover { border-color: var(--gold-primary); color: #fff; background: rgba(245, 166, 35, 0.12); }
CSS;
        $tagCss = str_replace("\n", "\r\n", $tagCss);
        $html = preg_replace('/(\s*@media \(max-width: 767px\))/', "\r\n" . $tagCss . "$1", $html, 1);
    }

    // 4. Inject or update visible Focus Keyword & Multiple Tags bar inside .article-header-card
    $tagsBarHtml = "<div class=\"article-tags-bar\" aria-label=\"Article Category and Tags\">\r\n"
                 . "          <span class=\"article-focus-chip\"><i class=\"fa-solid fa-bullseye\"></i> Focus: " . htmlspecialchars($focusKeyword, ENT_QUOTES, 'UTF-8') . "</span>\r\n";
    foreach ($tags as $tg) {
        $tgEsc = htmlspecialchars($tg, ENT_QUOTES, 'UTF-8');
        $tagsBarHtml .= "          <a href=\"../blog\" class=\"article-tag-chip\">#{$tgEsc}</a>\r\n";
    }
    $tagsBarHtml .= "        </div>";

    if (preg_match('/<div class="article-tags-bar".*?<\/div>/s', $html)) {
        $html = preg_replace('/<div class="article-tags-bar".*?<\/div>/s', str_replace('$', '\$', $tagsBarHtml), $html, 1);
    } else {
        $html = preg_replace(
            '/(<div class="article-meta-bar">.*?<\/div>)(\s*<\/header>)/s',
            '${1}' . "\r\n        " . str_replace('$', '\$', $tagsBarHtml) . '${2}',
            $html,
            1
        );
    }

    file_put_contents($file, $html);

    $articlesMeta[$slug] = [
        'slug' => $slug,
        'title' => $seoTitle,
        'desc' => $metaDesc,
        'category' => $category,
        'focus' => $focusKeyword,
        'tags' => $tags,
        'allTags' => $kwList,
        'pubTime' => $pubTime,
        'lastmod' => $lastmod,
        'ogImg' => $ogImg,
        'featAlt' => $featAlt,
    ];
    echo "Updated SEO head + tags UI: blog/{$slug}.html (tags=" . count($kwList) . ")\n";
}

// 5. Update blog.html standalone cards with data-tags and visible 3-chip .card-tags-strip
$blogHtml = file_get_contents($blogHtmlPath);
// First remove any existing .card-tags-strip blocks cleanly so re-runs or prior bugs never leave stale chips
$blogHtml = preg_replace('/\r?\n\s*<div class="card-tags-strip">.*?<\/div>/s', '', $blogHtml);

$updatedCards = 0;
$blogHtml = preg_replace_callback(
    '/<article class="editorial-card"[^>]*>(?:(?!<\/article>).)*?<\/article>/s',
    function ($m) use ($articlesMeta, &$updatedCards) {
        $card = $m[0];
        if (!preg_match('/href="blog\/([a-z0-9\-]+)\.html"/i', $card, $mHref)) {
            return $card;
        }
        $slug = $mHref[1];
        if (!isset($articlesMeta[$slug])) {
            return $card;
        }
        $meta = $articlesMeta[$slug];
        $allTagsEsc = htmlspecialchars(implode(', ', $meta['allTags']), ENT_QUOTES, 'UTF-8');

        // Clean existing data-tags if present, then set accurate data-tags
        $card = preg_replace('/\s+data-tags="[^"]*"/', '', $card, 1);
        $card = preg_replace(
            '/^(<article class="editorial-card")/',
            '$1 data-tags="' . str_replace('$', '\$', $allTagsEsc) . '"',
            $card,
            1
        );

        $top3 = array_slice($meta['tags'], 0, 3);
        $stripHtml = "<div class=\"card-tags-strip\">\r\n";
        foreach ($top3 as $t) {
            $tEsc = htmlspecialchars($t, ENT_QUOTES, 'UTF-8');
            $stripHtml .= "            <button type=\"button\" class=\"card-tag-chip\" data-tag=\"{$tEsc}\">#{$tEsc}</button>\r\n";
        }
        $stripHtml .= "          </div>";

        $card = preg_replace(
            '/\s*<div class="card-footer">/',
            "\r\n          " . str_replace('$', '\$', $stripHtml) . "\r\n          <div class=\"card-footer\">",
            $card,
            1
        );
        $updatedCards++;
        return $card;
    },
    $blogHtml
);
file_put_contents($blogHtmlPath, $blogHtml);
echo "Updated blog.html cards with data-tags & tag chips: $updatedCards\n";

// 6. Generate automatic XML sitemap covering core AnnaBook URLs + all standalone blog posts
uasort($articlesMeta, function ($a, $b) {
    return strcmp($b['pubTime'], $a['pubTime']);
});

$xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\r\n"
     . "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\"\r\n"
     . "        xmlns:image=\"http://www.google.com/schemas/sitemap-image/1.1\">\r\n\r\n";

$corePages = [
    [
        'loc' => 'https://annabook.org/',
        'lastmod' => '2026-12-27',
        'changefreq' => 'daily',
        'priority' => '1.0',
        'images' => [
            ['loc' => 'https://annabook.org/og-image.webp', 'title' => 'AnnaBook Official - Sports Platform Information & Cricket Guides', 'caption' => 'Official AnnaBook portal for sports analytics, cricket insights, and digital platform guides'],
        ],
    ],
    [
        'loc' => 'https://annabook.org/anna-id.html',
        'lastmod' => '2026-12-17',
        'changefreq' => 'weekly',
        'priority' => '0.9',
        'images' => [
            ['loc' => 'https://annabook.org/assets/images/hero-banner-1.webp', 'title' => 'AnnaBook Sports ID Guide', 'caption' => 'Overview of AnnaBook digital sports ID categories and verification information'],
        ],
    ],
    [
        'loc' => 'https://annabook.org/services.html',
        'lastmod' => '2026-12-17',
        'changefreq' => 'weekly',
        'priority' => '0.9',
        'images' => [
            ['loc' => 'https://annabook.org/assets/images/hero-banner-1.webp', 'title' => 'AnnaBook Sports Coverage Categories', 'caption' => 'Cricket, football, live casino, and platform education categories'],
        ],
    ],
    [
        'loc' => 'https://annabook.org/blog',
        'lastmod' => date('Y-m-d'),
        'changefreq' => 'daily',
        'priority' => '0.95',
        'images' => [
            ['loc' => 'https://annabook.org/assets/images/blog/art16-01-uday-saharan-196-runs-vijay-hazare-2026.webp', 'title' => 'AnnaBook Sports & Exchange Editorial Blog', 'caption' => 'Comprehensive cricket news, rankings, exchange mechanics, and digital safety articles'],
        ],
    ],
    [
        'loc' => 'https://annabook.org/about.html',
        'lastmod' => '2026-12-17',
        'changefreq' => 'monthly',
        'priority' => '0.8',
        'images' => [
            ['loc' => 'https://annabook.org/assets/images/logo-base-clean.webp', 'title' => 'About AnnaBook Official', 'caption' => 'About AnnaBook sports editorial and informational resources'],
        ],
    ],
    [
        'loc' => 'https://annabook.org/contact.html',
        'lastmod' => '2026-12-17',
        'changefreq' => 'monthly',
        'priority' => '0.8',
        'images' => [
            ['loc' => 'https://annabook.org/assets/images/logo-base-clean.webp', 'title' => 'Contact AnnaBook Official', 'caption' => 'Official support channels for AnnaBook inquiries'],
        ],
    ],
];

$xmlEsc = function ($str) {
    return htmlspecialchars($str, ENT_XML1 | ENT_QUOTES, 'UTF-8');
};

foreach ($corePages as $cp) {
    $xml .= "  <url>\r\n"
          . "    <loc>" . $xmlEsc($cp['loc']) . "</loc>\r\n"
          . "    <lastmod>" . $xmlEsc($cp['lastmod']) . "</lastmod>\r\n"
          . "    <changefreq>" . $xmlEsc($cp['changefreq']) . "</changefreq>\r\n"
          . "    <priority>" . $xmlEsc($cp['priority']) . "</priority>\r\n";
    foreach ($cp['images'] as $im) {
        $xml .= "    <image:image>\r\n"
              . "      <image:loc>" . $xmlEsc($im['loc']) . "</image:loc>\r\n"
              . "      <image:title>" . $xmlEsc($im['title']) . "</image:title>\r\n"
              . "      <image:caption>" . $xmlEsc($im['caption']) . "</image:caption>\r\n"
              . "    </image:image>\r\n";
    }
    $xml .= "  </url>\r\n\r\n";
}

foreach ($articlesMeta as $meta) {
    $loc = "https://annabook.org/blog/" . $meta['slug'];
    $xml .= "  <url>\r\n"
          . "    <loc>" . $xmlEsc($loc) . "</loc>\r\n"
          . "    <lastmod>" . $xmlEsc($meta['lastmod']) . "</lastmod>\r\n"
          . "    <changefreq>weekly</changefreq>\r\n"
          . "    <priority>0.85</priority>\r\n"
          . "    <image:image>\r\n"
          . "      <image:loc>" . $xmlEsc($meta['ogImg']) . "</image:loc>\r\n"
          . "      <image:title>" . $xmlEsc($meta['title']) . "</image:title>\r\n"
          . "      <image:caption>" . $xmlEsc($meta['featAlt']) . "</image:caption>\r\n"
          . "    </image:image>\r\n"
          . "  </url>\r\n\r\n";
}

$xml .= "</urlset>\r\n";
file_put_contents($sitemapPath, $xml);
echo "Regenerated sitemap.xml with " . count($corePages) . " core URLs + " . count($articlesMeta) . " blog article URLs (" . (count($corePages) + count($articlesMeta)) . " total)\n";
