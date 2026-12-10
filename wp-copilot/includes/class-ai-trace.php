<?php
/**
 * AI Trace
 *
 * Request-scoped record of what an AI action actually did: which posts went
 * into the model's context and how each got there, how long each stage took,
 * and what every model call cost. It exists so the AI can be evaluated —
 * "what did it retrieve, what did it miss, how fast, how much" — instead of
 * judged by feel.
 *
 * How it flows:
 *  - Code along the way records into it (context builder, vector search,
 *    reference search, fetch-posts query, the AI client).
 *  - WCP_AI_Logger::log_action() takes the trace and stores it on the audit
 *    row it writes, so each action's row carries its own trace.
 *  - If a request ends with trace data that no audit row took (the action
 *    failed, or doesn't log), a row is written for it anyway — see
 *    capture_unlogged(). Failures are exactly what an eval needs to see.
 *
 * What is stored: post IDs, similarity scores, counts, timings, token usage,
 * models, stop reasons and error messages. Not note text — the audit row's
 * own prompt/context columns already hold what is needed of that, and the
 * same retention purge applies to both.
 *
 * Recording is cheap (array appends) and never throws: tracing must not be
 * able to break the action it observes.
 */

if (!defined('ABSPATH')) {
    exit;
}

class WCP_AI_Trace {

    /** Bump when the stored shape changes, so readers can tell versions apart. */
    const VERSION = 1;

    /** Upper bound on IDs kept per source, so one huge page can't bloat a row. */
    const MAX_IDS = 300;

    private static $stages  = array();
    private static $sources = array();
    private static $llm     = array();
    private static $prompt  = array();
    private static $errors  = array();
    private static $notes   = array();

    // ------------------------------------------------------------------
    // Recording
    // ------------------------------------------------------------------

    /**
     * Start timing a stage. Pass the returned value to end().
     *
     * @return float
     */
    public static function start() {
        return microtime(true);
    }

    /**
     * Record a finished stage.
     *
     * @param float  $started Value from start().
     * @param string $stage   e.g. context_build, embed_query, vector_scan, reference_search.
     * @param array  $extra   Small scalar details (counts, provider, mode).
     */
    public static function end($started, $stage, $extra = array()) {
        self::$stages[] = array_merge(
            array('stage' => (string) $stage, 'ms' => self::ms_since($started)),
            self::scalars($extra)
        );
    }

    /**
     * Record posts that went into (or were returned for) the context.
     *
     * @param string $source How they were chosen: page_items, heading_items,
     *                       recent_sitewide, selected_page_items, pages, rag,
     *                       fetch_query, ...
     * @param array  $hits   Post IDs, or [id, score] pairs for ranked sources.
     * @param array  $meta   Small details: limit, capped, mode, query params.
     */
    public static function add_sources($source, $hits, $meta = array()) {
        $hits    = array_values((array) $hits);
        $total   = count($hits);
        $kept    = array_slice($hits, 0, self::MAX_IDS);
        $entry   = array('source' => (string) $source, 'count' => $total);

        $first = reset($kept);
        if (is_array($first)) {
            $entry['hits'] = array_map(function ($hit) {
                return array((int) $hit[0], round((float) $hit[1], 4));
            }, $kept);
        } else {
            $entry['ids'] = array_map('intval', $kept);
        }
        if ($total > self::MAX_IDS) {
            $entry['ids_truncated'] = true;
        }

        self::$sources[] = array_merge($entry, self::scalars($meta, true));
    }

    /**
     * Record one model API call. Called by WCP_AI_Client::request().
     */
    public static function llm($call) {
        self::$llm[] = self::scalars($call);
    }

    /**
     * Record what the formatted prompt context came to.
     *
     * @param int   $chars         Length of the formatted context.
     * @param int[] $truncated_ids Items whose text was cut to the per-item limit.
     */
    public static function prompt($chars, $truncated_ids = array()) {
        self::$prompt = array(
            'chars'     => (int) $chars,
            'truncated' => array_values(array_map('intval', array_slice($truncated_ids, 0, self::MAX_IDS))),
        );
    }

    /**
     * Record a failure that didn't stop the action — the kind that otherwise
     * looks like "nothing was found" (e.g. vector search failing).
     */
    public static function error($where, $message) {
        self::$errors[] = array('where' => (string) $where, 'message' => mb_substr((string) $message, 0, 300));
    }

    /** Free-form scalar fact about this request (e.g. context_mode). */
    public static function note($key, $value) {
        if (is_scalar($value) || $value === null) {
            self::$notes[(string) $key] = $value;
        }
    }

    // ------------------------------------------------------------------
    // Reading
    // ------------------------------------------------------------------

    public static function has_data() {
        return self::$stages || self::$sources || self::$llm || self::$errors;
    }

    /**
     * Hand over everything recorded so far and start afresh, so each audit
     * row carries only its own action's trace.
     *
     * @return array|null The trace, or null if nothing was recorded.
     */
    public static function consume() {
        if (!self::has_data()) {
            return null;
        }

        $trace = array(
            'v'        => self::VERSION,
            'total_ms' => self::request_ms(),
            'stages'   => self::$stages,
            'sources'  => self::$sources,
            'llm'      => self::$llm,
        );
        if (self::$prompt) {
            $trace['prompt'] = self::$prompt;
        }
        if (self::$errors) {
            $trace['errors'] = self::$errors;
        }
        if (self::$notes) {
            $trace['notes'] = self::$notes;
        }

        self::reset();

        return $trace;
    }

    public static function reset() {
        self::$stages = self::$sources = self::$llm = self::$errors = self::$notes = array();
        self::$prompt = array();
    }

    /**
     * Totals for the audit row's own columns (sortable, cheap to aggregate):
     * duration, and tokens summed over every model call in the trace.
     *
     * @param array|null $trace
     * @return array{duration_ms: ?int, input_tokens: ?int, output_tokens: ?int, cache_read_tokens: ?int}
     */
    public static function totals($trace) {
        $totals = array('duration_ms' => null, 'input_tokens' => null, 'output_tokens' => null, 'cache_read_tokens' => null);
        if (!is_array($trace)) {
            return $totals;
        }

        $totals['duration_ms'] = isset($trace['total_ms']) ? (int) $trace['total_ms'] : null;
        foreach ((array) ($trace['llm'] ?? array()) as $call) {
            foreach (array('input_tokens' => 'in', 'output_tokens' => 'out', 'cache_read_tokens' => 'cache_read') as $column => $key) {
                if (isset($call[$key])) {
                    $totals[$column] = (int) $totals[$column] + (int) $call[$key];
                }
            }
        }

        return $totals;
    }

    // ------------------------------------------------------------------
    // Requests that ended without an audit row
    // ------------------------------------------------------------------

    /**
     * rest_post_dispatch filter: if a WP Copilot request recorded trace data
     * that no audit row took — the action failed before logging, or it is an
     * action that doesn't log — write a row for it, so failures and silent
     * calls still show up (with the route and the response status).
     */
    public static function capture_unlogged($response, $server, $request) {
        if (!self::has_data() || !($request instanceof WP_REST_Request)) {
            return $response;
        }
        if (strpos($request->get_route(), '/work-copilot/v1/') !== 0) {
            return $response;
        }

        $status = ($response instanceof WP_HTTP_Response) ? $response->get_status() : 0;
        $data   = ($response instanceof WP_HTTP_Response) ? $response->get_data() : null;
        $failed = $status >= 400 || (is_array($data) && array_key_exists('success', $data) && !$data['success']);

        if ($failed) {
            $message = is_array($data) && !empty($data['message']) ? $data['message'] : 'HTTP ' . $status;
            self::error('response', $message);
        }

        $action = $request->get_param('action_type') ?: $request->get_param('action');
        WCP_AI_Logger::instance()->log_action(
            ($failed ? 'failed:' : 'unlogged:') . ($action ? sanitize_key($action) : sanitize_key(basename($request->get_route()))),
            array(
                'prompt'          => is_string($request->get_param('prompt')) ? $request->get_param('prompt') : null,
                'input_context'   => array('route' => $request->get_route(), 'status' => $status),
                'context_post_id' => (int) $request->get_param('page_id'),
            )
        );

        return $response;
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private static function ms_since($started) {
        return (int) round((microtime(true) - (float) $started) * 1000);
    }

    /** Milliseconds since the HTTP request began (falls back to 0 outside one). */
    private static function request_ms() {
        $start = isset($_SERVER['REQUEST_TIME_FLOAT']) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : 0;

        return $start ? self::ms_since($start) : 0;
    }

    /**
     * Keep only scalar values (and, if allowed, small scalar arrays), so a
     * caller can't accidentally drop note text or objects into the trace.
     */
    private static function scalars($values, $allow_small_arrays = false) {
        $clean = array();
        foreach ((array) $values as $key => $value) {
            if (is_string($value)) {
                $clean[$key] = mb_substr($value, 0, 300);
            } elseif (is_scalar($value) || $value === null) {
                $clean[$key] = $value;
            } elseif ($allow_small_arrays && is_array($value) && count($value) <= 20) {
                $clean[$key] = self::scalars($value);
            }
        }
        return $clean;
    }
}
