<?php
/**
 * AI Audit Log screen
 *
 * Shows every AI action with what it cost and what it retrieved:
 *  - a per-action summary (runs, failures, median and p95 time, tokens),
 *  - one row per action with duration and tokens,
 *  - an expandable trace per row: the stages and their timings, every
 *    source of context with the posts it contributed (and similarity scores
 *    for semantic search), each model call, and any errors.
 *
 * Plus a JSONL export of rows with their traces, as raw material for evals.
 */

if (!defined('ABSPATH')) {
    exit;
}

class WCP_AI_Log_Screen {

    const EXPORT_ACTION = 'wcp_export_ai_traces';

    /** How many posts per source to resolve to titles in the trace view. */
    const TITLES_PER_SOURCE = 25;

    public static function init() {
        add_action('admin_post_' . self::EXPORT_ACTION, array(__CLASS__, 'handle_export'));
    }

    // ------------------------------------------------------------------
    // Screen
    // ------------------------------------------------------------------

    public static function render() {
        $actions = WCP_AI_Logger::instance()->get_recent_actions(200);
        ?>
        <div class="wrap wcp-ai-log">
            <h1><?php esc_html_e('AI Audit Log', 'work-copilot'); ?></h1>
            <p><?php esc_html_e('Every AI action, with what it retrieved, how long it took and what it cost. Open a row to see its trace.', 'work-copilot'); ?></p>

            <?php if (current_user_can('manage_options')) : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin: 0 0 16px;">
                    <input type="hidden" name="action" value="<?php echo esc_attr(self::EXPORT_ACTION); ?>">
                    <?php wp_nonce_field(self::EXPORT_ACTION); ?>
                    <label>
                        <?php esc_html_e('Export the last', 'work-copilot'); ?>
                        <input type="number" name="days" value="30" min="1" max="365" style="width: 70px;">
                        <?php esc_html_e('days as JSONL', 'work-copilot'); ?>
                    </label>
                    <?php submit_button(__('Download', 'work-copilot'), 'secondary', 'submit', false); ?>
                    <span class="description"><?php esc_html_e('One action per line, with its trace — for building eval sets.', 'work-copilot'); ?></span>
                </form>
            <?php endif; ?>

            <?php self::render_summary($actions); ?>

            <h2><?php esc_html_e('Recent actions', 'work-copilot'); ?></h2>
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th style="width: 145px;"><?php esc_html_e('Time', 'work-copilot'); ?></th>
                        <th><?php esc_html_e('Action', 'work-copilot'); ?></th>
                        <th><?php esc_html_e('Model', 'work-copilot'); ?></th>
                        <th><?php esc_html_e('Context', 'work-copilot'); ?></th>
                        <th style="width: 80px;"><?php esc_html_e('Duration', 'work-copilot'); ?></th>
                        <th style="width: 120px;"><?php esc_html_e('Tokens in / out', 'work-copilot'); ?></th>
                        <th style="width: 90px;"><?php esc_html_e('Sources', 'work-copilot'); ?></th>
                        <th style="width: 90px;"><?php esc_html_e('Accepted', 'work-copilot'); ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($actions)) : ?>
                    <tr><td colspan="8"><?php esc_html_e('No AI actions logged yet.', 'work-copilot'); ?></td></tr>
                <?php else : ?>
                    <?php foreach ($actions as $action) : self::render_row($action); endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
        <style>
            .wcp-ai-log .wcp-trace { margin: 0; }
            .wcp-ai-log tr.wcp-trace-row td { padding-top: 0; }
            .wcp-ai-log .wcp-trace-body { max-width: 1100px; }
            .wcp-ai-log .wcp-trace summary { cursor: pointer; color: #2271b1; }
            .wcp-ai-log .wcp-trace-body { margin-top: 8px; padding: 10px 12px; background: #f6f7f7; border-left: 3px solid #c3c4c7; }
            .wcp-ai-log .wcp-trace-body h4 { margin: 10px 0 4px; }
            .wcp-ai-log .wcp-trace-body h4:first-child { margin-top: 0; }
            .wcp-ai-log .wcp-trace-body table { border-collapse: collapse; }
            .wcp-ai-log .wcp-trace-body td, .wcp-ai-log .wcp-trace-body th { padding: 2px 10px 2px 0; text-align: left; vertical-align: top; }
            .wcp-ai-log .wcp-flag { color: #b32d2e; font-weight: 600; }
            .wcp-ai-log .wcp-muted { color: #646970; }
        </style>
        <?php
    }

    /**
     * Per action type over the rows shown: runs, failures, median and p95
     * duration, average tokens.
     */
    private static function render_summary($actions) {
        $groups = array();
        foreach ($actions as $action) {
            $type = preg_replace('/^(failed|unlogged):/', '', (string) $action['action_type']);
            $g    = &$groups[$type];
            $g['runs']     = ($g['runs'] ?? 0) + 1;
            $g['failures'] = ($g['failures'] ?? 0) + (strpos((string) $action['action_type'], 'failed:') === 0 ? 1 : 0);
            if ($action['duration_ms'] !== null) {
                $g['durations'][] = (int) $action['duration_ms'];
            }
            if ($action['input_tokens'] !== null) {
                $g['in'][]  = (int) $action['input_tokens'];
                $g['out'][] = (int) $action['output_tokens'];
            }
            if (!empty($action['trace']['errors'])) {
                $g['errors'] = ($g['errors'] ?? 0) + 1;
            }
            unset($g);
        }
        if (!$groups) {
            return;
        }
        ksort($groups);
        ?>
        <h2><?php esc_html_e('By action (rows below)', 'work-copilot'); ?></h2>
        <table class="wp-list-table widefat fixed striped" style="max-width: 980px;">
            <thead><tr>
                <th><?php esc_html_e('Action', 'work-copilot'); ?></th>
                <th><?php esc_html_e('Runs', 'work-copilot'); ?></th>
                <th><?php esc_html_e('Failed', 'work-copilot'); ?></th>
                <th><?php esc_html_e('With errors', 'work-copilot'); ?></th>
                <th><?php esc_html_e('Median time', 'work-copilot'); ?></th>
                <th><?php esc_html_e('p95 time', 'work-copilot'); ?></th>
                <th><?php esc_html_e('Avg tokens in / out', 'work-copilot'); ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($groups as $type => $g) : ?>
                <tr>
                    <td><?php echo esc_html($type); ?></td>
                    <td><?php echo (int) $g['runs']; ?></td>
                    <td><?php echo $g['failures'] ? '<span class="wcp-flag">' . (int) $g['failures'] . '</span>' : '0'; ?></td>
                    <td><?php echo !empty($g['errors']) ? '<span class="wcp-flag">' . (int) $g['errors'] . '</span>' : '0'; ?></td>
                    <td><?php echo esc_html(self::fmt_ms(self::percentile($g['durations'] ?? array(), 50))); ?></td>
                    <td><?php echo esc_html(self::fmt_ms(self::percentile($g['durations'] ?? array(), 95))); ?></td>
                    <td><?php echo !empty($g['in'])
                        ? esc_html(number_format_i18n(array_sum($g['in']) / count($g['in'])) . ' / ' . number_format_i18n(array_sum($g['out']) / count($g['out'])))
                        : '<span class="wcp-muted">–</span>'; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p class="description"><?php esc_html_e('Rows written before tracing was added have no duration or tokens and are left out of those columns.', 'work-copilot'); ?></p>
        <?php
    }

    private static function render_row($action) {
        $trace   = is_array($action['trace']) ? $action['trace'] : null;
        $failed  = strpos((string) $action['action_type'], 'failed:') === 0;
        $sources = $trace ? count($trace['sources'] ?? array()) : null;
        ?>
        <tr>
            <td><?php echo esc_html($action['timestamp']); ?></td>
            <td>
                <?php echo $failed ? '<span class="wcp-flag">' . esc_html($action['action_type']) . '</span>' : esc_html($action['action_type']); ?>
            </td>
            <td><?php echo esc_html((string) $action['model']); ?></td>
            <td>
                <?php if (!empty($action['context_post_id'])) : ?>
                    <a href="<?php echo esc_url(get_permalink($action['context_post_id'])); ?>"><?php echo esc_html(get_the_title($action['context_post_id'])); ?></a>
                <?php else : ?>
                    <span class="wcp-muted">–</span>
                <?php endif; ?>
            </td>
            <td><?php echo esc_html(self::fmt_ms($action['duration_ms'])); ?></td>
            <td><?php echo $action['input_tokens'] !== null
                ? esc_html(number_format_i18n((int) $action['input_tokens']) . ' / ' . number_format_i18n((int) $action['output_tokens']))
                : '<span class="wcp-muted">–</span>'; ?></td>
            <td><?php echo $sources === null ? '<span class="wcp-muted">–</span>' : (int) $sources; ?></td>
            <td><?php echo !empty($action['accepted_items']) ? count((array) $action['accepted_items']) : 0; ?></td>
        </tr>
        <?php if ($trace) : ?>
            <tr class="wcp-trace-row">
                <td colspan="8">
                    <details class="wcp-trace">
                        <summary><?php esc_html_e('Trace', 'work-copilot'); ?></summary>
                        <div class="wcp-trace-body"><?php self::render_trace($trace, $action); ?></div>
                    </details>
                </td>
            </tr>
        <?php endif; ?>
        <?php
    }

    private static function render_trace($trace, $action) {
        if (!empty($action['prompt'])) {
            echo '<h4>' . esc_html__('Prompt', 'work-copilot') . '</h4>';
            echo '<div>' . esc_html(mb_substr((string) $action['prompt'], 0, 500)) . '</div>';
        }

        if (!empty($trace['errors'])) {
            echo '<h4 class="wcp-flag">' . esc_html__('Errors', 'work-copilot') . '</h4><ul>';
            foreach ($trace['errors'] as $error) {
                echo '<li><strong>' . esc_html($error['where']) . ':</strong> ' . esc_html($error['message']) . '</li>';
            }
            echo '</ul>';
        }

        echo '<h4>' . esc_html__('Stages', 'work-copilot') . '</h4><table>';
        foreach ((array) ($trace['stages'] ?? array()) as $stage) {
            $extra = $stage;
            unset($extra['stage'], $extra['ms']);
            echo '<tr><td>' . esc_html($stage['stage']) . '</td><td>' . esc_html(self::fmt_ms($stage['ms'])) . '</td><td class="wcp-muted">' . esc_html(self::kv($extra)) . '</td></tr>';
        }
        echo '<tr><td><strong>' . esc_html__('whole request', 'work-copilot') . '</strong></td><td><strong>' . esc_html(self::fmt_ms($trace['total_ms'] ?? null)) . '</strong></td><td></td></tr>';
        echo '</table>';

        if (!empty($trace['notes'])) {
            echo '<h4>' . esc_html__('Notes', 'work-copilot') . '</h4><div class="wcp-muted">' . esc_html(self::kv($trace['notes'])) . '</div>';
        }

        if (!empty($trace['sources'])) {
            echo '<h4>' . esc_html__('Context sources', 'work-copilot') . '</h4>';
            foreach ($trace['sources'] as $source) {
                self::render_source($source, $trace);
            }
        }

        if (!empty($trace['prompt'])) {
            $truncated = $trace['prompt']['truncated'] ?? array();
            echo '<h4>' . esc_html__('Prompt context', 'work-copilot') . '</h4><div>'
                . esc_html(sprintf(__('%s characters', 'work-copilot'), number_format_i18n((int) $trace['prompt']['chars'])))
                . ($truncated ? ' — <span class="wcp-flag">' . esc_html(sprintf(_n('%d item cut to the per-item limit', '%d items cut to the per-item limit', count($truncated), 'work-copilot'), count($truncated))) . '</span>' : '')
                . '</div>';
        }

        if (!empty($trace['llm'])) {
            echo '<h4>' . esc_html__('Model calls', 'work-copilot') . '</h4><table><tr class="wcp-muted"><th>model</th><th>time</th><th>in</th><th>out</th><th>cache read</th><th>stop</th><th></th></tr>';
            foreach ($trace['llm'] as $call) {
                $model = $call['model'] ?? $call['model_requested'] ?? '';
                if (!empty($call['model']) && !empty($call['model_requested']) && strpos($call['model'], $call['model_requested']) !== 0) {
                    $model .= ' (asked for ' . $call['model_requested'] . ')';
                }
                echo '<tr><td>' . esc_html($model) . '</td>'
                    . '<td>' . esc_html(self::fmt_ms($call['ms'] ?? null)) . '</td>'
                    . '<td>' . esc_html(isset($call['in']) ? number_format_i18n($call['in']) : '–') . '</td>'
                    . '<td>' . esc_html(isset($call['out']) ? number_format_i18n($call['out']) : '–') . '</td>'
                    . '<td>' . esc_html(isset($call['cache_read']) ? number_format_i18n($call['cache_read']) : '–') . '</td>'
                    . '<td>' . (in_array($call['stop'] ?? '', array('max_tokens', 'refusal'), true) ? '<span class="wcp-flag">' . esc_html($call['stop']) . '</span>' : esc_html((string) ($call['stop'] ?? ''))) . '</td>'
                    . '<td>' . (!empty($call['error']) ? '<span class="wcp-flag">' . esc_html($call['error']) . '</span>' : '') . '</td></tr>';
            }
            echo '</table>';
        }
    }

    private static function render_source($source, $trace) {
        $label = $source['source'] . ' — ' . sprintf(_n('%d post', '%d posts', (int) $source['count'], 'work-copilot'), (int) $source['count']);
        $flags = array();
        if (!empty($source['capped'])) {
            $flags[] = sprintf(__('hit its limit of %d; anything past it was left out', 'work-copilot'), (int) $source['limit']);
        }
        if (!empty($source['not_published'])) {
            $flags[] = sprintf(__('%d not published (trashed or draft)', 'work-copilot'), count((array) $source['not_published']));
        }

        $truncated = array_flip((array) ($trace['prompt']['truncated'] ?? array()));

        echo '<details style="margin: 2px 0;"><summary>' . esc_html($label) . '</summary>';
        if ($flags) {
            echo '<div class="wcp-flag">' . esc_html(implode('; ', $flags)) . '</div>';
        }

        $rows = array();
        if (!empty($source['hits'])) {
            foreach ($source['hits'] as $hit) {
                $rows[] = array((int) $hit[0], $hit[1]);
            }
        } else {
            foreach ((array) ($source['ids'] ?? array()) as $id) {
                $rows[] = array((int) $id, null);
            }
        }

        $shown = array_slice($rows, 0, self::TITLES_PER_SOURCE);
        _prime_post_caches(array_column($shown, 0), false, false);

        echo '<table>';
        foreach ($shown as $row) {
            list($id, $score) = $row;
            $post = get_post($id);
            echo '<tr><td class="wcp-muted">#' . (int) $id . '</td><td>'
                . ($score !== null ? esc_html(number_format((float) $score, 3)) : '')
                . '</td><td>'
                . ($post ? '<a href="' . esc_url(get_permalink($post)) . '">' . esc_html($post->post_title ?: '(untitled)') . '</a>' : '<span class="wcp-flag">' . esc_html__('deleted', 'work-copilot') . '</span>')
                . ($post && $post->post_status !== 'publish' ? ' <span class="wcp-flag">' . esc_html($post->post_status) . '</span>' : '')
                . (isset($truncated[$id]) ? ' <span class="wcp-flag">' . esc_html__('cut', 'work-copilot') . '</span>' : '')
                . '</td></tr>';
        }
        echo '</table>';
        if (count($rows) > count($shown)) {
            echo '<div class="wcp-muted">' . esc_html(sprintf(__('…and %d more (all are in the JSONL export).', 'work-copilot'), count($rows) - count($shown))) . '</div>';
        }
        echo '</details>';
    }

    // ------------------------------------------------------------------
    // Export
    // ------------------------------------------------------------------

    /**
     * Download recent audit rows as JSON Lines: one action per line with its
     * prompt, context post, outcome and full trace — the raw material for
     * turning real usage into eval cases.
     */
    public static function handle_export() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to export the AI log.', 'work-copilot'), '', array('response' => 403));
        }
        check_admin_referer(self::EXPORT_ACTION);

        global $wpdb;
        $days = isset($_POST['days']) ? max(1, min(365, (int) $_POST['days'])) : 30;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT action_id, action_type, timestamp, model, prompt, context_post_id, duration_ms, input_tokens, output_tokens, cache_read_tokens, accepted_items, dismissed_items, trace
             FROM {$wpdb->prefix}wcp_ai_actions
             WHERE timestamp >= DATE_SUB(NOW(), INTERVAL %d DAY)
             ORDER BY timestamp ASC",
            $days
        ), ARRAY_A);

        nocache_headers();
        header('Content-Type: application/x-ndjson; charset=utf-8');
        header('Content-Disposition: attachment; filename="wp-copilot-ai-traces-' . gmdate('Y-m-d') . '.jsonl"');

        foreach ((array) $rows as $row) {
            foreach (array('accepted_items', 'dismissed_items', 'trace') as $json_column) {
                $row[$json_column] = $row[$json_column] !== null ? json_decode($row[$json_column], true) : null;
            }
            foreach (array('context_post_id', 'duration_ms', 'input_tokens', 'output_tokens', 'cache_read_tokens') as $int_column) {
                $row[$int_column] = $row[$int_column] !== null ? (int) $row[$int_column] : null;
            }
            echo wp_json_encode($row) . "\n";
        }
        exit;
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private static function percentile($values, $pct) {
        if (!$values) {
            return null;
        }
        sort($values);
        $index = (int) ceil($pct / 100 * count($values)) - 1;

        return $values[max(0, min(count($values) - 1, $index))];
    }

    private static function fmt_ms($ms) {
        if ($ms === null || $ms === '') {
            return '–';
        }
        $ms = (int) $ms;

        return $ms >= 1000 ? number_format_i18n($ms / 1000, 1) . ' s' : $ms . ' ms';
    }

    private static function kv($values) {
        $parts = array();
        foreach ((array) $values as $key => $value) {
            if (is_array($value)) {
                $value = implode(',', array_map('strval', $value));
            } elseif (is_bool($value)) {
                $value = $value ? 'yes' : 'no';
            }
            $parts[] = $key . '=' . $value;
        }

        return implode('  ', $parts);
    }
}
