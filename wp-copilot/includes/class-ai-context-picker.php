<?php
/**
 * Smart context: let the assistant choose which pages/subpages to load.
 *
 * GUARDRAILS (CLAUDE.md): the model receives a BOUNDED outline (titles, ids,
 * depth, item counts — no content) and returns strict JSON naming page ids. It
 * can only choose ids that are in the outline we sent; invented ids are dropped.
 * It selects what to READ for the answer; it never writes anything. The result
 * (what loaded, what was skipped, why) is returned to the UI so the user can see it.
 */

if (!defined('ABSPATH')) {
    exit;
}

class WCP_AI_Context_Picker {

    const MAX_NODES = 200; // outline size sent to the model
    const MAX_PAGES = 8;   // pages the model may load

    /**
     * Candidate tree: the current page + its descendants, or every published
     * page when $page_id is 0 (site-wide / embedded chat).
     *
     * @return array{nodes: array, truncated: bool}  nodes: id, title, depth, items, parent
     */
    public static function outline($page_id) {
        $page_id = (int) $page_id;
        if ($page_id > 0) {
            $root = get_post($page_id);
            if (!$root || $root->post_type !== 'page') {
                return array('nodes' => array(), 'truncated' => false);
            }
            $pages = array_merge(array($root), get_pages(array(
                'child_of'    => $page_id,
                'post_status' => 'publish',
                'sort_column' => 'menu_order,post_title',
            )));
            $base = $page_id;
        } else {
            $pages = get_pages(array('post_status' => 'publish', 'sort_column' => 'menu_order,post_title'));
            $base = 0;
        }

        $by_parent = array();
        foreach ($pages as $p) {
            $by_parent[(int) $p->post_parent][] = $p;
        }

        // Item counts that include subpages and headings: roll each context term's own count up the
        // term tree (one pass, no per-page queries). "Items here" alone badly under-reports a page whose
        // items live under headings/subpages.
        $count_by_term = array();
        $kids = array();
        foreach (WCP_Taxonomy_Sync::get_all_contexts() as $t) {
            $count_by_term[(int) $t->term_id] = (int) $t->count;
            $kids[(int) $t->parent][] = (int) $t->term_id;
        }
        $rollup = function ($tid) use (&$rollup, $count_by_term, $kids) {
            $n = $count_by_term[$tid] ?? 0;
            foreach ($kids[$tid] ?? array() as $k) {
                $n += $rollup($k);
            }
            return $n;
        };

        $nodes = array();
        $truncated = false;
        $sync = WCP_Taxonomy_Sync::instance();
        $walk = function ($parent_id, $depth) use (&$walk, &$nodes, &$truncated, $by_parent, $sync, $rollup) {
            foreach ($by_parent[$parent_id] ?? array() as $p) {
                if (count($nodes) >= WCP_AI_Context_Picker::MAX_NODES) {
                    $truncated = true;
                    return;
                }
                if (!current_user_can('read_post', $p->ID)) {
                    continue;
                }
                $term = $sync->get_term_for_ref('page', $p->ID);
                $nodes[] = array(
                    'id'     => (int) $p->ID,
                    'title'  => html_entity_decode(get_the_title($p)),
                    'depth'  => $depth,
                    'items'  => ($term && !is_wp_error($term)) ? (int) $rollup((int) $term->term_id) : 0,
                    'parent' => (int) $p->post_parent,
                );
                $walk((int) $p->ID, $depth + 1);
            }
        };
        if ($base > 0) {
            // The current page is the root of the outline.
            $root_post = $pages[0];
            $term = $sync->get_term_for_ref('page', $root_post->ID);
            $nodes[] = array('id' => (int) $root_post->ID, 'title' => html_entity_decode(get_the_title($root_post)), 'depth' => 0,
                'items' => ($term && !is_wp_error($term)) ? (int) $rollup((int) $term->term_id) : 0, 'parent' => (int) $root_post->post_parent);
            $walk($base, 1);
        } else {
            $walk(0, 0);
        }
        return array('nodes' => $nodes, 'truncated' => $truncated);
    }

    /**
     * Ask the model which pages to load for this prompt.
     *
     * @return array|WP_Error {selected_pages[], loaded[{id,title}], skipped[titles], reason, outline_truncated}
     */
    public static function choose($prompt, $page_id) {
        $outline = self::outline($page_id);
        $nodes = $outline['nodes'];
        if (empty($nodes)) {
            return new WP_Error('no_pages', 'No pages to choose from.');
        }
        $by_id = array();
        $lines = array();
        foreach ($nodes as $n) {
            $by_id[$n['id']] = $n;
            $lines[] = str_repeat('  ', $n['depth']) . '- [' . $n['id'] . '] ' . $n['title'] . ' (' . $n['items'] . ' items incl. subpages)';
        }

        $system = "You choose which pages of a personal knowledge base to load as context for answering the user's request.\n"
            . "You are given an outline of pages as indented lines: [page_id] Title (total item count including subpages). Indentation shows subpages.\n"
            . "Choose at most " . self::MAX_PAGES . " pages whose content is needed. Prefer the most specific pages; if the request is about the "
            . "subpages of a page, choose those subpages (not the parent). Set include_children true only when a page's own subpages are also needed.\n"
            . "Only use page_ids that appear in the outline. Respond with strict JSON only: "
            . '{"pages":[{"page_id":123,"include_children":false}],"reason":"one short sentence"}';
        $user = "Request: " . $prompt . "\n\nPage outline:\n" . implode("\n", $lines);

        // Cheap one-off call: switch to the fast model with thinking off, then restore the caller's overrides.
        $client = WCP_AI_Client::instance();
        list($prev_model, $prev_think) = $client->get_overrides();
        $client->set_overrides('claude-haiku-5-5', 0);
        $response = $client->request_with_conversation($system, $user, array(), 600, 45);
        $client->set_overrides($prev_model, $prev_think);
        if (is_wp_error($response)) {
            return $response;
        }

        $parsed = WCP_AI_Actions::instance()->parse_json_response($response['content']);
        if (is_wp_error($parsed) || !is_array($parsed)) {
            return new WP_Error('picker_parse', 'Could not work out which pages to load.');
        }

        $selected = array();
        $loaded = array();
        $seen = array();
        $dropped = 0;
        foreach ((array) ($parsed['pages'] ?? array()) as $row) {
            $id = (int) (is_array($row) ? ($row['page_id'] ?? 0) : $row);
            if (!isset($by_id[$id]) || isset($seen[$id])) {
                $dropped++; // invented or duplicate id
                continue;
            }
            if (count($selected) >= self::MAX_PAGES) {
                $dropped++;
                continue;
            }
            $seen[$id] = true;
            $selected[] = array(
                'page_id'          => $id,
                'include_children' => !empty($row['include_children']),
                'include_items'    => true,
            );
            $loaded[] = array('id' => $id, 'title' => $by_id[$id]['title']);
        }

        $reason = sanitize_text_field((string) ($parsed['reason'] ?? ''));

        WCP_AI_Logger::instance()->log_action('auto_context', array(
            'model'         => $response['model'] ?? '',
            'prompt'        => $prompt,
            'input_context' => array('page_id' => (int) $page_id, 'outline_nodes' => count($nodes), 'outline_truncated' => $outline['truncated']),
            'output'        => array('selected' => $selected, 'reason' => $reason, 'dropped_invalid_or_over_cap' => $dropped),
        ));

        return array(
            'selected_pages'    => $selected,
            'loaded'            => $loaded,
            'reason'            => $reason,
            'dropped'           => $dropped,
            'outline_truncated' => $outline['truncated'],
            'outline_total'     => count($nodes),
        );
    }
}
