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
