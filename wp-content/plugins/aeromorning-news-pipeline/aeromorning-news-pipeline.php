<?php
/**
 * Plugin Name: AeroMorning News Pipeline
 * Description: Turns the news emails received on news@aeromorning.com into FR/EN articles (AI extraction, image, categories/tags, Yoast, hreflang). Native replacement for the extract_news Laravel app. Runs from WP-CLI via the system cron — never from WP-Cron or web requests.
 * Version: 0.1.0
 * Requires PHP: 8.1
 * Network: true
 * Text Domain: aeromorning-news-pipeline
 */

if (!defined('ABSPATH')) {
    exit;
}

define('AMNP_VERSION', '0.1.0');
define('AMNP_DB_VERSION', '3');
define('AMNP_DIR', __DIR__);
define('AMNP_FILE', __FILE__);

require_once AMNP_DIR . '/includes/class-amnp-config.php';
require_once AMNP_DIR . '/includes/class-amnp-db.php';
require_once AMNP_DIR . '/includes/class-amnp-logger.php';

register_activation_hook(__FILE__, ['AMNP_DB', 'install']);

// Tables are network-wide (base prefix): make sure they exist even if the
// plugin was deployed by rsync rather than activated through the admin.
// Checked only in admin / WP-CLI — front-end requests never touch the plugin.
add_action('plugins_loaded', function () {
    if ((is_admin() || (defined('WP_CLI') && WP_CLI)) && get_site_option('amnp_db_version') !== AMNP_DB_VERSION) {
        AMNP_DB::install();
    }
});

/**
 * Heavy classes (IMAP, OpenAI, image, processor, publisher) are only loaded
 * by the CLI commands and the admin page — never on front-end requests.
 */
function amnp_load_pipeline(): void
{
    static $loaded = false;
    if ($loaded) {
        return;
    }
    $loaded = true;

    require_once AMNP_DIR . '/vendor/autoload.php';
    foreach (['content', 'mailbox', 'openai', 'image', 'cloudflare', 'notifier', 'linkedin', 'security', 'processor', 'publisher'] as $part) {
        require_once AMNP_DIR . "/includes/class-amnp-{$part}.php";
    }
}

if (defined('WP_CLI') && WP_CLI) {
    require_once AMNP_DIR . '/includes/class-amnp-cli.php';
    WP_CLI::add_command('aeromorning-news', 'AMNP_CLI');
}

if (is_admin()) {
    require_once AMNP_DIR . '/includes/class-amnp-admin.php';
    AMNP_Admin::init();
}

/**
 * Manual edits in the admin (classic editor, Gutenberg/REST, quick edit) of a
 * published post also refresh Cloudflare: its URL, its category pages and the
 * homepage. Until now only the pipeline purged Cloudflare, so e.g. adding the
 * Chroniques category by hand left the homepage lead stale for hours
 * (2026-12-23). WP-CLI is skipped: the pipeline purges on its own. Purges are
 * collected and sent once, at the end of the request.
 *
 * @param array<int, array{0:int,1:int}> $queue [blog id, post id] pairs
 * @return string[]
 */
function amnp_manual_edit_purge_urls(array $queue): array
{
    $urls = [];
    foreach ($queue as [$blogId, $postId]) {
        switch_to_blog($blogId);
        $urls[] = get_home_url($blogId, '/');
        $urls[] = get_home_url($blogId, '/feed/');
        if (get_post_status($postId) === 'publish') {
            $urls[] = (string) get_permalink($postId);
        }
        foreach (wp_get_post_categories($postId) as $termId) {
            $urls[] = (string) get_category_link($termId);
        }
        restore_current_blog();
    }
    return array_values(array_unique(array_filter($urls)));
}

add_action('transition_post_status', function (string $new, string $old, WP_Post $post): void {
    if ((defined('WP_CLI') && WP_CLI) || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)
        || $post->post_type !== 'post' || ($new !== 'publish' && $old !== 'publish')
        || !AMNP_Config::bool('CLOUDFLARE_PURGE')) {
        return;
    }
    if (!isset($GLOBALS['amnp_manual_purge_queue'])) {
        $GLOBALS['amnp_manual_purge_queue'] = [];
        add_action('shutdown', function (): void {
            require_once AMNP_DIR . '/includes/class-amnp-cloudflare.php';
            (new AMNP_Cloudflare())->purgeUrls(amnp_manual_edit_purge_urls($GLOBALS['amnp_manual_purge_queue']));
        });
    }
    $GLOBALS['amnp_manual_purge_queue'][get_current_blog_id() . ':' . $post->ID] = [get_current_blog_id(), $post->ID];
}, 10, 3);
