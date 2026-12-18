<?php
/**
 * Plugin Name: AeroMorning homepage tweaks
 * Description: Homepage-only style adjustments (FR and EN).
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Article titles on the homepage: 20px instead of the 24px set in each site's
 * Additional CSS (".content-list-title, .content-grid-title { font-size: 24px
 * !important }"), which stays as is for categories, tags, search and archives.
 * "body.home" outranks that rule's specificity, so the order of the two
 * stylesheets does not matter.
 */
add_action('wp_head', function () {
    if (!is_front_page()) {
        return;
    }
    echo '<style id="aeromorning-home-titles">'
        . 'body.home .content-list-title,body.home .content-grid-title{font-size:20px!important}'
        . '</style>' . "\n";
}, 102);

/**
 * Homepage lead article = the latest column (John Smith's "Chroniques" on FR,
 * "Chronicles" on EN), shown large at the top of page 1. The column ALSO stays
 * at its normal place, by date, in the list below: readers who missed a day
 * scan the homepage for everything published that day (request of 2026-12-18).
 * Sticky posts are ignored on the homepage main query only.
 */
const AEROMORNING_LEAD_CATEGORY = [1 => 'chroniques', 2 => 'chronicles'];

function aeromorning_latest_column_id(): int
{
    $slug = AEROMORNING_LEAD_CATEGORY[get_current_blog_id()] ?? '';
    $term = $slug !== '' ? get_term_by('slug', $slug, 'category') : null;
    if (!$term) {
        return 0;
    }
    $ids = get_posts([
        'cat'                 => (int) $term->term_id,
        'posts_per_page'      => 1,
        'post_status'         => 'publish',
        'orderby'             => 'date',
        'order'               => 'DESC',
        'fields'              => 'ids',
        'ignore_sticky_posts' => true,
        'no_found_rows'       => true,
        'suppress_filters'    => false,
    ]);
    return $ids ? (int) $ids[0] : 0;
}

add_action('pre_get_posts', function (WP_Query $query) {
    if (is_admin() || !$query->is_main_query() || !$query->is_home() || $query->get('paged') > 1) {
        return;
    }
    $query->set('ignore_sticky_posts', true);
    $lead = aeromorning_latest_column_id();
    if (!$lead) {
        return; // no column found: regular homepage
    }
    // Prepend a copy: the theme renders post 1 as the large lead article, and the
    // column keeps its own place in the date-ordered grid. Page 2 is unchanged.
    add_filter('the_posts', static function ($posts, $q) use ($query, $lead) {
        if ($q !== $query) {
            return $posts;
        }
        $post = get_post($lead);
        return $post ? array_merge([$post], $posts) : $posts;
    }, 10, 2);
});

/**
 * One-off (2026-12-16): the "Why Safran Wants a Holistic Airframer–Engine
 * Model" articles (FR 39878, EN 37564) are no longer sticky. Runs once per
 * site, on the first request after deployment.
 */
add_action('init', function () {
    // Web request only: the LiteSpeed purge below works through response headers.
    if ((defined('WP_CLI') && WP_CLI) || get_site_option('aeromorning_safran_unstuck')) {
        return;
    }
    update_site_option('aeromorning_safran_unstuck', gmdate('c'));
    foreach ([1 => 39878, 2 => 37564] as $blogId => $postId) {
        switch_to_blog($blogId);
        if (is_sticky($postId) && str_contains((string) get_the_title($postId), 'Safran')) {
            unstick_post($postId);
        }
        restore_current_blog();
        // Cached homepages still show the old lead article.
        do_action('litespeed_purge_url', get_home_url($blogId, '/'));
    }
});

/**
 * One-off (2026-12-18): purge each site's cached homepage once, so the new
 * layout shows without waiting for the next news to be published. Runs on
 * the first normal page request of each site; never in WP-CLI or REST,
 * where LiteSpeed's purge headers are not applied.
 */
add_action('wp', function () {
    if ((defined('WP_CLI') && WP_CLI) || (defined('REST_REQUEST') && REST_REQUEST) || is_admin()
        || get_option('aeromorning_home_purge_20261218')) {
        return;
    }
    update_option('aeromorning_home_purge_20261218', gmdate('c'), false);
    do_action('litespeed_purge_url', home_url('/'));
});
