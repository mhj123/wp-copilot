<?php
/**
 * "Today" planning view: a day's plan (brain-dump, per-slot entries, pinned page cards),
 * free slots derived from the imported calendar, reminders/learnings surfacing, and a
 * per-page "recent work + suggested next step" card.
 *
 * Guardrails: nothing here writes items. The plan record only stores the owner's own text
 * and item references. The AI summary is display-only (proposal, never applied) and is
 * built from a bounded pack (titles + short excerpts of the 15 most recently edited items).
 * Routes are registered in WCP_REST_API::register_routes().
 *
 * @package WorkCopilot
 */

if (!defined('ABSPATH')) {
    exit;
}

class WCP_Today {

    const OPTION_PREFIX  = 'wcp_today_plan_';
    const WORK_START     = '09:00';
    const WORK_END       = '17:30';
    const MIN_SLOT_MINS  = 30;
    const CARD_COUNT     = 6;
    const AREA_RECENT    = 8;
    const SURFACE_LIMIT  = 8;

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function parse_date($raw) {
        $raw = is_string($raw) ? $raw : '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            return wp_date('Y-m-d');
        }
        return $raw;
    }

    private function day_ts($date, $hhmm) {
        $dt = date_create_immutable($date . ' ' . $hhmm, wp_timezone());
        return $dt ? $dt->getTimestamp() : 0;
    }

    /** Plain-text teaser: no markdown punctuation or HTML entities, ~18 words. */
    private function excerpt($content) {
        $t = html_entity_decode(wp_strip_all_tags($content), ENT_QUOTES, 'UTF-8');
        $t = preg_replace('/[#*`>_|]+/', ' ', $t);
        $t = preg_replace('/\s+/', ' ', $t);
        return html_entity_decode(wp_trim_words(trim($t), 18), ENT_QUOTES, 'UTF-8');
    }

    private function item_row($post) {
        $types = wp_get_post_terms($post->ID, 'item_type', array('fields' => 'slugs'));
        return array(
            'id'        => $post->ID,
            'title'     => html_entity_decode(get_the_title($post)),
            'type'      => !is_wp_error($types) && $types ? $types[0] : '',
            'excerpt'   => $this->excerpt($post->post_content),
            'permalink' => get_permalink($post),
            'when'      => human_time_diff(get_post_modified_time('U', true, $post), time()) . ' ago',
        );
    }

    /** Free gaps (>= MIN_SLOT_MINS) inside working hours, minus timed events. */
    private function free_slots($date, $events) {
        $start = $this->day_ts($date, self::WORK_START);
        $end   = $this->day_ts($date, self::WORK_END);
        if ($date === wp_date('Y-m-d')) {
            // Today: nothing before now (rounded up to the next 5 minutes).
            $start = max($start, (int) (ceil(time() / 300) * 300));
        }
        $busy = array();
        foreach ($events as $e) {
            if (!empty($e['all_day'])) {
                continue;
            }
            $busy[] = array(max($start, (int) $e['start_ts']), min($end, (int) ($e['end_ts'] ?? $e['start_ts'])));
        }
        usort($busy, function ($a, $b) { return $a[0] <=> $b[0]; });
        $slots = array();
        $cursor = $start;
        foreach ($busy as $b) {
            if ($b[1] <= $cursor) {
                continue;
            }
            if ($b[0] - $cursor >= self::MIN_SLOT_MINS * 60) {
                $slots[] = array($cursor, $b[0]);
            }
            $cursor = max($cursor, $b[1]);
        }
        if ($end - $cursor >= self::MIN_SLOT_MINS * 60) {
            $slots[] = array($cursor, $end);
        }
        return array_map(function ($s) {
            return array(
                'key'     => wp_date('H:i', $s[0]) . '-' . wp_date('H:i', $s[1]),
                'start'   => wp_date('H:i', $s[0]),
                'end'     => wp_date('H:i', $s[1]),
                'minutes' => (int) round(($s[1] - $s[0]) / 60),
            );
        }, $slots);
    }

    private function page_options() {
        $contexts = WCP_Taxonomy_Sync::get_all_contexts();
        $by_parent = array();
        foreach ($contexts as $t) {
            if (get_term_meta($t->term_id, 'wcp_ref_type', true) === 'page') {
                $by_parent[(int) $t->parent][] = $t;
            }
        }
        $out = array();
        $walk = function ($parent, $depth) use (&$walk, $by_parent, &$out) {
            foreach ($by_parent[$parent] ?? array() as $t) {
                $out[] = array('term_id' => (int) $t->term_id, 'name' => html_entity_decode($t->name), 'depth' => $depth);
                $walk((int) $t->term_id, $depth + 1);
            }
        };
        $walk(0, 0);
        return $out;
    }

    private function term_scope_ids($term_id) {
        $ids = get_term_children($term_id, 'wcp_context');
        return array_merge(array($term_id), is_wp_error($ids) ? array() : $ids);
    }

    private function scope_query($term_id, $extra = array()) {
        return array_merge(array(
            'post_type' => 'post', 'post_status' => 'publish',
            'tax_query' => array(array('taxonomy' => 'wcp_context', 'field' => 'term_id', 'terms' => $this->term_scope_ids($term_id))),
        ), $extra);
    }

    // ------------------------------------------------------------------
    // GET /today?date=
    // ------------------------------------------------------------------

    public function rest_get($request) {
        $date = $this->parse_date($request->get_param('date'));
        $plan = get_option(self::OPTION_PREFIX . $date, array());
        $plan = is_array($plan) ? $plan : array();

        $day_start = $this->day_ts($date, '00:00');
        $events = WCP_Calendar_Importer::instance()->get_events($day_start, $day_start + DAY_IN_SECONDS);
        usort($events, function ($a, $b) { return $a['start_ts'] <=> $b['start_ts']; });

        // Reminders: open tasks due on/before the chosen day (overdue first).
        $reminders = array();
        $due = get_posts(array(
            'post_type' => 'post', 'post_status' => 'publish', 'posts_per_page' => 15,
            'tax_query' => array('relation' => 'AND',
                array('taxonomy' => 'item_type', 'field' => 'slug', 'terms' => 'task'),
                array('taxonomy' => 'task_status', 'field' => 'slug', 'terms' => 'done', 'operator' => 'NOT IN')),
            'meta_key' => '_wcp_due_date', 'orderby' => 'meta_value', 'order' => 'ASC',
            'meta_query' => array(
                array('key' => '_wcp_due_date', 'value' => '', 'compare' => '!='),
                array('key' => '_wcp_due_date', 'value' => $date, 'compare' => '<=', 'type' => 'DATE')),
        ));
        foreach ($due as $p) {
            $row = $this->item_row($p);
            $row['due'] = get_post_meta($p->ID, '_wcp_due_date', true);
            $row['overdue'] = $row['due'] < $date;
            $reminders[] = $row;
        }

        // Learnings and best practices: most recent learning-type items, plus anything tagged "best practice".
        $learnings = array_map(array($this, 'item_row'), get_posts(array(
            'post_type' => 'post', 'post_status' => 'publish', 'posts_per_page' => 6, 'orderby' => 'modified',
            'tax_query' => array(array('taxonomy' => 'item_type', 'field' => 'slug', 'terms' => 'learning')),
        )));
        $practices = array();
        $tag_ids = get_terms(array('taxonomy' => 'post_tag', 'name__like' => 'best practice', 'fields' => 'ids', 'hide_empty' => true));
        if (!is_wp_error($tag_ids) && $tag_ids) {
            $practices = array_map(array($this, 'item_row'), get_posts(array(
                'post_type' => 'post', 'post_status' => 'publish', 'posts_per_page' => 6, 'orderby' => 'modified',
                'tax_query' => array(array('taxonomy' => 'post_tag', 'field' => 'term_id', 'terms' => $tag_ids)),
            )));
        }

        return rest_ensure_response(array(
            'success'   => true,
            'date'      => $date,
            'is_today'  => $date === wp_date('Y-m-d'),
            'plan'      => array(
                'notes' => (string) ($plan['notes'] ?? ''),
                'slots' => (object) ($plan['slots'] ?? array()),
                'cards' => array_values((array) ($plan['cards'] ?? array())),
            ),
            'events'    => array_map(function ($e) {
                return array(
                    'title'  => (string) $e['title'], 'all_day' => !empty($e['all_day']),
                    'start'  => wp_date('H:i', $e['start_ts']), 'end' => wp_date('H:i', $e['end_ts'] ?? $e['start_ts']),
                );
            }, $events),
            'free_slots' => $this->free_slots($date, $events),
            'reminders'  => $reminders,
            'learnings'  => $learnings,
            'practices'  => $practices,
            'pages'      => $this->page_options(),
            'work_hours' => array(self::WORK_START, self::WORK_END),
            'card_count' => self::CARD_COUNT,
        ));
    }

    // ------------------------------------------------------------------
    // POST /today/plan  {date, notes, slots:{key:{text, items:[{id,title}]}}, cards:[term_id]}
    // ------------------------------------------------------------------

    public function rest_save($request) {
        $date = $this->parse_date($request->get_param('date'));

        $slots = array();
        foreach ((array) $request->get_param('slots') as $key => $slot) {
            if (!preg_match('/^\d{2}:\d{2}-\d{2}:\d{2}$/', (string) $key) || !is_array($slot)) {
                continue;
            }
            $items = array();
            foreach ((array) ($slot['items'] ?? array()) as $it) {
                $id = (int) ($it['id'] ?? 0);
                if ($id && get_post_status($id) === 'publish' && current_user_can('read_post', $id)) {
                    $items[] = array('id' => $id, 'title' => html_entity_decode(get_the_title($id)));
                }
            }
            $text = sanitize_textarea_field((string) ($slot['text'] ?? ''));
            if ($text !== '' || $items) {
                $slots[$key] = array('text' => mb_substr($text, 0, 1000), 'items' => array_slice($items, 0, 10));
            }
        }

        $cards = array();
        foreach (array_slice((array) $request->get_param('cards'), 0, self::CARD_COUNT) as $tid) {
            $tid = (int) $tid;
            $cards[] = ($tid && term_exists($tid, 'wcp_context')) ? $tid : 0;
        }

        $plan = array(
            'notes' => mb_substr(sanitize_textarea_field((string) $request->get_param('notes')), 0, 20000),
            'slots' => $slots,
            'cards' => $cards,
        );
        update_option(self::OPTION_PREFIX . $date, $plan, false);
        return rest_ensure_response(array('success' => true));
    }

    // ------------------------------------------------------------------
    // GET /today/lookup?q=   (item title search for slot entries)
    // ------------------------------------------------------------------

    public function rest_lookup($request) {
        $q = trim((string) $request->get_param('q'));
        if (mb_strlen($q) < 2) {
            return rest_ensure_response(array('success' => true, 'items' => array()));
        }
        $posts = get_posts(array(
            'post_type' => 'post', 'post_status' => 'publish', 'posts_per_page' => 8,
            's' => $q, 'orderby' => 'relevance',
        ));
        return rest_ensure_response(array('success' => true, 'items' => array_map(function ($p) {
            return array('id' => $p->ID, 'title' => html_entity_decode(get_the_title($p)));
        }, $posts)));
    }

    // ------------------------------------------------------------------
    // POST /today/surface {text}  — related learnings/notes for the brain-dump (embeddings)
    // ------------------------------------------------------------------

    public function rest_surface($request) {
        $text = trim(mb_substr((string) $request->get_param('text'), 0, 4000));
        if ($text === '') {
            return rest_ensure_response(array('success' => true, 'items' => array()));
        }
        if (!WCP_Embeddings_Manager::is_enabled() || !WCP_Embeddings_Client::instance()->is_configured()) {
            return rest_ensure_response(array('success' => false, 'message' => 'Embeddings are not enabled, so related items can\'t be matched to your notes.'));
        }
        $found = WCP_Embeddings_Client::instance()->find_similar_posts($text, self::SURFACE_LIMIT, 'post');
        if (is_wp_error($found)) {
            return rest_ensure_response(array('success' => false, 'message' => $found->get_error_message()));
        }
        $items = array();
        foreach ($found as $f) {
            $id = (int) (is_array($f) ? ($f['post_id'] ?? $f['id'] ?? $f['ID'] ?? 0) : (is_object($f) ? ($f->ID ?? 0) : 0));
            $post = $id ? get_post($id) : null;
            if (!$post || $post->post_status !== 'publish') {
                continue;
            }
            $row = $this->item_row($post);
            $row['similarity'] = is_array($f) && isset($f['similarity']) ? round((float) $f['similarity'], 2) : null;
            $items[] = $row;
        }
        return rest_ensure_response(array('success' => true, 'items' => $items));
    }

    // ------------------------------------------------------------------
    // GET /today/area?term_id=  — recent items + facts for a page/subpage card
    // ------------------------------------------------------------------

    public function rest_area($request) {
        $term_id = (int) $request->get_param('term_id');
        $term = $term_id ? get_term($term_id, 'wcp_context') : null;
        if (!$term || is_wp_error($term)) {
            return new WP_Error('not_found', 'Page not found', array('status' => 404));
        }
        $recent = get_posts($this->scope_query($term_id, array('posts_per_page' => self::AREA_RECENT, 'orderby' => 'modified', 'order' => 'DESC')));
        $total  = (int) (new WP_Query($this->scope_query($term_id, array('posts_per_page' => 1, 'fields' => 'ids'))))->found_posts;
        $open_tasks = (int) (new WP_Query($this->scope_query($term_id, array(
            'posts_per_page' => 1, 'fields' => 'ids',
            'tax_query' => array('relation' => 'AND',
                array('taxonomy' => 'wcp_context', 'field' => 'term_id', 'terms' => $this->term_scope_ids($term_id)),
                array('taxonomy' => 'item_type', 'field' => 'slug', 'terms' => 'task'),
                array('taxonomy' => 'task_status', 'field' => 'slug', 'terms' => 'done', 'operator' => 'NOT IN')),
        ))))->found_posts;
        $week = (int) (new WP_Query($this->scope_query($term_id, array(
            'posts_per_page' => 1, 'fields' => 'ids',
            'date_query' => array(array('column' => 'post_modified_gmt', 'after' => '7 days ago')),
        ))))->found_posts;

        $ref_id = (int) get_term_meta($term_id, 'wcp_ref_id', true);
        return rest_ensure_response(array(
            'success'    => true,
            'term_id'    => $term_id,
            'name'       => html_entity_decode($term->name),
            'url'        => $ref_id && get_term_meta($term_id, 'wcp_ref_type', true) === 'page' ? get_permalink($ref_id) : '',
            'total'      => $total,
            'open_tasks' => $open_tasks,
            'this_week'  => $week,
            'recent'     => array_map(array($this, 'item_row'), $recent),
        ));
    }

    // ------------------------------------------------------------------
    // POST /today/area-summary {term_id}  — AI: what was done recently + suggested next step.
    // Display-only; nothing is created or changed.
    // ------------------------------------------------------------------

    public function rest_area_summary($request) {
        $term_id = (int) $request->get_param('term_id');
        $term = $term_id ? get_term($term_id, 'wcp_context') : null;
        if (!$term || is_wp_error($term)) {
            return new WP_Error('not_found', 'Page not found', array('status' => 404));
        }
        if (!get_option('wcp_ai_enabled', false) || !WCP_AI_Client::instance()->is_configured()) {
            return new WP_Error('ai_disabled', 'AI is not enabled or configured.', array('status' => 400));
        }

        // Bounded pack: 15 most recently edited items (title, type, age, 220-char excerpt) + open tasks.
        $recent = get_posts($this->scope_query($term_id, array('posts_per_page' => 15, 'orderby' => 'modified', 'order' => 'DESC')));
        if (!$recent) {
            return rest_ensure_response(array('success' => true, 'summary' => '', 'next' => array(), 'message' => 'No items here yet.'));
        }
        $lines = array();
        foreach ($recent as $p) {
            $r = $this->item_row($p);
            $text = mb_substr(wp_strip_all_tags($p->post_content), 0, 220);
            $lines[] = '- "' . $r['title'] . '" (' . ($r['type'] ?: 'item') . ', edited ' . $r['when'] . ')' . ($text !== '' ? ': ' . $text : '');
        }
        $tasks = get_posts($this->scope_query($term_id, array(
            'posts_per_page' => 8, 'meta_key' => '_wcp_due_date', 'orderby' => 'meta_value', 'order' => 'ASC',
            'tax_query' => array('relation' => 'AND',
                array('taxonomy' => 'wcp_context', 'field' => 'term_id', 'terms' => $this->term_scope_ids($term_id)),
                array('taxonomy' => 'item_type', 'field' => 'slug', 'terms' => 'task'),
                array('taxonomy' => 'task_status', 'field' => 'slug', 'terms' => 'done', 'operator' => 'NOT IN')),
        )));
        $task_lines = array();
        foreach ($tasks as $p) {
            $d = get_post_meta($p->ID, '_wcp_due_date', true);
            $task_lines[] = '- "' . html_entity_decode(get_the_title($p)) . '"' . ($d ? " (due $d)" : '');
        }
        $mission = WCP_Mission_Loader::instance()->get_global_mission();

        $sys = "You help a person plan their day. You get the most recently edited items in one area of their knowledge base, "
             . "plus its open tasks. Use ONLY this data; never invent items, dates or facts. Return ONLY a JSON object: "
             . "{\"summary\": \"2-4 sentences on what has been worked on recently\", "
             . "\"next\": [{\"title\": \"a concrete next step\", \"why\": \"one sentence grounded in the data\"}]} "
             . "with 2-3 next steps, most valuable first. Plain text only.";
        $usr = 'Area: ' . html_entity_decode($term->name) . "\nToday: " . wp_date('l j F Y') . "\n\nRecently edited:\n" . implode("\n", $lines)
             . "\n\nOpen tasks:\n" . ($task_lines ? implode("\n", $task_lines) : '(none)')
             . ($mission ? "\n\nMission:\n" . $mission : '');

        $response = WCP_AI_Client::instance()->request_with_conversation($sys, $usr, array(), 1024, 60);
        if (is_wp_error($response)) {
            return $response;
        }
        $parsed = WCP_AI_Actions::instance()->parse_json_response($response['content']);
        if (is_wp_error($parsed) || !is_array($parsed)) {
            return new WP_Error('invalid_response', 'The AI response could not be read. Try again.', array('status' => 502));
        }
        $next = array();
        foreach (array_slice((array) ($parsed['next'] ?? array()), 0, 3) as $n) {
            if (is_array($n) && !empty($n['title'])) {
                $next[] = array('title' => sanitize_text_field($n['title']), 'why' => sanitize_text_field($n['why'] ?? ''));
            }
        }
        $summary = sanitize_textarea_field((string) ($parsed['summary'] ?? ''));

        WCP_AI_Logger::instance()->log_action('today_area_summary', array(
            'model'           => $response['model'] ?? '',
            'prompt'          => 'Summarise recent work and suggest next steps: ' . $term->name,
            'input_context'   => array('term_id' => $term_id, 'recent_ids' => wp_list_pluck($recent, 'ID'), 'open_tasks' => count($tasks)),
            'output'          => array('summary' => $summary, 'next' => $next),
        ));

        return rest_ensure_response(array('success' => true, 'summary' => $summary, 'next' => $next));
    }
}
