<?php
/**
 * Automode: a bounded, transparent, cancellable agent that chains the assistant's
 * existing actions to fulfil one prompt.
 *
 * GUARDRAILS (CLAUDE.md — human-in-the-loop, AI never writes):
 *  - PLAN FIRST: plan() makes one model call with no side effects; nothing runs until
 *    the user approves the (editable) bullets and the browser calls step().
 *  - READ tools only read. WRITE tools only create PROPOSALS (the same wcp_proposal_*
 *    transients the chips use); they are grouped into approval batches at the end and
 *    applied only if the user accepts them via /ai/proposals/decide.
 *  - BOUNDED: MAX_STEPS steps, READ_BUDGET_CHARS characters of read context, a fixed
 *    tool whitelist, args validated (ids must exist, be inside the run's scope and, for
 *    write targets, be editable by the user).
 *  - CANCELLABLE: the browser drives one step per request; cancel() stops the run.
 *  - HONEST REPORT: the "limits" list is computed here from facts, not written by the
 *    model; the model only narrates what was done / couldn't be done.
 * Every step and the run are logged via WCP_AI_Logger.
 */

if (!defined('ABSPATH')) {
    exit;
}

class WCP_AI_Auto {

    const MAX_STEPS          = 8;
    const READ_BUDGET_CHARS  = 60000;
    const OBS_CHARS          = 3500;  // per observation shown back to the model (a 40-row item listing needs room)
    const OBS_TOTAL_CHARS    = 16000; // all observations shown back to the model
    const PER_PAGE_ITEMS     = 60;
    const RUN_TTL            = HOUR_IN_SECONDS;

    /** Capabilities deliberately NOT available in automode (named in every report). */
    const EXCLUDED = 'creating new pages, rewriting or appending page content, importing documents or PDFs, '
                   . 'linking related items, and applying any change directly';

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    // ---------------------------------------------------------------------
    // Tool catalogue
    // ---------------------------------------------------------------------

    /** name => array(kind, desc, args). kind: read | write */
    private static function catalogue() {
        return array(
            'get_structure' => array('read',  'List the pages and subpages (ids, titles, item counts) within scope.', '{"page_id": optional int}'),
            'read_pages'    => array('read',  'Load the content and items of specific pages into context (bounded). Use ids from get_structure.', '{"page_ids": [int,...max 6], "include_children": optional bool}'),
            'list_items'    => array('read',  'List the items filed under a page (this is how to enumerate a page\'s items — NOT search). Paged: returns the total and up to 40 per call.', '{"page_id": int, "include_subpages": optional bool (default true), "offset": optional int, "limit": optional int<=40, "contains": optional string (title/content filter), "sort": optional "recent"|"oldest"|"title"}'),
            'search_items'  => array('read',  'Find items ANYWHERE by meaning (or title match if embeddings are off). Not for listing a page\'s items — use list_items.', '{"query": string}'),
            'web_search'    => array('read',  'Search the web and summarise the findings (external).', '{"query": string}'),
            'generate_items'      => array('write', 'Propose new items for a page, based on what has been read.', '{"prompt": string, "page_id": int, "item_count": optional int<=8}'),
            'brainstorm_subitems' => array('write', 'Propose sub-items/ideas that riff on existing items of a page.', '{"prompt": string, "page_id": int}'),
            'generate_structure'  => array('write', 'Propose new headings and items (placed under new or existing headings) for ONE page. Good for building out or reorganising a page\'s outline.', '{"prompt": string, "page_id": int}'),
            'spot_gaps'     => array('write', 'Propose items that fill gaps in a page, based on what has been read.', '{"prompt": string, "page_id": int}'),
            'edit_items'    => array('write', 'Propose edits to existing items of a page.', '{"prompt": string, "page_id": int}'),
        );
    }

    /** name => true | string reason it is unavailable right now. */
    private static function availability() {
        $out = array();
        foreach (array_keys(self::catalogue()) as $name) {
            $out[$name] = true;
        }
        if (!WCP_Exa_Client::instance()->is_configured()) {
            $out['web_search'] = 'needs an Exa API key, which is not configured';
        }
        return $out;
    }

    // ---------------------------------------------------------------------
    // Scope
    // ---------------------------------------------------------------------

    /** Page ids the run may read/target: the current page + subpages, or every page when site-wide. */
    private static function scope_ids($page_id) {
        $outline = WCP_AI_Context_Picker::outline($page_id);
        return array_map('intval', wp_list_pluck($outline['nodes'], 'id'));
    }

    private static function scope_label($page_id) {
        return $page_id > 0
            ? 'this page and its subpages (“' . html_entity_decode(get_the_title($page_id)) . '”)'
            : 'the whole site (site-wide chat)';
    }

    // ---------------------------------------------------------------------
    // Run state
    // ---------------------------------------------------------------------

    private static function load_run($run_id) {
        $run = get_transient('wcp_auto_run_' . sanitize_key($run_id));
        if (!is_array($run) || (int) $run['user_id'] !== get_current_user_id()) {
            return new WP_Error('run_not_found', 'This automode run has expired or does not belong to you.', array('status' => 404));
        }
        return $run;
    }

    private static function save_run($run) {
        set_transient('wcp_auto_run_' . $run['id'], $run, self::RUN_TTL);
    }

    // ---------------------------------------------------------------------
    // 1. Plan (no side effects)
    // ---------------------------------------------------------------------

    public function plan($goal, $page_id, $conversation_id) {
        $goal = trim((string) $goal);
        if ($goal === '') {
            return new WP_Error('empty_goal', 'Describe what you want automode to do.', array('status' => 400));
        }
        $avail = self::availability();
        $cat = self::catalogue();

        $tool_lines = array();
        $unavailable = array();
        foreach ($cat as $name => $t) {
            if ($avail[$name] === true) {
                $tool_lines[] = "- {$name} ({$t[0]}): {$t[1]}";
            } else {
                $unavailable[] = array('tool' => $name, 'reason' => $avail[$name]);
            }
        }

        $system = "You plan how an AI assistant will fulfil a request inside a personal knowledge base, using ONLY these tools:\n"
            . implode("\n", $tool_lines)
            . "\nRead tools only read. Write tools only create PROPOSALS that the user must accept; nothing is ever changed directly. "
            . "At most " . self::MAX_STEPS . " steps will run, and reading is limited to " . self::scope_label($page_id) . ".\n"
            . "Write a short plan of 2-6 bullets in plain language, in the order you intend to do them, each naming what you'll do (e.g. "
            . "\"Look at the structure of this page's subpages\", \"Load the 'Hiring' subpage\", \"Propose 5 new items\"). "
            . "If the request is a question or asks for analysis, explanation or advice, plan to read what you need and then \"Write the answer as a chat reply\" (instead of proposing items). "
            . "Every bullet must be an ACTION one of the tools performs (or that final chat reply) — no notes, caveats or disclaimers (the user is told separately that results are proposals). Do not promise anything the tools cannot do. Respond with strict JSON only: {\"plan\":[\"...\"]}";
        $user = "Request: " . $goal;

        $response = WCP_AI_Client::instance()->request_with_conversation($system, $user, array(), 700, 60);
        if (is_wp_error($response)) {
            return $response;
        }
        $parsed = WCP_AI_Actions::instance()->parse_json_response($response['content']);
        $bullets = array();
        if (is_array($parsed)) {
            foreach ((array) ($parsed['plan'] ?? array()) as $b) {
                $b = sanitize_text_field((string) $b);
                if ($b !== '') {
                    $bullets[] = mb_substr($b, 0, 220);
                }
            }
        }
        $bullets = array_slice($bullets, 0, 8);
        if (empty($bullets)) {
            return new WP_Error('plan_failed', 'Could not draft a plan — try rephrasing the request.', array('status' => 502));
        }

        $run = array(
            'id'              => sanitize_key(wp_generate_uuid4()),
            'user_id'         => get_current_user_id(),
            'goal'            => $goal,
            'page_id'         => (int) $page_id,
            'conversation_id' => $conversation_id ?: null,
            'plan'            => $bullets,
            'plan_edited'     => false,
            'status'          => 'planned',
            'steps'           => array(),
            'chars_read'      => 0,
            'read_pages'      => array(),   // page ids loaded so far (also the context for write tools)
            'limits_hit'      => array(),   // facts recorded while running
            'proposals'       => array(),   // outcome => proposal arrays
            'structures'      => array(),   // pass-through create_structure results
            'created'         => time(),
        );
        self::save_run($run);

        return array(
            'run_id'      => $run['id'],
            'plan'        => $bullets,
            'scope'       => self::scope_label($page_id),
            'max_steps'   => self::MAX_STEPS,
            'unavailable' => $unavailable,
        );
    }

    // ---------------------------------------------------------------------
    // 2. Step (executes at most one tool)
    // ---------------------------------------------------------------------

    public function step($run_id, $plan_override = null) {
        set_time_limit(180);
        $run = self::load_run($run_id);
        if (is_wp_error($run)) {
            return $run;
        }
        if (in_array($run['status'], array('done', 'cancelled'), true)) {
            return new WP_Error('run_closed', 'This run has already finished.', array('status' => 409));
        }

        // The user may have edited the bullets before pressing Run.
        if ($run['status'] === 'planned' && is_array($plan_override)) {
            $clean = array();
            foreach ($plan_override as $b) {
                $b = mb_substr(sanitize_text_field((string) $b), 0, 220);
                if ($b !== '') {
                    $clean[] = $b;
                }
            }
            $clean = array_slice($clean, 0, 10);
            if (!empty($clean) && $clean !== $run['plan']) {
                $run['plan'] = $clean;
                $run['plan_edited'] = true;
            }
        }
        $run['status'] = 'running';

        if (count($run['steps']) >= self::MAX_STEPS) {
            $run['limits_hit'][] = 'step_cap';
            return $this->finalize($run, 'step_cap');
        }

        // ---- ask the model for the next action ----
        $decision = $this->decide($run);
        if (is_wp_error($decision)) {
            $run['limits_hit'][] = 'decision_error:' . $decision->get_error_message();
            return $this->finalize($run, 'error');
        }
        if (!empty($decision['finish'])) {
            // The assistant may finish with a chat answer instead of (or as well as) proposals.
            $answer = isset($decision['answer']) && is_string($decision['answer']) ? trim($decision['answer']) : '';
            if ($answer !== '') {
                $run['answer'] = mb_substr($answer, 0, 20000);
            }
            return $this->finalize($run, 'finished');
        }

        $tool = (string) ($decision['next']['tool'] ?? '');
        $args = is_array($decision['next']['args'] ?? null) ? $decision['next']['args'] : array();
        $plan_ref = isset($decision['plan_ref']) && is_numeric($decision['plan_ref']) ? (int) $decision['plan_ref'] : null;

        $n = count($run['steps']) + 1;
        $step = array('n' => $n, 'tool' => $tool, 'args' => $args, 'plan_ref' => $plan_ref, 'ok' => false, 'summary' => '', 'for_model' => '');

        $cat = self::catalogue();
        $avail = self::availability();
        if (!isset($cat[$tool])) {
            $step['summary'] = 'Rejected: “' . sanitize_text_field($tool) . '” is not an automode tool.';
        } elseif ($avail[$tool] !== true) {
            $step['summary'] = 'Not available: ' . $tool . ' ' . $avail[$tool] . '.';
        } else {
            $result = $this->run_tool($run, $tool, $args);
            if (is_wp_error($result)) {
                $step['summary'] = 'Failed: ' . $result->get_error_message();
            } else {
                $step['ok'] = true;
                $step['summary'] = $result['summary'];
                $step['for_model'] = $result['for_model'];
            }
        }
        $run['steps'][] = $step;

        WCP_AI_Logger::instance()->log_action('auto_step', array(
            'model'         => WCP_AI_Client::instance()->effective_model(),
            'prompt'        => $run['goal'],
            'input_context' => array('run_id' => $run['id'], 'step' => $n, 'tool' => $tool, 'args' => $args),
            'output'        => array('ok' => $step['ok'], 'summary' => $step['summary']),
        ));

        self::save_run($run);

        return array(
            'done'  => false,
            'step'  => array('n' => $n, 'tool' => $tool, 'ok' => $step['ok'], 'summary' => $step['summary'], 'why' => sanitize_text_field((string) ($decision['thought'] ?? ''))),
            'steps_left' => self::MAX_STEPS - count($run['steps']),
        );
    }

    /** One model call: what should happen next? */
    private function decide($run) {
        $avail = self::availability();
        $tool_lines = array();
        foreach (self::catalogue() as $name => $t) {
            $tool_lines[] = '- ' . $name . ' (' . $t[0] . ($avail[$name] === true ? '' : ', UNAVAILABLE: ' . $avail[$name]) . '): ' . $t[1] . ' args: ' . $t[2];
        }
        $plan_lines = array();
        foreach ($run['plan'] as $i => $b) {
            $plan_lines[] = $i . '. ' . $b;
        }

        // Observations so far, trimmed (newest kept if the total is too long).
        $obs = array();
        $total = 0;
        foreach (array_reverse($run['steps']) as $s) {
            $line = 'Step ' . $s['n'] . ' ' . $s['tool'] . ' ' . wp_json_encode($s['args']) . ' => ' . ($s['ok'] ? $s['for_model'] : $s['summary']);
            $line = mb_substr($line, 0, self::OBS_CHARS);
            if ($total + strlen($line) > self::OBS_TOTAL_CHARS) {
                break;
            }
            $total += strlen($line);
            array_unshift($obs, $line);
        }

        $system = "You are the controller of a bounded assistant agent inside a personal knowledge base. Fulfil the user's request by choosing ONE next tool call at a time, following the approved plan unless something you learned makes a different step clearly better.\n"
            . "Tools:\n" . implode("\n", $tool_lines) . "\n"
            . "Rules: read tools only read; write tools only create proposals the user must accept. Use page ids exactly as shown by get_structure — never invent ids. "
            . "Pages can hold hundreds of items: get_structure shows each page's total item count (including subpages). To enumerate or find items belonging to a page use list_items (it is paged and gives the total); read_pages only loads the most recent ~60 items per page; search_items searches the whole site and must NOT be used to list a page's items. "
            . "Reading is limited to " . self::scope_label($run['page_id']) . ". You have at most " . self::MAX_STEPS . " steps in total and have used " . count($run['steps']) . ". "
            . "Finish as soon as the request is fulfilled; do not repeat a step that already succeeded. If a tool is UNAVAILABLE or a step failed, work around it or finish.\n"
            . "Respond with strict JSON only, either {\"thought\":\"one short sentence why\",\"plan_ref\":<index of the plan bullet this serves, or null if off-plan>,\"next\":{\"tool\":\"name\",\"args\":{...}}} or {\"finish\":true} or {\"finish\":true,\"answer\":\"your reply in markdown\"}. "
            . "Creating items is not the only way to respond: when the best response to the request is an explanation, analysis, summary, comparison or recommendation, put it in \"answer\" (it is shown to the user as a chat reply) instead of proposing items. Only propose items when the user asked for them or they are clearly the better outcome. An answer must be grounded in what you read in this run — say so plainly if you could not read something.";
        $user = "Request: " . $run['goal'] . "\n\nApproved plan:\n" . implode("\n", $plan_lines)
            . "\n\nWhat has happened so far:\n" . (empty($obs) ? '(nothing yet)' : implode("\n", $obs));

        $response = WCP_AI_Client::instance()->request_with_conversation($system, $user, array(), 4096, 90);
        if (is_wp_error($response)) {
            return $response;
        }
        $parsed = WCP_AI_Actions::instance()->parse_json_response($response['content']);
        if (is_wp_error($parsed) || !is_array($parsed)) {
            return new WP_Error('decide_parse', 'The assistant’s next-step reply could not be read.');
        }
        return $parsed;
    }

    // ---------------------------------------------------------------------
    // Tools
    // ---------------------------------------------------------------------

    /** @return array{summary:string,for_model:string}|WP_Error */
    private function run_tool(&$run, $tool, $args) {
        $page_id = (int) $run['page_id'];
        $scope = self::scope_ids($page_id);

        switch ($tool) {
            case 'get_structure':
                $root = isset($args['page_id']) ? (int) $args['page_id'] : $page_id;
                if ($root > 0 && $page_id > 0 && !in_array($root, $scope, true)) {
                    $run['limits_hit'][] = 'out_of_scope:' . $root;
                    return new WP_Error('out_of_scope', 'That page is outside this run’s scope.');
                }
                $outline = WCP_AI_Context_Picker::outline($root);
                $lines = array();
                foreach ($outline['nodes'] as $nd) {
                    $lines[] = str_repeat('  ', $nd['depth']) . '- [' . $nd['id'] . '] ' . $nd['title'] . ' (' . $nd['items'] . ' items incl. subpages)';
                }
                if ($outline['truncated']) {
                    $run['limits_hit'][] = 'outline_truncated';
                }
                $text = implode("\n", $lines);
                return array('summary' => 'Listed ' . count($lines) . ' page(s).', 'for_model' => mb_substr($text, 0, 5000));

            case 'read_pages':
                return $this->tool_read_pages($run, $args, $scope);

            case 'list_items':
                return $this->tool_list_items($run, $args, $scope);

            case 'search_items':
                $q = trim(sanitize_text_field((string) ($args['query'] ?? '')));
                if ($q === '') {
                    return new WP_Error('bad_args', 'A query is required.');
                }
                $semantic = WCP_Embeddings_Manager::is_enabled();
                $found = array();
                if ($semantic) {
                    $sim = WCP_Embeddings_Client::instance()->find_similar_posts($q, 8, 'post');
                    if (!is_wp_error($sim)) {
                        foreach ((array) $sim as $row) {
                            if (get_post_status($row['post_id']) === 'publish') {
                                $found[] = (int) $row['post_id'];
                            }
                        }
                    }
                } else {
                    $run['limits_hit'][] = 'embeddings_off';
                    $found = get_posts(array('post_type' => 'post', 'post_status' => 'publish', 's' => $q, 'posts_per_page' => 8, 'fields' => 'ids'));
                }
                $lines = array();
                foreach ($found as $id) {
                    $lines[] = '- [' . $id . '] ' . html_entity_decode(get_the_title($id));
                }
                return array('summary' => 'Found ' . count($lines) . ' item(s) for “' . mb_substr($q, 0, 60) . '”.', 'for_model' => $lines ? implode("\n", $lines) : '(no matches)');

            case 'web_search':
                $q = trim(sanitize_text_field((string) ($args['query'] ?? '')));
                if ($q === '') {
                    return new WP_Error('bad_args', 'A query is required.');
                }
                $res = WCP_AI_Actions::instance()->web_search($q, $page_id, null);
                if (is_wp_error($res)) {
                    return $res;
                }
                $msg = is_array($res) ? (string) ($res['message'] ?? '') : '';
                return array('summary' => 'Searched the web for “' . mb_substr($q, 0, 60) . '”.', 'for_model' => mb_substr($msg, 0, self::OBS_CHARS));

            case 'generate_items':
            case 'brainstorm_subitems':
            case 'generate_structure':
            case 'spot_gaps':
            case 'edit_items':
                return $this->tool_write($run, $tool, $args, $scope);
        }
        return new WP_Error('unknown_tool', 'Unknown tool.');
    }

    /**
     * Enumerate the items filed under a page (via the wcp_context taxonomy), paged. This exists so the
     * agent never has to approximate "all items on a page" with a search.
     */
    private function tool_list_items(&$run, $args, $scope) {
        $pid = isset($args['page_id']) ? (int) $args['page_id'] : (int) $run['page_id'];
        if ($pid <= 0 || get_post_type($pid) !== 'page') {
            return new WP_Error('bad_args', 'A valid page_id is required.');
        }
        if ($run['page_id'] > 0 && !in_array($pid, $scope, true)) {
            $run['limits_hit'][] = 'out_of_scope:' . $pid;
            return new WP_Error('out_of_scope', 'That page is outside this run’s scope.');
        }
        if (!current_user_can('read_post', $pid)) {
            return new WP_Error('forbidden', 'You can’t read that page.');
        }
        $with_sub = !isset($args['include_subpages']) || !empty($args['include_subpages']);
        $terms = WCP_Context_Builder::instance()->get_scope_term_ids($pid, $with_sub);
        if (empty($terms)) {
            return array('summary' => 'No items are filed under “' . html_entity_decode(get_the_title($pid)) . '”.', 'for_model' => 'Total: 0 items.');
        }
        $limit  = max(1, min(40, (int) ($args['limit'] ?? 40)));
        $offset = max(0, (int) ($args['offset'] ?? 0));
        $sort   = (string) ($args['sort'] ?? 'recent');
        $query = array(
            'post_type'      => 'post',
            'post_status'    => 'publish',
            'posts_per_page' => $limit,
            'offset'         => $offset,
            'tax_query'      => array(array('taxonomy' => 'wcp_context', 'field' => 'term_id', 'terms' => $terms, 'include_children' => false)),
            'orderby'        => $sort === 'title' ? 'title' : 'date',
            'order'          => ($sort === 'oldest' || $sort === 'title') ? 'ASC' : 'DESC',
        );
        $contains = trim(sanitize_text_field((string) ($args['contains'] ?? '')));
        if ($contains !== '') {
            $query['s'] = $contains;
        }
        $q = new WP_Query($query);
        $total = (int) $q->found_posts;
        $lines = array();
        foreach ($q->posts as $post) {
            $types = wp_get_post_terms($post->ID, 'item_type', array('fields' => 'names'));
            $lines[] = '- [' . $post->ID . '] ' . html_entity_decode($post->post_title) . ' (' . (is_wp_error($types) || empty($types) ? 'item' : $types[0]) . ', ' . substr($post->post_date, 0, 10) . ')';
        }
        $title = html_entity_decode(get_the_title($pid));
        $from = $total ? $offset + 1 : 0;
        $to = $offset + count($lines);
        $head = "Items under “{$title}”" . ($with_sub ? ' (incl. subpages)' : '') . ($contains !== '' ? " matching “{$contains}”" : '') . ": {$total} in total; showing {$from}-{$to}, sorted " . ($sort === 'title' ? 'by title' : ($sort === 'oldest' ? 'oldest first' : 'newest first')) . '.';
        // Fact for the report: whether the agent has seen the whole set. Keep only the latest window per page.
        $run['limits_hit'] = array_values(array_filter($run['limits_hit'], function ($h) use ($title) {
            return strpos($h, 'list_window:' . $title . '|') !== 0;
        }));
        if ($to < $total) {
            $head .= " More remain — call list_items again with offset {$to} to continue.";
            $run['limits_hit'][] = 'list_window:' . $title . '|' . $to . '|' . $total;
        }
        return array('summary' => "Listed {$from}-{$to} of {$total} item(s) under “{$title}”.", 'for_model' => $head . "\n" . implode("\n", $lines));
    }

    private function tool_read_pages(&$run, $args, $scope) {
        $ids = array_slice(array_values(array_unique(array_map('intval', (array) ($args['page_ids'] ?? array())))), 0, 6);
        if (empty($ids)) {
            return new WP_Error('bad_args', 'page_ids is required.');
        }
        $with_children = !empty($args['include_children']);
        $builder = WCP_Context_Builder::instance();
        $loaded = array();
        $skipped = array();
        $texts = array();

        foreach ($ids as $id) {
            if ($run['page_id'] > 0 && !in_array($id, $scope, true)) {
                $run['limits_hit'][] = 'out_of_scope:' . $id;
                $skipped[] = '#' . $id . ' (outside scope)';
                continue;
            }
            if (!$id || get_post_type($id) !== 'page' || !current_user_can('read_post', $id)) {
                $run['limits_hit'][] = 'not_readable:' . $id;
                $skipped[] = '#' . $id . ' (not found or not permitted)';
                continue;
            }
            $title = html_entity_decode(get_the_title($id));
            $remaining = self::READ_BUDGET_CHARS - $run['chars_read'];
            if ($remaining < 2000) {
                $run['limits_hit'][] = 'budget_skipped:' . $title;
                $skipped[] = $title . ' (read budget used up)';
                continue;
            }
            $ctx = $builder->build_context_by_mode($id, 'select', array(
                'selected_pages' => array(array('page_id' => $id, 'include_children' => $with_children, 'include_items' => true)),
                'include_items'  => true,
                'item_limit'     => self::PER_PAGE_ITEMS,
                'limits'         => array('max_chars_per_item' => 3000, 'max_chars_page_summary' => 30000),
            ));
            $text = $builder->format_for_prompt($ctx, array('max_chars_per_item' => 3000, 'max_chars_page_summary' => 30000));
            if (strlen($text) > $remaining) {
                $text = mb_substr($text, 0, $remaining);
                $run['limits_hit'][] = 'budget_truncated:' . $title;
            }
            $run['chars_read'] += strlen($text);
            $run['read_pages'][] = $id;
            foreach ((array) ($ctx['item_totals'] ?? array()) as $it) {
                if ($it['shown'] < $it['total']) {
                    $run['limits_hit'][] = 'items_truncated:' . $it['title'] . '|' . $it['shown'] . '|' . $it['total'];
                    $title .= ' [' . $it['shown'] . ' of ' . $it['total'] . ' items loaded, most recent first]';
                }
            }
            $loaded[] = $title;
            $texts[] = "## {$title}\n" . $text;
        }
        $run['read_pages'] = array_values(array_unique($run['read_pages']));

        if (empty($loaded)) {
            return new WP_Error('nothing_read', 'No pages could be read: ' . implode('; ', $skipped));
        }
        $summary = 'Loaded ' . implode(', ', $loaded) . '.' . ($skipped ? ' Skipped: ' . implode('; ', $skipped) . '.' : '');
        // The model sees a digest only (write tools rebuild the full context themselves).
        return array('summary' => $summary, 'for_model' => $summary . "\n" . mb_substr(implode("\n\n", $texts), 0, self::OBS_CHARS - 200));
    }

    private function tool_write(&$run, $tool, $args, $scope) {
        $prompt = trim(sanitize_textarea_field((string) ($args['prompt'] ?? '')));
        $target = isset($args['page_id']) ? (int) $args['page_id'] : (int) $run['page_id'];
        if ($prompt === '') {
            return new WP_Error('bad_args', 'A prompt is required.');
        }
        if ($target <= 0 || get_post_type($target) !== 'page') {
            return new WP_Error('bad_args', 'A valid page_id is required.');
        }
        if ($run['page_id'] > 0 && !in_array($target, $scope, true)) {
            $run['limits_hit'][] = 'out_of_scope:' . $target;
            return new WP_Error('out_of_scope', 'That page is outside this run’s scope.');
        }
        if (!current_user_can('edit_post', $target)) {
            $run['limits_hit'][] = 'not_editable:' . $target;
            return new WP_Error('forbidden', 'You can’t edit that page, so no proposals were made for it.');
        }

        // Context for the action = the pages read so far (else just the target page).
        if (!empty($run['read_pages'])) {
            $mode = 'select';
            $selected = array();
            foreach ($run['read_pages'] as $pid) {
                $selected[] = array('page_id' => (int) $pid, 'include_children' => false, 'include_items' => true);
            }
        } else {
            $mode = 'page';
            $selected = array();
        }

        $actions = WCP_AI_Actions::instance();
        // conversation_id null: sub-steps must not write into the chat history; the run adds one report message.
        switch ($tool) {
            case 'generate_items':
                $count = isset($args['item_count']) ? max(1, min(8, (int) $args['item_count'])) : 0;
                $res = $actions->generate_items($prompt, $target, $mode, $selected, null, $count);
                break;
            case 'brainstorm_subitems':
                $res = $actions->brainstorm_subitems($prompt, $target, $mode, $selected, null, 0);
                break;
            case 'generate_structure':
                $res = $actions->generate_structure($prompt, $target, $mode, $selected, null, 0);
                break;
            case 'spot_gaps':
                $res = $actions->spot_gaps($target, $prompt, $mode, $selected, null, 0);
                break;
            default:
                $res = $actions->edit_items($prompt, $target, $mode, $selected, null);
        }

        if (is_wp_error($res)) {
            if ($res->get_error_code() === 'no_json') {
                $d = $res->get_error_data();
                $raw = is_array($d) ? (string) ($d['raw'] ?? '') : '';
                return array('summary' => 'The assistant replied with a note instead of proposals: ' . mb_substr($raw, 0, 200), 'for_model' => mb_substr($raw, 0, self::OBS_CHARS));
            }
            return $res;
        }
        $outcome = is_array($res) ? (string) ($res['outcome'] ?? '') : '';
        if ($outcome === 'create_structure') {
            // Structure proposals carry a plan tree and their own batch (applied via the structure approval
            // UI), so they pass through to finalize() unmerged rather than joining the item batches.
            $plan = (array) ($res['plan'] ?? array());
            $nh = count((array) ($plan['new_headings'] ?? array()));
            $ni = count((array) ($plan['page_items'] ?? array()));
            foreach ((array) ($plan['existing_groups'] ?? array()) as $g) {
                $ni += count((array) ($g['items'] ?? array()));
            }
            foreach ((array) ($plan['new_headings'] ?? array()) as $h) {
                $ni += count((array) ($h['items'] ?? array()));
            }
            if (!$nh && !$ni) {
                return array('summary' => 'No structure changes were proposed.', 'for_model' => 'No structure changes were proposed.');
            }
            $run['structures'][] = array('batch_id' => (string) ($res['batch_id'] ?? ''), 'plan' => $plan, 'count' => $nh + $ni);
            $t = html_entity_decode(get_the_title($target));
            return array(
                'summary'   => 'Proposed ' . $nh . ' new heading(s) and ' . $ni . ' item(s) for “' . $t . '” (awaiting your approval).',
                'for_model' => 'Proposed ' . $nh . ' heading(s) and ' . $ni . ' item(s) as a structure update.',
            );
        }
        $props = is_array($res) ? (array) ($res['proposals'] ?? array()) : array();
        if (!in_array($outcome, array('create_items', 'edit_items'), true) || empty($props)) {
            $msg = is_array($res) ? (string) ($res['message'] ?? 'No proposals were produced.') : 'No proposals were produced.';
            return array('summary' => mb_substr($msg, 0, 240), 'for_model' => mb_substr($msg, 0, self::OBS_CHARS));
        }
        foreach ($props as $p) {
            $run['proposals'][$outcome][] = $p;
        }
        // The per-action batch is superseded by the merged batches built in finalize().
        if (!empty($res['batch_id'])) {
            delete_transient('wcp_batch_' . $res['batch_id']);
        }
        $titles = array();
        foreach ($props as $p) {
            $titles[] = (string) ($p['item']['title'] ?? $p['title'] ?? '');
        }
        $titles = array_filter($titles);
        $verb = $outcome === 'edit_items' ? 'edit(s)' : 'new item(s)';
        return array(
            'summary'   => 'Proposed ' . count($props) . ' ' . $verb . ' for “' . html_entity_decode(get_the_title($target)) . '” (awaiting your approval).',
            'for_model' => 'Proposed ' . count($props) . ' ' . $verb . ': ' . mb_substr(implode('; ', $titles), 0, 600),
        );
    }

    // ---------------------------------------------------------------------
    // 3. Cancel
    // ---------------------------------------------------------------------

    public function cancel($run_id) {
        $run = self::load_run($run_id);
        if (is_wp_error($run)) {
            return $run;
        }
        if ($run['status'] === 'done' || $run['status'] === 'cancelled') {
            return array('done' => true);
        }
        $run['limits_hit'][] = 'cancelled_after:' . count($run['steps']);
        return $this->finalize($run, 'cancelled');
    }

    // ---------------------------------------------------------------------
    // 4. Finalize: merge proposals, build the honest report
    // ---------------------------------------------------------------------

    private function finalize($run, $reason) {
        $run['status'] = ($reason === 'cancelled') ? 'cancelled' : 'done';
        $user_id = get_current_user_id();

        // Run-level log row (also the log_action_id the merged batches carry, so accept/dismiss is recorded).
        $log_id = WCP_AI_Logger::instance()->log_action('auto_run', array(
            'model'         => WCP_AI_Client::instance()->effective_model(),
            'prompt'        => $run['goal'],
            'input_context' => array('page_id' => $run['page_id'], 'plan' => $run['plan'], 'plan_edited' => $run['plan_edited'], 'scope' => self::scope_label($run['page_id'])),
            'output'        => array('reason' => $reason, 'steps' => array_map(function ($s) {
                return array('n' => $s['n'], 'tool' => $s['tool'], 'args' => $s['args'], 'ok' => $s['ok'], 'summary' => $s['summary']);
            }, $run['steps'])),
        ));

        // Merge proposals into one approval batch per outcome type.
        $batches = array();
        $proposal_total = 0;
        foreach ($run['proposals'] as $outcome => $props) {
            if (empty($props)) {
                continue;
            }
            $batch_id = wp_generate_uuid4();
            $ids = array();
            foreach ($props as &$p) {
                $p['batch_id'] = $batch_id;
                if (!empty($p['proposal_id'])) {
                    set_transient('wcp_proposal_' . $p['proposal_id'], $p, HOUR_IN_SECONDS);
                    $ids[] = $p['proposal_id'];
                }
            }
            unset($p);
            $data = array('proposal_ids' => $ids, 'page_id' => $run['page_id'], 'conversation_id' => $run['conversation_id']);
            if ($log_id) {
                $data['log_action_id'] = $log_id;
            }
            set_transient('wcp_batch_' . $batch_id, $data, HOUR_IN_SECONDS);
            $batches[] = array('outcome' => $outcome, 'batch_id' => $batch_id, 'proposals' => array_values($props));
            $proposal_total += count($ids);
        }

        foreach ((array) ($run['structures'] ?? array()) as $st) {
            if (empty($st['batch_id'])) { continue; }
            $batches[] = array('outcome' => 'create_structure', 'batch_id' => $st['batch_id'], 'plan' => $st['plan']);
            $proposal_total += (int) $st['count'];
        }

        $report = $this->build_report($run, $reason, $proposal_total);

        $text = $this->report_text($report, $run);
        $answer = (string) ($run['answer'] ?? '');
        if (!empty($run['conversation_id']) && WCP_Conversations_Manager::instance()->user_can_access($run['conversation_id'])) {
            $cm = WCP_Conversations_Manager::instance();
            $cm->add_message($run['conversation_id'], 'user', '[Automode] ' . $run['goal']);
            if ($answer !== '') {
                $cm->add_message($run['conversation_id'], 'assistant', $answer);
            }
            $cm->add_message($run['conversation_id'], 'assistant', $text);
        }

        self::save_run($run);

        return array(
            'done'        => true,
            'reason'      => $reason,
            'report'      => $report,
            'report_text' => $text,
            'answer'      => $answer,
            'batches'     => $batches,
        );
    }

    private function build_report($run, $reason, $proposal_total) {
        $steps = $run['steps'];
        $ran = array();
        foreach ($steps as $s) {
            if ($s['ok']) {
                $ran[$s['tool']] = true;
            }
        }

        // ---- limits: deterministic facts ----
        $limits = array();
        $limits[] = 'Reading was limited to ' . self::scope_label($run['page_id']) . '.';
        $hit = $run['limits_hit'];
        $starts = function ($prefix) use ($hit) {
            return array_values(array_map(function ($h) use ($prefix) {
                return substr($h, strlen($prefix));
            }, array_filter($hit, function ($h) use ($prefix) {
                return strpos($h, $prefix) === 0;
            })));
        };
        if (in_array('step_cap', $hit, true)) {
            $limits[] = 'Stopped at the ' . self::MAX_STEPS . '-step limit before the plan was necessarily complete.';
        }
        if ($reason === 'cancelled') {
            $limits[] = 'You stopped the run after ' . count($steps) . ' step(s).';
        }
        if ($reason === 'error') {
            $why = $starts('decision_error:');
            $limits[] = 'The run ended early because the assistant could not choose a next step' . ($why ? ' (' . $why[0] . ')' : '') . '.';
        }
        $trunc = $starts('budget_truncated:');
        $skipb = $starts('budget_skipped:');
        if ($trunc || $skipb) {
            $limits[] = 'Reading used the ' . number_format(self::READ_BUDGET_CHARS) . '-character budget'
                . ($trunc ? '; cut short: ' . implode(', ', array_unique($trunc)) : '')
                . ($skipb ? '; not read at all: ' . implode(', ', array_unique($skipb)) : '') . '.';
        }
        foreach (array_unique($starts('items_truncated:')) as $row) {
            list($t, $shown, $tot) = array_pad(explode('|', $row), 3, '');
            $limits[] = 'Only the ' . $shown . ' most recent of ' . $tot . ' items under “' . $t . '” were loaded into context for the proposals.';
        }
        foreach (array_unique($starts('list_window:')) as $row) {
            list($t, $seen, $tot) = array_pad(explode('|', $row), 3, '');
            $limits[] = 'Item listing under “' . $t . '” stopped after ' . $seen . ' of ' . $tot . ' items (the rest were not looked at).';
        }
        if (in_array('outline_truncated', $hit, true)) {
            $limits[] = 'The page outline was cut off at ' . WCP_AI_Context_Picker::MAX_NODES . ' pages, so some pages were not visible to the assistant.';
        }
        if ($starts('out_of_scope:')) {
            $limits[] = count($starts('out_of_scope:')) . ' attempt(s) to read or target pages outside the allowed scope were refused.';
        }
        if ($starts('not_readable:') || $starts('not_editable:')) {
            $limits[] = 'Some pages were skipped because they were not found or you don’t have permission for them.';
        }
        foreach (self::availability() as $name => $a) {
            if ($a !== true) {
                $limits[] = 'Tool “' . $name . '” was unavailable (' . $a . ').';
            }
        }
        if (in_array('embeddings_off', $hit, true)) {
            $limits[] = 'Item search used title matching only, because embeddings are off.';
        }
        $failed = array_filter($steps, function ($s) {
            return !$s['ok'];
        });
        foreach ($failed as $s) {
            $limits[] = 'Step ' . $s['n'] . ' (' . $s['tool'] . ') did not succeed: ' . $s['summary'];
        }
        // Plan fidelity
        $off = array_filter($steps, function ($s) {
            return $s['plan_ref'] === null;
        });
        if ($off) {
            $limits[] = count($off) . ' step(s) went beyond the approved plan.';
        }
        $covered = array();
        foreach ($steps as $s) {
            if ($s['ok'] && $s['plan_ref'] !== null) {
                $covered[(int) $s['plan_ref']] = true;
            }
        }
        $uncovered = array();
        foreach ($run['plan'] as $i => $b) {
            if (empty($covered[$i])) {
                $uncovered[] = $b;
            }
        }
        if (!empty($run['answer'])) {
            $uncovered = array(); // the chat answer itself fulfils the closing bullet(s)
        }
        if ($uncovered && $reason !== 'finished') {
            $limits[] = 'Plan items not completed: ' . implode(' · ', $uncovered);
        } elseif ($uncovered) {
            $limits[] = 'Plan items the run did not clearly carry out: ' . implode(' · ', $uncovered);
        }
        if ($run['plan_edited']) {
            $limits[] = 'You edited the plan before running it.';
        }
        $limits[] = $proposal_total
            ? 'Everything produced is a proposal: ' . $proposal_total . ' item(s) are waiting for your approval and nothing has been changed yet.'
            : 'No changes were made or proposed.';
        $limits[] = 'Not available in automode: ' . self::EXCLUDED . '.';

        // ---- did / couldn't: model narrative over the real step log, then checked ----
        $did = array();
        $couldnt = array();
        $log = array();
        foreach ($steps as $s) {
            $log[] = 'Step ' . $s['n'] . ' ' . $s['tool'] . ' (' . ($s['ok'] ? 'ok' : 'FAILED') . '): ' . $s['summary'];
        }
        $system = "You write an honest end-of-run report for an AI assistant run. Use ONLY the step log provided. "
            . "Return strict JSON: {\"did\":[\"...\"],\"couldnt\":[\"...\"]}. \"did\": 1-5 short plain sentences about what was actually accomplished, each only mentioning actions that appear as ok in the log. "
            . "\"couldnt\": things the request asked for that were NOT accomplished or only partly (failed steps, unfinished plan items, missing information); empty array if none. Never claim a change was made — everything is a proposal until the user accepts it.";
        $user = "Request: " . $run['goal'] . "\nApproved plan:\n- " . implode("\n- ", $run['plan']) . "\nRun ended: " . $reason . "\nStep log:\n" . (empty($log) ? '(no steps ran)' : implode("\n", $log));
        $resp = WCP_AI_Client::instance()->request_with_conversation($system, $user, array(), 700, 60);
        $parsed = !is_wp_error($resp) ? WCP_AI_Actions::instance()->parse_json_response($resp['content']) : null;
        if (is_array($parsed)) {
            $tool_names = array_keys(self::catalogue());
            foreach ((array) ($parsed['did'] ?? array()) as $line) {
                $line = sanitize_text_field((string) $line);
                // Drop any "did" claim that names a tool that never ran successfully.
                $bad = false;
                foreach ($tool_names as $tn) {
                    if (stripos($line, $tn) !== false && empty($ran[$tn])) {
                        $bad = true;
                    }
                }
                if ($line !== '' && !$bad) {
                    $did[] = $line;
                }
            }
            foreach ((array) ($parsed['couldnt'] ?? array()) as $line) {
                $line = sanitize_text_field((string) $line);
                if ($line !== '') {
                    $couldnt[] = $line;
                }
            }
        }
        if (empty($did)) {
            // Fallback: the factual step summaries.
            foreach ($steps as $s) {
                if ($s['ok']) {
                    $did[] = $s['summary'];
                }
            }
        }
        if (empty($did)) {
            $did[] = 'Nothing was completed.';
        }

        return array('did' => array_slice($did, 0, 6), 'couldnt' => array_slice($couldnt, 0, 6), 'limits' => $limits);
    }

    private function report_text($report, $run) {
        $out = "**Automode report**\n\n**What I did**\n";
        foreach ($report['did'] as $l) {
            $out .= '- ' . $l . "\n";
        }
        $out .= "\n**What I couldn’t do**\n";
        if (empty($report['couldnt'])) {
            $out .= "- Nothing that I know of beyond the limits below.\n";
        }
        foreach ($report['couldnt'] as $l) {
            $out .= '- ' . $l . "\n";
        }
        $out .= "\n**Limits that applied**\n";
        foreach ($report['limits'] as $l) {
            $out .= '- ' . $l . "\n";
        }
        return $out;
    }
}
