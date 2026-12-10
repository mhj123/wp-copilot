<?php
/**
 * Context Builder
 *
 * Builds hierarchical context for AI prompts by walking up page tree
 */

if (!defined('ABSPATH')) {
    exit;
}

class WCP_Context_Builder {

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Constructor
    }

    /**
     * Build hierarchical context for a page
     *
     * @param int $page_id The page ID to build context for
     * @param array $options Context building options
     *   - include_items: bool - Include recent items
     *   - item_limit: int - Max items to include
     *   - use_rag: bool - Use semantic search
     *   - query: string - RAG search query
     *   - rag_limit: int - Max RAG items
     *   - limits: array - Character limits (max_chars_per_item, max_chars_page_summary)
     * @return array Context data structure
     */
    public function build_hierarchical_context($page_id, $options = array()) {
        $defaults = array(
            'include_items' => false,
            'item_limit' => 200,
            'use_rag' => false,
            'query' => '',
            'rag_limit' => 10,
            'limits' => array(
                'max_chars_per_item' => 50000,
                'max_chars_page_summary' => 8000
            )
        );

        $options = wp_parse_args($options, $defaults);

        // Ensure limits is an array with defaults
        if (!isset($options['limits']) || !is_array($options['limits'])) {
            $options['limits'] = $defaults['limits'];
        } else {
            $options['limits'] = array_merge($defaults['limits'], $options['limits']);
        }

        $started = WCP_AI_Trace::start();

        $context = array(
            'pages' => array(),
            'items' => array(),
            'rag_items' => array(),
            'limits' => $options['limits'] // Store limits in context data
        );

        // Walk up page hierarchy
        $context['pages'] = $this->collect_parent_contexts($page_id);

        // Reverse so root is first, current page is last
        $context['pages'] = array_reverse($context['pages']);

        // Get items for current page (if requested)
        if ($options['include_items']) {
            $context['items'] = $this->get_page_items($page_id, $options['item_limit']);
        }

        // Include RAG items (if enabled and query provided)
        if ($options['use_rag'] && !empty($options['query'])) {
            $context['rag_items'] = $this->include_rag_items($options['query'], array(
                'limit' => $options['rag_limit'],
                'exclude_page' => $page_id
            ));
        }

        $this->trace_context($started, $context, 'hierarchical', $options['include_items'] ? 'page_items' : '', $options['item_limit']);

        return $context;
    }

    /**
     * Record what a context build gathered: which posts, from where, and
     * whether a limit cut the list short. Vector search records its own hits
     * (see include_rag_items()), and its timings sit inside this stage.
     */
    private function trace_context($started, $context, $mode, $item_source, $item_limit) {
        WCP_AI_Trace::note('context_mode', $mode);

        $page_ids = array();
        foreach ((array) $context['pages'] as $page) {
            if (isset($page['id']) && is_numeric($page['id'])) {
                $page_ids[] = (int) $page['id'];
            }
        }
        if ($page_ids) {
            WCP_AI_Trace::add_sources('pages', $page_ids);
        }

        if ($item_source !== '') {
            $item_ids = array();
            foreach ((array) $context['items'] as $item) {
                if (isset($item['id'])) {
                    $item_ids[] = (int) $item['id'];
                }
            }
            // A list that fills its limit exactly was probably cut short:
            // items past the limit never reach the model, with no warning.
            WCP_AI_Trace::add_sources($item_source, $item_ids, array(
                'limit'  => (int) $item_limit,
                'capped' => $item_limit > 0 && count($item_ids) >= (int) $item_limit,
            ));
        }

        WCP_AI_Trace::end($started, 'context_build', array('mode' => $mode));
    }

    /**
     * Truncate content to max characters, preserving word boundaries
     *
     * @param string $content Content to truncate
     * @param int $max_chars Maximum characters
     * @return string Truncated content
     */
    private function truncate_content($content, $max_chars) {
        // Count and cut in characters, not bytes: a byte cut can land in the
        // middle of a multibyte character (accents, CJK, emoji) and leave
        // invalid UTF-8, which json_encode() then refuses to send.
        if (mb_strlen($content) <= $max_chars) {
            return $content;
        }

        // Truncate to max_chars - 3 (for ellipsis)
        $truncated = mb_substr($content, 0, $max_chars - 3);

        // Find last space to preserve word boundary. A space is a single
        // byte and never part of a multibyte sequence, so the byte-based
        // search and cut are safe on the already character-safe string.
        $last_space = strrpos($truncated, ' ');
        if ($last_space !== false && $last_space > strlen($truncated) * 0.8) {
            $truncated = substr($truncated, 0, $last_space);
        }

        return $truncated . '...';
    }

    /**
     * Build context based on mode selection
     *
     * @param int $page_id The current page ID (for 'page' mode)
     * @param string $context_mode Mode: 'page', 'corpus', or 'select'
     * @param array $options Options including:
     *   - selected_pages: array of page IDs (for 'select' mode)
     *   - query: string for RAG search (for 'corpus' mode)
     *   - include_items: bool - Include items from pages
     *   - item_limit: int - Max items per page
     *   - limits: array - Character limits (max_chars_per_item, max_chars_page_summary)
     * @return array Context data structure
     */
    public function build_context_by_mode($page_id, $context_mode = 'page', $options = array()) {
        $defaults = array(
            'selected_pages' => array(),
            'query' => '',
            'include_items' => true,
            'item_limit' => 200,
            'limits' => array(
                'max_chars_per_item' => 50000,
                'max_chars_page_summary' => 8000
            )
        );

        $options = wp_parse_args($options, $defaults);

        // Ensure limits is an array with defaults
        if (!isset($options['limits']) || !is_array($options['limits'])) {
            $options['limits'] = $defaults['limits'];
        } else {
            $options['limits'] = array_merge($defaults['limits'], $options['limits']);
        }

        $started = WCP_AI_Trace::start();

        $context = array(
            'pages' => array(),
            'items' => array(),
            'rag_items' => array(),
            'memories' => array(),
            'limits' => $options['limits'] // Store limits in context data
        );

        // Disabled 2026-07-09 (per user request): the always-on 5-item "Relevant
        // Memories" injection ran on every turn/context mode and — because
        // get_relevant_memories' scoping arg is ignored — pulled from the whole
        // corpus (mislabelled as memories, duplicating the RAG block in corpus
        // mode). Re-enable by uncommenting. $context['memories'] stays an empty
        // array (see init above), so format_for_prompt skips the section.
        // if (get_option('wcp_embeddings_enabled', false) && !empty($options['query'])) {
        //     $memory_manager = WCP_Memory_Manager::instance();
        //     $context['memories'] = $memory_manager->get_relevant_memories($options['query'], 5);
        // }

        switch ($context_mode) {
            case 'corpus':
                // Baseline site-wide gather — always populated, independent of RAG,
                // so corpus mode still has real content to work with when embeddings
                // are disabled or no query is given (e.g. the site-wide "Ask
                // anything" chat, which has no single query to search against).
                $context['pages'] = $this->get_all_top_level_pages_summary(30);
                $context['items'] = $this->get_recent_items_sitewide(20);

                // Layer in semantic search results, when available, on top of the
                // baseline gather above.
                if (!empty($options['query'])) {
                    $context['rag_items'] = $this->include_rag_items($options['query'], array(
                        'limit' => 20
                    ));
                }
                // Also include current page context if available
                if ($page_id) {
                    $page = get_post($page_id);
                    if ($page && $page->post_type === 'page') {
                        $context['pages'][] = array(
                            'id' => $page->ID,
                            'title' => $page->post_title,
                            'content' => $page->post_content,
                            'level' => 0
                        );
                    }
                }
                break;

            case 'select':
                // User-selected pages mode with hierarchical support
                $selected_pages = isset($options['selected_pages']) ? $options['selected_pages'] : array();

                foreach ($selected_pages as $selection) {
                    // Handle both old format (int) and new format (array with options)
                    if (is_int($selection)) {
                        $page_id_to_process = $selection;
                        $include_children = false;
                        $include_items = true;
                    } else {
                        $page_id_to_process = $selection['page_id'];
                        $include_children = isset($selection['include_children']) ? $selection['include_children'] : false;
                        $include_items = isset($selection['include_items']) ? $selection['include_items'] : true;
                    }

                    // Get parent hierarchy for context
                    $parent_contexts = $this->collect_parent_contexts($page_id_to_process);
                    $context['pages'] = array_merge($context['pages'], $parent_contexts);

                    // If include_children, get all descendants
                    if ($include_children) {
                        $descendants = $this->get_descendant_pages($page_id_to_process);
                        foreach ($descendants as $desc_page) {
                            $context['pages'][] = array(
                                'id' => $desc_page->ID,
                                'title' => $desc_page->post_title,
                                'content' => $desc_page->post_content,
                                'level' => 0
                            );
                        }
                    }

                    // If include_items, get items for this page
                    if ($include_items) {
                        $page_items = $this->get_page_items($page_id_to_process, $options['item_limit']);
                        $context['items'] = array_merge($context['items'], $page_items);
                    }
                }

                // Deduplicate pages by ID
                $context['pages'] = $this->deduplicate_pages($context['pages']);
                break;

            case 'heading':
                // Same page hierarchy as 'page' mode, but items are scoped to
                // one heading only — used by the heading-level AI panel so
                // actions like iterate/spot-gaps only see that section's items.
                $context['pages'] = array_reverse($this->collect_parent_contexts($page_id));

                $heading_id = isset($options['heading_id']) ? (int) $options['heading_id'] : 0;
                if ($options['include_items'] && $heading_id) {
                    $context['items'] = $this->get_heading_items($heading_id, $options['item_limit']);
                }
                break;

            case 'page':
            default:
                // Default: current page + parent hierarchy
                $context['pages'] = $this->collect_parent_contexts($page_id);
                // Reverse so root is first, current page is last
                $context['pages'] = array_reverse($context['pages']);

                // Get items for current page
                if ($options['include_items'] && $page_id) {
                    $context['items'] = $this->get_page_items($page_id, $options['item_limit']);
                }
                break;
        }

        $item_sources = array(
            'corpus'  => array('recent_sitewide', 20),
            'select'  => array('selected_page_items', (int) $options['item_limit'] * max(1, count((array) $options['selected_pages']))),
            'heading' => array('heading_items', (int) $options['item_limit']),
        );
        list($item_source, $item_limit) = isset($item_sources[$context_mode])
            ? $item_sources[$context_mode]
            : array('page_items', (int) $options['item_limit']);
        $this->trace_context($started, $context, $context_mode ?: 'page', $item_source, $item_limit);

        return $context;
    }

    /**
     * Walk up page hierarchy and collect contexts
     *
     * @param int $page_id Starting page ID
     * @param int $max_depth Maximum depth to traverse
     * @return array Array of page context data
     */
    private function collect_parent_contexts($page_id, $max_depth = 10) {
        $pages = array();
        $current_id = $page_id;
        $depth = 0;

        while ($current_id && $depth < $max_depth) {
            $page = get_post($current_id);

            if (!$page || $page->post_type !== 'page') {
                break;
            }

            $pages[] = array(
                'id' => $page->ID,
                'title' => $page->post_title,
                'content' => $page->post_content,
                'level' => $depth
            );

            $current_id = $page->post_parent;
            $depth++;
        }

        return $pages;
    }

    /**
     * Get page heading outline
     *
     * @param int $page_id The page ID
     * @return array Array of heading data
     */
    private function get_page_heading_outline($page_id) {
        // Check cache first to avoid repeated queries
        $cache_key = 'wcp_headings_' . $page_id;
        $cached = wp_cache_get($cache_key, 'wcp_context');
        if ($cached !== false) {
            return $cached;
        }

        try {
            // Query headings that belong to this page with timeout protection
            $headings = get_posts(array(
                'post_type' => 'wcp_heading',
                'post_status' => 'publish',
                'posts_per_page' => 50, // Limit to prevent excessive results
                'meta_query' => array(
                    'relation' => 'AND',
                    array('key' => '_wcp_parent_id', 'value' => $page_id, 'compare' => '='),
                    array('key' => '_wcp_parent_type', 'value' => 'page', 'compare' => '=')
                ),
                'orderby' => 'menu_order',
                'order' => 'ASC',
                'fields' => 'ids', // Only get IDs first for faster query
                'suppress_filters' => true
            ));

            if (empty($headings) || is_wp_error($headings)) {
                wp_cache_set($cache_key, array(), 'wcp_context', 300); // Cache empty result for 5 min
                return array();
            }

            // Now get full post objects only for found IDs
            $heading_data = array();
            foreach ($headings as $heading_id) {
                $heading = get_post($heading_id);
                if ($heading) {
                    $heading_data[] = array(
                        'id' => $heading->ID,
                        'title' => $heading->post_title,
                        'menu_order' => $heading->menu_order
                    );
                }
            }

            // Cache for 5 minutes
            wp_cache_set($cache_key, $heading_data, 'wcp_context', 300);

            return $heading_data;
        } catch (Exception $e) {
            // Silently fail and return empty array
            error_log('WCP: Error getting heading outline for page ' . $page_id . ': ' . $e->getMessage());
            return array();
        }
    }

    /**
     * Format heading outline as markdown
     *
     * @param array $headings Array of heading data
     * @return string Formatted outline
     */
    private function format_heading_outline($headings) {
        if (empty($headings)) {
            return '';
        }

        $outline = "## Page Structure:\n\n";
        foreach ($headings as $heading) {
            $outline .= "- {$heading['title']}\n";
        }
        $outline .= "\n";

        return $outline;
    }

    /**
     * Get recent items for a page
     *
     * @param int $page_id The page ID
     * @param int $limit Maximum items to return
     * @return array Array of item data
     */
    private function get_page_items($page_id, $limit = 200) {
        // Find context term for this page
        $terms = get_terms(array(
            'taxonomy' => 'wcp_context',
            'hide_empty' => false,
            'meta_query' => array(
                array('key' => 'wcp_ref_type', 'value' => 'page'),
                array('key' => 'wcp_ref_id', 'value' => $page_id),
            ),
        ));

        if (empty($terms) || is_wp_error($terms)) {
            return array();
        }

        $context_term = $terms[0];

        // Get term and all descendants
        $term_ids = array($context_term->term_id);
        $children = get_term_children($context_term->term_id, 'wcp_context');
        if (!is_wp_error($children)) {
            $term_ids = array_merge($term_ids, $children);
        }

        // Get posts in this context
        $posts = get_posts(array(
            'post_type' => 'post',
            'posts_per_page' => $limit,
            'tax_query' => array(
                array(
                    'taxonomy' => 'wcp_context',
                    'field' => 'term_id',
                    'terms' => $term_ids,
                ),
            ),
            'orderby' => 'date',
            'order' => 'DESC',
        ));

        $items = array();
        foreach ($posts as $post) {
            $items[] = array(
                'id' => $post->ID,
                'title' => $post->post_title,
                'content' => $post->post_content,
                'date' => $post->post_date,
            );
        }

        return $items;
    }

    /**
     * wcp_context term IDs covering a page's scope: the page's own term plus
     * its headings, and — when $include_subpages — every descendant term
     * (sub-pages and their headings). Without $include_subpages, sub-page
     * terms are skipped even though they are taxonomy children of the page.
     *
     * @param int  $page_id
     * @param bool $include_subpages
     * @return int[]
     */
    public function get_scope_term_ids($page_id, $include_subpages = true) {
        $term = WCP_Taxonomy_Sync::instance()->get_term_for_ref('page', (int) $page_id);
        if (!$term || is_wp_error($term)) {
            return array();
        }
        $term_id  = (int) (is_object($term) ? $term->term_id : $term);
        $term_ids = array($term_id);

        if ($include_subpages) {
            $children = get_term_children($term_id, 'wcp_context');
            if (!is_wp_error($children)) {
                $term_ids = array_merge($term_ids, array_map('intval', $children));
            }
        } else {
            $direct = get_terms(array(
                'taxonomy'   => 'wcp_context',
                'hide_empty' => false,
                'parent'     => $term_id,
                'fields'     => 'ids',
                'meta_query' => array(array('key' => 'wcp_ref_type', 'value' => 'wcp_heading')),
            ));
            if (!is_wp_error($direct)) {
                $term_ids = array_merge($term_ids, array_map('intval', $direct));
            }
        }

        return array_values(array_unique($term_ids));
    }

    /**
     * Items belonging to one heading only (not the whole page) — the
     * heading-scoped counterpart to get_page_items(). Headings have no
     * sub-headings, so unlike get_page_items() there are no descendant
     * terms to merge in.
     *
     * @param int $heading_id The wcp_heading post ID
     * @param int $limit
     * @return array
     */
    private function get_heading_items($heading_id, $limit = 200) {
        $terms = get_terms(array(
            'taxonomy' => 'wcp_context',
            'hide_empty' => false,
            'meta_query' => array(
                array('key' => 'wcp_ref_type', 'value' => 'wcp_heading'),
                array('key' => 'wcp_ref_id', 'value' => $heading_id),
            ),
        ));

        if (empty($terms) || is_wp_error($terms)) {
            return array();
        }

        $posts = get_posts(array(
            'post_type' => 'post',
            'posts_per_page' => $limit,
            'tax_query' => array(
                array(
                    'taxonomy' => 'wcp_context',
                    'field' => 'term_id',
                    'terms' => $terms[0]->term_id,
                ),
            ),
            'orderby' => 'date',
            'order' => 'DESC',
        ));

        $items = array();
        foreach ($posts as $post) {
            $items[] = array(
                'id' => $post->ID,
                'title' => $post->post_title,
                'content' => $post->post_content,
                'date' => $post->post_date,
            );
        }

        return $items;
    }

    /**
     * Baseline site-wide page gather for 'corpus' context mode — every
     * top-level page's own content, independent of RAG/embeddings.
     * Shape matches collect_parent_contexts() so format_for_prompt()
     * renders it with no changes.
     *
     * @param int $limit Maximum pages to return
     * @return array Array of page context data
     */
    private function get_all_top_level_pages_summary($limit = 30) {
        $pages = get_posts(array(
            'post_type' => 'page',
            'post_parent' => 0,
            'posts_per_page' => $limit,
            'orderby' => 'menu_order title',
            'order' => 'ASC',
        ));

        $summary = array();
        foreach ($pages as $page) {
            $summary[] = array(
                'id' => $page->ID,
                'title' => $page->post_title,
                'content' => $page->post_content,
                'level' => 0,
            );
        }

        return $summary;
    }

    /**
     * Baseline site-wide recent items for 'corpus' context mode — the most
     * recently created ItemPosts across the whole site, independent of any
     * single page's context term. Shape matches get_page_items() so
     * format_for_prompt() renders it with no changes.
     *
     * @param int $limit Maximum items to return
     * @return array Array of item data
     */
    public function get_recent_items_sitewide($limit = 20) {
        $posts = get_posts(array(
            'post_type' => 'post',
            'posts_per_page' => $limit,
            'orderby' => 'date',
            'order' => 'DESC',
        ));

        $items = array();
        foreach ($posts as $post) {
            $items[] = array(
                'id' => $post->ID,
                'title' => $post->post_title,
                'content' => $post->post_content,
                'date' => $post->post_date,
            );
        }

        return $items;
    }

    /**
     * Include semantically similar items via RAG
     *
     * @param string $query The search query
     * @param array $options RAG options
     * @return array Array of similar items with similarity scores
     */
    private function include_rag_items($query, $options = array()) {
        $defaults = array(
            'limit' => 10,
            'exclude_page' => null
        );

        $options = wp_parse_args($options, $defaults);

        // Check if embeddings are enabled. Recorded either way: a corpus
        // question answered without semantic search is a different (and much
        // weaker) answer, and the trace should say so.
        if (!get_option('wcp_embeddings_enabled', false)) {
            WCP_AI_Trace::note('rag', 'disabled');
            return array();
        }

        $embeddings_client = WCP_Embeddings_Client::instance();

        if (!$embeddings_client->is_configured()) {
            WCP_AI_Trace::note('rag', 'not_configured');
            return array();
        }

        // Perform semantic search
        $similar_posts = $embeddings_client->find_similar_posts(
            $query,
            $options['limit'],
            'post', // Only search ItemPosts
            array() // No excluded IDs for now
        );

        if (is_wp_error($similar_posts)) {
            // Still returns nothing (the action carries on without semantic
            // results), but no longer silently: this used to be
            // indistinguishable from "nothing relevant in the corpus".
            WCP_AI_Trace::error('rag', $similar_posts->get_error_message());
            return array();
        }

        $rag_items  = array();
        $hits       = array();
        $not_public = array();
        foreach ($similar_posts as $similar) {
            $post = get_post($similar['post_id']);
            if ($post) {
                $rag_items[] = array(
                    'id' => $post->ID,
                    'title' => $post->post_title,
                    'content' => $post->post_content,
                    'similarity' => $similar['similarity'],
                );
                $hits[] = array($post->ID, $similar['similarity']);
                if ($post->post_status !== 'publish') {
                    // Trashed or draft items reaching the model is a known
                    // blind spot; count them so an eval can see how often.
                    $not_public[] = $post->ID;
                }
            }
        }

        WCP_AI_Trace::add_sources('rag', $hits, array(
            'limit'          => (int) $options['limit'],
            'not_published'  => $not_public,
        ));

        return $rag_items;
    }

    /**
     * Format context data for AI prompt
     *
     * @param array $context_data Context data from build_hierarchical_context() or build_context_by_mode()
     * @param array $limits Optional character limits (max_chars_per_item, max_chars_page_summary)
     * @return string Formatted context string
     */
    public function format_for_prompt($context_data, $limits = array()) {
        // Set default limits
        $defaults = array(
            'max_chars_per_item' => 50000,
            'max_chars_page_summary' => 8000
        );

        // Check if limits are stored in context data (preferred method)
        if (isset($context_data['limits']) && is_array($context_data['limits'])) {
            $limits = array_merge($defaults, $context_data['limits'], $limits);
        } else {
            $limits = array_merge($defaults, $limits);
        }

        $prompt = '';
        $truncated_ids = array(); // items cut to the per-item limit, for the AI trace

        // Add page hierarchy
        if (!empty($context_data['pages'])) {
            $prompt .= "## Page Context:\n\n";

            foreach ($context_data['pages'] as $page) {
                $level = isset($page['level']) ? $page['level'] : 0;
                $indent = str_repeat('  ', $level);

                // level 0 is always the actual page being discussed (across
                // every context mode); level > 0 is an ancestor walked up for
                // structural awareness only ("this page sits under X") — its
                // BODY content is deliberately never included. An ancestor's
                // full prose previously risked dominating a level-0 page whose
                // own content lives in Headings/Items rather than its native
                // page body (often empty) — the AI would default to
                // summarising the richer-looking ancestor instead of the page
                // actually being asked about. Title-only keeps the hierarchy
                // signal without that risk.
                if ($level === 0) {
                    $prompt .= "{$indent}CURRENT PAGE (this is the page being discussed): {$page['title']}\n";

                    if (!empty($page['content'])) {
                        $content = wp_strip_all_tags($page['content']);
                        $original_length = strlen($content);
                        $truncated = false;
                        if ($original_length > $limits['max_chars_page_summary']) {
                            $content = $this->truncate_content($content, $limits['max_chars_page_summary']);
                            $truncated = true;
                        }
                        $prompt .= "{$indent}Content: {$content}";
                        if ($truncated) {
                            $prompt .= " [truncated from {$original_length} chars]";
                        }
                        $prompt .= "\n";
                    } else {
                        // Common and expected: this plugin's real content model is
                        // Headings/Items, not the native page body — an empty
                        // page body does not mean the page is empty.
                        $prompt .= "{$indent}Content: (this page has no content of its own in its page body — its real content is in the heading outline and items below/in Recent Items)\n";
                    }
                } else {
                    // Ancestor — title only, structural context, never its content.
                    $prompt .= "{$indent}Parent page (structural context only — NOT the page being discussed, and its content is intentionally omitted): {$page['title']}\n";
                }

                // Add heading outline for this page if it's depth 0 (current page)
                if ($level === 0 && isset($page['id']) && is_numeric($page['id'])) {
                    try {
                        $headings = $this->get_page_heading_outline($page['id']);
                        if (!empty($headings) && is_array($headings)) {
                            $outline = $this->format_heading_outline($headings);
                            if (!empty($outline)) {
                                $prompt .= "\n" . $outline;
                            }
                        }
                    } catch (Exception $e) {
                        // Silently skip headings if there's an error
                        error_log('WCP: Error formatting heading outline: ' . $e->getMessage());
                    }
                }

                $prompt .= "\n";
            }
        }

        // Add recent items
        if (!empty($context_data['items'])) {
            $prompt .= "## Recent Items:\n\n";

            foreach ($context_data['items'] as $item) {
                $content = wp_strip_all_tags($item['content']);
                $original_length = strlen($content);
                $truncated = false;

                // Apply character limit to items
                if ($original_length > $limits['max_chars_per_item']) {
                    $content = $this->truncate_content($content, $limits['max_chars_per_item']);
                    $truncated = true;
                    if (isset($item['id'])) {
                        $truncated_ids[] = (int) $item['id'];
                    }
                }

                $date_prefix = !empty($item['date']) ? '[' . substr($item['date'], 0, 10) . '] ' : '';
                $prompt .= "- {$date_prefix}{$item['title']}: {$content}";
                if ($truncated) {
                    $prompt .= " [truncated from {$original_length} chars]";
                }
                $prompt .= "\n";
            }

            $prompt .= "\n";
        }

        // Add semantically similar items (RAG)
        if (!empty($context_data['rag_items'])) {
            $prompt .= "## Semantically Related Items:\n\n";

            foreach ($context_data['rag_items'] as $item) {
                $similarity_pct = round($item['similarity'] * 100);
                $content = wp_strip_all_tags($item['content']);
                $original_length = strlen($content);
                $truncated = false;

                // Apply character limit to RAG items
                if ($original_length > $limits['max_chars_per_item']) {
                    $content = $this->truncate_content($content, $limits['max_chars_per_item']);
                    $truncated = true;
                    if (isset($item['id'])) {
                        $truncated_ids[] = (int) $item['id'];
                    }
                }

                $prompt .= "- [{$similarity_pct}% match] {$item['title']}: {$content}";
                if ($truncated) {
                    $prompt .= " [truncated from {$original_length} chars]";
                }
                $prompt .= "\n";
            }

            $prompt .= "\n";
        }

        // Add relevant memories if available
        if (!empty($context_data['memories'])) {
            $prompt .= "## Relevant Memories:\n\n";

            foreach ($context_data['memories'] as $memory) {
                $type = get_post_meta($memory->ID, '_wcp_memory_type', true);
                $content_preview = wp_trim_words($memory->post_content, 30, '...');
                $prompt .= "- **{$memory->post_title}** ({$type})\n";
                $prompt .= "  {$content_preview}\n\n";
            }

            $prompt .= "\n";
        }

        WCP_AI_Trace::prompt(mb_strlen($prompt), $truncated_ids);

        return $prompt;
    }

    /**
     * Get all descendant pages recursively
     *
     * @param int $page_id Parent page ID
     * @param array $descendants Accumulator for recursive calls
     * @return array Array of descendant page objects
     */
    private function get_descendant_pages($page_id, &$descendants = array()) {
        $children = get_pages(array(
            'child_of' => $page_id,
            'parent' => $page_id,
            'post_status' => 'publish'
        ));

        foreach ($children as $child) {
            $descendants[] = $child;
            $this->get_descendant_pages($child->ID, $descendants);
        }

        return $descendants;
    }

    /**
     * Deduplicate pages by ID
     *
     * @param array $pages Array of page data
     * @return array Deduplicated array
     */
    private function deduplicate_pages($pages) {
        $seen = array();
        $unique = array();

        foreach ($pages as $page) {
            if (!in_array($page['id'], $seen)) {
                $seen[] = $page['id'];
                $unique[] = $page;
            }
        }

        return $unique;
    }
}
