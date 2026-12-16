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
 * "Chronicles" on EN), instead of a hand-picked sticky post. Only the main
 * query of page 1 of the homepage sees this sticky list; WordPress then puts
 * the column first and drops it from its normal position (no duplicate).
 * Widgets, ticker, categories and the admin keep the real sticky list.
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
    $lead = aeromorning_latest_column_id();
    if (!$lead) {
        return; // no column found: regular homepage, real sticky list
    }
    $override = static fn () => [$lead];
    add_filter('option_sticky_posts', $override);
    // Back to the real list as soon as the main query has its posts.
    add_filter('the_posts', static function ($posts, $q) use ($query, $override) {
        if ($q === $query) {
            remove_filter('option_sticky_posts', $override);
        }
        return $posts;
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
