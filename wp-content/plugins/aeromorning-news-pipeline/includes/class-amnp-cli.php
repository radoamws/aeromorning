<?php
/**
 * WP-CLI entry points, meant for the system crontab (replacing the
 * extract_news artisan crons):
 *
 *   0,30 * * * *  wp --path=… aeromorning-news process-emails
 *   * /5 * * * *  wp --path=… aeromorning-news publish
 */

if (!defined('ABSPATH')) {
    exit;
}

class AMNP_CLI
{
    /**
     * Read the mailbox and turn each news email into pending FR/EN news.
     *
     * ## OPTIONS
     *
     * [--latest=<n>]
     * : Test mode: process the N most recent emails, read or unread. Combine
     * with AMNP_IMAP_MARK_READ=false to leave the mailbox untouched.
     *
     * @subcommand process-emails
     */
    public function process_emails($args, $assoc): void
    {
        amnp_load_pipeline();
        @set_time_limit(0);

        $latest = isset($assoc['latest']) ? max(1, (int) $assoc['latest']) : null;
        if ($latest && AMNP_Config::bool('IMAP_MARK_READ')) {
            WP_CLI::warning('--latest with AMNP_IMAP_MARK_READ on: processed emails will be flagged as read.');
        }
        $this->processEmails($latest);
    }

    /** Shared by process-emails and by publish when the back office asked for a rescan. */
    private function processEmails(?int $latest = null): void
    {
        if (!AMNP_DB::lock('process')) {
            WP_CLI::warning('Another process-emails run is still in progress; skipping.');
            return;
        }

        try {
            $processor = new AMNP_Processor([WP_CLI::class, 'log']);

            $forced = $processor->runForceQueue();
            if ($forced['created'] || $forced['failed']) {
                WP_CLI::log("Forced publications: {$forced['created']} news created, {$forced['failed']} failed.");
            }

            $counts = $processor->run($latest);
            WP_CLI::success("Processed: {$counts['processed']} | skipped: {$counts['skipped']} | failed: {$counts['failed']}");
        } catch (\Throwable $e) {
            WP_CLI::warning('process-emails failed: ' . $e->getMessage());
        } finally {
            AMNP_DB::unlock('process');
        }
    }

    /**
     * Publish pending news to the FR / EN sites.
     *
     * ## OPTIONS
     *
     * [--status=<status>]
     * : publish or draft. Defaults to AMNP_PUBLISH_STATUS.
     *
     * [--id=<id>]
     * : Publish only this news record.
     */
    public function publish($args, $assoc): void
    {
        amnp_load_pipeline();
        @set_time_limit(0);

        // One-off (requested 2026-12-15): John Smith's articles of 14 Dec were
        // published before the Chroniques rule existed. Runs once, then never.
        if (!get_site_option('amnp_backfill_chroniques_20261214')) {
            update_site_option('amnp_backfill_chroniques_20261214', gmdate('c'));
            $done = AMNP_Processor::backfillAuthorCategories('2026-12-14 00:00:00', false, [WP_CLI::class, 'log']);
            WP_CLI::log('Chroniques backfill: ' . count($done['updated']) . ' article(s) updated out of ' . $done['checked'] . ' checked.');
        }

        // One-off (requested 2026-12-15): the Boeing 777X article was published
        // with "GéX" instead of "GE9X" (mailbox encoding repair bug, fixed).
        if (!get_site_option('amnp_fix_ge9x_20261215')) {
            update_site_option('amnp_fix_ge9x_20261215', gmdate('c'));
            $this->fixWord(['FR' => 41552, 'EN' => 39277], 'GéX', 'GE9X');
        }

        // "Relancer" button of the back office: the AI work runs here, in the
        // 5-minute cron, never in the web request that asked for it.
        $rescan = get_site_option(AMNP_DB::RESCAN_OPTION);
        if ($rescan && !isset($assoc['id'])) {
            delete_site_option(AMNP_DB::RESCAN_OPTION);
            WP_CLI::log('Rescan requested from the back office (' . ($rescan['by'] ?? '?') . ', ' . ($rescan['at'] ?? '?') . ' UTC): reading the mailbox first.');
            $this->processEmails();
        }

        if (!AMNP_DB::lock('publish')) {
            WP_CLI::warning('Another publish run is still in progress; skipping.');
            return;
        }

        try {
            $results = (new AMNP_Publisher([WP_CLI::class, 'log']))->run($assoc['status'] ?? null, isset($assoc['id']) ? [(int) $assoc['id']] : null);
            WP_CLI::success('Published: ' . count($results['success']) . ' | failed: ' . count($results['failed']));
        } catch (\Throwable $e) {
            WP_CLI::error($e->getMessage());
        } finally {
            AMNP_DB::unlock('publish');
        }
    }

    /**
     * Replace a corrupted word in published posts: title, content, excerpt,
     * slug (WordPress keeps the old URL as a 301 via _wp_old_slug), Yoast
     * meta, featured image title/alt, and the pipeline's own news record.
     * A post is touched only if its title really contains $bad.
     *
     * @param array<string, int> $postsByLang
     */
    private function fixWord(array $postsByLang, string $bad, string $good): void
    {
        global $wpdb;
        $urls = [];
        foreach ($postsByLang as $lang => $postId) {
            switch_to_blog(AMNP_Config::blogForLang($lang));
            $post = get_post($postId);
            if (!$post || !str_contains($post->post_title, $bad)) {
                WP_CLI::log("fix {$bad}: post {$postId} ({$lang}) skipped, title does not contain it.");
                restore_current_blog();
                continue;
            }
            $urls[] = (string) get_permalink($postId);
            $badSlug = sanitize_title($bad);
            $goodSlug = sanitize_title($good);
            $slug = preg_replace('/(^|-)' . preg_quote($badSlug, '/') . '(-|$)/', '$1' . $goodSlug . '$2', $post->post_name) ?? $post->post_name;

            // Same user (and kses rules) as the publisher; wp_update_post expects slashed data.
            $author = get_user_by('login', AMNP_Config::str('AUTHOR_LOGIN'));
            if ($author) {
                wp_set_current_user($author->ID);
            }
            $result = wp_update_post(wp_slash([
                'ID'           => $postId,
                'post_title'   => str_replace($bad, $good, $post->post_title),
                'post_content' => str_replace($bad, $good, $post->post_content),
                'post_excerpt' => str_replace($bad, $good, $post->post_excerpt),
                'post_name'    => $slug,
            ]), true);
            if (is_wp_error($result)) {
                WP_CLI::warning("fix {$bad}: post {$postId} ({$lang}) failed: " . $result->get_error_message());
                restore_current_blog();
                continue;
            }

            foreach (get_post_meta($postId) as $key => $values) {
                if (str_starts_with($key, '_yoast_wpseo_') && isset($values[0]) && str_contains($values[0], $bad)) {
                    update_post_meta($postId, $key, str_replace($bad, $good, $values[0]));
                }
            }
            $thumb = (int) get_post_thumbnail_id($postId);
            if ($thumb) {
                $attachment = get_post($thumb);
                if ($attachment && str_contains($attachment->post_title, $bad)) {
                    wp_update_post(wp_slash(['ID' => $thumb, 'post_title' => str_replace($bad, $good, $attachment->post_title)]));
                }
                $alt = (string) get_post_meta($thumb, '_wp_attachment_image_alt', true);
                if (str_contains($alt, $bad)) {
                    update_post_meta($thumb, '_wp_attachment_image_alt', str_replace($bad, $good, $alt));
                }
            }
            clean_post_cache($postId);
            do_action('litespeed_purge_post', $postId);
            $newUrl = (string) get_permalink($postId);
            $urls[] = $newUrl;
            foreach (wp_get_post_categories($postId) as $termId) {
                $urls[] = (string) get_category_link($termId);
            }
            restore_current_blog();

            $wpdb->query($wpdb->prepare(
                'UPDATE ' . AMNP_DB::news() . ' SET title = REPLACE(title, %s, %s), seotitle = REPLACE(seotitle, %s, %s), content = REPLACE(content, %s, %s), metadescription = REPLACE(metadescription, %s, %s), focuskeyphrase = REPLACE(focuskeyphrase, %s, %s), wp_link = %s WHERE wp_post_id = %d AND lang = %s',
                $bad, $good, $bad, $good, $bad, $good, $bad, $good, $bad, $good, $newUrl, $postId, $lang
            ));
            WP_CLI::log("fix {$bad}: post {$postId} ({$lang}) fixed → {$newUrl}");
        }

        if ($urls && AMNP_Config::bool('CLOUDFLARE_PURGE')) {
            $urls[] = get_home_url(AMNP_Config::int('FR_BLOG_ID'), '/');
            $urls[] = get_home_url(AMNP_Config::int('EN_BLOG_ID'), '/');
            WP_CLI::log('Cloudflare: ' . wp_json_encode((new AMNP_Cloudflare())->purgeUrls(array_values(array_unique(array_filter($urls))))));
        }
    }

    /**
     * Add the columnist category (Chroniques / Chronicles) to articles already
     * published by a columnist. Appends only; existing categories are kept.
     *
     * ## OPTIONS
     *
     * [--since=<date>]
     * : News created since this UTC date (YYYY-MM-DD). Default: 7 days ago.
     *
     * [--dry-run]
     * : List what would change, change nothing.
     *
     * @subcommand author-categories
     */
    public function author_categories($args, $assoc): void
    {
        amnp_load_pipeline();
        $since = isset($assoc['since']) ? gmdate('Y-m-d 00:00:00', strtotime($assoc['since'])) : gmdate('Y-m-d 00:00:00', time() - 7 * DAY_IN_SECONDS);
        $done = AMNP_Processor::backfillAuthorCategories($since, isset($assoc['dry-run']), [WP_CLI::class, 'log']);
        WP_CLI::success(count($done['updated']) . " article(s) " . (isset($assoc['dry-run']) ? 'to update' : 'updated') . " out of {$done['checked']} published since {$since} UTC.");
    }

    /**
     * Post one published EN news to LinkedIn (honours AMNP_LINKEDIN_MODE).
     *
     * ## OPTIONS
     *
     * <id>
     * : News record id.
     */
    public function linkedin($args, $assoc): void
    {
        amnp_load_pipeline();
        $news = AMNP_DB::getNews((int) $args[0]);
        if (!$news) {
            WP_CLI::error('News not found.');
        }
        if (!$news['wp_link']) {
            WP_CLI::error('This news has not been published to WordPress yet.');
        }

        try {
            $result = (new AMNP_LinkedIn())->postNews($news);
        } catch (\Throwable $e) {
            WP_CLI::error($e->getMessage());
        }

        if (!empty($result['skipped'])) {
            WP_CLI::warning($result['reason']);
            return;
        }
        if (AMNP_LinkedIn::mode() === 'live') {
            AMNP_DB::updateNews((int) $news['id'], ['linkedin_posted' => 1]);
        }
        if (isset($result['text'])) {
            WP_CLI::log("----- post text -----\n{$result['text']}\n---------------------");
            WP_CLI::log('annotations: ' . wp_json_encode($result['input']['metadata']['linkedin']['annotations'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        WP_CLI::success(AMNP_LinkedIn::mode() . ': ' . ($result['post_id'] ?? '') . ', ' . ($result['annotations'] ?? 0) . ' mention(s)');
    }

    /**
     * Import the LinkedIn company URN/name cache of extract_news.
     *
     * ## OPTIONS
     *
     * --file=<path>
     * : Path to extract_news storage/app/linkedin.json.
     *
     * @subcommand linkedin-import-cache
     */
    public function linkedin_import_cache($args, $assoc): void
    {
        amnp_load_pipeline();
        $data = json_decode((string) @file_get_contents($assoc['file']), true);
        if (!is_array($data)) {
            WP_CLI::error('Unreadable JSON file.');
        }
        $counts = AMNP_LinkedIn::importCache($data);
        WP_CLI::success("LinkedIn cache: {$counts['urns']} URNs, {$counts['names']} names.");
    }

    /**
     * Alert by email on high server load or abnormal Cloudflare traffic
     * (meant to run every 5 minutes).
     *
     * @subcommand security-monitor
     */
    public function security_monitor($args, $assoc): void
    {
        amnp_load_pipeline();
        $result = (new AMNP_Security())->run();

        $load = $result['load'] ? vsprintf('%.2f / %.2f / %.2f', $result['load']) : 'n/a';
        $traffic = ($result['summary']['success'] ?? false)
            ? "{$result['summary']['total_requests']} requests, {$result['summary']['mitigated_requests']} mitigated (5 min)"
            : 'Cloudflare: ' . ($result['summary']['message'] ?? 'unavailable');
        // Timestamp at the end: grep "^load" and the "$2 = 1-min load" parsing keep working.
        WP_CLI::log("load {$load} · {$traffic} · " . gmdate('Y-m-d H:i') . ' UTC');
        foreach ($result['snapshot'] ?? [] as $line) {
            WP_CLI::log("snapshot {$line}");
        }

        if (!$result['alerts']) {
            WP_CLI::success("OK — rien d'anormal.");
        } elseif ($result['suppressed']) {
            WP_CLI::warning('Anomalie détectée, alerte déjà envoyée récemment (cooldown) : ' . implode(' | ', $result['alerts']));
        } else {
            WP_CLI::warning(($result['sent'] ? 'ALERTE envoyée : ' : 'ALERTE non envoyée (pas de destinataire) : ') . implode(' | ', $result['alerts']));
        }
    }

    /**
     * List news records.
     *
     * ## OPTIONS
     *
     * [--status=<status>]
     * : 0 pending, 1 syncing, 2 synced.
     *
     * [--limit=<n>]
     * : Default 20.
     */
    public function list($args, $assoc): void
    {
        global $wpdb;
        $where = isset($assoc['status']) ? $wpdb->prepare(' WHERE status = %d', (int) $assoc['status']) : '';
        $limit = max(1, (int) ($assoc['limit'] ?? 20));
        $rows = $wpdb->get_results('SELECT id, lang, status, wp_post_id, LEFT(title, 70) AS title, categories, tags, image_path, created_at FROM ' . AMNP_DB::news() . $where . " ORDER BY id DESC LIMIT {$limit}", ARRAY_A);
        foreach ($rows as &$row) {
            $row['image_path'] = $row['image_path'] ? basename($row['image_path']) : '';
        }
        WP_CLI\Utils\format_items('table', $rows, ['id', 'lang', 'status', 'wp_post_id', 'title', 'categories', 'tags', 'image_path', 'created_at']);
    }

    /**
     * Check configuration and connectivity (IMAP, OpenAI, author, GD).
     */
    public function check($args, $assoc): void
    {
        amnp_load_pipeline();
        $line = static fn (string $label, bool $ok, string $detail = '') => WP_CLI::log(($ok ? '✓ ' : '✗ ') . str_pad($label, 22) . $detail);

        $line('PHP imap extension', extension_loaded('imap'));
        $line('PHP gd extension', extension_loaded('gd'), function_exists('imagewebp') ? '(webp ok)' : '');
        $line('Author user', (bool) get_user_by('login', AMNP_Config::str('AUTHOR_LOGIN')), AMNP_Config::str('AUTHOR_LOGIN'));
        $line('OpenAI key set', AMNP_Config::str('OPENAI_API_KEY') !== '', AMNP_Config::str('OPENAI_MODEL') . ' / ' . AMNP_Config::str('OPENAI_FALLBACK_MODEL'));
        $line('Publish status', true, AMNP_Config::str('PUBLISH_STATUS'));
        $line('Mark emails read', true, AMNP_Config::bool('IMAP_MARK_READ') ? 'yes' : 'NO (test mode)');
        $line('Cloudflare purge', true, AMNP_Config::bool('CLOUDFLARE_PURGE') ? 'on' : 'off');
        $line('LinkedIn mode', true, AMNP_LinkedIn::mode() . (AMNP_Config::str('BUFFER_API_KEY') !== '' ? ' (Buffer key set)' : ' (no Buffer key)'));
        $line('Notify email', true, AMNP_Config::str('NOTIFY_EMAIL') ?: '(disabled)');
        $line('Image queue dir', is_writable(AMNP_Image::queueDir()), AMNP_Image::queueDir());

        try {
            $ids = (new AMNP_Mailbox())->getLatestEmailIds(1);
            $line('IMAP connection', true, 'latest id ' . ($ids[0] ?? '-'));
        } catch (\Throwable $e) {
            $line('IMAP connection', false, $e->getMessage());
        }

        $ping = wp_remote_get('https://api.openai.com/v1/models', ['timeout' => 15, 'headers' => ['Authorization' => 'Bearer ' . AMNP_Config::str('OPENAI_API_KEY')]]);
        $code = is_wp_error($ping) ? $ping->get_error_message() : (string) wp_remote_retrieve_response_code($ping);
        $line('OpenAI API reachable', $code === '200', $code);
    }

    /**
     * Drop the raw email copies kept on old records (keeps the table small).
     *
     * ## OPTIONS
     *
     * [--days=<n>]
     * : Keep raw data younger than N days. Default 30.
     *
     * @subcommand purge-raw
     */
    public function purge_raw($args, $assoc): void
    {
        global $wpdb;
        $days = max(1, (int) ($assoc['days'] ?? 30));
        $cutoff = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
        $news = $wpdb->query($wpdb->prepare('UPDATE ' . AMNP_DB::news() . ' SET content_brut = NULL WHERE status = %d AND content_brut IS NOT NULL AND created_at < %s', AMNP_DB::STATUS_SYNCED, $cutoff));
        $ignored = $wpdb->query($wpdb->prepare('UPDATE ' . AMNP_DB::ignored() . ' SET raw_email_json = NULL WHERE raw_email_json IS NOT NULL AND created_at < %s', $cutoff));
        $logs = $wpdb->query($wpdb->prepare('DELETE FROM ' . AMNP_DB::logs() . ' WHERE started_at < %s', gmdate('Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS)));
        WP_CLI::success("Raw data cleared: {$news} news, {$ignored} ignored emails; {$logs} logs older than 90 days deleted.");
    }
}
