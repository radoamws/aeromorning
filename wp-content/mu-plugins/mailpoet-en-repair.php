<?php
/**
 * Plugin Name: AeroMorning MailPoet EN database repair
 * Description: Diagnoses and re-runs the MailPoet 5.45.2 database migrations that never took effect on the EN site. See DEPLOYMENT-NOTES.md (2026-11-30). Remove once the EN newsletter sends again.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * MailPoet 5.33 -> 5.45.2 (2026-11-20) added columns that the EN tables never got
 * (subscribers.tracking_consent, subscribers.segments_count,
 * statistics_newsletters.sent_with_tracking). The sending worker treats that error as
 * "schema mid-migration" and silently retries every 20 s, so nothing was sent. All the
 * schema migrations of that update check before altering, so re-running them is safe.
 */
const AEROMORNING_MP_DB_MIGRATIONS = [
    'Migration_20260622_120000_Db', 'Migration_20260709_120000_Db', 'Migration_20260715_100000_Db',
    'Migration_20260907_120000_Db', 'Migration_20260914_143939_Db', 'Migration_20260914_145549_Db',
    'Migration_20260922_082011_Db', 'Migration_20260929_101500_Db', 'Migration_20261002_093000_Db',
    'Migration_20261015_120000_Db',
];
const AEROMORNING_MP_APP_MIGRATIONS = [
    'Migration_20260623_120000_App', 'Migration_20260805_120000_App', 'Migration_20260826_120000_App',
    'Migration_20260902_130046_App', 'Migration_20261006_143614_App', 'Migration_20261103_092807_App',
];
const AEROMORNING_MP_COLUMNS = [
    'subscribers' => ['tracking_consent', 'segments_count', 'source_plugin', 'source_url'],
    'statistics_newsletters' => ['sent_with_tracking'],
];

function aeromorning_mp_repair_allowed(): bool
{
    global $wpdb;
    return is_admin()
        && get_current_blog_id() === 2
        && current_user_can('manage_options')
        && class_exists('\MailPoet\Config\Env')
        && class_exists('\MailPoet\DI\ContainerWrapper')
        && class_exists('\MailPoet\Migrator\Migrator')
        // MailPoet must have booted for this very site (see mailpoet-multisite.php).
        && \MailPoet\Config\Env::$dbPrefix === $wpdb->prefix . 'mailpoet_';
}

function aeromorning_mp_missing_columns(): array
{
    global $wpdb;
    $missing = [];
    foreach (AEROMORNING_MP_COLUMNS as $table => $columns) {
        $full = $wpdb->prefix . 'mailpoet_' . $table;
        $existing = (array) $wpdb->get_col("SHOW COLUMNS FROM `{$full}`");
        foreach ($columns as $column) {
            if (!in_array($column, $existing, true)) {
                $missing[] = "{$table}.{$column}";
            }
        }
    }
    return $missing;
}

function aeromorning_mp_migration_rows(): array
{
    global $wpdb;
    $names = array_merge(AEROMORNING_MP_DB_MIGRATIONS, AEROMORNING_MP_APP_MIGRATIONS);
    $in = implode(',', array_fill(0, count($names), '%s'));
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT name, started_at, completed_at, retries, LEFT(error, 300) AS error
         FROM `{$wpdb->prefix}mailpoet_migrations` WHERE name IN ($in)",
        $names
    ), ARRAY_A);
    $byName = [];
    foreach ((array) $rows as $row) {
        $byName[$row['name']] = $row;
    }
    return $byName;
}

add_action('admin_init', function () {
    if (empty($_GET['aeromorning_mp_repair']) || !aeromorning_mp_repair_allowed()) {
        return;
    }
    check_admin_referer('aeromorning_mp_repair');
    global $wpdb;

    @set_time_limit(600);
    $before = aeromorning_mp_missing_columns();
    $result = ['before' => $before, 'error' => null];

    // Forget the schema migrations so the Migrator runs them again (they are idempotent).
    $in = implode(',', array_fill(0, count(AEROMORNING_MP_DB_MIGRATIONS), '%s'));
    $result['reset'] = (int) $wpdb->query($wpdb->prepare(
        "DELETE FROM `{$wpdb->prefix}mailpoet_migrations` WHERE name IN ($in)",
        AEROMORNING_MP_DB_MIGRATIONS
    ));
    try {
        \MailPoet\DI\ContainerWrapper::getInstance()->get(\MailPoet\Migrator\Migrator::class)->run();
    } catch (\Throwable $e) {
        $result['error'] = $e->getMessage();
        error_log('[aeromorning] MailPoet EN migration repair failed: ' . $e);
    }
    $result['after'] = aeromorning_mp_missing_columns();
    set_transient('aeromorning_mp_repair_result', $result, HOUR_IN_SECONDS);

    wp_safe_redirect(remove_query_arg(['aeromorning_mp_repair', '_wpnonce']));
    exit;
});

add_action('admin_notices', function () {
    if (!aeromorning_mp_repair_allowed()) {
        return;
    }
    $page = isset($_GET['page']) ? (string) $_GET['page'] : '';
    $result = get_transient('aeromorning_mp_repair_result');
    $missing = aeromorning_mp_missing_columns();
    // Stay quiet everywhere except MailPoet pages once the schema is complete.
    if (!$missing && !$result && strpos($page, 'mailpoet') !== 0) {
        return;
    }

    $settings = \MailPoet\DI\ContainerWrapper::getInstance()->get(\MailPoet\Settings\SettingsController::class);
    $rows = aeromorning_mp_migration_rows();
    $class = $missing ? 'notice-error' : 'notice-success';

    echo '<div class="notice ' . esc_attr($class) . '"><p><strong>AeroMorning : base MailPoet EN</strong> — version ',
        esc_html((string) \MailPoet\Config\Env::$version), ', db_version ', esc_html((string) $settings->get('db_version')), '</p>';

    if ($result) {
        echo '<p>Dernière réparation : ', (int) $result['reset'], ' migration(s) relancée(s). Colonnes manquantes avant : ',
            esc_html(implode(', ', $result['before']) ?: 'aucune'), ' ; après : ',
            esc_html(implode(', ', $result['after']) ?: 'aucune'), '.',
            $result['error'] ? ' <strong>Erreur : ' . esc_html($result['error']) . '</strong>' : '', '</p>';
    }

    echo '<p>Colonnes manquantes : <strong>', esc_html(implode(', ', $missing) ?: 'aucune'), '</strong></p>';
    echo '<details><summary>Migrations de la mise à jour 5.45.2</summary><table class="widefat striped" style="max-width:1100px"><tr><th>Migration</th><th>Début</th><th>Fin</th><th>Essais</th><th>Erreur</th></tr>';
    foreach (array_merge(AEROMORNING_MP_DB_MIGRATIONS, AEROMORNING_MP_APP_MIGRATIONS) as $name) {
        $row = $rows[$name] ?? null;
        echo '<tr><td>', esc_html($name), '</td>';
        if ($row) {
            echo '<td>', esc_html((string) $row['started_at']), '</td><td>', esc_html((string) $row['completed_at']), '</td><td>',
                esc_html((string) $row['retries']), '</td><td>', esc_html((string) $row['error']), '</td>';
        } else {
            echo '<td colspan="4"><em>jamais lancée</em></td>';
        }
        echo '</tr>';
    }
    echo '</table></details>';

    if ($missing) {
        $url = wp_nonce_url(add_query_arg('aeromorning_mp_repair', '1'), 'aeromorning_mp_repair');
        echo '<p><a class="button button-primary" href="', esc_url($url), '">Réparer la base MailPoet EN</a> ',
            '(relance les 10 migrations de structure de la mise à jour, sans toucher aux données)</p>';
    }
    echo '</div>';
});
