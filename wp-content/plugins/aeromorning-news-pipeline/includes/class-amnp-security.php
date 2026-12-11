<?php
/**
 * Load + attack-traffic alert. Port of extract_news security:monitor, now
 * running on the WordPress server itself (so the load average is the one
 * that matters again). Same thresholds, one alert per hour at most.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class AMNP_Security
{
    private const LOAD_THRESHOLD = 8.0;
    private const REQUESTS_PER_MINUTE_THRESHOLD = 1000; // ~60k/h sustained
    private const MITIGATED_RATIO_THRESHOLD = 0.5;      // >50% blocked/challenged
    private const ALERT_COOLDOWN_MINUTES = 60;
    private const CHECK_WINDOW_MINUTES = 5;
    private const COOLDOWN_KEY = 'amnp_security_last_alert';

    /** @return array{alerts: string[], sent: bool, suppressed: bool, load: ?array, summary: array} */
    public function run(): array
    {
        $alerts = [];

        $load = function_exists('sys_getloadavg') ? (sys_getloadavg() ?: null) : null;
        if ($load !== null && $load[0] > self::LOAD_THRESHOLD) {
            $alerts[] = sprintf("Charge serveur élevée : load average %.2f (1min) / %.2f (5min) / %.2f (15min) — seuil d'alerte : %.1f", $load[0], $load[1], $load[2], self::LOAD_THRESHOLD);
        }

        $summary = (new AMNP_Cloudflare())->getThreatSummary(self::CHECK_WINDOW_MINUTES);
        if ($summary['success'] ?? false) {
            $total = $summary['total_requests'];
            $mitigated = $summary['mitigated_requests'];
            $perMinute = $total / self::CHECK_WINDOW_MINUTES;
            $ratio = $total > 0 ? $mitigated / $total : 0;

            if ($perMinute > self::REQUESTS_PER_MINUTE_THRESHOLD) {
                $alerts[] = sprintf('Volume de trafic anormal : %d requêtes en %d min (~%d/min) — seuil : %d/min', $total, self::CHECK_WINDOW_MINUTES, $perMinute, self::REQUESTS_PER_MINUTE_THRESHOLD);
            }
            if ($total > 100 && $ratio > self::MITIGATED_RATIO_THRESHOLD) {
                $alerts[] = sprintf('Part anormale de trafic bloqué/challengé par Cloudflare : %d/%d requêtes (%.0f%%) — seuil : %.0f%%', $mitigated, $total, $ratio * 100, self::MITIGATED_RATIO_THRESHOLD * 100);
            }
        } else {
            AMNP_Logger::warning('security-monitor: Cloudflare threat summary unavailable', $summary);
        }

        // On high load, record what the server is busy with. The cooldown only
        // throttles emails, so every 5-minute run during an incident logs one.
        $snapshot = ($load !== null && $load[0] > self::LOAD_THRESHOLD) ? $this->loadSnapshot() : [];

        $result = ['alerts' => $alerts, 'sent' => false, 'suppressed' => false, 'load' => $load, 'summary' => $summary, 'snapshot' => $snapshot];
        if (!$alerts) {
            return $result;
        }
        if (get_site_transient(self::COOLDOWN_KEY)) {
            AMNP_Logger::info('security-monitor: anomaly detected, alert suppressed by cooldown', ['alerts' => $alerts]);
            $result['suppressed'] = true;
            return $result;
        }

        $result['sent'] = $this->sendAlert($alerts, $summary, $snapshot);
        set_site_transient(self::COOLDOWN_KEY, gmdate('c'), self::ALERT_COOLDOWN_MINUTES * MINUTE_IN_SECONDS);
        return $result;
    }

    /**
     * What the account is running right now: busiest processes, process count
     * per command, and active MySQL queries. Each part is skipped silently if
     * the host does not allow it (shell_exec disabled, no PROCESS privilege).
     *
     * @return string[]
     */
    private function loadSnapshot(): array
    {
        $lines = [];

        if (function_exists('shell_exec')) {
            $top = (string) @shell_exec('ps -u "$(id -un)" -o pid=,etimes=,pcpu=,pmem=,stat=,args= --sort=-pcpu 2>/dev/null | head -15');
            if (trim($top) !== '') {
                $lines[] = 'Top processes (pid, seconds running, %cpu, %mem, state, command):';
                foreach (explode("\n", rtrim($top)) as $row) {
                    $lines[] = '  ' . mb_substr(trim($row), 0, 220);
                }
            }
            $count = (string) @shell_exec('ps -u "$(id -un)" -o comm= 2>/dev/null | sort | uniq -c | sort -rn | head -8');
            if (trim($count) !== '') {
                $lines[] = 'Process count per command: ' . preg_replace('/\s+/', ' ', trim($count));
            }
        }

        global $wpdb;
        $queries = $wpdb->get_results('SHOW FULL PROCESSLIST', ARRAY_A);
        if (is_array($queries)) {
            $active = array_filter($queries, static fn ($q) => ($q['Command'] ?? '') !== 'Sleep' && stripos((string) ($q['Info'] ?? ''), 'PROCESSLIST') === false);
            usort($active, static fn ($a, $b) => (int) $b['Time'] <=> (int) $a['Time']);
            $lines[] = sprintf('MySQL: %d connections, %d active', count($queries), count($active));
            foreach (array_slice($active, 0, 10) as $q) {
                $lines[] = sprintf('  %ss %s %s', $q['Time'], $q['State'] ?? '', mb_substr(preg_replace('/\s+/', ' ', (string) $q['Info']), 0, 200));
            }
        }

        return $lines;
    }

    private function sendAlert(array $alerts, array $summary, array $snapshot = []): bool
    {
        $to = AMNP_Config::str('NOTIFY_EMAIL');
        if ($to === '') {
            AMNP_Logger::warning('security-monitor: AMNP_NOTIFY_EMAIL not set, cannot send alert', ['alerts' => $alerts]);
            return false;
        }

        $lines = ['Alerte sécurité/charge — aeromorning.com (' . gmdate('Y-m-d H:i:s') . ' UTC)', ''];
        foreach ($alerts as $alert) {
            $lines[] = "- {$alert}";
        }
        $lines[] = '';
        foreach (['top_countries' => ['Top pays', 'clientCountryName'], 'top_paths' => ['Top chemins', 'clientRequestPath']] as $key => [$label, $dimension]) {
            if (!empty($summary[$key])) {
                $lines[] = "{$label} (" . self::CHECK_WINDOW_MINUTES . ' min) :';
                foreach ($summary[$key] as $row) {
                    $lines[] = sprintf('  %s : %d', $row['dimensions'][$dimension] ?? '?', $row['count']);
                }
                $lines[] = '';
            }
        }
        if ($snapshot) {
            $lines[] = 'Instantané du serveur :';
            array_push($lines, ...$snapshot);
            $lines[] = '';
        }
        $lines[] = 'Vérifier : Cloudflare → Security → Events, et le load average serveur (uptime).';
        $lines[] = 'Prochaine alerte possible dans ' . self::ALERT_COOLDOWN_MINUTES . " min si l'anomalie persiste.";

        $subject = '[aeromorning.com] Alerte sécurité / charge serveur';
        $body = implode("\n", $lines);

        if (wp_mail($to, $subject, $body)) {
            return true;
        }
        // SMTP plugin down: last resort through PHP mail(), as before.
        AMNP_Logger::error('security-monitor: wp_mail failed, falling back to mail()');
        return @mail($to, $subject, $body, 'From: news@aeromorning.com');
    }
}
