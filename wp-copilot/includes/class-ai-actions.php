<?php
/**
 * AI Actions
 *
 * Handles all AI action types with context building and proposal management
 */

if (!defined('ABSPATH')) {
    exit;
}

class WCP_AI_Actions {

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
     * Execute coaching dialogue action
     *
     * @param string $prompt User's question/prompt
     * @param int $page_id Current page ID for context
     * @param bool $use_rag Whether to include RAG items
     * @param string $conversation_id Conversation ID
     * @return array|WP_Error Response with message and metadata
     */
    public function coaching_dialogue($prompt, $page_id, $use_rag, $conversation_id) {
        // Same item_limit=200 context load as chat_qa() — needs the same
        // extended timeout headroom.
        set_time_limit(120);

        // Get current user
        $user_id = get_current_user_id();
        if (!$user_id) {
            return new WP_Error('auth_error', 'User not authenticated');
        }

        // Build context with character limits
        $context_builder = WCP_Context_Builder::instance();
        $context_data = $context_builder->build_hierarchical_context($page_id, array(
            'include_items' => true,
            'item_limit' => 200,
            'use_rag' => $use_rag,
            'query' => $prompt,
            'rag_limit' => 10,
            'limits' => array(
                'max_chars_per_item' => 100000,
                'max_chars_page_summary' => 100000
            )
        ));

        // Build system prompt (4 layers)
        $prompt_builder = WCP_Prompt_Builder::instance();
        $system_prompt = $prompt_builder->build_system_prompt('coaching', $page_id);

        // Build user message with context
        $user_message = $prompt_builder->build_user_message($prompt, $context_data);

        // Get conversation history
        $conversations_manager = WCP_Conversations_Manager::instance();
        $messages = $conversations_manager->get_messages($conversation_id, WCP_Conversations_Manager::AI_HISTORY_LIMIT);

        // Format conversation history for AI
        $conversation_history = array();
        foreach ($messages as $msg) {
            $conversation_history[] = array(
                'role' => $msg['role'],
                'content' => $msg['content']
            );
        }

        // Call AI with conversation history
        $ai_client = WCP_AI_Client::instance();
        $response = $ai_client->request_with_conversation(
            $system_prompt,
            $user_message,
            $conversation_history,
            4096,
            120
        );

        if (is_wp_error($response)) {
            return $response;
        }

        // Save user message to conversation
        $conversations_manager->add_message($conversation_id, 'user', $prompt);

        // Save assistant response to conversation
        $conversations_manager->add_message($conversation_id, 'assistant', $response['content']);

        // Log AI action
        $logger = WCP_AI_Logger::instance();
        $logger->log_action(array(
            'action_type' => 'coaching_dialogue',
            'user_id' => $user_id,
            'model' => $response['model'],
            'prompt' => $prompt,
            'input_context' => json_encode($context_data),
            'output_snapshot' => $response['content'],
            'context_post_id' => $page_id,
            'accepted_items' => array(),
            'dismissed_items' => array()
        ));

        return array(
            'outcome' => 'chat',
            'message' => $response['content'],
            'metadata' => array(
                'model' => $response['model'],
                'tokens' => $response['usage'] ?? null
            )
        );
    }

    /**
     * Chat/Q&A action for frontend widget
     *
     * @param string $prompt User's question
     * @param int $page_id Current page ID
     * @param string $context_mode Context mode: 'page', 'corpus', or 'select'
     * @param array $selected_pages Array of page IDs (for 'select' mode)
     * @param string $conversation_id Conversation ID
     * @return array|WP_Error Response with message
     */
    public function chat_qa($prompt, $page_id, $context_mode = 'page', $selected_pages = array(), $conversation_id = null, $item_id = 0) {
        // Large-context, free-form Q&A can legitimately take longer than the
        // 30s default (esp. with the full item_limit=200 page context and
        // conversation history) — match the timeout used by other
        // context-heavy actions (edit_items/iterate_items/spot_gaps).
        set_time_limit(120);

        // Get current user
        $user_id = get_current_user_id();
        if (!$user_id) {
            return new WP_Error('auth_error', 'User not authenticated');
        }

        // Build context based on mode with character limits
        $context_builder = WCP_Context_Builder::instance();
        $context_data = $context_builder->build_context_by_mode($page_id, $context_mode, array(
            'selected_pages' => $selected_pages,
            'query' => $prompt,
            'include_items' => true,
            'item_limit' => 200,
            'item_id' => (int) $item_id, // used by the 'item' context mode (Brainstorm chat)
            'limits' => array(
                'max_chars_per_item' => 100000,
                'max_chars_page_summary' => 100000
            )
        ));

        // Build system prompt (4 layers)
        $prompt_builder = WCP_Prompt_Builder::instance();
        $system_prompt = $prompt_builder->build_system_prompt('chat', $page_id);

        // Build user message with context (limits are already in context_data)
        $user_message = $prompt_builder->build_user_message($prompt, $context_data);

        // Get conversation history if provided
        $conversation_history = array();
        if ($conversation_id) {
            $conversations_manager = WCP_Conversations_Manager::instance();
            $messages = $conversations_manager->get_messages($conversation_id, WCP_Conversations_Manager::AI_HISTORY_LIMIT);

            foreach ($messages as $msg) {
                $conversation_history[] = array(
                    'role' => $msg['role'],
                    'content' => $msg['content']
                );
            }
        }

        // Call AI
        $ai_client = WCP_AI_Client::instance();
        $response = $ai_client->request_with_conversation(
            $system_prompt,
            $user_message,
            $conversation_history,
            4096,
            120
        );

        if (is_wp_error($response)) {
            return $response;
        }

        // Save messages to conversation if provided
        if ($conversation_id) {
            $conversations_manager = WCP_Conversations_Manager::instance();
            $conversations_manager->add_message($conversation_id, 'user', $prompt);
            $conversations_manager->add_message($conversation_id, 'assistant', $response['content']);
        }

        // Log AI action
        $logger = WCP_AI_Logger::instance();
        $logger->log_action(array(
            'action_type' => 'chat_qa',
            'user_id' => $user_id,
            'model' => $response['model'],
            'prompt' => $prompt,
            'input_context' => json_encode(array('context_mode' => $context_mode, 'page_id' => $page_id)),
            'output_snapshot' => $response['content'],
            'context_post_id' => $page_id,
            'accepted_items' => array(),
            'dismissed_items' => array()
        ));

        return array(
            'outcome' => 'chat',
            'message' => $response['content'],
            'metadata' => array(
                'model' => $response['model'],
                'tokens' => $response['usage'] ?? null
            )
        );
    }

    /**
     * Page-scoped research chip guard. WCP_Researcher_Mode owns the feature flag;
     * chips must not infer researcher mode from page title/template shape.
     */
    private function require_researcher_mode($page_id) {
        $active = WCP_Researcher_Mode::require_active();
        if (is_wp_error($active)) {
            return $active;
        }

        if ($page_id <= 0) {
            return new WP_Error('missing_page', 'Research chips must be invoked from a research-space page.', array('status' => 400));
        }

        $auth = WCP_REST_Auth::require_object($page_id, 'edit_post');
        if (is_wp_error($auth)) {
            return $auth;
        }

        return true;
    }

    /** Return the invoking page's wcp_context term plus descendants. */
    private function research_context_term_ids($page_id) {
        $root = $this->page_context_term_id($page_id);
        if (!$root) {
            return array();
        }

        $ids = array($root);
        $queue = array($root);
        while (!empty($queue)) {
            $parent = array_shift($queue);
            $children = get_terms(array(
                'taxonomy'   => 'wcp_context',
                'hide_empty' => false,
                'parent'     => $parent,
                'fields'     => 'ids',
            ));
            if (is_wp_error($children) || empty($children)) {
                continue;
            }
            foreach ($children as $child_id) {
                $child_id = (int) $child_id;
                if (!in_array($child_id, $ids, true)) {
                    $ids[] = $child_id;
                    $queue[] = $child_id;
                }
            }
        }

        return $ids;
    }

    /** Load accepted atoms/summaries only; deliberately never loads PDF full text. */
    private function research_space_atoms($page_id, $limit = 200) {
        $context_ids = $this->research_context_term_ids($page_id);
        if (empty($context_ids)) {
            return array();
        }

        $posts = get_posts(array(
            'post_type'      => 'post',
            'post_status'    => 'publish',
            'posts_per_page' => $limit,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'tax_query'      => array(array(
                'taxonomy' => 'wcp_context',
                'field'    => 'term_id',
                'terms'    => $context_ids,
                'operator' => 'IN',
            )),
        ));

        $atoms = array();
        foreach ($posts as $post) {
            $item_types = wp_get_post_terms($post->ID, 'item_type', array('fields' => 'names'));
            $tags       = wp_get_post_terms($post->ID, 'post_tag', array('fields' => 'names'));
            $contexts   = wp_get_post_terms($post->ID, 'wcp_context', array('fields' => 'names'));
            $atoms[] = array(
                'id'       => $post->ID,
                'title'    => get_the_title($post),
                'content'  => mb_substr(wp_strip_all_tags($post->post_content), 0, 700),
                'type'     => (!is_wp_error($item_types) && !empty($item_types)) ? $item_types[0] : '',
                'tags'     => is_wp_error($tags) ? array() : $tags,
                'contexts' => is_wp_error($contexts) ? array() : $contexts,
                'url'      => get_permalink($post),
            );
        }

        return $atoms;
    }

    /**
     * A page's own body text, stripped and truncated — for prompts that
     * ground on "the project's actual topic," not just its items/atoms.
     * Item-based context helpers (research_space_atoms, build_structure_
     * snapshot) never include this, so any action grounding purely on
     * those is blind to content that lives directly in the page body
     * (e.g. Researcher Mode's Description/Objectives/Context sections) —
     * this is the shared fix point for that whole class of gap.
     *
     * @return string '' if the page has no body content.
     */
    private function page_body_text($page_id, $max_chars = 100000) {
        $page = get_post($page_id);
        $text = $page ? trim(wp_strip_all_tags($page->post_content)) : '';
        if ($text === '') {
            return '';
        }
        if (mb_strlen($text) > $max_chars) {
            $text = mb_substr($text, 0, $max_chars) . ' [truncated]';
        }
        return $text;
    }

    private function research_atoms_text($atoms) {
        if (empty($atoms)) {
            return '(no accepted atoms or summaries yet)';
        }

        $lines = array();
        foreach ($atoms as $atom) {
            $type = $atom['type'] ? " [{$atom['type']}]" : '';
            $tags = !empty($atom['tags']) ? ' #' . implode(' #', $atom['tags']) : '';
            $lines[] = "- {$atom['title']}{$type}{$tags}: {$atom['content']}";
        }
        return implode("\n", $lines);
    }

    /**
     * Turn a free-form chat instruction into an actual Exa search query,
     * grounded in the research space's own content. Without this step, a
     * message like "find academic sources about the items on this page"
     * gets sent to Exa LITERALLY — a search engine has no way to resolve
     * "the items on this page" itself, so it returns generic results about
     * researching in general rather than the page's real topic.
     *
     * Falls back to the raw instruction if the derivation call fails, so a
     * transient AI error degrades to the old (bad but working) behavior
     * rather than blocking the action outright.
     */
    private function research_derive_search_query($instruction, $page_id, $atoms) {
        $page_title = get_the_title($page_id);
        $page_body = $this->page_body_text($page_id);
        // One natural-language sentence, not a keyword string: the semantic
        // providers (Exa, OpenAlex search.semantic) match on meaning and do
        // worse on keyword soup; keyword OpenAlex still copes with a sentence.
        $sys = 'You turn a research assistant instruction into a single, well-formed search query for an academic/web search API. '
             . 'Write it as one concise natural-language sentence describing the kind of source being sought (not a list of keywords), keeping any key technical terms or proper nouns verbatim. '
             . 'Ground the query in the research space\'s actual topic (page title, page content, and accepted atoms/summaries below) — '
             . 'do not search for the literal instruction text (e.g. "items on this page" is not a search query). '
             . 'Respond with ONLY the search query itself: no quotes, no explanation, no markdown.';
        $usr = "Instruction: " . trim($instruction) . "\n\n"
             . "Page: {$page_title}\n\n"
             . ($page_body !== '' ? "Page content:\n{$page_body}\n\n" : '')
             . "Accepted atoms/summaries in this space:\n" . $this->research_atoms_text($atoms);

        $response = WCP_AI_Client::instance()->request_with_conversation($sys, $usr, array(), 150, 30);
        if (is_wp_error($response) || empty(trim($response['content'] ?? ''))) {
            return trim($instruction);
        }

        return trim($response['content'], " \t\n\r\0\x0B\"'");
    }

    private function research_conversation_history($conversation_id) {
        $history = array();
        if ($conversation_id) {
            $cm = WCP_Conversations_Manager::instance();
            foreach ($cm->get_messages($conversation_id, WCP_Conversations_Manager::AI_HISTORY_LIMIT) as $msg) {
                $history[] = array('role' => $msg['role'], 'content' => $msg['content']);
            }
        }
        return $history;
    }

    public function research_list_references($query, $page_id) {
        $guard = $this->require_researcher_mode($page_id);
        if (is_wp_error($guard)) { return $guard; }

        $atoms = $this->research_space_atoms($page_id);
        $needle = strtolower(trim($query));
        $matches = array();
        foreach ($atoms as $atom) {
            $haystack = strtolower($atom['title'] . ' ' . $atom['content'] . ' ' . $atom['type'] . ' ' . implode(' ', $atom['tags']));
            $matches_query = ($needle === '' || strpos($haystack, $needle) !== false);
            // This is a query-backed view: include only atoms that actually match
            // the user's filter across title/content/type/tags. It deliberately
            // does not fabricate or auto-include unrelated references.
            if ($matches_query) {
                $matches[] = $atom;
            }
        }

        $message = empty($matches)
            ? 'No matching stored references/atoms found in this research space. This chip only queries saved data; it does not fabricate references.'
            : "Stored matches in this research space:\n";
        foreach ($matches as $atom) {
            $type = $atom['type'] ? " ({$atom['type']})" : '';
            $tags = !empty($atom['tags']) ? ' — tags: ' . implode(', ', $atom['tags']) : '';
            $message .= "\n- [{$atom['title']}]({$atom['url']}){$type}{$tags}";
            if ($atom['content']) {
                $message .= "\n  " . mb_substr($atom['content'], 0, 220);
            }
        }

        return array(
            'outcome' => 'chat',
            'message' => $message,
            'metadata' => array('query_backed' => true, 'match_count' => count($matches)),
        );
    }

    private function research_create_item_proposals($items, $page_id, $conversation_id, $action_type, $target_heading = '', $parent_item_id = 0, $phrase = '', $phrase_start = 0) {
        $proposals = array();
        $batch_id = wp_generate_uuid4();
        foreach ($items as $index => $item) {
            if (empty($item['title']) || empty($item['content'])) { continue; }
            $proposal_id = wp_generate_uuid4();
            $proposal = array(
                'proposal_id' => $proposal_id,
                'batch_id' => $batch_id,
                'index' => $index,
                'action_type' => $action_type,
                'item' => $item,
                'conversation_id' => $conversation_id,
                'page_id' => $page_id,
                'created_at' => current_time('mysql'),
            );
            if ($target_heading !== '') {
                $proposal['target_heading'] = sanitize_text_field($target_heading);
            }
            if ($parent_item_id) {
                // Reference items nest as real subitems of the item that
                // triggered the search — not filed under a heading. Takes
                // priority over target_heading if both were somehow set.
                $proposal['parent_item_id'] = (int) $parent_item_id;
            }
            if ($phrase !== '') {
                // Writing-mode paragraph: the references are "about" this highlighted
                // phrase. Carried on the proposal only — the phrase item itself is not
                // created until the user accepts a reference (see execute_proposal).
                $proposal['phrase'] = $phrase;
                $proposal['phrase_start'] = (int) $phrase_start;
            }
            set_transient('wcp_proposal_' . $proposal_id, $proposal, HOUR_IN_SECONDS);
            $proposals[] = $proposal;
        }
        set_transient('wcp_batch_' . $batch_id, array('proposal_ids' => array_column($proposals, 'proposal_id'), 'page_id' => $page_id, 'conversation_id' => $conversation_id), HOUR_IN_SECONDS);
        return array($proposals, $batch_id);
    }

    private function research_generate_candidate_atoms($prompt, $page_id, $conversation_id, $action_type, $target_heading = '') {
        $guard = $this->require_researcher_mode($page_id);
        if (is_wp_error($guard)) { return $guard; }

        $atoms = $this->research_space_atoms($page_id);
        $sys = "You propose candidate research atoms for a workspace. Do not invent item_type values; accepted research-chip atoms are stored as item_type 'note' and their research role is carried by heading placement/tags. Do not mention or create typed links. Do not use full paper text; reason only from the compressed atoms/summaries supplied. These are candidates requiring human acceptance.\n\n"
             . "Return ONLY a valid JSON array. No text before or after — no headings, no commentary, no markdown fences. Format:\n"
             . '[{"title":"Subtopic title","content":"the item itself","tags":["tag1"]}]'
             . "\n\nEach item's content must BE the missing thing itself, drafted — not a description of it. If the gap is a research plan, the content is the plan (its actual methods, participants per persona/market, success criteria); if it is a decision, the content is the options and a recommended answer; if it is a question, the content is the question with initial answers or angles. Write it ready to use, as concise as the thing allows (short paragraphs or bullet lines). Do NOT say what is needed, why it is a gap, what existing items do or don't cover (no \"A plan covering…\", \"Items mention…\", \"There is no…\"), and do NOT mention sources or provenance. Base specifics on the supplied atoms; where they don't supply a detail, make a clearly reasonable proposal rather than leaving a placeholder.";

        // research_space_atoms() only covers items — without the page's own
        // body, framing content that lives there (e.g. Researcher Mode's
        // Description/Objectives/Context sections) is invisible here, same
        // gap onboard() had.
        $page_body = $this->page_body_text($page_id);
        $usr = trim($prompt)
             . ($page_body !== '' ? "\n\nPage content:\n{$page_body}" : '')
             . "\n\nAccepted atoms/summaries:\n" . $this->research_atoms_text($atoms);
        $response = WCP_AI_Client::instance()->request_with_conversation($sys, $usr, $this->research_conversation_history($conversation_id), 4096, 120);
        if (is_wp_error($response)) { return $response; }
        $parsed = $this->parse_json_response($response['content']);
        if (is_wp_error($parsed)) {
            // Corrective retry: the model answered in prose despite the
            // "ONLY a JSON array" instruction (observed in practice, not
            // hypothetical). Feed its own answer back and ask it to
            // reformat — more reliable than just re-asking the original
            // question, which can fail the same way twice.
            $retry_usr = "Reformat the following into ONLY a valid JSON array, no other text before or after. Format:\n"
                . '[{"title":"...","content":"...","tags":["..."]}]' . "\n\n"
                . "Content to reformat:\n" . $response['content'];
            $retry_response = WCP_AI_Client::instance()->request_with_conversation($sys, $retry_usr, array(), 2048, 60);
            if (!is_wp_error($retry_response)) {
                $parsed = $this->parse_json_response($retry_response['content']);
            }
            if (is_wp_error($parsed)) { return $parsed; }
        }
        if (isset($parsed['title'])) { $parsed = array($parsed); }

        $items = array();
        foreach ((array) $parsed as $candidate) {
            if (empty($candidate['title']) || empty($candidate['content'])) { continue; }
            $items[] = array(
                'title' => sanitize_text_field($candidate['title']),
                'content' => wp_kses_post($candidate['content']),
                'item_type' => 'note',
                'tags' => array_map('sanitize_text_field', (array) ($candidate['tags'] ?? array('research'))),
            );
        }

        list($proposals, $batch_id) = $this->research_create_item_proposals($items, $page_id, $conversation_id, $action_type, $target_heading);

        WCP_AI_Logger::instance()->log_action($action_type, array(
            'model' => $response['model'],
            'prompt' => $prompt,
            'input_context' => array('page_id' => $page_id, 'atom_count' => count($atoms), 'full_text_loaded' => false, 'typed_links_used' => false),
            'output' => $items,
            'context_post_id' => $page_id,
        ));

        if ($conversation_id) {
            WCP_Conversations_Manager::instance()->add_message($conversation_id, 'user', $prompt);
            WCP_Conversations_Manager::instance()->add_message($conversation_id, 'assistant', 'Generated ' . count($proposals) . ' research candidate(s) for review.', array('batch_id' => $batch_id));
        }

        return array('outcome' => 'create_items', 'proposals' => $proposals, 'batch_id' => $batch_id, 'metadata' => array('model' => $response['model'], 'tokens' => $response['usage'] ?? null));
    }

    public function research_suggest_topics($prompt, $page_id, $conversation_id = null) {
        $prompt = trim($prompt) ?: 'Suggest useful sub-topics or sub-questions for this research space.';
        return $this->research_generate_candidate_atoms($prompt, $page_id, $conversation_id, 'research_suggest_topics', 'Topics');
    }

    public function research_identify_gaps($prompt, $page_id, $conversation_id = null) {
        $prompt = trim($prompt) ?: 'Identify gaps in the research headings and items on this page, and propose additional topics';
        return $this->research_generate_candidate_atoms($prompt, $page_id, $conversation_id, 'research_identify_gaps', 'Gaps');
    }

    /**
     * Derive-only: turns a typed instruction into the Exa search query
     * research_find_references() would use, without actually searching —
     * lets the caller show the query for review/editing before it's issued.
     */
    public function research_derive_reference_query($instruction, $page_id) {
        $guard = $this->require_researcher_mode($page_id);
        if (is_wp_error($guard)) { return $guard; }
        $instruction = trim($instruction);
        if ($instruction === '') { return new WP_Error('empty_query', 'A reference search query is required'); }

        $atoms = $this->research_space_atoms($page_id);
        $query = $this->research_derive_search_query($instruction, $page_id, $atoms);
        return array('query' => $query);
    }

    /**
     * @param string|null $query_override If given (e.g. the user edited the
     *   derived query before confirming), used verbatim instead of deriving
     *   a fresh one from $instruction.
     * @param bool $include_relevance Create the short "what it says / why it's
     *   relevant" item per finding — the original, default behaviour.
     * @param bool $include_summary   Create a second, separate item per finding:
     *   a faithful, long-form summary of the source's actual content (fetches
     *   full text, not just the search excerpt). Off by default — opt-in since
     *   it's slower (a full-text fetch per finding) and more verbose.
     */
    public function research_find_references($instruction, $page_id, $conversation_id = null, $query_override = null, $include_relevance = true, $include_summary = false, $provider = 'exa') {
        $guard = $this->require_researcher_mode($page_id);
        if (is_wp_error($guard)) { return $guard; }
        $instruction = trim($instruction);
        $query_override = trim((string) $query_override);
        if ($instruction === '' && $query_override === '') { return new WP_Error('empty_query', 'A reference search query is required'); }
        // Neither box checked would silently return zero items — fall back to
        // the original default rather than surfacing a confusing empty result.
        if (!$include_relevance && !$include_summary) { $include_relevance = true; }

        $provider = $this->normalise_reference_provider($provider);
        $search_client = $this->reference_search_client($provider);
        if (!$search_client->is_configured()) {
            return new WP_Error('not_configured', 'Exa API key not configured. Add one in WP Copilot → Settings.');
        }

        if ($query_override !== '') {
            $query = $query_override;
        } else {
            $atoms = $this->research_space_atoms($page_id);
            $query = $this->research_derive_search_query($instruction, $page_id, $atoms);
        }

        $findings = $this->reference_search_new_only($provider, $query, 6, $skipped_in_library);
        if (is_wp_error($findings)) { return $findings; }

        $items = array();
        if ($include_relevance) {
            $items = array_merge($items, $this->research_findings_to_items($findings, $query));
        }
        if ($include_summary) {
            $items = array_merge($items, $this->research_findings_to_full_summary_items($findings, $query));
        }

        list($proposals, $batch_id) = $this->research_create_item_proposals($items, $page_id, $conversation_id, 'research_find_references', 'References');

        WCP_AI_Logger::instance()->log_action('research_find_references', array(
            'model' => $provider . '-search',
            'prompt' => $instruction,
            'input_context' => array('page_id' => $page_id, 'source' => $this->reference_provider_label($provider), 'derived_query' => $query, 'full_text_loaded' => false, 'typed_links_used' => false),
            'output' => $items,
            'context_post_id' => $page_id,
        ));

        // Surface the actual Exa query in the reply — the instruction and the
        // search query are no longer the same text, and seeing the gap is the
        // whole point of exposing this (was previously invisible).
        $summary = 'Searched ' . $this->reference_provider_label($provider, true) . ' for: "' . $query . '" — found ' . count($proposals) . ' reference candidate(s) for review' . $this->skipped_in_library_note($skipped_in_library) . '.';
        if ($conversation_id) {
            WCP_Conversations_Manager::instance()->add_message($conversation_id, 'user', $instruction);
            WCP_Conversations_Manager::instance()->add_message($conversation_id, 'assistant', $summary, array('batch_id' => $batch_id));
        }

        return array('outcome' => 'create_items', 'proposals' => $proposals, 'batch_id' => $batch_id, 'metadata' => array('source' => $this->reference_provider_label($provider), 'query' => $query), 'message' => $summary);
    }

    /**
     * Reference-search providers for the Find References flows. The user
     * picks one at the point of placing the query; anything unrecognised
     * falls back to Exa. Both return findings in the same
     * {title, url, snippet} shape, so nothing downstream is provider-aware
     * except where noted (full-text fetches, which only Exa can do).
     */
    private function normalise_reference_provider($provider) {
        return in_array($provider, array('exa', 'exa_papers', 'openalex', 'openalex_semantic'), true) ? $provider : 'exa';
    }

    private function reference_search_client($provider) {
        return strpos($provider, 'openalex') === 0 ? WCP_OpenAlex_Client::instance() : WCP_Exa_Client::instance();
    }

    /**
     * Run the chosen provider's search. Exa "papers" and OpenAlex "semantic"
     * are modes of the same two clients, not separate clients.
     */
    private function reference_search($provider, $query, $num_results = 6) {
        $client = $this->reference_search_client($provider);
        switch ($provider) {
            case 'exa_papers':        return $client->search($query, $num_results, 'publication');
            case 'openalex_semantic': return $client->search($query, $num_results, true);
            default:                  return $client->search($query, $num_results);
        }
    }

    /**
     * Search, then drop findings already in the Library so they aren't
     * proposed again. Over-fetches (2x) so the user still gets roughly
     * $num_results new candidates. $skipped is set to the number dropped.
     */
    private function reference_search_new_only($provider, $query, $num_results, &$skipped) {
        $skipped = 0;
        $findings = $this->reference_search($provider, $query, $num_results * 2);
        if (is_wp_error($findings)) { return $findings; }

        $library_id = WCP_Researcher_Mode::instance()->get_library_page_id();
        if (!$library_id) { return array_slice($findings, 0, $num_results); }

        $norm_url = function ($url) {
            return strtolower(untrailingslashit(preg_replace('#^https?://(www\.)?#i', '', trim((string) $url))));
        };
        $norm_title = function ($title) {
            return preg_replace('/[^a-z0-9]+/', '', strtolower((string) $title));
        };

        // Match on source URL or title: the same paper can come back under a
        // different URL (publisher page from Exa vs DOI from OpenAlex).
        $known_urls = array();
        $known_titles = array();
        $paper_ids = get_posts(array('post_type' => 'page', 'post_parent' => $library_id, 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids'));
        foreach ($paper_ids as $paper_id) {
            $known_urls[$norm_url(get_post_meta($paper_id, '_wcp_source_url', true))] = true;
            $known_titles[$norm_title(get_the_title($paper_id))] = true;
        }
        unset($known_urls[''], $known_titles['']);

        $new = array();
        foreach ($findings as $finding) {
            if (isset($known_urls[$norm_url($finding['url'] ?? '')]) || isset($known_titles[$norm_title($finding['title'] ?? '')])) {
                $skipped++;
                continue;
            }
            $new[] = $finding;
        }
        return array_slice($new, 0, $num_results);
    }

    private function skipped_in_library_note($skipped) {
        return $skipped > 0 ? ' (' . $skipped . ' already in Library skipped)' : '';
    }

    private function reference_provider_label($provider, $short = false) {
        switch ($provider) {
            case 'exa_papers':        return $short ? 'Exa (papers)' : 'Exa paper search';
            case 'openalex':          return 'OpenAlex (keyword)';
            case 'openalex_semantic': return 'OpenAlex (semantic)';
            default:                  return $short ? 'Exa' : 'Exa web search';
        }
    }

    /**
     * Full text for a finding: Exa fetches it from the URL; OpenAlex has no
     * page-text endpoint (and its DOI URLs usually hit paywalled landing
     * pages), so its abstract is the full text we have.
     */
    private function reference_full_text($finding) {
        if (($finding['provider'] ?? '') === 'openalex') {
            return !empty($finding['abstract']) ? $finding['abstract'] : new WP_Error('no_content', 'OpenAlex returned no abstract for this work');
        }
        return WCP_Exa_Client::instance()->get_full_text($finding['url']);
    }

    /**
     * Turn raw Exa findings into the item-array shape research_create_item_proposals()
     * expects. Shared by research_find_references() (page-level) and
     * find_references_for_item() (item-level) — same findings-to-items
     * conversion, only the query/grounding that produced $findings differs.
     */
    /** Max verbatim excerpts kept per reference. */
    const REFERENCE_MAX_EXCERPTS = 3;

    /**
     * One Claude call over all findings, extracting what each source actually
     * SAYS about the topic as verbatim excerpts, each with a one-line
     * condensed gloss. Returns an array in the same order as $findings, each
     * entry `array('excerpts' => [['quote' => ..., 'gloss' => ...], ...])`.
     *
     * AI guardrail: every quote is verified against the source text the model
     * was given (verify_excerpts()) and dropped if it isn't really there, so
     * a paraphrase or invented passage can never be saved as a quote. An entry
     * can therefore come back with an empty `excerpts` list — callers decide
     * the fallback. If the AI call itself fails, an empty array is returned.
     */
    private function research_synthesize_finding_summaries($findings, $topic) {
        if (empty($findings)) {
            return array();
        }

        $listing = '';
        $source_texts = array();
        foreach ($findings as $i => $finding) {
            $text = trim((string) ($finding['snippet'] ?? ''));
            if (!empty($finding['abstract']) && strpos($text, $finding['abstract']) === false) {
                $text .= "\n" . $finding['abstract'];
            }
            $source_texts[$i] = $text;
            $listing .= ($i + 1) . ". Title: " . ($finding['title'] ?? '') . "\n   URL: " . ($finding['url'] ?? '') . "\n";
            if ($text !== '') {
                $listing .= "   Source text: " . $text . "\n";
            }
            $listing .= "\n";
        }

        $sys = "For each numbered search result below, extract what the source actually SAYS about the topic. "
             . "For each result return up to " . self::REFERENCE_MAX_EXCERPTS . " excerpts, each with two fields:\n"
             . "1. \"quote\": a passage copied VERBATIM, character for character, from that result's Source text — "
             . "the sentences that bear most directly on the topic. Do not paraphrase, reword, correct or combine "
             . "sentences. You may use \"...\" inside a quote only to skip text between two verbatim pieces. Prefer "
             . "one to three sentences per quote.\n"
             . "2. \"gloss\": one short sentence condensing what that quote says about the topic, stated directly "
             . "in the source's own terms. Do not start with \"This source...\" or \"The text...\" and do not "
             . "comment on what kind of source it is or how authoritative it is.\n"
             . "Use only the Source text given for each result — never invent, complete or extend text. Separate "
             . "passages within the Source text are divided by \" … \"; never join text across that divider in "
             . "one quote. If a result's Source text contains nothing that bears on the topic, return an empty "
             . "excerpts array for it. Do not repeat the title or URL. Return ONLY a valid JSON array with exactly "
             . "one object per result, in the same order, shape: "
             . '[{"excerpts": [{"quote": "...", "gloss": "..."}]}]' . ". No text before or after.";
        $usr = "Topic: {$topic}\n\nResults:\n{$listing}";

        $response = WCP_AI_Client::instance()->request_with_conversation($sys, $usr, array(), 3072, 90);
        if (is_wp_error($response)) {
            return array();
        }
        $parsed = $this->parse_json_response($response['content']);
        if (is_wp_error($parsed) || !is_array($parsed)) {
            return array();
        }

        $results = array();
        foreach ($findings as $i => $finding) {
            $raw = (isset($parsed[$i]) && is_array($parsed[$i]) && isset($parsed[$i]['excerpts']) && is_array($parsed[$i]['excerpts']))
                ? $parsed[$i]['excerpts']
                : array();
            $results[$i] = array('excerpts' => $this->verify_excerpts($raw, $source_texts[$i]));
        }
        return $results;
    }

    /**
     * Normalise text for verbatim-quote matching: decode entities, fold curly
     * quotes/dashes/nbsp, lowercase, collapse whitespace. Matching is
     * deliberately forgiving about typography but nothing else.
     */
    private function normalise_for_quote_match($text) {
        $text = html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = strtr($text, array(
            "\u{2018}" => "'", "\u{2019}" => "'", "\u{201C}" => '"', "\u{201D}" => '"',
            "\u{2013}" => '-', "\u{2014}" => '-', "\u{00A0}" => ' ',
        ));
        $text = mb_strtolower($text, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * AI guardrail for Find references: keep only excerpts whose quote really
     * appears in $source_text. A quote may contain "..." / "…" to skip text;
     * it is split on those, and every fragment of 20+ characters must be found
     * in the source. At least one such fragment is required, so a quote can't
     * pass by being nothing but ellipses and short filler. Capped at
     * REFERENCE_MAX_EXCERPTS. Returns clean [{quote, gloss}] (tags stripped).
     */
    private function verify_excerpts($excerpts, $source_text) {
        $haystack = $this->normalise_for_quote_match($source_text);
        if ($haystack === '' || !is_array($excerpts)) {
            return array();
        }

        $verified = array();
        foreach ($excerpts as $ex) {
            if (!is_array($ex) || empty($ex['quote']) || !is_string($ex['quote'])) {
                continue;
            }
            $quote = trim(wp_strip_all_tags($ex['quote']));
            // preg (not trim()) with /u: trim()'s character list is byte-wise
            // and would corrupt multibyte quote characters.
            $quote = preg_replace('/^[\s"“”]+|[\s"“”]+$/u', '', $quote);
            $fragments = preg_split('/\s*(?:\.{3}|…)\s*/u', $quote);
            $checked = 0;
            $ok = true;
            foreach ($fragments as $fragment) {
                $needle = trim($this->normalise_for_quote_match($fragment), " \"'.,;:");
                if (mb_strlen($needle) < 20) {
                    continue;
                }
                $checked++;
                if (mb_strpos($haystack, $needle) === false) {
                    $ok = false;
                    break;
                }
            }
            if (!$ok || $checked === 0) {
                continue;
            }
            $verified[] = array(
                'quote' => preg_replace('/\s+/u', ' ', $quote),
                'gloss' => trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags((string) ($ex['gloss'] ?? '')))),
            );
            if (count($verified) >= self::REFERENCE_MAX_EXCERPTS) {
                break;
            }
        }
        return $verified;
    }

    /**
     * Fallback when no model excerpt survives verification (or the AI call
     * failed): the longest raw passage from the source snippet. It is genuine
     * source text, so it is shown as an un-glossed quote — never invented.
     */
    private function fallback_excerpts_from_snippet($snippet) {
        $passages = preg_split('/\s+…\s+/u', trim((string) $snippet));
        $best = '';
        foreach ($passages as $passage) {
            $passage = trim($passage);
            if (mb_strlen($passage) > mb_strlen($best)) {
                $best = $passage;
            }
        }
        if ($best === '') {
            return array();
        }
        if (mb_strlen($best) > 600) {
            $best = rtrim(mb_substr($best, 0, 600), " .,;:") . '…';
        }
        return array(array('quote' => $best, 'gloss' => ''));
    }

    /**
     * Render verified excerpts as markdown for a reference item body: each
     * quote as a blockquote, its one-line gloss beneath. Also accepts a plain
     * string (older data / defensive), returned tag-stripped.
     */
    private function format_finding_summary($summary) {
        if (is_array($summary) && isset($summary['excerpts']) && is_array($summary['excerpts'])) {
            $blocks = array();
            foreach ($summary['excerpts'] as $ex) {
                $quote = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags((string) ($ex['quote'] ?? ''))));
                if ($quote === '') {
                    continue;
                }
                $block = '> ' . $quote;
                $gloss = trim(wp_strip_all_tags((string) ($ex['gloss'] ?? '')));
                if ($gloss !== '') {
                    $block .= "\n\n" . $gloss;
                }
                $blocks[] = $block;
            }
            return implode("\n\n", $blocks);
        }
        if (is_array($summary)) {
            // Legacy {content, relevance} shape.
            $content = trim(wp_strip_all_tags((string) ($summary['content'] ?? '')));
            $relevance = trim(wp_strip_all_tags((string) ($summary['relevance'] ?? '')));
            return trim($content . ($content !== '' && $relevance !== '' ? "\n\n" : '') . $relevance);
        }
        return trim(wp_strip_all_tags((string) $summary));
    }

    private function research_findings_to_items($findings, $query) {
        $summaries = $this->research_synthesize_finding_summaries($findings, $query);

        $items = array();
        $seen_urls = array();
        $seen_titles = array();
        foreach ($findings as $i => $finding) {
            if (empty($finding['url'])) { continue; }
            $title = sanitize_text_field($finding['title'] ?: $finding['url']);
            $url = esc_url_raw($finding['url']);

            // Exa occasionally returns the same source twice (identical URL,
            // or the same title via a near-duplicate URL) — dedupe within
            // this batch rather than presenting visible duplicates.
            $url_key = strtolower(untrailingslashit($url));
            $title_key = strtolower(trim($title));
            if (isset($seen_urls[$url_key]) || isset($seen_titles[$title_key])) {
                continue;
            }
            $seen_urls[$url_key] = true;
            $seen_titles[$title_key] = true;

            $domain = wp_parse_url($url, PHP_URL_HOST) ?: $url;
            // Verified excerpts (verbatim quote + one-line gloss) as markdown.
            // If the model returned none that survive verification, or the AI
            // call failed, fall back to the longest raw passage from the
            // source — genuine text, shown as an un-glossed quote.
            $excerpts = $summaries[$i]['excerpts'] ?? array();
            if (empty($excerpts)) {
                $excerpts = $this->fallback_excerpts_from_snippet($finding['snippet'] ?? '');
            }
            $summary = $this->format_finding_summary(array('excerpts' => $excerpts));
            // Already tag-stripped by format_finding_summary(); sanitize_textarea_field
            // keeps the "> " blockquote markers (wp_kses_post would turn them into &gt;).
            $body = sanitize_textarea_field($summary);

            // summary_content is the same excerpt markdown, kept as its own field
            // so accept-time handling can file it in two places for item-level
            // Find References: the Library paper page's reference item, and a
            // topic note under the triggering item. Page-level uses $body as one item.
            $items[] = array(
                'title' => $title,
                'content' => $body !== '' ? "{$body}\n\nSource: {$domain} — {$url}" : "Source: {$domain} — {$url}",
                'item_type' => 'reference',
                'url' => $url,
                'domain' => $domain,
                'source_type' => 'web_search',
                'provider' => $finding['provider'] ?? 'exa',
                'meta' => $finding['meta'] ?? array(),
                'topic' => $query,
                'summary_content' => $body,
            );
        }
        return $items;
    }

    /**
     * "Long-form summary" output style for Find References: a condensed,
     * topic-focused summary of each finding's actual source text — the
     * alternative to the verbatim excerpts research_findings_to_items()
     * produces. Fetches full text per finding up front (proposal time, not
     * accept time) so the proposal the user reviews already shows the real
     * summary.
     */
    private function research_findings_to_full_summary_items($findings, $query) {
        $full_texts = array();
        foreach ($findings as $i => $finding) {
            if (empty($finding['url'])) { continue; }
            $full_text = $this->reference_full_text($finding);
            // A fetch failure just drops this one finding from the "summarise
            // content" set rather than failing the whole action — the other
            // findings (and the "describe relevance" set, if also requested)
            // are unaffected.
            if (!is_wp_error($full_text)) {
                $full_texts[$i] = $full_text;
            }
        }
        if (empty($full_texts)) {
            return array();
        }

        $summaries = $this->research_synthesize_content_summaries($findings, $full_texts, $query);

        $items = array();
        $seen_urls = array();
        $seen_titles = array();
        foreach ($findings as $i => $finding) {
            if (!isset($full_texts[$i]) || empty($summaries[$i])) { continue; }
            $title = sanitize_text_field($finding['title'] ?: $finding['url']);
            $url = esc_url_raw($finding['url']);

            $url_key = strtolower(untrailingslashit($url));
            $title_key = strtolower(trim($title)) . '::full';
            if (isset($seen_urls[$url_key . '::full']) || isset($seen_titles[$title_key])) {
                continue;
            }
            $seen_urls[$url_key . '::full'] = true;
            $seen_titles[$title_key] = true;

            $domain = wp_parse_url($url, PHP_URL_HOST) ?: $url;
            $summary = sanitize_textarea_field(trim(wp_strip_all_tags((string) $summaries[$i])));
            if ($summary === '') { continue; }

            $items[] = array(
                'title' => $title,
                'content' => "{$summary}\n\nSource: {$domain} — {$url}",
                'item_type' => 'reference',
                'url' => $url,
                'domain' => $domain,
                'source_type' => 'web_search',
                'provider' => $finding['provider'] ?? 'exa',
                'meta' => $finding['meta'] ?? array(),
                'topic' => $query,
                // Distinguishes this item from the "describe relevance" item
                // for the same source at accept time: routed to its own
                // "Full summary" heading, and skipped by the accept-time
                // re-enrichment step (which would otherwise overwrite this
                // long-form summary with a short relevance-style one).
                'summary_style' => 'full',
            );
        }
        return $items;
    }

    /**
     * One Claude call over all findings with fetched full text, asking for a
     * condensed, topic-focused summary of each source — synthesised around
     * the topic rather than walking the page in order. Companion to
     * research_synthesize_finding_summaries() (the verbatim-excerpts
     * version). Returns an array of summary strings keyed by the same index
     * as $findings; a missing/failed entry is simply absent from the array.
     *
     * @param array $findings   Original Exa findings (for title/url).
     * @param array $full_texts Fetched full text, keyed by the same index as
     *   $findings — only entries present here are summarised.
     */
    private function research_synthesize_content_summaries($findings, $full_texts, $topic) {
        if (empty($full_texts)) {
            return array();
        }

        $indices = array_keys($full_texts);
        $listing = '';
        foreach ($indices as $n => $i) {
            $finding = $findings[$i];
            $listing .= ($n + 1) . ". Title: " . ($finding['title'] ?? '') . "\n   URL: " . ($finding['url'] ?? '') . "\n";
            $listing .= "   Full text:\n" . mb_substr($full_texts[$i], 0, 12000) . "\n\n";
        }

        $sys = "For each numbered source below, write a condensed, topic-focused summary of what the source's full "
             . "text says. This is a SUMMARY, not a walkthrough: synthesise, do not reproduce the page.\n"
             . "- Organise it around the topic: what the source says about the topic, plus only the minimum "
             . "surrounding context needed to understand that. Group related points by theme rather than "
             . "following the source's order.\n"
             . "- For lists, changelogs, indexes and the like, itemise only the entries that bear on the topic and "
             . "collapse everything else into a single summarising sentence (e.g. \"Earlier entries cover indexing "
             . "and facet fixes\"). Never list every entry.\n"
             . "- Stay faithful: keep names, dates, versions, numbers and defined terms exactly as the source states "
             . "them. Do not add anything the text doesn't contain, do not editorialise, and do not explain why it "
             . "matters.\n"
             . "- Length: roughly 150-400 words per source — shorter for a short source, and never more than about "
             . "a quarter of the length of the source text.\n"
             . "- State the content directly; do not open with \"This page...\" or \"This article...\". Markdown is "
             . "fine: short paragraphs, bullets only for genuine lists, bold used sparingly.\n"
             . "Base each summary only on the full text given for that source.\n"
             . "Return ONLY a valid JSON array of strings, exactly one per source, in the same order: "
             . '["summary 1", "summary 2", ...]' . ". No text before or after.";
        $usr = "Topic: {$topic}\n\nSources:\n{$listing}";

        // ~150-400 words of markdown inside a JSON string is ~900 tokens per
        // source (measured: a 330-word summary = ~880 output tokens; a 768
        // budget truncated the JSON and lost every summary), so leave headroom.
        $max_tokens = min(8192, 1280 * max(1, count($indices)));
        $response = WCP_AI_Client::instance()->request_with_conversation($sys, $usr, array(), $max_tokens, 90);
        if (is_wp_error($response)) {
            return array();
        }
        $parsed = $this->parse_json_response($response['content']);
        if (is_wp_error($parsed) || !is_array($parsed)) {
            return array();
        }

        $summaries = array();
        foreach ($indices as $n => $i) {
            if (isset($parsed[$n]) && is_string($parsed[$n])) {
                $summaries[$i] = $parsed[$n];
            }
        }
        return $summaries;
    }

    /**
     * Item-level counterpart to research_find_references(): finds references
     * grounded in a SPECIFIC item's own title/content rather than a typed
     * instruction, and files them under a heading named after that item
     * (a sibling heading, not a conversion of the item) instead of "References".
     * The heading is only actually created when the resulting proposal is
     * accepted (find_or_create_heading() runs inside execute_proposal()'s
     * target_heading resolution) — nothing is created here, preserving the
     * human-in-the-loop guarantee even for the heading itself.
     *
     * @param int $page_id The page the user was viewing when they triggered
     *   this — an item can appear on multiple pages via multi-context
     *   association, so this must come from the viewing context, not be
     *   inferred from the item.
     */
    private function guard_find_references_for_item($item_id, $page_id) {
        $active = WCP_Researcher_Mode::require_active();
        if (is_wp_error($active)) {
            return $active;
        }
        $item_id = (int) $item_id;
        $item = get_post($item_id);
        if (!$item || $item->post_type !== 'post') {
            return new WP_Error('not_found', 'Item not found', array('status' => 404));
        }
        if ($item->post_parent) {
            // References become subitems of the target — a subitem searching
            // for references would nest a third level deep. Only top-level
            // items can be searched directly; use "Convert to item" first
            // if this genuinely needs its own references.
            return new WP_Error('is_subitem', 'Find references is only available on top-level items, not subitems.', array('status' => 400));
        }
        $auth = WCP_REST_Auth::require_object($item_id, 'edit_post');
        if (is_wp_error($auth)) { return $auth; }
        if (!$page_id) {
            return new WP_Error('missing_page', 'A page context is required', array('status' => 400));
        }
        return $item;
    }

    /** Set once every pre-graph phrase reference has been copied to an edge. */
    const PHRASE_REFS_MIGRATED_OPTION = 'wcp_phrase_refs_migrated_to_graph';

    /**
     * One-time migration: phrase references saved before references moved
     * to wcp-graph were stored as post meta on the reference item
     * (_wcp_rel = 'about', _wcp_rel_target = phrase anchor ID). Nothing
     * reads that meta any more, so without this those references vanish
     * from their phrase and duplicate detection stops seeing them.
     *
     * Copies each one to a reference --discusses--> anchor edge. The old
     * meta is left in place, so the migration can be re-run safely and
     * nothing is lost if it is interrupted. Runs on admin_init; if
     * wcp-graph isn't active yet it does nothing and tries again later.
     *
     * @return array|null Counts {migrated, existing, skipped}, or null when it did not run.
     */
    public static function migrate_phrase_refs_to_graph() {
        if (get_option(self::PHRASE_REFS_MIGRATED_OPTION)) {
            return null;
        }
        if (!class_exists('WCPG_Graph_Repository')) {
            return null; // retry once the add-on is active
        }

        $graph  = WCPG_Graph_Repository::instance();
        $counts = array('migrated' => 0, 'existing' => 0, 'skipped' => 0);

        $reference_ids = get_posts(array(
            'post_type'      => 'post',
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'meta_query'     => array(
                array('key' => '_wcp_rel', 'value' => 'about'),
                array('key' => '_wcp_rel_target', 'compare' => 'EXISTS'),
            ),
        ));

        foreach ($reference_ids as $reference_id) {
            $anchor_id = (int) get_post_meta($reference_id, '_wcp_rel_target', true);
            if (!$anchor_id) {
                $counts['skipped']++;
                continue;
            }

            $edge = $graph->add_edge((int) $reference_id, 'discusses', $anchor_id);
            if (!is_wp_error($edge)) {
                $counts['migrated']++;
            } elseif ($edge->get_error_code() === 'wcpg_duplicate') {
                $counts['existing']++;
            } else {
                // Typically the anchor or reference was deleted or trashed:
                // there is nothing left to link.
                $counts['skipped']++;
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    error_log(sprintf('WP Copilot: phrase reference %d -> %d not migrated: %s', $reference_id, $anchor_id, $edge->get_error_message()));
                }
            }
        }

        update_option(self::PHRASE_REFS_MIGRATED_OPTION, $counts, false);

        return $counts;
    }

    /**
     * IDs of the phrase anchors a reference item is linked to (outbound
     * 'discusses' edges). Empty when wcp-graph isn't active.
     */
    private function reference_anchor_ids($reference_id) {
        if (!class_exists('WCPG_Graph_Repository')) { return array(); }
        $edges = WCPG_Graph_Repository::instance()->edges_for_post($reference_id);
        $ids = array();
        foreach ($edges['outbound'] as $edge) {
            if (empty($edge['derived']) && ($edge['predicate_slug'] ?? '') === 'discusses' && !empty($edge['object_id'])) {
                $ids[] = (int) $edge['object_id'];
            }
        }
        return $ids;
    }

    /**
     * Find or create the phrase item for a writing-mode paragraph: a child of the
     * paragraph (contained-in), de-duplicated by its exact text. Called only from
     * the accept path, so highlighting/searching never writes anything.
     *
     * @return int Phrase item ID (0 on failure).
     */
    private function find_or_create_phrase_item($paragraph_id, $phrase, $phrase_start, $user_id) {
        $existing = get_posts(array(
            'post_type'      => 'post',
            'post_parent'    => $paragraph_id,
            'posts_per_page' => 1,
            'post_status'    => 'any',
            'fields'         => 'ids',
            'meta_query'     => array(
                array('key' => '_wcp_anchor_text', 'value' => $phrase),
            ),
        ));
        if (!empty($existing)) { return (int) $existing[0]; }

        $phrase_id = wp_insert_post(array(
            'post_type'   => 'post',
            'post_title'  => $phrase,
            'post_status' => 'publish',
            'post_author' => $user_id,
            'post_parent' => $paragraph_id,
        ));
        if (is_wp_error($phrase_id) || !$phrase_id) { return 0; }

        WCP_Post_Types::mark_creator($phrase_id, 'copilot');
        wp_set_post_terms($phrase_id, array('note'), 'item_type');
        $context_ids = wp_get_post_terms($paragraph_id, 'wcp_context', array('fields' => 'ids'));
        if (!is_wp_error($context_ids) && !empty($context_ids)) {
            wp_set_post_terms($phrase_id, $context_ids, 'wcp_context');
        }
        update_post_meta($phrase_id, '_wcp_anchor_text', $phrase);
        update_post_meta($phrase_id, '_wcp_anchor_start', max(0, (int) $phrase_start));
        return (int) $phrase_id;
    }

    /**
     * Validate a highlighted phrase against its paragraph: it must literally
     * occur in the item's text, so a client can't attach arbitrary text.
     *
     * @return string The cleaned phrase, or '' if absent/not in the paragraph.
     */
    private function clean_item_phrase($item, $phrase) {
        $phrase = trim(sanitize_text_field((string) $phrase));
        if ($phrase === '' || mb_strlen($phrase) > 300) { return ''; }
        $haystack = $item->post_title . "\n" . wp_strip_all_tags($item->post_content);
        return mb_stripos($haystack, $phrase) !== false ? $phrase : '';
    }

    /**
     * Search instruction for an item: its title/content, or — when a phrase was
     * highlighted in a writing-mode paragraph — the phrase, with the paragraph
     * as surrounding context.
     */
    private function item_reference_instruction($item, $phrase) {
        $body = $item->post_title . ($item->post_content ? "\n" . wp_strip_all_tags($item->post_content) : '');
        if ($phrase === '') { return $body; }
        return "Find references about this phrase: \"{$phrase}\"\n\nIt appears in this paragraph (context only):\n" . $body;
    }

    /**
     * Derive-only counterpart to find_references_for_item(): computes the
     * Exa query from the item's own title/content without searching, so the
     * caller can show it for review/editing first.
     */
    public function find_references_for_item_query_preview($item_id, $page_id, $phrase = '') {
        $item = $this->guard_find_references_for_item($item_id, $page_id);
        if (is_wp_error($item)) { return $item; }

        $instruction = $this->item_reference_instruction($item, $this->clean_item_phrase($item, $phrase));
        $atoms = $this->research_space_atoms($page_id);
        $query = $this->research_derive_search_query($instruction, $page_id, $atoms);
        return array('query' => $query);
    }

    /**
     * @param string|null $query_override If given (e.g. the user edited the
     *   derived query before confirming), used verbatim instead of deriving
     *   a fresh one from the item's own title/content.
     */
    public function find_references_for_item($item_id, $page_id, $conversation_id = null, $query_override = null, $phrase = '', $phrase_start = 0, $provider = 'exa') {
        $item = $this->guard_find_references_for_item($item_id, $page_id);
        if (is_wp_error($item)) { return $item; }
        $item_id = (int) $item_id;

        $provider = $this->normalise_reference_provider($provider);
        $search_client = $this->reference_search_client($provider);
        if (!$search_client->is_configured()) {
            return new WP_Error('not_configured', 'Exa API key not configured. Add one in WP Copilot → Settings.');
        }

        $phrase = $this->clean_item_phrase($item, $phrase);
        $query_override = trim((string) $query_override);
        if ($query_override !== '') {
            $query = $query_override;
        } else {
            $instruction = $this->item_reference_instruction($item, $phrase);
            $atoms = $this->research_space_atoms($page_id);
            $query = $this->research_derive_search_query($instruction, $page_id, $atoms);
        }

        $findings = $this->reference_search_new_only($provider, $query, 6, $skipped_in_library);
        if (is_wp_error($findings)) { return $findings; }

        $items = $this->research_findings_to_items($findings, $query);

        list($proposals, $batch_id) = $this->research_create_item_proposals($items, $page_id, $conversation_id, 'find_references_for_item', '', $item_id, $phrase, $phrase_start);

        WCP_AI_Logger::instance()->log_action('find_references_for_item', array(
            'model' => $provider . '-search',
            'prompt' => $item->post_title,
            'input_context' => array('page_id' => $page_id, 'item_id' => $item_id, 'source' => $this->reference_provider_label($provider), 'derived_query' => $query, 'phrase' => $phrase),
            'output' => $items,
            'context_post_id' => $page_id,
        ));

        $summary = 'Searched ' . $this->reference_provider_label($provider, true) . ' for: "' . $query . '" — found ' . count($proposals) . ' reference candidate(s) for "' . $item->post_title . '"' . $this->skipped_in_library_note($skipped_in_library) . '.';
        if ($conversation_id) {
            WCP_Conversations_Manager::instance()->add_message($conversation_id, 'user', 'Find references for: ' . $item->post_title);
            WCP_Conversations_Manager::instance()->add_message($conversation_id, 'assistant', $summary, array('batch_id' => $batch_id));
        }

        return array('outcome' => 'create_items', 'proposals' => $proposals, 'batch_id' => $batch_id, 'metadata' => array('source' => $this->reference_provider_label($provider), 'query' => $query), 'message' => $summary);
    }

    /**
     * Promote a top-level item into a real wcp_heading on the same page —
     * a genuine conversion, not a sibling: the item post is deleted, its
     * title/content carry over to the new heading, and any of its own
     * subitems (post_parent children) become real items filed under that
     * heading via wcp_context instead of post_parent nesting, since that's
     * how headings hold items. Not an AI action — a direct, user-invoked
     * structural mutation, gated on Researcher Mode for consistency with
     * the rest of this toolkit (it only becomes relevant once Suggest
     * Subtopics has produced subitems worth formalising).
     */
    public function convert_item_to_heading($item_id, $page_id) {
        $active = WCP_Researcher_Mode::require_active();
        if (is_wp_error($active)) {
            return $active;
        }
        $item_id = (int) $item_id;
        $item = get_post($item_id);
        if (!$item || $item->post_type !== 'post') {
            return new WP_Error('not_found', 'Item not found', array('status' => 404));
        }
        if ($item->post_parent) {
            return new WP_Error('is_subitem', 'Only top-level items can be converted to headings.', array('status' => 400));
        }
        $auth = WCP_REST_Auth::require_object($item_id, 'edit_post');
        if (is_wp_error($auth)) { return $auth; }
        $page_id = (int) $page_id;
        if (!$page_id) {
            return new WP_Error('missing_page', 'A page context is required', array('status' => 400));
        }

        $heading_id = wp_insert_post(array(
            'post_type'    => 'wcp_heading',
            'post_title'   => $item->post_title,
            'post_content' => $item->post_content,
            'post_status'  => 'publish',
            'post_author'  => get_current_user_id() ?: $item->post_author,
            'menu_order'   => WCP_Post_Types::next_heading_menu_order('page', $page_id),
        ));
        if (is_wp_error($heading_id)) {
            return $heading_id;
        }
        update_post_meta($heading_id, '_wcp_parent_type', 'page');
        update_post_meta($heading_id, '_wcp_parent_id', $page_id);
        // The initial auto-sync (save_post, fired inside wp_insert_post above)
        // runs before the parent meta above exists, so it doesn't know the
        // real parent yet — sync again now that it does.
        WCP_Taxonomy_Sync::instance()->sync_heading_to_taxonomy($heading_id, get_post($heading_id), true);
        $heading_term_id = $this->heading_context_term_id($heading_id);

        // Cascade: subitems of the original item become real items under
        // the new heading — un-nest and re-file via wcp_context.
        $children = get_posts(array(
            'post_type'      => 'post',
            'post_status'    => 'publish',
            'post_parent'    => $item_id,
            'posts_per_page' => -1,
        ));
        foreach ($children as $child) {
            wp_update_post(array('ID' => $child->ID, 'post_parent' => 0));
            if ($heading_term_id) {
                wp_set_post_terms($child->ID, array($heading_term_id), 'wcp_context');
            }
        }

        wp_delete_post($item_id, true);

        return array(
            'success'            => true,
            'heading_id'         => $heading_id,
            'converted_children' => count($children),
        );
    }

    /**
     * Web search: runs a live web search via Exa, then has Claude synthesise
     * the raw results into a focused answer before returning to the user.
     * Raw Exa results were tried first (a flat itemized findings list, no
     * synthesis) on the theory that an already-itemized list splits more
     * reliably via the "save as item(s)" flow's "multiple" mode — but in
     * practice Exa's raw results are often noisy/diverse (API docs, articles,
     * commentary all mixed together), so a synthesis pass wins on quality.
     * Source links are preserved via markdown citations so findings remain
     * traceable and still savable.
     * AI guardrail: read-only — answers in chat, writes nothing. Saving any
     * finding as an item is a separate, explicit user action.
     */
    public function web_search($query, $page_id = 0, $conversation_id = null) {
        $user_id = get_current_user_id();
        if (!$user_id) {
            return new WP_Error('auth_error', 'User not authenticated');
        }
        if (trim($query) === '') {
            return new WP_Error('empty_query', 'A search query is required');
        }

        $exa_client = WCP_Exa_Client::instance();
        if (!$exa_client->is_configured()) {
            return new WP_Error('not_configured', 'Exa API key not configured. Add one in WP Copilot → Settings.');
        }

        $findings = $exa_client->search($query);
        if (is_wp_error($findings)) {
            return $findings;
        }

        if (empty($findings)) {
            return array(
                'outcome' => 'chat',
                'message' => "No web results found for \"{$query}\".",
            );
        }

        $raw_listing = '';
        foreach ($findings as $finding) {
            $raw_listing .= "Title: {$finding['title']}\nURL: {$finding['url']}\n";
            if ($finding['snippet'] !== '') {
                $raw_listing .= "Excerpt: {$finding['snippet']}\n";
            }
            $raw_listing .= "\n";
        }

        $sys = "You are helping the user with a web search. Below are raw search results for their query — they "
             . "are often noisy: a mix of relevant material, tangential articles, API docs, and commentary. "
             . "Synthesise them into a clear, focused answer to the query: filter out anything irrelevant or "
             . "low-value, don't just list every result. Cite the specific sources you actually draw from as "
             . "markdown links, e.g. [source title](url) — never cite a source you didn't use. Structure the "
             . "answer with short paragraphs or bullet points so distinct findings stay identifiable (useful if "
             . "the user later saves parts of this as separate items). Do not fabricate anything not present in "
             . "the results below.";
        $usr = "Query: {$query}\n\nRaw search results:\n{$raw_listing}";

        $conversation_history = array();
        if ($conversation_id) {
            $conversations_manager = WCP_Conversations_Manager::instance();
            $messages = $conversations_manager->get_messages($conversation_id, WCP_Conversations_Manager::AI_HISTORY_LIMIT);
            foreach ($messages as $msg) {
                $conversation_history[] = array('role' => $msg['role'], 'content' => $msg['content']);
            }
        }

        $ai_client = WCP_AI_Client::instance();
        $response = $ai_client->request_with_conversation($sys, $usr, $conversation_history, 2048, 60);

        if (is_wp_error($response)) {
            return $response;
        }

        if (($response['stop_reason'] ?? null) === 'max_tokens') {
            return new WP_Error(
                'response_truncated',
                'The AI response was cut off before it finished. Try a narrower query.'
            );
        }

        $message = $response['content'];

        if ($conversation_id) {
            $conversations_manager = WCP_Conversations_Manager::instance();
            $conversations_manager->add_message($conversation_id, 'user', $query);
            $conversations_manager->add_message($conversation_id, 'assistant', $message);
        }

        $logger = WCP_AI_Logger::instance();
        $logger->log_action('web_search', array(
            'model'           => $response['model'],
            'prompt'          => $query,
            'input_context'   => array('page_id' => $page_id, 'raw_findings' => $findings),
            'output'          => $message,
            'context_post_id' => $page_id,
        ));

        return array(
            'outcome' => 'chat',
            'message' => $message,
        );
    }

    /**
     * Site-level: a readable taxonomy outline of the whole corpus (every
     * Page → Heading, walked from the wcp_context taxonomy tree).
     * AI guardrail: read-only — answers in chat, writes nothing.
     */
    public function taxonomy_outline($prompt, $conversation_id = null) {
        $user_id = get_current_user_id();
        if (!$user_id) {
            return new WP_Error('auth_error', 'User not authenticated');
        }

        $terms   = WCP_Taxonomy_Sync::get_all_contexts();
        $outline = is_wp_error($terms) ? '' : $this->format_taxonomy_outline_text($terms);
        if (empty($outline)) {
            return new WP_Error('no_structure', 'No page/heading structure found to outline');
        }

        $prompt_builder = WCP_Prompt_Builder::instance();
        $system_prompt  = $prompt_builder->build_system_prompt('taxonomy_outline', 0);
        $user_message   = trim($prompt) . "\n\nSite structure (Page → Heading):\n" . $outline;

        $conversation_history = array();
        if ($conversation_id) {
            $cm = WCP_Conversations_Manager::instance();
            foreach ($cm->get_messages($conversation_id, WCP_Conversations_Manager::AI_HISTORY_LIMIT) as $msg) {
                $conversation_history[] = array('role' => $msg['role'], 'content' => $msg['content']);
            }
        }

        $ai_client = WCP_AI_Client::instance();
        $response  = $ai_client->request_with_conversation($system_prompt, $user_message, $conversation_history, 2048, 90);
        if (is_wp_error($response)) {
            return $response;
        }

        if ($conversation_id) {
            $cm = WCP_Conversations_Manager::instance();
            $cm->add_message($conversation_id, 'user', $prompt);
            $cm->add_message($conversation_id, 'assistant', $response['content']);
        }

        WCP_AI_Logger::instance()->log_action(array(
            'action_type'     => 'taxonomy_outline',
            'user_id'         => $user_id,
            'model'           => $response['model'],
            'prompt'          => $prompt,
            'input_context'   => json_encode(array('term_count' => count($terms))),
            'output_snapshot' => $response['content'],
            'context_post_id' => 0,
            'accepted_items'  => array(),
            'dismissed_items' => array(),
        ));

        return array(
            'outcome'  => 'chat',
            'message'  => $response['content'],
            'metadata' => array('model' => $response['model'], 'tokens' => $response['usage'] ?? null),
        );
    }

    /**
     * Recursively render a wcp_context term tree (as returned by
     * WCP_Taxonomy_Sync::get_all_contexts()) into an indented text outline.
     * Mirrors build_structure_snapshot()'s "readable text from taxonomy/post
     * data" style below.
     */
    private function format_taxonomy_outline_text($terms, $parent_id = 0, $depth = 0) {
        $lines = array();
        foreach ($terms as $term) {
            if ((int) $term->parent !== (int) $parent_id) {
                continue;
            }
            $ref_type = get_term_meta($term->term_id, 'wcp_ref_type', true);
            $label    = $ref_type === 'wcp_heading' ? 'heading' : 'page';
            $lines[]  = str_repeat('  ', $depth) . "- {$term->name} ({$label})";
            $child_outline = $this->format_taxonomy_outline_text($terms, $term->term_id, $depth + 1);
            if ($child_outline !== '') {
                $lines[] = $child_outline;
            }
        }
        return implode("\n", $lines);
    }

    /**
     * Site-level: the 5 most important things to work on, weighed against
     * the global mission and recent site-wide activity.
     * AI guardrail: read-only — answers in chat, writes nothing.
     */
    public function mission_priorities($prompt, $conversation_id = null) {
        $user_id = get_current_user_id();
        if (!$user_id) {
            return new WP_Error('auth_error', 'User not authenticated');
        }

        $mission = WCP_Mission_Loader::instance()->get_global_mission();
        if (empty($mission)) {
            return new WP_Error('no_mission', 'No mission is set — add one before using this action');
        }

        $items      = WCP_Context_Builder::instance()->get_recent_items_sitewide(20);
        $items_text = '';
        foreach ($items as $it) {
            $excerpt = wp_strip_all_tags($it['content'] ?? '');
            $excerpt = $excerpt ? ' — ' . mb_substr($excerpt, 0, 200) : '';
            $items_text .= "- {$it['title']}{$excerpt}\n";
        }

        $prompt_builder = WCP_Prompt_Builder::instance();
        $system_prompt  = $prompt_builder->build_system_prompt('mission_priorities', 0);
        $user_message   = trim($prompt) . "\n\nMission:\n{$mission}"
            . "\n\nRecently created items:\n" . ($items_text ?: '(none)');

        $conversation_history = array();
        if ($conversation_id) {
            $cm = WCP_Conversations_Manager::instance();
            foreach ($cm->get_messages($conversation_id, WCP_Conversations_Manager::AI_HISTORY_LIMIT) as $msg) {
                $conversation_history[] = array('role' => $msg['role'], 'content' => $msg['content']);
            }
        }

        $ai_client = WCP_AI_Client::instance();
        $response  = $ai_client->request_with_conversation($system_prompt, $user_message, $conversation_history, 2048, 90);
        if (is_wp_error($response)) {
            return $response;
        }

        if ($conversation_id) {
            $cm = WCP_Conversations_Manager::instance();
            $cm->add_message($conversation_id, 'user', $prompt);
            $cm->add_message($conversation_id, 'assistant', $response['content']);
        }

        WCP_AI_Logger::instance()->log_action(array(
            'action_type'     => 'mission_priorities',
            'user_id'         => $user_id,
            'model'           => $response['model'],
            'prompt'          => $prompt,
            'input_context'   => json_encode(array('item_count' => count($items))),
            'output_snapshot' => $response['content'],
            'context_post_id' => 0,
            'accepted_items'  => array(),
            'dismissed_items' => array(),
        ));

        return array(
            'outcome'  => 'chat',
            'message'  => $response['content'],
            'metadata' => array('model' => $response['model'], 'tokens' => $response['usage'] ?? null),
        );
    }

    /**
     * Site-level: a chat-delivered weekly activity summary. Reuses the same
     * query + prompt approach as WCP_Rest_API::generate_activity_summary()
     * (which powers the dashboard's "This week" card) but returns a chat
     * reply saved to the conversation, rather than that endpoint's bespoke
     * {summary, post_count, generated_at} shape / 6-hour transient cache.
     * AI guardrail: read-only — answers in chat, writes nothing.
     */
    public function weekly_summary($prompt, $conversation_id = null) {
        $user_id = get_current_user_id();
        if (!$user_id) {
            return new WP_Error('auth_error', 'User not authenticated');
        }

        $posts = get_posts(array(
            'post_type'      => 'post',
            'post_status'    => 'publish',
            'posts_per_page' => 50,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'date_query'     => array(array('after' => '7 days ago', 'inclusive' => true)),
        ));

        if (empty($posts)) {
            $message = 'No items were created in the last 7 days.';
            if ($conversation_id) {
                $cm = WCP_Conversations_Manager::instance();
                $cm->add_message($conversation_id, 'user', $prompt);
                $cm->add_message($conversation_id, 'assistant', $message);
            }
            return array('outcome' => 'chat', 'message' => $message, 'metadata' => array());
        }

        $items_text = '';
        foreach ($posts as $p) {
            $excerpt  = wp_strip_all_tags($p->post_content);
            $excerpt  = $excerpt ? ' — ' . mb_substr($excerpt, 0, 200) : '';
            $contexts = wp_get_post_terms($p->ID, 'wcp_context', array('fields' => 'names'));
            $ctx      = !empty($contexts) && !is_wp_error($contexts) ? ' [' . implode(', ', $contexts) . ']' : '';
            $items_text .= "- {$p->post_title}{$ctx}{$excerpt}\n";
        }

        $mission      = WCP_Mission_Loader::instance()->get_global_mission();
        $mission_line = $mission ? "\n\nMission:\n{$mission}" : '';

        $count = count($posts);
        $prompt_builder = WCP_Prompt_Builder::instance();
        $system_prompt  = $prompt_builder->build_system_prompt('weekly_summary', 0);
        $user_message   = trim($prompt) . "\n\nItems created in the last 7 days ({$count} total):\n\n{$items_text}{$mission_line}";

        $conversation_history = array();
        if ($conversation_id) {
            $cm = WCP_Conversations_Manager::instance();
            foreach ($cm->get_messages($conversation_id, WCP_Conversations_Manager::AI_HISTORY_LIMIT) as $msg) {
                $conversation_history[] = array('role' => $msg['role'], 'content' => $msg['content']);
            }
        }

        $ai_client = WCP_AI_Client::instance();
        $response  = $ai_client->request_with_conversation($system_prompt, $user_message, $conversation_history, 1024, 90);
        if (is_wp_error($response)) {
            return $response;
        }

        if ($conversation_id) {
            $cm = WCP_Conversations_Manager::instance();
            $cm->add_message($conversation_id, 'user', $prompt);
            $cm->add_message($conversation_id, 'assistant', $response['content']);
        }

        WCP_AI_Logger::instance()->log_action(array(
            'action_type'     => 'weekly_summary',
            'user_id'         => $user_id,
            'model'           => $response['model'],
            'prompt'          => $prompt,
            'input_context'   => json_encode(array('post_count' => $count)),
            'output_snapshot' => $response['content'],
            'context_post_id' => 0,
            'accepted_items'  => array(),
            'dismissed_items' => array(),
        ));

        return array(
            'outcome'  => 'chat',
            'message'  => $response['content'],
            'metadata' => array('model' => $response['model'], 'tokens' => $response['usage'] ?? null),
        );
    }

    /**
     * Expand/modify draft content for editor sidebar
     *
     * @param string $prompt User's instruction for how to modify the draft
     * @param string $draft_content Current draft content from editor
     * @param int $post_id Post ID being edited
     * @param string $context_mode Context mode: 'page', 'corpus', or 'select'
     * @param array $selected_pages Array of page IDs (for 'select' mode)
     * @return array|WP_Error Response with expanded content
     */
    public function expand_draft($prompt, $draft_content, $post_id, $context_mode = 'page', $selected_pages = array()) {
        // Get current user
        $user_id = get_current_user_id();
        if (!$user_id) {
            return new WP_Error('auth_error', 'User not authenticated');
        }

        // Validate draft content
        if (empty($draft_content)) {
            return new WP_Error('empty_draft', 'Draft content is empty. Please add some content first.');
        }

        $draft_length = strlen($draft_content);
        if ($draft_length > 20000) {
            return new WP_Error('draft_too_large', 'Draft content is too large (' . number_format($draft_length) . ' chars). Maximum is 15,000 characters. Please reduce content size or work in sections.');
        }

        // Get the post to determine page context
        $post = get_post($post_id);
        $page_id = null;

        if ($post) {
            if ($post->post_type === 'page') {
                $page_id = $post_id;
            } else {
                // For posts, try to get the page context from taxonomy
                $terms = wp_get_post_terms($post_id, 'wcp_context');
                if (!empty($terms) && !is_wp_error($terms)) {
                    // Get the page ID from term meta
                    $ref_id = get_term_meta($terms[0]->term_id, 'wcp_ref_id', true);
                    if ($ref_id) {
                        $page_id = intval($ref_id);
                    }
                }
            }
        }

        // Build context based on mode with character limits
        $context_builder = WCP_Context_Builder::instance();
        $context_data = $context_builder->build_context_by_mode($page_id, $context_mode, array(
            'selected_pages' => $selected_pages,
            'query' => $prompt,
            'include_items' => true,
            'item_limit' => 10,
            'limits' => array(
                'max_chars_per_item' => 100000,
                'max_chars_page_summary' => 100000
            )
        ));

        // Build system prompt (4 layers)
        $prompt_builder = WCP_Prompt_Builder::instance();
        $system_prompt = $prompt_builder->build_system_prompt('expand_draft', $page_id);

        // Build user message with draft content
        $user_message = "User Instruction:\n{$prompt}\n\n";
        $user_message .= "Current Draft:\n{$draft_content}\n\n";

        // Add context with character limits applied
        $formatted_context = $context_builder->format_for_prompt($context_data, array(
            'max_chars_per_item' => 100000,
            'max_chars_page_summary' => 100000
        ));
        if (!empty($formatted_context)) {
            $user_message .= $formatted_context;
        }

        // Call AI with longer timeout for expand operations
        try {
            $ai_client = WCP_AI_Client::instance();
            $response = $ai_client->request_with_conversation(
                $system_prompt,
                $user_message,
                array(), // No conversation history for expand
                4096,    // max_tokens for response
                60       // 60-second timeout for expand operations
            );

            if (is_wp_error($response)) {
                // Log specific error
                error_log('WCP Expand Draft Error: ' . $response->get_error_message());

                // Return user-friendly error
                if (strpos($response->get_error_message(), 'timeout') !== false) {
                    return new WP_Error('timeout', 'AI request timed out. Try reducing the content size or try again.');
                } elseif (strpos($response->get_error_message(), 'token') !== false) {
                    return new WP_Error('token_limit', 'Content is too large for AI processing. Please reduce content size and try again.');
                } else {
                    return $response; // Return original error
                }
            }
        } catch (Exception $e) {
            error_log('WCP Expand Draft Exception: ' . $e->getMessage());
            return new WP_Error('api_error', 'AI API error: ' . $e->getMessage());
        }

        // Log AI action
        $logger = WCP_AI_Logger::instance();
        $logger->log_action(array(
            'action_type' => 'expand_draft',
            'user_id' => $user_id,
            'model' => $response['model'],
            'prompt' => $prompt,
            'input_context' => json_encode(array(
                'draft_length' => strlen($draft_content),
                'context_mode' => $context_mode,
                'post_id' => $post_id
            )),
            'output_snapshot' => $response['content'],
            'context_post_id' => $post_id,
            'accepted_items' => array(),
            'dismissed_items' => array()
        ));

        return array(
            'outcome' => 'content',
            'content' => $response['content'],
            'metadata' => array(
                'model' => $response['model'],
                'tokens' => $response['usage'] ?? null
            )
        );
    }

    /**
     * Generate items with context mode support
     *
     * @param string $prompt User's request for item generation
     * @param int $page_id Current page ID for context
     * @param string $context_mode Context mode: 'page', 'corpus', or 'select'
     * @param array $selected_pages Array of page IDs (for 'select' mode)
     * @param string $conversation_id Conversation ID
     * @param int $item_count Optional number of items to generate (0 = let AI decide)
     * @return array|WP_Error Response with proposals requiring approval
     */
    public function generate_items($prompt, $page_id, $context_mode = 'page', $selected_pages = array(), $conversation_id = null, $item_count = 0) {
        set_time_limit(120);

        // Get current user
        $user_id = get_current_user_id();
        if (!$user_id) {
            return new WP_Error('auth_error', 'User not authenticated');
        }

        // Build context based on mode with character limits
        // Page summary limit is raised so the full page content (e.g. a list of items to process) is visible to the AI
        $context_builder = WCP_Context_Builder::instance();
        $context_data = $context_builder->build_context_by_mode($page_id, $context_mode, array(
            'selected_pages' => $selected_pages,
            'query' => $prompt,
            'include_items' => true,
            'item_limit' => 200,
            'limits' => array(
                'max_chars_per_item' => 100000,
                'max_chars_page_summary' => 100000
            )
        ));

        // Build system prompt (4 layers) - use generate-multiple
        $prompt_builder = WCP_Prompt_Builder::instance();
        $system_prompt = $prompt_builder->build_system_prompt('generate-multiple', $page_id, $item_count);

        // Build user message with context
        $user_message = $prompt_builder->build_user_message($prompt, $context_data);

        // Heading routing: tell the AI which headings exist on this page so
        // items can be placed under one when the user asks. Only headings in
        // this map are honoured on the way back (the AI never invents targets).
        $heading_map = array();
        if ($page_id && get_post_type($page_id) === 'page') {
            $page_headings = get_posts(array('post_type' => 'wcp_heading', 'post_status' => 'publish', 'posts_per_page' => -1,
                'orderby' => 'menu_order', 'order' => 'ASC',
                'meta_query' => array(array('key' => '_wcp_parent_type', 'value' => 'page'), array('key' => '_wcp_parent_id', 'value' => $page_id))));
            foreach ($page_headings as $h) {
                $tid = $this->heading_context_term_id($h->ID);
                if ($tid) {
                    $heading_map[strtolower(trim($h->post_title))] = array('term_id' => (int) $tid, 'title' => $h->post_title);
                }
            }
        }
        if (!empty($heading_map)) {
            $titles = array_map(function ($h) { return '"' . $h['title'] . '"'; }, array_values($heading_map));
            $user_message .= "\n\nHEADINGS ON THIS PAGE: " . implode(', ', $titles) . ".\n"
                . "If the user asks for items under a particular heading, add a \"heading\" field to each of those items "
                . "containing that heading's exact title from the list above. Omit \"heading\" if no heading was requested.";
        }

        // Get conversation history if provided
        $conversation_history = array();
        if ($conversation_id) {
            $conversations_manager = WCP_Conversations_Manager::instance();
            $messages = $conversations_manager->get_messages($conversation_id, WCP_Conversations_Manager::AI_HISTORY_LIMIT);

            foreach ($messages as $msg) {
                $conversation_history[] = array(
                    'role' => $msg['role'],
                    'content' => $msg['content']
                );
            }
        }

        // Call AI with extended timeout — generating multiple items can take >30s
        $ai_client = WCP_AI_Client::instance();
        $response = $ai_client->request_with_conversation(
            $system_prompt,
            $user_message,
            $conversation_history,
            4096,
            90
        );

        if (is_wp_error($response)) {
            return $response;
        }

        // Save user message to conversation
        if ($conversation_id) {
            $conversations_manager = WCP_Conversations_Manager::instance();
            $conversations_manager->add_message($conversation_id, 'user', $prompt);
        }

        // Parse JSON from response (expecting array of items)
        $parsed_items = $this->parse_json_response($response['content']);

        if (is_wp_error($parsed_items)) {
            // Save error to conversation
            if ($conversation_id) {
                $error_msg = 'Failed to parse AI response: ' . $parsed_items->get_error_message();
                $conversations_manager->add_message($conversation_id, 'system', $error_msg);
            }
            return $parsed_items;
        }

        // Normalize to array (in case AI returned single item)
        if (isset($parsed_items['title'])) {
            $parsed_items = array($parsed_items);
        }

        // Validate we have items
        if (empty($parsed_items) || !is_array($parsed_items)) {
            $error = new WP_Error('invalid_response', 'AI did not return any items');
            if ($conversation_id) {
                $conversations_manager->add_message($conversation_id, 'system', $error->get_error_message());
            }
            return $error;
        }

        // Create proposals for each item
        $proposals = array();
        $batch_id = wp_generate_uuid4(); // Group proposals together

        foreach ($parsed_items as $index => $item) {
            // Validate item structure
            if (!isset($item['title']) || !isset($item['content'])) {
                continue; // Skip invalid items
            }

            $proposal_id = wp_generate_uuid4();
            $proposal = array(
                'proposal_id' => $proposal_id,
                'batch_id' => $batch_id,
                'index' => $index,
                'action_type' => 'generate-multiple',
                'item' => $item,
                'conversation_id' => $conversation_id,
                'page_id' => $page_id,
                'created_at' => current_time('mysql')
            );

            // Resolve the requested heading against this page's real headings.
            $wanted = isset($item['heading']) ? strtolower(trim((string) $item['heading'])) : '';
            if ($wanted !== '' && isset($heading_map[$wanted])) {
                $proposal['target_term_id'] = $heading_map[$wanted]['term_id'];
                $proposal['target_heading_title'] = $heading_map[$wanted]['title'];
            }

            // Store proposal in transient (expires in 1 hour)
            set_transient('wcp_proposal_' . $proposal_id, $proposal, HOUR_IN_SECONDS);

            $proposals[] = $proposal;
        }

        // Store batch info
        set_transient('wcp_batch_' . $batch_id, array(
            'proposal_ids' => array_column($proposals, 'proposal_id'),
            'page_id' => $page_id,
            'conversation_id' => $conversation_id
        ), HOUR_IN_SECONDS);

        // Save assistant response to conversation
        if ($conversation_id) {
            $item_count_msg = count($proposals);
            $conversations_manager->add_message(
                $conversation_id,
                'assistant',
                "Generated {$item_count_msg} item(s) for your review",
                array('batch_id' => $batch_id)
            );
        }

        // Log AI action
        $logger = WCP_AI_Logger::instance();
        $action_id = $logger->log_action(array(
            'action_type' => 'generate_items',
            'user_id' => $user_id,
            'model' => $response['model'],
            'prompt' => $prompt,
            'input_context' => json_encode(array('context_mode' => $context_mode, 'page_id' => $page_id, 'item_count' => $item_count)),
            'output_snapshot' => json_encode($parsed_items),
            'context_post_id' => $page_id,
            'accepted_items' => array(),
            'dismissed_items' => array()
        ));

        return array(
            'outcome' => 'create_items',
            'proposals' => $proposals,
            'batch_id' => $batch_id,
            'action_id' => $action_id,
            'metadata' => array(
                'model' => $response['model'],
                'tokens' => $response['usage'] ?? null
            )
        );
    }

    /**
     * Generate heading proposals for a page.
     * AI guardrail: headings are proposals only — never written directly.
     */
    public function generate_headings($prompt, $page_id, $context_mode = 'page', $selected_pages = array(), $conversation_id = null, $item_count = 0) {
        $user_id = get_current_user_id();
        if (!$user_id) {
            return new WP_Error('auth_error', 'User not authenticated');
        }

        $context_builder = WCP_Context_Builder::instance();
        $context_data = $context_builder->build_context_by_mode($page_id, $context_mode, array(
            'selected_pages' => $selected_pages,
            'query' => $prompt,
            'include_items' => true,
            'item_limit' => 200,
            'limits' => array(
                'max_chars_per_item' => 100000,
                'max_chars_page_summary' => 100000
            )
        ));

        $prompt_builder = WCP_Prompt_Builder::instance();
        $system_prompt = $prompt_builder->build_system_prompt('generate-headings', $page_id, $item_count);
        $user_message = $prompt_builder->build_user_message($prompt, $context_data);

        $conversation_history = array();
        if ($conversation_id) {
            $conversations_manager = WCP_Conversations_Manager::instance();
            $messages = $conversations_manager->get_messages($conversation_id, WCP_Conversations_Manager::AI_HISTORY_LIMIT);
            foreach ($messages as $msg) {
                $conversation_history[] = array('role' => $msg['role'], 'content' => $msg['content']);
            }
        }

        $ai_client = WCP_AI_Client::instance();
        $response = $ai_client->request_with_conversation($system_prompt, $user_message, $conversation_history, 2048, 90);

        if (is_wp_error($response)) {
            return $response;
        }

        if ($conversation_id) {
            $conversations_manager = WCP_Conversations_Manager::instance();
            $conversations_manager->add_message($conversation_id, 'user', $prompt);
        }

        $parsed = $this->parse_json_response($response['content']);
        if (is_wp_error($parsed)) {
            return $parsed;
        }

        // Normalise single object to array
        if (isset($parsed['title'])) {
            $parsed = array($parsed);
        }

        if (empty($parsed) || !is_array($parsed)) {
            return new WP_Error('invalid_response', 'AI did not return any headings');
        }

        $proposals = array();
        $batch_id = wp_generate_uuid4();

        foreach ($parsed as $index => $heading) {
            if (empty($heading['title'])) {
                continue;
            }

            $proposal_id = wp_generate_uuid4();
            $proposal = array(
                'proposal_id' => $proposal_id,
                'batch_id'    => $batch_id,
                'index'       => $index,
                'action_type' => 'generate_headings',
                'item'        => array('title' => sanitize_text_field($heading['title'])),
                'conversation_id' => $conversation_id,
                'page_id'     => $page_id,
                'created_at'  => current_time('mysql'),
            );

            set_transient('wcp_proposal_' . $proposal_id, $proposal, HOUR_IN_SECONDS);
            $proposals[] = $proposal;
        }

        set_transient('wcp_batch_' . $batch_id, array(
            'proposal_ids'    => array_column($proposals, 'proposal_id'),
            'page_id'         => $page_id,
            'conversation_id' => $conversation_id,
        ), HOUR_IN_SECONDS);

        if ($conversation_id) {
            $conversations_manager = WCP_Conversations_Manager::instance();
            $count = count($proposals);
            $conversations_manager->add_message($conversation_id, 'assistant',
                "Generated {$count} heading(s) for your review",
                array('batch_id' => $batch_id)
            );
        }

        $logger = WCP_AI_Logger::instance();
        $logger->log_action(array(
            'action_type'    => 'generate_headings',
            'user_id'        => $user_id,
            'model'          => $response['model'],
            'prompt'         => $prompt,
            'input_context'  => json_encode(array('context_mode' => $context_mode, 'page_id' => $page_id)),
            'output_snapshot' => json_encode($parsed),
            'context_post_id' => $page_id,
            'accepted_items' => array(),
            'dismissed_items' => array(),
        ));

        return array(
            'outcome'   => 'create_items',
            'proposals' => $proposals,
            'batch_id'  => $batch_id,
            'metadata'  => array('model' => $response['model'], 'tokens' => $response['usage'] ?? null),
        );
    }

    /**
     * Propose edits to the title/description of one or more existing items.
     * The model is shown candidate items with their IDs (context prompts
     * elsewhere don't expose IDs, so this builds its own listing) and must
     * reference one of those IDs for each edit — anything else is discarded
     * rather than guessed at.
     * AI guardrail: proposals only; execute_proposal() applies the edit only
     * once the user accepts it.
     */
    public function edit_items($prompt, $page_id, $context_mode = 'page', $selected_pages = array(), $conversation_id = null) {
        $user_id = get_current_user_id();
        if (!$user_id) {
            return new WP_Error('auth_error', 'User not authenticated');
        }

        $context_builder = WCP_Context_Builder::instance();
        $context_data = $context_builder->build_context_by_mode($page_id, $context_mode, array(
            'selected_pages' => $selected_pages,
            'query' => $prompt,
            'include_items' => true,
            'item_limit' => 200,
        ));

        $candidate_items = $context_data['items'] ?? array();
        if (empty($candidate_items)) {
            return new WP_Error('no_items', 'No items found in this context to edit');
        }

        $by_id = array();
        $items_listing = '';
        foreach ($candidate_items as $it) {
            $by_id[(int) $it['id']] = $it;
            $content = wp_strip_all_tags($it['content'] ?? '');
            if (strlen($content) > 500) {
                $content = substr($content, 0, 500) . '…';
            }
            $items_listing .= "ID {$it['id']}: \"{$it['title']}\" — " . ($content !== '' ? $content : '(no description)') . "\n";
        }

        // Headings on this page — lets the AI propose moving items under one.
        $heading_titles = array();
        if ($page_id) {
            $heading_posts = get_posts(array(
                'post_type' => 'wcp_heading', 'post_status' => 'publish', 'posts_per_page' => -1,
                'orderby' => 'menu_order', 'order' => 'ASC',
                'meta_query' => array(
                    array('key' => '_wcp_parent_type', 'value' => 'page'),
                    array('key' => '_wcp_parent_id', 'value' => (int) $page_id),
                ),
            ));
            foreach ($heading_posts as $hp) {
                $heading_titles[] = $hp->post_title;
            }
        }

        $sys = "You are helping the user edit the title and/or description of one or more existing items, "
             . "and/or move them under a different heading. "
             . "Below is a list of candidate items, each with its ID, current title, and current description. "
             . "Decide which item(s) the user's instruction refers to and propose a new title and description for "
             . "each. Only include items the instruction clearly refers to — do not touch items it doesn't mention. "
             . "Return ONLY a JSON array: [{\"id\": <item id, must match one from the list>, \"title\": \"...\", "
             . "\"content\": \"...\"}, ...]. Use the item's existing title/description for whichever of the two "
             . "the instruction doesn't ask you to change. Content may be an empty string if the item should end up "
             . "with no description. Content may use Markdown (bullet lists with -, **bold**, headings with #) "
             . "where it improves clarity — it will be rendered, not shown as raw text.";
        if (!empty($heading_titles)) {
            // Moving is an optional extra key; title/content stay unchanged for a pure move.
            $sys .= " If the user asks to move item(s) under a heading, add \"move_to_heading\": \"<exact heading title "
                  . "from the Page headings list>\" to that item's object (keeping its existing title and content). "
                  . "Omit move_to_heading for items that aren't being moved.";
        }
        $usr = "User instruction: {$prompt}\n\n"
             . (!empty($heading_titles) ? "Page headings:\n- " . implode("\n- ", $heading_titles) . "\n\n" : '')
             . "Candidate items:\n{$items_listing}";

        $conversation_history = array();
        if ($conversation_id) {
            $conversations_manager = WCP_Conversations_Manager::instance();
            $messages = $conversations_manager->get_messages($conversation_id, WCP_Conversations_Manager::AI_HISTORY_LIMIT);
            foreach ($messages as $msg) {
                $conversation_history[] = array('role' => $msg['role'], 'content' => $msg['content']);
            }
        }

        $ai_client = WCP_AI_Client::instance();
        $response = $ai_client->request_with_conversation($sys, $usr, $conversation_history, 8192, 120);

        if (is_wp_error($response)) {
            return $response;
        }

        if ($conversation_id) {
            $conversations_manager = WCP_Conversations_Manager::instance();
            $conversations_manager->add_message($conversation_id, 'user', $prompt);
        }

        if (($response['stop_reason'] ?? null) === 'max_tokens') {
            return new WP_Error(
                'response_truncated',
                'The AI response was cut off before it finished (too many items to edit at once). Try narrowing the request to fewer items — e.g. by page section or item type.'
            );
        }

        $parsed = $this->parse_json_response($response['content']);
        if (is_wp_error($parsed)) {
            return $parsed;
        }
        if (isset($parsed['id'])) {
            $parsed = array($parsed);
        }
        if (empty($parsed) || !is_array($parsed)) {
            return new WP_Error('invalid_response', 'AI did not propose any edits');
        }

        $proposals = array();
        $batch_id  = wp_generate_uuid4();

        foreach ($parsed as $index => $edit) {
            $item_id = isset($edit['id']) ? (int) $edit['id'] : 0;
            if (!$item_id || !isset($by_id[$item_id])) {
                continue; // AI referenced something outside the candidate set — skip, don't guess
            }
            $original = $by_id[$item_id];

            // Optional move: resolve the heading by title among THIS page's headings only
            // (don't guess — an unknown title means no move is proposed).
            $move_to = null;
            if (!empty($edit['move_to_heading']) && $page_id) {
                $target_heading_id = $this->find_child_heading_by_title($page_id, (string) $edit['move_to_heading']);
                $target_term_id    = $target_heading_id ? $this->heading_context_term_id($target_heading_id) : 0;
                if ($target_term_id) {
                    $move_to = array(
                        'heading_id' => $target_heading_id,
                        'term_id'    => $target_term_id,
                        'title'      => get_the_title($target_heading_id),
                    );
                }
            }

            $proposal_id = wp_generate_uuid4();
            $proposal = array(
                'proposal_id'     => $proposal_id,
                'batch_id'        => $batch_id,
                'index'           => $index,
                'move_to'         => $move_to,
                'action_type'     => 'edit_item',
                'item_id'         => $item_id,
                'original'        => array('title' => $original['title'], 'content' => $original['content']),
                'item'            => array(
                    'title'   => isset($edit['title']) ? $edit['title'] : $original['title'],
                    'content' => isset($edit['content']) ? $edit['content'] : $original['content'],
                ),
                'conversation_id' => $conversation_id,
                'page_id'         => $page_id,
                'created_at'      => current_time('mysql'),
            );

            set_transient('wcp_proposal_' . $proposal_id, $proposal, HOUR_IN_SECONDS);
            $proposals[] = $proposal;
        }

        if (empty($proposals)) {
            return new WP_Error('no_matching_items', 'Could not match the AI’s response to any item in this context');
        }

        set_transient('wcp_batch_' . $batch_id, array(
            'proposal_ids'    => array_column($proposals, 'proposal_id'),
            'page_id'         => $page_id,
            'conversation_id' => $conversation_id,
        ), HOUR_IN_SECONDS);

        if ($conversation_id) {
            $conversations_manager = WCP_Conversations_Manager::instance();
            $count = count($proposals);
            $conversations_manager->add_message($conversation_id, 'assistant',
                "Proposed edits to {$count} item(s) for your review",
                array('batch_id' => $batch_id)
            );
        }

        $logger = WCP_AI_Logger::instance();
        $logger->log_action(array(
            'action_type'     => 'edit_items',
            'user_id'         => $user_id,
            'model'           => $response['model'],
            'prompt'          => $prompt,
            'input_context'   => json_encode(array('context_mode' => $context_mode, 'page_id' => $page_id)),
            'output_snapshot' => json_encode($parsed),
            'context_post_id' => $page_id,
            'accepted_items'  => array(),
            'dismissed_items' => array(),
        ));

        return array(
            'outcome'   => 'edit_items',
            'proposals' => $proposals,
            'batch_id'  => $batch_id,
            'metadata'  => array('model' => $response['model'], 'tokens' => $response['usage'] ?? null),
        );
    }

    /**
     * Brainstorm Mode A: given a specific set of existing item IDs (selected
     * by the user), propose a rewrite for each (optional — the model may
     * decide an item needs no change) and/or new sub-items typed task/note/
     * spec, to be created as real post_parent children of that item.
     * AI guardrail: everything is a proposal — nothing is written here.
     */
    /**
     * Iterate: apply a transformation instruction to every item in scope —
     * an explicit selection if $item_ids is given, otherwise every item
     * visible in the page/context scope. Unlike edit_items() (which lets the
     * AI decide which items its instruction "refers to"), every item in
     * scope is guaranteed a rewrite proposal here — the instruction is
     * assumed to apply to all of them, whatever it says (any format,
     * structure, or example the user specifies at request time — nothing
     * about the transformation is hardcoded). Reuses the existing edit_item
     * proposal shape.
     * AI guardrail: everything is a proposal — nothing is written here.
     */
    public function iterate_items($item_ids, $prompt, $page_id = 0, $context_mode = 'page', $selected_pages = array(), $conversation_id = null, $heading_id = 0) {
        $user_id = get_current_user_id();
        if (!$user_id) {
            return new WP_Error('auth_error', 'User not authenticated');
        }
        if (trim($prompt) === '') {
            return new WP_Error('missing_prompt', 'An instruction is required — describe how each item should be rewritten');
        }

        $item_ids = array_filter(array_map('intval', (array) $item_ids));

        $by_id = array();
        $items_listing = '';

        if (!empty($item_ids)) {
            foreach ($item_ids as $id) {
                $post = get_post($id);
                if (!$post || $post->post_type !== 'post') {
                    continue;
                }
                $by_id[$id] = array('title' => $post->post_title, 'content' => $post->post_content);
            }
        } else {
            // No explicit selection — every item currently in scope.
            $context_builder = WCP_Context_Builder::instance();
            $context_data = $context_builder->build_context_by_mode($page_id, $context_mode, array(
                'selected_pages' => $selected_pages,
                'query'          => $prompt,
                'include_items'  => true,
                'item_limit'     => 200,
                'heading_id'     => $heading_id,
            ));
            foreach ($context_data['items'] ?? array() as $it) {
                $by_id[(int) $it['id']] = array('title' => $it['title'], 'content' => $it['content'] ?? '');
            }
        }

        if (empty($by_id)) {
            return new WP_Error('no_items', 'No items found to iterate over');
        }

        foreach ($by_id as $id => $it) {
            $content = wp_strip_all_tags($it['content']);
            if (strlen($content) > 500) {
                $content = substr($content, 0, 500) . '…';
            }
            $items_listing .= "ID {$id}: \"{$it['title']}\" — " . ($content !== '' ? $content : '(no description)') . "\n";
        }

        $sys = "You are applying an instruction to EVERY item in the list below — every single item listed must "
             . "appear in your response with a rewritten title/description, none may be skipped, even if the "
             . "instruction only requires a small change for a particular item. Return ONLY a JSON array: "
             . "[{\"id\": <item id, must match one from the list>, \"title\": \"...\", \"content\": \"...\"}, ...]. "
             . "Content may use Markdown (bullet lists with -, **bold**, headings with #) where it improves clarity.";
        $usr = "Instruction: {$prompt}\n\nItems:\n{$items_listing}";

        $conversation_history = array();
        if ($conversation_id) {
            $conversations_manager = WCP_Conversations_Manager::instance();
            $messages = $conversations_manager->get_messages($conversation_id, WCP_Conversations_Manager::AI_HISTORY_LIMIT);
            foreach ($messages as $msg) {
                $conversation_history[] = array('role' => $msg['role'], 'content' => $msg['content']);
            }
        }

        $ai_client = WCP_AI_Client::instance();
        $response = $ai_client->request_with_conversation($sys, $usr, $conversation_history, 8192, 120);

        if (is_wp_error($response)) {
            return $response;
        }

        if ($conversation_id) {
            $conversations_manager = WCP_Conversations_Manager::instance();
            $conversations_manager->add_message($conversation_id, 'user', '[Iterate items] ' . $prompt);
        }

        if (($response['stop_reason'] ?? null) === 'max_tokens') {
            return new WP_Error(
                'response_truncated',
                'The AI response was cut off before it finished (too many items in scope). Try again with a smaller selection.'
            );
        }

        $parsed = $this->parse_json_response($response['content']);
        if (is_wp_error($parsed)) {
            return $parsed;
        }
        $entries = is_array($parsed) ? $parsed : array();
        if (empty($entries)) {
            return new WP_Error('invalid_response', 'AI did not propose any changes');
        }

        $proposals = array();
        $batch_id  = wp_generate_uuid4();

        foreach ($entries as $index => $entry) {
            $item_id = isset($entry['id']) ? (int) $entry['id'] : 0;
            if (!$item_id || !isset($by_id[$item_id])) {
                continue; // AI referenced something outside scope — skip, don't guess
            }
            $original = $by_id[$item_id];

            $proposal_id = wp_generate_uuid4();
            $proposal = array(
                'proposal_id'     => $proposal_id,
                'batch_id'        => $batch_id,
                'index'           => $index,
                'action_type'     => 'edit_item',
                'item_id'         => $item_id,
                'original'        => $original,
                'item'            => array(
                    'title'   => isset($entry['title']) ? $entry['title'] : $original['title'],
                    'content' => isset($entry['content']) ? $entry['content'] : $original['content'],
                ),
                'conversation_id' => $conversation_id,
                'page_id'         => $page_id,
                'created_at'      => current_time('mysql'),
            );
            set_transient('wcp_proposal_' . $proposal_id, $proposal, HOUR_IN_SECONDS);
            $proposals[] = $proposal;
        }

        if (empty($proposals)) {
            return new WP_Error('no_matching_items', 'Could not match the AI’s response to any item in scope');
        }

        set_transient('wcp_batch_' . $batch_id, array(
            'proposal_ids'    => array_column($proposals, 'proposal_id'),
            'page_id'         => $page_id,
            'conversation_id' => $conversation_id,
        ), HOUR_IN_SECONDS);

        $logger = WCP_AI_Logger::instance();
        $logger->log_action(array(
            'action_type'     => 'iterate_items',
            'user_id'         => $user_id,
            'model'           => $response['model'],
            'prompt'          => $prompt,
            'input_context'   => json_encode(array('item_ids' => $item_ids, 'page_id' => $page_id, 'heading_id' => $heading_id)),
            'output_snapshot' => json_encode($entries),
            'context_post_id' => $page_id,
            'accepted_items'  => array(),
            'dismissed_items' => array(),
        ));

        return array(
            'outcome'   => 'iterate_items',
            'proposals' => $proposals,
            'batch_id'  => $batch_id,
            'metadata'  => array('model' => $response['model'], 'tokens' => $response['usage'] ?? null),
        );
    }

    /**
     * Spot gaps: reviews the existing items in scope against the page
     * mission and proposes ONLY new items filling genuine gaps — never
     * touches/rewrites existing items. Reuses the existing plain-new-item
     * proposal shape (same as generate_items()).
     * AI guardrail: everything is a proposal — nothing is written here.
     */
    public function spot_gaps($page_id, $prompt = '', $context_mode = 'page', $selected_pages = array(), $conversation_id = null, $heading_id = 0) {
        $user_id = get_current_user_id();
        if (!$user_id) {
            return new WP_Error('auth_error', 'User not authenticated');
        }

        $context_builder = WCP_Context_Builder::instance();
        $context_data = $context_builder->build_context_by_mode($page_id, $context_mode, array(
            'selected_pages' => $selected_pages,
            'query'          => $prompt,
            'include_items'  => true,
            'item_limit'     => 200,
            'heading_id'     => $heading_id,
        ));

        $items_listing = '';
        foreach ($context_data['items'] ?? array() as $it) {
            $content = wp_strip_all_tags($it['content'] ?? '');
            if (strlen($content) > 500) {
                $content = substr($content, 0, 500) . '…';
            }
            $items_listing .= "ID {$it['id']}: \"{$it['title']}\" — " . ($content !== '' ? $content : '(no description)') . "\n";
        }

        $heading_title = '';
        if ($heading_id) {
            $heading_post = get_post($heading_id);
            if ($heading_post && $heading_post->post_type === 'wcp_heading') {
                $heading_title = $heading_post->post_title;
            }
        }

        $mission_context = WCP_Mission_Loader::instance()->get_mission_context($page_id);
        $mission_text = trim(($mission_context['global'] ?? '') . "\n" . ($mission_context['page'] ?? ''));

        $scope_desc = $heading_title !== '' ? "the \"{$heading_title}\" section" : "its stated goal";
        $sys = "You are reviewing an existing set of items against {$scope_desc}, looking for gaps. Below is the "
             . "mission/goal (if any) and the full list of items already present, each with its ID. Propose ONLY "
             . "NEW items that fill genuine gaps — things the mission/instruction implies but that "
             . "nothing in the existing list already covers. Do not propose anything that duplicates or "
             . "near-duplicates an existing item. Do NOT propose changes to any existing item — new items only. "
             . "Return ONLY a JSON array: [{\"title\": \"...\", \"content\": \"...\", \"item_type\": "
             . "\"task|note|learning|spec\"}, ...]. Content may use Markdown (bullet lists with -, **bold**, "
             . "headings with #) where it improves clarity.";
        if ($heading_title !== '') {
            $sys .= " Every item you propose belongs under the \"{$heading_title}\" heading — do not propose items for the rest of the page.";
        }
        if (trim($prompt) !== '') {
            $sys .= " The user has also given this specific instruction — follow it: " . trim($prompt);
        }
        $usr = "Mission/goal:\n" . ($mission_text !== '' ? $mission_text : '(none set)')
             . "\n\nExisting items:\n" . ($items_listing !== '' ? $items_listing : '(none yet)');

        $conversation_history = array();
        if ($conversation_id) {
            $conversations_manager = WCP_Conversations_Manager::instance();
            $messages = $conversations_manager->get_messages($conversation_id, WCP_Conversations_Manager::AI_HISTORY_LIMIT);
            foreach ($messages as $msg) {
                $conversation_history[] = array('role' => $msg['role'], 'content' => $msg['content']);
            }
        }

        $ai_client = WCP_AI_Client::instance();
        $response = $ai_client->request_with_conversation($sys, $usr, $conversation_history, 8192, 120);

        if (is_wp_error($response)) {
            return $response;
        }

        if ($conversation_id) {
            $conversations_manager = WCP_Conversations_Manager::instance();
            $conversations_manager->add_message($conversation_id, 'user', '[Spot gaps] ' . $prompt);
        }

        if (($response['stop_reason'] ?? null) === 'max_tokens') {
            return new WP_Error(
                'response_truncated',
                'The AI response was cut off before it finished. Try again — this is usually transient — or narrow the page down first.'
            );
        }

        $parsed = $this->parse_json_response($response['content']);
        if (is_wp_error($parsed)) {
            return $parsed;
        }
        $new_items = is_array($parsed) ? $parsed : array();
        if (empty($new_items)) {
            return new WP_Error('invalid_response', 'AI did not propose any gaps');
        }

        $proposals = array();
        $batch_id  = wp_generate_uuid4();

        foreach ($new_items as $index => $item) {
            if (empty($item['title']) || !isset($item['content'])) {
                continue;
            }
            $proposal_id = wp_generate_uuid4();
            $proposal = array(
                'proposal_id'     => $proposal_id,
                'batch_id'        => $batch_id,
                'index'           => $index,
                'action_type'     => 'generate-multiple',
                'item'            => $item,
                'conversation_id' => $conversation_id,
                'page_id'         => $page_id,
                'created_at'      => current_time('mysql'),
            );
            if ($heading_title !== '') {
                $proposal['target_heading'] = $heading_title;
            }
            set_transient('wcp_proposal_' . $proposal_id, $proposal, HOUR_IN_SECONDS);
            $proposals[] = $proposal;
        }

        if (empty($proposals)) {
            return new WP_Error('no_matching_items', 'Could not turn the AI’s response into any usable proposals');
        }

        set_transient('wcp_batch_' . $batch_id, array(
            'proposal_ids'    => array_column($proposals, 'proposal_id'),
            'page_id'         => $page_id,
            'conversation_id' => $conversation_id,
        ), HOUR_IN_SECONDS);

        $logger = WCP_AI_Logger::instance();
        $logger->log_action(array(
            'action_type'     => 'spot_gaps',
            'user_id'         => $user_id,
            'model'           => $response['model'],
            'prompt'          => $prompt,
            'input_context'   => json_encode(array('context_mode' => $context_mode, 'page_id' => $page_id, 'heading_id' => $heading_id)),
            'output_snapshot' => json_encode($new_items),
            'context_post_id' => $page_id,
            'accepted_items'  => array(),
            'dismissed_items' => array(),
        ));

        return array(
            'outcome'   => 'spot_gaps',
            'proposals' => $proposals,
            'batch_id'  => $batch_id,
            'metadata'  => array('model' => $response['model'], 'tokens' => $response['usage'] ?? null),
        );
    }

    /** Max candidates sent to the model for find_related_items(). */
    const FIND_RELATED_SHORTLIST = 40;

    /** Max proposals the model may return for find_related_items(). */
    const FIND_RELATED_MAX_RESULTS = 15;

    /**
     * Find related items: the forward direction of the per-item
     * "Auto-associate" action. Given a heading and a user-chosen scope of
     * pages, proposes EXISTING items that belong under the heading.
     * Accepting a proposal ADDS the heading's wcp_context term to the item
     * (see the 'associate_item' branch in execute_proposal()); nothing is
     * removed and no content is generated.
     *
     * AI guardrails:
     * - Nothing is written here — every result is a proposal the user must
     *   explicitly select and accept.
     * - The model only sees a bounded candidate pack (≤ FIND_RELATED_SHORTLIST
     *   items, snippets capped), and any ID it returns that wasn't in that
     *   pack is discarded.
     *
     * @param int    $heading_id     wcp_heading post ID
     * @param array  $selected_pages [{page_id, include_children}], empty = whole corpus
     * @param string $prompt         Optional extra guidance from the user
     * @param int    $conversation_id
     * @return array|WP_Error
     */
    public function find_related_items($heading_id, $selected_pages = array(), $prompt = '', $conversation_id = null) {
        $user_id = get_current_user_id();
        if (!$user_id) {
            return new WP_Error('auth_error', 'User not authenticated');
        }

        $heading = get_post($heading_id);
        if (!$heading || $heading->post_type !== 'wcp_heading') {
            return new WP_Error('invalid_heading', 'Heading not found');
        }
        $heading_term = WCP_Taxonomy_Sync::instance()->get_term_for_ref('wcp_heading', $heading_id);
        if (!$heading_term) {
            return new WP_Error('invalid_heading', 'Heading has no context term — try re-saving the page');
        }
        $heading_term_id = (int) $heading_term->term_id;
        $page_id = (int) get_post_meta($heading_id, '_wcp_parent_id', true);

        // ── Resolve scope → candidate pool ─────────────────────────────────
        // Only top-level items (post_parent 0) that aren't done: those are
        // what renders under a heading, so a sub-item or done item would
        // "accept" and then never appear.
        $pool_args = array(
            'post_type'      => 'post',
            'post_status'    => array('publish', 'private'),
            'post_parent'    => 0,
            'posts_per_page' => 500,
            'fields'         => 'ids',
            'orderby'        => 'modified',
            'order'          => 'DESC',
            'tax_query'      => array(
                'relation' => 'AND',
                array(
                    'taxonomy' => 'wcp_context',
                    'field'    => 'term_id',
                    'terms'    => array($heading_term_id),
                    'operator' => 'NOT IN',
                ),
                array(
                    'taxonomy' => 'task_status',
                    'field'    => 'slug',
                    'terms'    => array('done'),
                    'operator' => 'NOT IN',
                ),
            ),
        );

        $scope_term_ids = array();
        $scope_labels   = array();
        if (!empty($selected_pages) && is_array($selected_pages)) {
            $builder = WCP_Context_Builder::instance();
            foreach ($selected_pages as $sel) {
                $sel_page_id = (int) ($sel['page_id'] ?? 0);
                if (!$sel_page_id) {
                    continue;
                }
                $include_children = !empty($sel['include_children']) && $sel['include_children'] !== 'false';
                $scope_term_ids = array_merge($scope_term_ids, $builder->get_scope_term_ids($sel_page_id, $include_children));
                $scope_labels[] = get_the_title($sel_page_id) . ($include_children ? ' (+ sub-pages)' : '');
            }
            $scope_term_ids = array_values(array_unique($scope_term_ids));
            if (empty($scope_term_ids)) {
                return new WP_Error('empty_scope', 'The selected pages have no items to search');
            }
            $pool_args['tax_query'][] = array(
                'taxonomy' => 'wcp_context',
                'field'    => 'term_id',
                'terms'    => $scope_term_ids,
            );
        }

        $pool_ids = array_map('intval', get_posts($pool_args));
        if (empty($pool_ids)) {
            return array(
                'outcome'   => 'find_related_items',
                'proposals' => array(),
                'batch_id'  => null,
                'message'   => 'No candidate items in this scope.',
            );
        }

        // ── Shortlist ──────────────────────────────────────────────────────
        $existing = get_posts(array(
            'post_type'      => 'post',
            'post_parent'    => 0,
            'posts_per_page' => 10,
            'tax_query'      => array(array('taxonomy' => 'wcp_context', 'field' => 'term_id', 'terms' => $heading_term_id)),
            'orderby'        => array('menu_order' => 'ASC', 'date' => 'ASC'),
        ));
        $existing_titles = wp_list_pluck($existing, 'post_title');

        $heading_path = html_entity_decode(
            get_term_meta($heading_term_id, 'wcp_cached_path', true) ?: $heading->post_title,
            ENT_QUOTES,
            'UTF-8'
        );
        $heading_desc = trim(wp_strip_all_tags($heading->post_content));

        $shortlisted_by = 'recent';
        $shortlist = array();
        if (count($pool_ids) <= self::FIND_RELATED_SHORTLIST) {
            $shortlist = $pool_ids;
            $shortlisted_by = 'all';
        } elseif (get_option('wcp_embeddings_enabled', false) && WCP_Embeddings_Client::instance()->is_configured()) {
            $query = $heading_path . "\n" . $heading_desc . "\n" . implode("\n", $existing_titles);
            if (trim($prompt) !== '') {
                $query .= "\n" . trim($prompt);
            }
            // Over-fetch across the corpus, then keep only in-pool hits: the
            // embeddings search isn't scope-aware.
            $hits = WCP_Embeddings_Client::instance()->find_similar_posts($query, 300, 'post');
            if (!is_wp_error($hits)) {
                $pool_lookup = array_flip($pool_ids);
                foreach ($hits as $hit) {
                    $pid = (int) ($hit['post_id'] ?? 0);
                    if (isset($pool_lookup[$pid])) {
                        $shortlist[] = $pid;
                        if (count($shortlist) >= self::FIND_RELATED_SHORTLIST) {
                            break;
                        }
                    }
                }
                if (!empty($shortlist)) {
                    $shortlisted_by = 'embeddings';
                }
            }
        }
        // Fallback / top-up with the most recently modified pool items.
        if (count($shortlist) < self::FIND_RELATED_SHORTLIST) {
            foreach ($pool_ids as $pid) {
                if (!in_array($pid, $shortlist, true)) {
                    $shortlist[] = $pid;
                    if (count($shortlist) >= self::FIND_RELATED_SHORTLIST) {
                        break;
                    }
                }
            }
        }

        // ── Bounded context pack ───────────────────────────────────────────
        $candidates = array(); // id => [title, location]
        $listing = '';
        foreach ($shortlist as $pid) {
            $p = get_post($pid);
            if (!$p) {
                continue;
            }
            $snippet = wp_strip_all_tags($p->post_content);
            if (strlen($snippet) > 300) {
                $snippet = substr($snippet, 0, 300) . '…';
            }
            $locations = array();
            $terms = wp_get_post_terms($pid, 'wcp_context');
            if (!is_wp_error($terms)) {
                foreach ($terms as $t) {
                    $path = get_term_meta($t->term_id, 'wcp_cached_path', true);
                    $locations[] = html_entity_decode($path ?: $t->name, ENT_QUOTES, 'UTF-8');
                }
            }
            $location = !empty($locations) ? implode('; ', $locations) : '(unfiled)';
            $candidates[$pid] = array(
                'title'    => $p->post_title,
                'location' => $location,
            );
            $listing .= "ID {$pid}: \"{$p->post_title}\" — " . ($snippet !== '' ? $snippet : '(no description)')
                      . " [currently under: {$location}]\n";
        }

        $mission_context = WCP_Mission_Loader::instance()->get_mission_context($page_id);
        $mission_text = trim(($mission_context['global'] ?? '') . "\n" . ($mission_context['page'] ?? ''));

        $max = self::FIND_RELATED_MAX_RESULTS;
        $sys = "You are helping organise a personal knowledge base. The user has a section (heading) and wants to "
             . "find EXISTING items elsewhere that also belong under it. Below is the section, examples of items "
             . "already in it, and a list of candidate items with their IDs and where they currently live. Pick only "
             . "candidates that genuinely belong in this section — be selective; returning none is fine. Items can "
             . "live in several sections at once, so an item's current location is not a reason to exclude it. "
             . "Return ONLY a JSON array, at most {$max} entries, best match first: "
             . "[{\"id\": <candidate ID>, \"reason\": \"<one short sentence>\"}, ...]. Use [] if nothing fits.";
        if (trim($prompt) !== '') {
            $sys .= " The user has also given this guidance — follow it: " . trim($prompt);
        }
        $usr = "Section: {$heading_path}\n"
             . "Section description: " . ($heading_desc !== '' ? $heading_desc : '(none)') . "\n"
             . "Mission/goal:\n" . ($mission_text !== '' ? $mission_text : '(none set)') . "\n\n"
             . "Items already in this section:\n" . (!empty($existing_titles) ? '- ' . implode("\n- ", $existing_titles) : '(none yet)') . "\n\n"
             . "Candidates:\n" . $listing;

        $ai_client = WCP_AI_Client::instance();
        $response = $ai_client->request_with_conversation($sys, $usr, array(), 4096, 120);
        if (is_wp_error($response)) {
            return $response;
        }
        if (($response['stop_reason'] ?? null) === 'max_tokens') {
            return new WP_Error('response_truncated', 'The AI response was cut off before it finished. Try again, or narrow the scope.');
        }

        $parsed = $this->parse_json_response($response['content']);
        if (is_wp_error($parsed)) {
            return $parsed;
        }
        $picked = is_array($parsed) ? $parsed : array();

        // AI guardrail: keep only IDs that were actually offered, de-duplicated
        // and capped — the model cannot propose an item outside the pack.
        $accepted_ids = array();
        $matches = array();
        foreach ($picked as $entry) {
            $id = (int) (is_array($entry) ? ($entry['id'] ?? 0) : $entry);
            if (!$id || !isset($candidates[$id]) || isset($accepted_ids[$id])) {
                continue;
            }
            $accepted_ids[$id] = true;
            $matches[] = array(
                'id'     => $id,
                'reason' => is_array($entry) ? sanitize_text_field((string) ($entry['reason'] ?? '')) : '',
            );
            if (count($matches) >= $max) {
                break;
            }
        }

        $logger = WCP_AI_Logger::instance();
        $log_action_id = $logger->log_action(array(
            'action_type'     => 'find_related_items',
            'user_id'         => $user_id,
            'model'           => $response['model'],
            'prompt'          => $sys . "\n\n" . $usr,
            'input_context'   => array(
                'heading_id'     => $heading_id,
                'heading_term'   => $heading_term_id,
                'selected_pages' => $selected_pages,
                'pool_size'      => count($pool_ids),
                'shortlisted_by' => $shortlisted_by,
                'candidate_ids'  => array_keys($candidates),
            ),
            'output_snapshot' => array('raw' => $response['content'], 'validated' => $matches),
            'context_post_id' => $heading_id,
        ));

        if (empty($matches)) {
            return array(
                'outcome'   => 'find_related_items',
                'proposals' => array(),
                'batch_id'  => null,
                'message'   => 'No related items found in this scope.',
            );
        }

        $batch_id  = wp_generate_uuid4();
        $proposals = array();
        foreach ($matches as $index => $m) {
            $proposal_id = wp_generate_uuid4();
            $proposal = array(
                'proposal_id'      => $proposal_id,
                'batch_id'         => $batch_id,
                'index'            => $index,
                'action_type'      => 'associate_item',
                'item_id'          => $m['id'],
                'heading_id'       => $heading_id,
                'context_term_id'  => $heading_term_id,
                'reason'           => $m['reason'],
                'current_contexts' => $candidates[$m['id']]['location'],
                'item'             => array(
                    'title'     => $candidates[$m['id']]['title'],
                    'permalink' => get_permalink($m['id']),
                ),
                'page_id'          => $page_id,
                'conversation_id'  => $conversation_id,
                'created_at'       => current_time('mysql'),
            );
            set_transient('wcp_proposal_' . $proposal_id, $proposal, HOUR_IN_SECONDS);
            $proposals[] = $proposal;
        }

        set_transient('wcp_batch_' . $batch_id, array(
            'proposal_ids'    => array_column($proposals, 'proposal_id'),
            'page_id'         => $page_id,
            'conversation_id' => $conversation_id,
            'log_action_id'   => $log_action_id,
        ), HOUR_IN_SECONDS);

        return array(
            'outcome'   => 'find_related_items',
            'proposals' => $proposals,
            'batch_id'  => $batch_id,
            'scope'     => $scope_labels,
            'metadata'  => array('model' => $response['model'], 'tokens' => $response['usage'] ?? null, 'shortlisted_by' => $shortlisted_by),
        );
    }

    /** Brainstorm mode (item-level): modes, per-run caps. */
    const BRAINSTORM_MODES = array('riff', 'expand', 'research', 'questions', 'challenge', 'mission_fit');
    const BRAINSTORM_MAX_PROPOSALS = 8;

    /**
     * The page an item primarily belongs to: its first page context, or the
     * page a heading context hangs off. 0 if it has none.
     */
    private function item_primary_page_id($item_id) {
        $terms = wp_get_post_terms((int) $item_id, 'wcp_context');
        if (is_wp_error($terms)) {
            return 0;
        }
        foreach ($terms as $t) {
            $type = get_term_meta($t->term_id, 'wcp_ref_type', true);
            $ref  = (int) get_term_meta($t->term_id, 'wcp_ref_id', true);
            if ($type === 'page' && $ref) {
                return $ref;
            }
            if ($type === 'wcp_heading' && $ref && get_post_meta($ref, '_wcp_parent_type', true) === 'page') {
                $parent = (int) get_post_meta($ref, '_wcp_parent_id', true);
                if ($parent) {
                    return $parent;
                }
            }
        }
        return 0;
    }

    /**
     * Bounded context pack shared by every Brainstorm mode. This is the ONLY
     * context the model receives: the item (content capped), where it lives,
     * up to 20 child titles, the mission/goal text, and up to 5 related items
     * (titles + short snippets) when embeddings are on.
     */
    private function build_item_brainstorm_pack($item) {
        $content = trim(wp_strip_all_tags($item->post_content));
        if (mb_strlen($content) > 4000) {
            $content = mb_substr($content, 0, 4000) . '…';
        }

        $locations = array();
        $terms = wp_get_post_terms($item->ID, 'wcp_context');
        if (!is_wp_error($terms)) {
            foreach (array_slice($terms, 0, 5) as $t) {
                $path = get_term_meta($t->term_id, 'wcp_cached_path', true);
                $locations[] = html_entity_decode($path ? $path : $t->name, ENT_QUOTES, 'UTF-8');
            }
        }

        $children = get_posts(array('post_type' => 'post', 'post_parent' => $item->ID, 'posts_per_page' => 20, 'post_status' => 'publish', 'orderby' => array('menu_order' => 'ASC', 'date' => 'ASC')));
        $child_titles = wp_list_pluck($children, 'post_title');

        $page_id = $this->item_primary_page_id($item->ID);
        $mission = WCP_Mission_Loader::instance()->get_mission_context($page_id);

        $related = array();
        if (get_option('wcp_embeddings_enabled', false) && WCP_Embeddings_Client::instance()->is_configured()) {
            $hits = WCP_Embeddings_Client::instance()->find_similar_posts(mb_substr($item->post_title . "\n" . $content, 0, 2000), 5, 'post', array_merge(array($item->ID), wp_list_pluck($children, 'ID')));
            if (!is_wp_error($hits)) {
                foreach ($hits as $hit) {
                    $rp = get_post((int) ($hit['post_id'] ?? 0));
                    if ($rp && $rp->post_type === 'post' && $rp->post_status === 'publish') {
                        $snippet = trim(wp_strip_all_tags($rp->post_content));
                        $related[] = array('title' => $rp->post_title, 'snippet' => mb_strlen($snippet) > 300 ? mb_substr($snippet, 0, 300) . '…' : $snippet);
                    }
                }
            }
        }

        return array(
            'item_id'       => $item->ID,
            'page_id'       => $page_id,
            'title'         => $item->post_title,
            'content'       => $content,
            'locations'     => $locations,
            'child_titles'  => $child_titles,
            'mission'       => trim(($mission['global'] ?? '') . "\n" . ($mission['page'] ?? '')),
            'related'       => $related,
        );
    }

    private function format_item_brainstorm_pack($pack) {
        $out  = "Item title: {$pack['title']}\n";
        $out .= "Item description:\n" . ($pack['content'] !== '' ? $pack['content'] : '(none yet)') . "\n\n";
        $out .= "Lives under: " . (!empty($pack['locations']) ? implode('; ', $pack['locations']) : '(not filed)') . "\n";
        $out .= "Existing subitems: " . (!empty($pack['child_titles']) ? implode('; ', $pack['child_titles']) : '(none)') . "\n";
        $out .= "Mission/goal context:\n" . ($pack['mission'] !== '' ? $pack['mission'] : '(none set)') . "\n";
        if (!empty($pack['related'])) {
            $out .= "\nRelated items elsewhere in the knowledge base (for awareness; don't duplicate them):\n";
            foreach ($pack['related'] as $r) {
                $out .= "- \"{$r['title']}\" — {$r['snippet']}\n";
            }
        }
        return $out;
    }

    /**
     * Brainstorm mode, item-level: one chip = one mode, run against a single
     * item with the bounded pack above. Modes:
     *   riff | questions | challenge → subitem proposals (create_items)
     *   expand                       → a rewritten description (edit_items)
     *   research                     → web-sourced description addition + subitems
     *   mission_fit                  → display-only analysis (chat)
     *
     * AI guardrails: everything except mission_fit is a PROPOSAL — nothing is
     * written until the user accepts it (execute_proposal). Description edits
     * carry the item's post_modified so a stale proposal is refused.
     *
     * @return array|WP_Error
     */
    public function brainstorm_item($item_id, $mode, $steer = '', $conversation_id = null) {
        $user_id = get_current_user_id();
        if (!$user_id) {
            return new WP_Error('auth_error', 'User not authenticated');
        }
        $item = get_post((int) $item_id);
        if (!$item || $item->post_type !== 'post') {
            return new WP_Error('invalid_item', 'Item not found');
        }
        if (!in_array($mode, self::BRAINSTORM_MODES, true)) {
            return new WP_Error('invalid_mode', 'Unknown brainstorm mode');
        }
        $steer = mb_substr(trim(wp_strip_all_tags((string) $steer)), 0, 500);

        $pack     = $this->build_item_brainstorm_pack($item);
        $pack_txt = $this->format_item_brainstorm_pack($pack);
        $page_id  = (int) $pack['page_id'];
        $steer_sys = $steer !== '' ? " The user also gave this steer — follow it: " . $steer : '';
        $ai_client = WCP_AI_Client::instance();

        $labels = array('riff' => 'Riff on item', 'expand' => 'Make comprehensive', 'research' => 'Web research', 'questions' => 'Open questions & gaps', 'challenge' => 'Challenge it', 'mission_fit' => 'Goal & mission fit');
        if ($conversation_id) {
            WCP_Conversations_Manager::instance()->add_message($conversation_id, 'user', '[Brainstorm: ' . $labels[$mode] . ']' . ($steer !== '' ? ' ' . $steer : ''));
        }

        // ── mission_fit: display-only analysis ────────────────────────────
        if ($mode === 'mission_fit') {
            if ($pack['mission'] === '') {
                return array('outcome' => 'chat', 'message' => 'No mission or goal is set for this item\'s page yet, so there is nothing to measure it against. Set one in the Mission panel, then try again.');
            }
            $sys = "You assess how well one item serves the user's goals. Using only the mission/goal context given, say: "
                 . "which goal or priority it serves (quote the relevant wording), how directly it does, what is missing or weak "
                 . "between this item and that goal, and 2-4 concrete next moves. Be honest if it doesn't fit. "
                 . "Markdown, under 250 words." . $steer_sys;
            $response = $ai_client->request_with_conversation($sys, $pack_txt, array(), 1024, 90);
            if (is_wp_error($response)) {
                return $response;
            }
            WCP_AI_Logger::instance()->log_action('brainstorm_mission_fit', array(
                'model' => $response['model'], 'prompt' => $sys . "\n\n" . $pack_txt, 'input_context' => $pack,
                'output' => $response['content'], 'context_post_id' => $item->ID, 'user_id' => $user_id,
            ));
            if ($conversation_id) {
                WCP_Conversations_Manager::instance()->add_message($conversation_id, 'assistant', $response['content']);
            }
            return array('outcome' => 'chat', 'message' => $response['content']);
        }

        // ── expand: rewrite the description ───────────────────────────────
        if ($mode === 'expand') {
            $sys = "You build out the description of one item in a personal knowledge base into a comprehensive, well-structured "
                 . "Markdown description. Keep everything the existing description already says, and its intent and tone; add what "
                 . "is missing — context, scope, key considerations, an approach or steps, success criteria — as suits the item. "
                 . "Do not invent facts about the user's situation: where something is unknown, list it under an \"Open questions\" "
                 . "heading instead. Return ONLY a JSON object: {\"content\": \"<the full new description in Markdown>\"}."
                 . $steer_sys;
            $response = $ai_client->request_with_conversation($sys, $pack_txt, array(), 4096, 120);
            if (is_wp_error($response)) {
                return $response;
            }
            if (($response['stop_reason'] ?? null) === 'max_tokens') {
                return new WP_Error('response_truncated', 'The AI response was cut off before it finished. Try again.');
            }
            $parsed = $this->parse_json_response($response['content']);
            if (is_wp_error($parsed)) {
                return $parsed;
            }
            $new_content = is_array($parsed) ? trim((string) ($parsed['content'] ?? '')) : '';
            if ($new_content === '') {
                return new WP_Error('invalid_response', 'AI did not return a description');
            }
            $log_id = WCP_AI_Logger::instance()->log_action('brainstorm_expand', array(
                'model' => $response['model'], 'prompt' => $sys . "\n\n" . $pack_txt, 'input_context' => $pack,
                'output' => $parsed, 'context_post_id' => $item->ID, 'user_id' => $user_id,
            ));
            $proposal = $this->brainstorm_edit_proposal($item, $new_content, $page_id, $conversation_id);
            return $this->brainstorm_finish(array($proposal), $page_id, $conversation_id, $log_id, 'edit_items', $response);
        }

        // ── research: web-sourced build-out ───────────────────────────────
        if ($mode === 'research') {
            return $this->brainstorm_research($item, $pack, $pack_txt, $steer, $steer_sys, $conversation_id);
        }

        // ── riff / questions / challenge: subitem proposals ───────────────
        $focus = array(
            'riff'      => "Riff on this item: propose new SUBITEMS — alternative angles, variations, adjacent ideas, reframings or constituent parts. Each must be a distinct, concrete idea, not a restatement of the item or of its existing subitems.",
            'questions' => "Surface the open questions and gaps around this item: what is unclear, which assumptions are unstated and worth testing, and what needs to be found out. Each subitem's title is the question or unknown; its content says why it matters and how to find out.",
            'challenge' => "Play devil's advocate against this item: its risks, counter-arguments, failure modes and the strongest objections. Each subitem's title is the risk or objection; its content says why it could be true and a possible mitigation or test.",
        );
        $sys = "You are brainstorming around one item in a personal knowledge base. " . $focus[$mode] . " Propose up to 6 subitems. "
             . "Return ONLY a JSON array: [{\"title\": \"...\", \"content\": \"...\", \"item_type\": \"task|note|learning|spec\"}]. "
             . "Content is short Markdown (a few lines)." . $steer_sys;
        $response = $ai_client->request_with_conversation($sys, $pack_txt, array(), 4096, 120);
        if (is_wp_error($response)) {
            return $response;
        }
        if (($response['stop_reason'] ?? null) === 'max_tokens') {
            return new WP_Error('response_truncated', 'The AI response was cut off before it finished. Try again.');
        }
        $parsed = $this->parse_json_response($response['content']);
        if (is_wp_error($parsed)) {
            return $parsed;
        }
        $entries = $this->brainstorm_clean_entries(is_array($parsed) ? $parsed : array(), $pack['child_titles']);
        if (empty($entries)) {
            return new WP_Error('no_matching_items', 'The AI did not propose anything usable. Try again, or add a steer.');
        }
        $log_id = WCP_AI_Logger::instance()->log_action('brainstorm_' . $mode, array(
            'model' => $response['model'], 'prompt' => $sys . "\n\n" . $pack_txt, 'input_context' => $pack,
            'output' => $entries, 'context_post_id' => $item->ID, 'user_id' => $user_id,
        ));
        $proposals = array();
        foreach ($entries as $entry) {
            $proposals[] = $this->brainstorm_subitem_proposal($item, $entry, $page_id, $conversation_id);
        }
        return $this->brainstorm_finish($proposals, $page_id, $conversation_id, $log_id, 'create_items', $response);
    }

    /**
     * Validate model-proposed subitems: title + content required, known type,
     * capped, and no duplicates of existing subitem titles (or of each other).
     */
    private function brainstorm_clean_entries($entries, $existing_titles = array()) {
        $seen = array_map('mb_strtolower', array_map('strval', $existing_titles));
        $out = array();
        foreach ($entries as $e) {
            if (!is_array($e)) {
                continue;
            }
            $title   = trim(sanitize_text_field((string) ($e['title'] ?? '')));
            $content = trim(sanitize_textarea_field((string) ($e['content'] ?? '')));
            if ($title === '' || $content === '' || in_array(mb_strtolower($title), $seen, true)) {
                continue;
            }
            $seen[] = mb_strtolower($title);
            $type = in_array($e['item_type'] ?? '', array('task', 'note', 'learning', 'spec'), true) ? $e['item_type'] : 'note';
            $clean = array('title' => $title, 'content' => $content, 'item_type' => $type);
            if (!empty($e['url'])) {
                $clean['url'] = esc_url_raw((string) $e['url']);
            }
            $out[] = $clean;
            if (count($out) >= self::BRAINSTORM_MAX_PROPOSALS) {
                break;
            }
        }
        return $out;
    }

    private function brainstorm_subitem_proposal($item, $entry, $page_id, $conversation_id) {
        $proposal_id = wp_generate_uuid4();
        return array(
            'proposal_id'     => $proposal_id,
            'action_type'     => 'generate-multiple',
            'item'            => $entry,
            'parent_item_id'  => $item->ID,   // nests under the item; inherits its contexts on accept
            'parent_title'    => $item->post_title,
            'conversation_id' => $conversation_id,
            'page_id'         => $page_id,
            'created_at'      => current_time('mysql'),
        );
    }

    private function brainstorm_edit_proposal($item, $new_content, $page_id, $conversation_id) {
        $proposal_id = wp_generate_uuid4();
        return array(
            'proposal_id'     => $proposal_id,
            'action_type'     => 'edit_item',
            'item_id'         => $item->ID,
            'item'            => array('title' => $item->post_title, 'content' => $new_content),
            'original'        => array('title' => $item->post_title, 'content' => $item->post_content),
            // Stale-write guard: execute_proposal refuses if the item changed since.
            'base_modified'   => $item->post_modified_gmt,
            'conversation_id' => $conversation_id,
            'page_id'         => $page_id,
            'created_at'      => current_time('mysql'),
        );
    }

    /** Store a brainstorm batch (proposal + batch transients) and shape the widget result. */
    private function brainstorm_finish($proposals, $page_id, $conversation_id, $log_action_id, $outcome, $response) {
        $batch_id = wp_generate_uuid4();
        foreach ($proposals as $i => $p) {
            $proposals[$i]['batch_id'] = $batch_id;
            $proposals[$i]['index']    = $i;
            set_transient('wcp_proposal_' . $p['proposal_id'], $proposals[$i], HOUR_IN_SECONDS);
        }
        set_transient('wcp_batch_' . $batch_id, array(
            'proposal_ids'    => array_column($proposals, 'proposal_id'),
            'page_id'         => $page_id,
            'conversation_id' => $conversation_id,
            'log_action_id'   => $log_action_id,
        ), HOUR_IN_SECONDS);
        return array(
            'outcome'   => $outcome,
            'proposals' => $proposals,
            'batch_id'  => $batch_id,
            'metadata'  => array('model' => $response['model'] ?? '', 'tokens' => $response['usage'] ?? null),
        );
    }

    /**
     * Brainstorm "Web research": derive a query from the item, search the web
     * (Exa, same client as Find references — not gated on Researcher mode), then
     * ONE model call restricted to those sources proposes a description addition
     * with [n] citations plus new subitems. Cited indexes are validated against
     * the sources actually fetched; ungrounded subitems are dropped.
     */
    private function brainstorm_research($item, $pack, $pack_txt, $steer, $steer_sys, $conversation_id) {
        $user_id  = get_current_user_id();
        $page_id  = (int) $pack['page_id'];
        $exa      = WCP_Exa_Client::instance();
        if (!$exa->is_configured()) {
            return new WP_Error('not_configured', 'Exa API key not configured. Add one in WP Copilot → Settings.');
        }
        $ai_client = WCP_AI_Client::instance();

        // 1. A concise search query for this item.
        $q_sys = "Write ONE concise natural-language web search query that would find authoritative material to help build out the "
               . "item below (its subject and what is missing from it). Use at most 15 words." . $steer_sys . " Return ONLY the query, no quotes or commentary.";
        $q_resp = $ai_client->request_with_conversation($q_sys, mb_substr($pack_txt, 0, 3000), array(), 150, 30);
        $query = !is_wp_error($q_resp) ? trim(trim($q_resp['content']), "\"' \n") : '';
        if ($query === '') {
            $query = $item->post_title;
        }
        $query = mb_substr($query, 0, 200); // belt and braces: the model can ignore "at most 15 words"

        // 2. Search.
        $findings = $exa->search($query, 6);
        if (is_wp_error($findings)) {
            return $findings;
        }
        $sources = array();
        foreach ($findings as $f) {
            if (!empty($f['url'])) {
                $sources[] = array('title' => (string) ($f['title'] ?? $f['url']), 'url' => esc_url_raw($f['url']), 'text' => (string) ($f['snippet'] ?? ''));
            }
        }
        if (empty($sources)) {
            return new WP_Error('no_results', 'The web search found nothing usable for this item.');
        }

        // 3. One synthesis call, restricted to the numbered sources.
        $listing = '';
        foreach ($sources as $i => $src) {
            $listing .= ($i + 1) . ". {$src['title']}\n   URL: {$src['url']}\n   Text: {$src['text']}\n\n";
        }
        $max_n = count($sources);
        $sys = "You build out one item in a personal knowledge base using ONLY the numbered web sources provided. Return ONLY a JSON object: "
             . "{\"addition\": \"<Markdown, 150-400 words of specific, useful points that extend the item's description, every factual claim "
             . "followed by its source number like [2]>\", \"new_items\": [{\"title\": \"...\", \"content\": \"<short Markdown, citing [n]>\", "
             . "\"item_type\": \"task|note|learning|spec\", \"sources\": [<source numbers>]}]}. Up to 5 new_items — concrete subitems worth "
             . "adding, each grounded in at least one source. Do not repeat what the description already says. Never state anything the sources "
             . "do not support, and never use a source number higher than {$max_n}." . $steer_sys;
        $usr = $pack_txt . "\nWeb sources:\n" . $listing;
        $response = $ai_client->request_with_conversation($sys, $usr, array(), 4096, 120);
        if (is_wp_error($response)) {
            return $response;
        }
        if (($response['stop_reason'] ?? null) === 'max_tokens') {
            return new WP_Error('response_truncated', 'The AI response was cut off before it finished. Try again.');
        }
        $parsed = $this->parse_json_response($response['content']);
        if (is_wp_error($parsed)) {
            return $parsed;
        }
        $parsed = is_array($parsed) ? $parsed : array();

        // 4. Validate citations: drop markers that point outside the fetched sources.
        $valid = function ($n) use ($max_n) { return $n >= 1 && $n <= $max_n; };
        $cited = array();
        $addition = trim((string) ($parsed['addition'] ?? ''));
        $addition = preg_replace_callback('/\s?\[(\d+)\]/', function ($m) use ($valid, &$cited) {
            $n = (int) $m[1];
            if (!$valid($n)) {
                return '';
            }
            $cited[$n] = true;
            return $m[0];
        }, $addition);

        $proposals = array();
        if ($addition !== '') {
            ksort($cited);
            $sources_md = '';
            foreach (array_keys($cited) as $n) {
                $sources_md .= "{$n}. [" . str_replace(array('[', ']'), '', $sources[$n - 1]['title']) . "](" . $sources[$n - 1]['url'] . ")\n";
            }
            $existing = trim($item->post_content);
            $new_content = ($existing !== '' ? $existing . "\n\n" : '') . "## Research notes\n\n" . $addition
                         . ($sources_md !== '' ? "\n\n**Sources**\n\n" . $sources_md : '');
            $proposals[] = $this->brainstorm_edit_proposal($item, $new_content, $page_id, $conversation_id);
        }

        $entries = array();
        foreach ((array) ($parsed['new_items'] ?? array()) as $ni) {
            if (!is_array($ni)) {
                continue;
            }
            $ns = array_values(array_filter(array_map('intval', (array) ($ni['sources'] ?? array())), $valid));
            if (empty($ns)) {
                continue; // ungrounded — drop
            }
            $ni['url'] = $sources[$ns[0] - 1]['url']; // first grounding source; surfaces as the item's source link
            $entries[] = $ni;
        }
        foreach ($this->brainstorm_clean_entries($entries, $pack['child_titles']) as $entry) {
            $proposals[] = $this->brainstorm_subitem_proposal($item, $entry, $page_id, $conversation_id);
        }
        if (empty($proposals)) {
            return new WP_Error('no_matching_items', 'The research did not produce anything usable. Try again, or add a steer.');
        }

        $log_id = WCP_AI_Logger::instance()->log_action('brainstorm_research', array(
            'model' => $response['model'], 'prompt' => $sys . "\n\n" . $usr, 'input_context' => array('pack' => $pack, 'query' => $query, 'sources' => array_map(function ($s) { return array('title' => $s['title'], 'url' => $s['url']); }, $sources)),
            'output' => $parsed, 'context_post_id' => $item->ID, 'user_id' => $user_id,
        ));
        $result = $this->brainstorm_finish($proposals, $page_id, $conversation_id, $log_id, 'create_items', $response);
        $result['message'] = 'Searched the web for: "' . $query . '"';
        return $result;
    }

    /**
     * Brainstorm: for each item in scope, riffs on it per the user's
     * instruction (or "brainstorm related ideas" by default) and proposes
     * the results as SUBITEMS — real nested items (post_parent) under the
     * item that inspired them, not new top-level items like spot_gaps().
     * Reuses the generic single-item proposal path in execute_proposal()
     * (action_type 'generate-multiple' + parent_item_id), which already
     * knows how to nest under a parent and inherit its context.
     * AI guardrail: everything is a proposal — nothing is written here.
     */
    public function brainstorm_subitems($prompt, $page_id, $context_mode = 'page', $selected_pages = array(), $conversation_id = null, $heading_id = 0) {
        $user_id = get_current_user_id();
        if (!$user_id) {
            return new WP_Error('auth_error', 'User not authenticated');
        }

        $instruction = trim($prompt) !== '' ? trim($prompt) : 'Brainstorm related ideas.';

        $context_builder = WCP_Context_Builder::instance();
        $context_data = $context_builder->build_context_by_mode($page_id, $context_mode, array(
            'selected_pages' => $selected_pages,
            'query'          => $instruction,
            'include_items'  => true,
            'item_limit'     => 200,
            'heading_id'     => $heading_id,
        ));

        $by_id = array();
        $items_listing = '';
        foreach ($context_data['items'] ?? array() as $it) {
            $by_id[(int) $it['id']] = array('title' => $it['title']);
            $content = wp_strip_all_tags($it['content'] ?? '');
            if (strlen($content) > 500) {
                $content = substr($content, 0, 500) . '…';
            }
            $items_listing .= "ID {$it['id']}: \"{$it['title']}\" — " . ($content !== '' ? $content : '(no description)') . "\n";
        }

        if (empty($by_id)) {
            return new WP_Error('no_items', 'No items found to brainstorm from');
        }

        $sys = "You are brainstorming, for each item in the list below, new SUBITEMS (children nested under that "
             . "specific item) — follow this instruction for how to riff on each one: \"{$instruction}\". "
             . "This could mean expanding an item into its constituent parts, riffing on related ideas, "
             . "reframing it as a different kind of item, or whatever else the instruction implies — read it "
             . "literally. Not every item needs to produce subitems; skip ones the instruction doesn't apply to, "
             . "and give ones that clearly warrant it several. Return ONLY a JSON object mapping each item's ID "
             . "(as given) to an array of new subitem objects: {\"<item id>\": [{\"title\": \"...\", \"content\": "
             . "\"...\", \"item_type\": \"task|note|learning|spec\"}, ...], ...}. Omit IDs you have nothing to "
             . "propose for. Content may use Markdown (bullet lists with -, **bold**, headings with #) where it "
             . "improves clarity.";
        $usr = "Items:\n{$items_listing}";

        $conversation_history = array();
        if ($conversation_id) {
            $conversations_manager = WCP_Conversations_Manager::instance();
            $messages = $conversations_manager->get_messages($conversation_id, WCP_Conversations_Manager::AI_HISTORY_LIMIT);
            foreach ($messages as $msg) {
                $conversation_history[] = array('role' => $msg['role'], 'content' => $msg['content']);
            }
        }

        $ai_client = WCP_AI_Client::instance();
        $response = $ai_client->request_with_conversation($sys, $usr, $conversation_history, 8192, 120);

        if (is_wp_error($response)) {
            return $response;
        }

        if ($conversation_id) {
            $conversations_manager = WCP_Conversations_Manager::instance();
            $conversations_manager->add_message($conversation_id, 'user', '[Brainstorm subitems] ' . $instruction);
        }

        if (($response['stop_reason'] ?? null) === 'max_tokens') {
            return new WP_Error(
                'response_truncated',
                'The AI response was cut off before it finished (too many items in scope). Try again with a smaller selection.'
            );
        }

        $parsed = $this->parse_json_response($response['content']);
        if (is_wp_error($parsed)) {
            return $parsed;
        }
        $by_item = is_array($parsed) ? $parsed : array();
        if (empty($by_item)) {
            return new WP_Error('invalid_response', 'AI did not propose any subitems');
        }

        $proposals = array();
        $batch_id  = wp_generate_uuid4();
        $index     = 0;

        foreach ($by_item as $parent_id => $entries) {
            $parent_id = (int) $parent_id;
            if (!$parent_id || !isset($by_id[$parent_id]) || !is_array($entries)) {
                continue; // AI referenced something outside scope — skip, don't guess
            }
            foreach ($entries as $entry) {
                if (empty($entry['title']) || !isset($entry['content'])) {
                    continue;
                }
                $proposal_id = wp_generate_uuid4();
                $proposal = array(
                    'proposal_id'     => $proposal_id,
                    'batch_id'        => $batch_id,
                    'index'           => $index++,
                    'action_type'     => 'generate-multiple',
                    'item'            => $entry,
                    'parent_item_id'  => $parent_id,
                    'parent_title'    => $by_id[$parent_id]['title'],
                    'conversation_id' => $conversation_id,
                    'page_id'         => $page_id,
                    'created_at'      => current_time('mysql'),
                );
                set_transient('wcp_proposal_' . $proposal_id, $proposal, HOUR_IN_SECONDS);
                $proposals[] = $proposal;
            }
        }

        if (empty($proposals)) {
            return new WP_Error('no_matching_items', 'Could not turn the AI’s response into any usable proposals');
        }

        set_transient('wcp_batch_' . $batch_id, array(
            'proposal_ids'    => array_column($proposals, 'proposal_id'),
            'page_id'         => $page_id,
            'conversation_id' => $conversation_id,
        ), HOUR_IN_SECONDS);

        $logger = WCP_AI_Logger::instance();
        $logger->log_action(array(
            'action_type'     => 'brainstorm_subitems',
            'user_id'         => $user_id,
            'model'           => $response['model'],
            'prompt'          => $instruction,
            'input_context'   => json_encode(array('context_mode' => $context_mode, 'page_id' => $page_id, 'heading_id' => $heading_id)),
            'output_snapshot' => json_encode($by_item),
            'context_post_id' => $page_id,
            'accepted_items'  => array(),
            'dismissed_items' => array(),
        ));

        return array(
            'outcome'   => 'brainstorm_subitems',
            'proposals' => $proposals,
            'batch_id'  => $batch_id,
            'metadata'  => array('model' => $response['model'], 'tokens' => $response['usage'] ?? null),
        );
    }

    /**
     * Structure-aware generation: the model sees the current page's existing
     * headings (with ids) and items, and proposes new headings and/or items
     * placed under new headings, existing headings, or page level. Combines the
     * old generate_items + generate_headings into one action.
     * AI guardrail: everything is a proposal — nothing is written here.
     */
    public function generate_structure($prompt, $page_id, $context_mode = 'page', $selected_pages = array(), $conversation_id = null, $heading_id = 0) {
        set_time_limit(120);
        $user_id = get_current_user_id();
        if (!$user_id) {
            return new WP_Error('auth_error', 'User not authenticated');
        }

        // Heading-scoped: resolve the one heading being targeted up front —
        // everything below narrows to it instead of the whole page.
        $heading_term_id = 0;
        $heading_post    = null;
        if ($heading_id) {
            $heading_post = get_post($heading_id);
            if (!$heading_post || $heading_post->post_type !== 'wcp_heading') {
                return new WP_Error('not_found', 'Heading not found');
            }
            $heading_term_id = $this->heading_context_term_id($heading_id);
        }

        $page_term_id = $this->page_context_term_id($page_id);
        list($snapshot, $valid_heading_terms) = $this->build_structure_snapshot($page_id, $page_term_id);

        // Build item content section so the AI can reason about what already exists
        $context_builder = WCP_Context_Builder::instance();
        $context_data    = $context_builder->build_hierarchical_context( $page_id, array(
            'include_items' => true,
            'item_limit'    => 200,
        ) );
        // Ancestor page titles/hierarchy are already covered by the snapshot above,
        // but ancestor CONTENT isn't — and neither is the current page's own content,
        // which the snapshot never carried. Keep just the current page's content.
        $context_data['pages'] = array_values(array_filter($context_data['pages'], function($p) use ($page_id) {
            return isset($p['id']) && (int) $p['id'] === (int) $page_id;
        }));
        $items_context = $context_builder->format_for_prompt( $context_data );

        $prompt_builder = WCP_Prompt_Builder::instance();
        $system_prompt  = $prompt_builder->build_system_prompt('generate-structure', $page_id);
        $user_message   = trim($prompt)
            . "\n\nCURRENT PAGE STRUCTURE (use these ids for existing headings):\n" . $snapshot
            . ( $items_context ? "\n\n" . $items_context : '' );

        // Forced target overrides whatever the AI proposes for "target" and
        // "headings" once parsed below — this instruction just keeps the
        // model from wasting output on headings/targets we'll discard anyway.
        if ($heading_term_id) {
            $user_message .= "\n\nSCOPE: only propose new ITEMS under the heading \""
                . $heading_post->post_title . "\" [id:" . $heading_term_id . "] — do NOT propose any new "
                . "headings, and every item belongs to this heading regardless of what \"target\" you'd "
                . "otherwise choose.";
        }

        $conversation_history = array();
        if ($conversation_id) {
            $cm = WCP_Conversations_Manager::instance();
            foreach ($cm->get_messages($conversation_id, WCP_Conversations_Manager::AI_HISTORY_LIMIT) as $msg) {
                $conversation_history[] = array('role' => $msg['role'], 'content' => $msg['content']);
            }
        }

        $ai_client = WCP_AI_Client::instance();
        $response  = $ai_client->request_with_conversation($system_prompt, $user_message, $conversation_history, 8192, 90);
        if (is_wp_error($response)) {
            return $response;
        }

        if ($conversation_id) {
            WCP_Conversations_Manager::instance()->add_message($conversation_id, 'user', $prompt);
        }

        // Catch truncation before attempting to parse — a response cut off
        // mid-JSON produces a confusing "Failed to parse JSON" error instead
        // of the real cause (see spot_gaps()/iterate_items() for the same check).
        if (($response['stop_reason'] ?? null) === 'max_tokens') {
            $truncated_error = new WP_Error(
                'response_truncated',
                'The AI response was cut off before it finished (too much structure requested at once). Try again with a narrower request.'
            );
            if ($conversation_id) {
                WCP_Conversations_Manager::instance()->add_message($conversation_id, 'system', 'Failed to parse AI response: ' . $truncated_error->get_error_message());
            }
            return $truncated_error;
        }

        $parsed = $this->parse_json_response($response['content']);
        if (is_wp_error($parsed)) {
            if ($conversation_id) {
                WCP_Conversations_Manager::instance()->add_message($conversation_id, 'system', 'Failed to parse AI response: ' . $parsed->get_error_message());
            }
            return $parsed;
        }

        // Belt-and-braces: enforce the scope server-side rather than trusting
        // the model followed the instruction above.
        $forced_target = null;
        if ($heading_term_id) {
            $parsed['headings'] = array();
            $forced_target = array('type' => 'existing', 'id' => $heading_term_id);
            $valid_heading_terms = array($heading_term_id);
        }

        return $this->build_structure_proposal($parsed, $page_id, $valid_heading_terms, $conversation_id, array(
            'action_type'         => 'generate_structure',
            'prompt'              => $prompt,
            'model'               => $response['model'],
            'raw_content'         => $response['content'],
            'conversation_message' => 'Proposed a structure update for your review',
        ), $forced_target);
    }

    /**
     * Shared by generate_structure() and split_markdown_document(): turns
     * parsed AI JSON ({headings:[{ref,title}], items:[{title,content,
     * item_type,target}]}) into proposal transients + the plan tree shape
     * the existing structure-proposal review UI (showStructureProposal() in
     * ai-widget.js, accept_structure() in class-rest-api.php) already
     * consumes unchanged.
     *
     * @param array  $parsed              Parsed AI JSON — {headings, items}
     * @param int    $page_id
     * @param array  $valid_heading_terms Existing wcp_context term ids items may target as "existing"
     * @param string|null $conversation_id
     * @param array  $log_context         {action_type, prompt, model, raw_content, conversation_message}
     * @param array|null $forced_target   When set (e.g. heading-scoped generation), every item's
     *                                    target is overridden to this instead of whatever the
     *                                    parsed JSON says — the caller has already validated it.
     * @return array|WP_Error
     */
    private function build_structure_proposal($parsed, $page_id, $valid_heading_terms, $conversation_id, $log_context, $forced_target = null) {
        $headings_in = (isset($parsed['headings']) && is_array($parsed['headings'])) ? $parsed['headings'] : array();
        $items_in    = (isset($parsed['items']) && is_array($parsed['items']))       ? $parsed['items']    : array();
        if (empty($headings_in) && empty($items_in)) {
            return new WP_Error('invalid_response', 'AI did not return any headings or items');
        }

        $batch_id         = wp_generate_uuid4();
        $valid_item_types = array('task', 'note', 'learning', 'spec', 'source');

        // Existing headings by lowercase title → term id, so a target the model names by title
        // (or a "new" heading that duplicates an existing one) still lands under the real heading
        // instead of a duplicate heading or silently falling back to page level.
        $existing_by_title = array();
        foreach ($valid_heading_terms as $vtid) {
            $vterm = get_term((int) $vtid, 'wcp_context');
            if ($vterm && !is_wp_error($vterm)) {
                $existing_by_title[strtolower(trim(html_entity_decode($vterm->name)))] = (int) $vtid;
            }
        }
        $ref_existing = array(); // new-heading ref → existing term id it duplicates

        // New headings → proposals + ref map for the plan tree.
        $headings   = array();
        $ref_titles = array();
        foreach ($headings_in as $h) {
            $title = isset($h['title']) ? sanitize_text_field($h['title']) : '';
            $ref   = isset($h['ref'])   ? sanitize_text_field($h['ref'])   : '';
            if ($title === '' || $ref === '') {
                continue;
            }
            $dup_key = strtolower(trim($title));
            if (isset($existing_by_title[$dup_key])) {
                $ref_existing[$ref] = $existing_by_title[$dup_key];
                continue; // heading already exists — don't propose a duplicate
            }
            $pid  = wp_generate_uuid4();
            set_transient('wcp_proposal_' . $pid, array(
                'proposal_id' => $pid, 'batch_id' => $batch_id, 'action_type' => 'structure_heading',
                'ref' => $ref, 'title' => $title, 'page_id' => $page_id, 'created_at' => current_time('mysql'),
            ), HOUR_IN_SECONDS);
            $ref_titles[$ref] = $title;
            $headings[] = array('proposal_id' => $pid, 'ref' => $ref, 'title' => $title, 'items' => array());
        }

        // Items → proposals with validated targets, grouped for the plan tree.
        $page_items      = array();
        $existing_groups = array();
        foreach ($items_in as $it) {
            $title = isset($it['title']) ? sanitize_text_field($it['title']) : '';
            if ($title === '') {
                continue;
            }
            $content = isset($it['content']) ? wp_kses_post($it['content']) : '';
            $type    = isset($it['item_type']) ? sanitize_key($it['item_type']) : '';
            if (!in_array($type, $valid_item_types, true)) {
                $type = 'task';
            }

            if ($forced_target !== null) {
                $resolved = $forced_target;
            } else {
                $target   = (isset($it['target']) && is_array($it['target'])) ? $it['target'] : array('type' => 'page');
                $ttype    = isset($target['type']) ? $target['type'] : 'page';
                $resolved = array('type' => 'page');
                if ($ttype === 'new' && !empty($target['ref']) && isset($ref_titles[$target['ref']])) {
                    $resolved = array('type' => 'new', 'ref' => sanitize_text_field($target['ref']));
                } elseif ($ttype === 'new' && !empty($target['ref']) && isset($ref_existing[$target['ref']])) {
                    $resolved = array('type' => 'existing', 'id' => $ref_existing[$target['ref']]);
                } elseif ($ttype === 'existing' && !empty($target['id']) && in_array((int) $target['id'], $valid_heading_terms, true)) {
                    $resolved = array('type' => 'existing', 'id' => (int) $target['id']);
                } elseif (!empty($target['title']) && isset($existing_by_title[strtolower(trim($target['title']))])) {
                    $resolved = array('type' => 'existing', 'id' => $existing_by_title[strtolower(trim($target['title']))]);
                }
            }

            $pid = wp_generate_uuid4();
            set_transient('wcp_proposal_' . $pid, array(
                'proposal_id' => $pid, 'batch_id' => $batch_id, 'action_type' => 'structure_item',
                'item' => array('title' => $title, 'content' => $content, 'item_type' => $type),
                'target' => $resolved, 'page_id' => $page_id, 'created_at' => current_time('mysql'),
            ), HOUR_IN_SECONDS);

            $entry = array('proposal_id' => $pid, 'title' => $title, 'content' => $content, 'item_type' => $type);
            if ($resolved['type'] === 'new') {
                foreach ($headings as &$hh) {
                    if ($hh['ref'] === $resolved['ref']) { $hh['items'][] = $entry; break; }
                }
                unset($hh);
            } elseif ($resolved['type'] === 'existing') {
                $tid = $resolved['id'];
                if (!isset($existing_groups[$tid])) {
                    $term = get_term($tid, 'wcp_context');
                    $existing_groups[$tid] = array('term_id' => $tid, 'title' => ($term && !is_wp_error($term)) ? $term->name : 'Heading', 'items' => array());
                }
                $existing_groups[$tid]['items'][] = $entry;
            } else {
                $page_items[] = $entry;
            }
        }

        set_transient('wcp_batch_' . $batch_id, array('page_id' => $page_id, 'conversation_id' => $conversation_id), HOUR_IN_SECONDS);

        if ($conversation_id) {
            WCP_Conversations_Manager::instance()->add_message(
                $conversation_id, 'assistant',
                $log_context['conversation_message'] ?? 'Proposed a structure update for your review',
                array('batch_id' => $batch_id)
            );
        }

        $logger = WCP_AI_Logger::instance();
        $logger->log_action($log_context['action_type'], array(
            'model'           => $log_context['model'],
            'prompt'          => $log_context['prompt'],
            'input_context'   => array('page_id' => $page_id),
            'output'          => $log_context['raw_content'],
            'context_post_id' => $page_id,
        ));

        return array(
            'outcome'  => 'create_structure',
            'batch_id' => $batch_id,
            'plan'     => array(
                'new_headings'    => $headings,
                'existing_groups' => array_values($existing_groups),
                'page_items'      => $page_items,
            ),
            'metadata' => array('model' => $log_context['model']),
        );
    }

    /**
     * Import an uploaded PDF as a reference paper page under Researcher
     * Mode's Library, with one Summary item proposal. AI guardrail: no post
     * is written here; acceptance still goes through execute_proposal()'s
     * dedicated import_pdf_reference branch.
     *
     * The PDF is sent to Claude as a native document block via WCP_AI_Client;
     * do not extract or log base64/PDF contents locally.
     */
    public function summarize_pdf_document($attachment_id, $page_id, $source = array(), $conversation_id = null) {
        set_time_limit(120);
        $user_id = get_current_user_id();
        if (!$user_id) {
            return new WP_Error('auth_error', 'User not authenticated');
        }

        // Importing a PDF always files it under the Library, so this
        // inherently requires Researcher Mode (the page it's invoked from is
        // the "origin" for the References cross-link, not the write target).
        $guard = $this->require_researcher_mode($page_id);
        if (is_wp_error($guard)) {
            return $guard;
        }

        $attachment_id = (int) $attachment_id;
        if (!$attachment_id) {
            return new WP_Error('missing_attachment', 'A PDF attachment is required');
        }

        $filename = sanitize_text_field($source['filename'] ?? 'Uploaded PDF');
        $system_prompt = "You summarise uploaded PDFs for a personal work knowledge base. Return ONLY valid JSON with keys title and content. The title must be concise. The content should be a faithful, useful summary in Markdown-style plain text with: 1) short overview, 2) key points, 3) relevant actions or decisions if present. Do not invent facts. Keep the summary to roughly 400-700 words — this is a reference pointer to the source document, not a reproduction of it; go for the most load-bearing points rather than exhaustive coverage, even for long or dense source documents.";
        $user_message = "PDF filename: {$filename}\n\nRead the attached PDF directly and produce the requested JSON summary.";

        $response = WCP_AI_Client::instance()->request_with_document($system_prompt, $user_message, $attachment_id, 4096, 120);
        if (is_wp_error($response)) {
            return $response;
        }
        if (($response['stop_reason'] ?? null) === 'max_tokens') {
            return new WP_Error('response_truncated', 'The AI response was cut off before it finished. Try a smaller PDF.');
        }

        $parsed = $this->parse_json_response($response['content']);
        if (is_wp_error($parsed)) {
            return $parsed;
        }
        if (empty($parsed['title']) || empty($parsed['content'])) {
            return new WP_Error('invalid_summary', 'AI did not return a title and content for the PDF summary');
        }

        $proposal_id = wp_generate_uuid4();
        $batch_id = wp_generate_uuid4();
        $content = trim($parsed['content']);
        $content .= "\n\nSource: PDF upload — " . $filename;
        if (!empty($source['attachment_url'])) {
            $content .= "\nAttachment: " . esc_url_raw($source['attachment_url']);
        }

        $paper_title = sanitize_text_field($parsed['title']);

        $proposal = array(
            'proposal_id'     => $proposal_id,
            'batch_id'        => $batch_id,
            'index'           => 0,
            'action_type'     => 'import_pdf_reference',
            'item'            => array(
                'title'     => $paper_title,
                'content'   => $content,
                'item_type' => 'reference',
            ),
            'source'          => array(
                'type'           => 'pdf_upload',
                'filename'       => $filename,
                'attachment_id'  => $attachment_id,
                'attachment_url' => esc_url_raw($source['attachment_url'] ?? ''),
                'file_size'      => (int) ($source['file_size'] ?? 0),
                'char_count'     => 0,
                'truncated'      => false,
            ),
            // Import PDF reference contract: creates a new paper page under
            // Researcher Mode's Library (inheriting the paper template's
            // headings), files the summary item under that page's own
            // "Summary" heading, and — if invoked from a page other than
            // Library itself — also associates the item with that origin
            // page under a "References" heading there. Resolved at acceptance
            // time by execute_proposal()'s import_pdf_reference branch.
            'paper_title'     => $paper_title,
            'origin_page_id'  => (int) $page_id,
            'conversation_id' => $conversation_id,
            'page_id'         => $page_id,
            'created_at'      => current_time('mysql'),
        );

        set_transient('wcp_proposal_' . $proposal_id, $proposal, HOUR_IN_SECONDS);
        set_transient('wcp_batch_' . $batch_id, array(
            'proposal_ids'    => array($proposal_id),
            'page_id'         => $page_id,
            'conversation_id' => $conversation_id,
        ), HOUR_IN_SECONDS);

        if ($conversation_id) {
            WCP_Conversations_Manager::instance()->add_message($conversation_id, 'user', 'Uploaded PDF: ' . $filename);
            WCP_Conversations_Manager::instance()->add_message($conversation_id, 'assistant', 'Proposed "' . $paper_title . '" as a new Library reference for your review', array('batch_id' => $batch_id));
        }

        WCP_AI_Logger::instance()->log_action('import_pdf_reference', array(
            'model'           => $response['model'],
            'prompt'          => $filename,
            'input_context'   => array(
                'page_id' => $page_id,
                'source'  => $proposal['source'],
                // Trust guardrail: attachment metadata only; never log base64/document bytes.
            ),
            'output'          => $parsed,
            'context_post_id' => $page_id,
        ));

        return array(
            'outcome'   => 'create_items',
            'proposals' => array($proposal),
            'batch_id'  => $batch_id,
            'metadata'  => array('model' => $response['model'], 'tokens' => $response['usage'] ?? null, 'source' => $proposal['source']),
        );
    }


    /**
     * Splits an uploaded markdown document into a proposed Heading/Item
     * structure on the current page — markdown headings become headings,
     * paragraphs/bullets under them become items. Reuses the exact same
     * proposal shape and review/accept UI as generate_structure().
     * AI guardrail: everything is a proposal — nothing is written here.
     */
    public function split_markdown_document($markdown_content, $page_id, $instructions = '', $conversation_id = null) {
        set_time_limit(120);
        $user_id = get_current_user_id();
        if (!$user_id) {
            return new WP_Error('auth_error', 'User not authenticated');
        }
        if (trim($markdown_content) === '') {
            return new WP_Error('empty_document', 'The uploaded document is empty');
        }

        $max_chars = 1000000; // large docs are split locally (no model limit); was 15000. Matches editor_expand_draft()'s truncation convention
        if (strlen($markdown_content) > $max_chars) {
            $original_length = strlen($markdown_content);
            $markdown_content = mb_substr($markdown_content, 0, $max_chars);
            $markdown_content .= "\n\n[...CONTENT TRUNCATED FOR PROCESSING - Original: " . number_format($original_length) . " chars, Truncated to: " . number_format($max_chars) . " chars...]";
        }

        $page_term_id = $this->page_context_term_id($page_id);
        list($snapshot, $valid_heading_terms) = $this->build_structure_snapshot($page_id, $page_term_id);

        // Large documents can't go through the model: it would have to re-emit the whole text as JSON
        // (far beyond the output cap and the request timeout). The split is mechanical anyway — markdown
        // headings become headings, blocks become items — so do it locally, faithfully and instantly.
        // Still only a proposal: the user reviews and accepts it like any other import.
        if (mb_strlen($markdown_content) > self::SPLIT_MODEL_MAX_CHARS) {
            $parsed = $this->split_markdown_locally($markdown_content);
            if (empty($parsed['items'])) {
                return new WP_Error('empty_document', 'No importable content found in the document');
            }
            if ($conversation_id) {
                WCP_Conversations_Manager::instance()->add_message($conversation_id, 'user', 'Imported document (' . strlen($markdown_content) . ' chars)');
            }
            return $this->build_structure_proposal($parsed, $page_id, $valid_heading_terms, $conversation_id, array(
                'action_type'          => 'split_markdown_document',
                'prompt'               => trim($instructions) . ' [large document: split by markdown structure, no model call]',
                'model'                => 'local-markdown-split',
                'raw_content'          => 'headings=' . count($parsed['headings']) . ' items=' . count($parsed['items']),
                'conversation_message' => 'Proposed a document import for your review (split by the document\'s own headings)',
            ));
        }

        $prompt_builder = WCP_Prompt_Builder::instance();
        $system_prompt  = $prompt_builder->build_system_prompt('split-markdown', $page_id);
        $user_message   = ( trim($instructions) !== '' ? "Instructions: " . trim($instructions) . "\n\n" : '' )
            . "CURRENT PAGE STRUCTURE (use these ids for existing headings):\n" . $snapshot
            . "\n\nDocument to split:\n\n" . $markdown_content;

        $conversation_history = array();
        if ($conversation_id) {
            $cm = WCP_Conversations_Manager::instance();
            foreach ($cm->get_messages($conversation_id, WCP_Conversations_Manager::AI_HISTORY_LIMIT) as $msg) {
                $conversation_history[] = array('role' => $msg['role'], 'content' => $msg['content']);
            }
        }

        $ai_client = WCP_AI_Client::instance();
        $response  = $ai_client->request_with_conversation($system_prompt, $user_message, $conversation_history, 8192, 90);
        if (is_wp_error($response)) {
            return $response;
        }

        if (($response['stop_reason'] ?? null) === 'max_tokens') {
            return new WP_Error(
                'response_truncated',
                'The AI response was cut off before it finished. Try a smaller document.'
            );
        }

        if ($conversation_id) {
            WCP_Conversations_Manager::instance()->add_message($conversation_id, 'user', 'Imported document (' . strlen($markdown_content) . ' chars)');
        }

        $parsed = $this->parse_json_response($response['content']);
        if (is_wp_error($parsed)) {
            if ($conversation_id) {
                WCP_Conversations_Manager::instance()->add_message($conversation_id, 'system', 'Failed to parse AI response: ' . $parsed->get_error_message());
            }
            return $parsed;
        }

        // Everything created from an imported document is provenance-typed
        // 'source' — it represents external source material, not
        // internally-authored task/note/learning/spec content — regardless
        // of what type the AI would otherwise have classified it as.
        if (!empty($parsed['items']) && is_array($parsed['items'])) {
            foreach ($parsed['items'] as &$_imported_item) {
                $_imported_item['item_type'] = 'source';
            }
            unset($_imported_item);
        }

        return $this->build_structure_proposal($parsed, $page_id, $valid_heading_terms, $conversation_id, array(
            'action_type'          => 'split_markdown_document',
            'prompt'               => $instructions,
            'model'                => $response['model'],
            'raw_content'          => $response['content'],
            'conversation_message' => 'Proposed a document import for your review',
        ));
    }

    /** Documents longer than this are split locally instead of by the model. */
    const SPLIT_MODEL_MAX_CHARS = 14000;

    /**
     * Mechanical markdown split used for large imports: each markdown heading becomes a (flat) heading;
     * each paragraph, list entry or table under it becomes one item. Same JSON shape the model returns.
     */
    private function split_markdown_locally($md) {
        $md = str_replace(array("\r\n", "\r"), "\n", $md);
        $headings = array();
        $items    = array();
        $ref      = '';
        $block    = array();
        $in_code  = false;

        $title_of = function ($text) {
            $t = preg_replace('/[*_`#>|]+/', '', $text);
            $t = trim(preg_replace('/\s+/', ' ', $t));
            if (mb_strlen($t) > 90) {
                $cut = mb_substr($t, 0, 90);
                $sp  = mb_strrpos($cut, ' ');
                $t   = ($sp !== false && $sp > 50 ? mb_substr($cut, 0, $sp) : $cut) . '…';
            }
            return $t !== '' ? $t : 'Untitled';
        };
        $flush = function () use (&$block, &$items, &$ref, $title_of) {
            $text = trim(implode("\n", $block));
            $block = array();
            if ($text === '') {
                return;
            }
            $first = strtok($text, "\n");
            $items[] = array(
                'title'   => $title_of($first),
                'content' => $text,
                'target'  => $ref !== '' ? array('type' => 'new', 'ref' => $ref) : array('type' => 'page'),
            );
        };

        foreach (explode("\n", $md) as $line) {
            if (preg_match('/^\s*```/', $line)) {
                $in_code = !$in_code;
                $block[] = $line;
                continue;
            }
            if ($in_code) {
                $block[] = $line;
                continue;
            }
            if (preg_match('/^#{1,6}\s+(.+?)\s*#*\s*$/', $line, $m)) {
                $flush();
                $ref = 'h' . (count($headings) + 1);
                $headings[] = array('ref' => $ref, 'title' => $title_of($m[1]));
                continue;
            }
            if (trim($line) === '') {
                $flush();
                continue;
            }
            // A new bullet / numbered entry starts its own item (unless we're inside a table).
            if (preg_match('/^(?:[-*+]|\d+[.)])\s+/', $line) && !empty($block) && strpos($block[0], '|') !== 0) {
                $flush();
            }
            $block[] = $line;
        }
        $flush();

        return array('headings' => $headings, 'items' => array_map(function ($i) {
            $i['item_type'] = 'source';
            return $i;
        }, $items));
    }

    private function page_context_term_id($page_id) {
        $terms = get_terms(array('taxonomy' => 'wcp_context', 'hide_empty' => false, 'number' => 1,
            'meta_query' => array(array('key' => 'wcp_ref_type', 'value' => 'page'), array('key' => 'wcp_ref_id', 'value' => $page_id))));
        return (!is_wp_error($terms) && !empty($terms)) ? (int) $terms[0]->term_id : 0;
    }

    private function heading_context_term_id($heading_id) {
        $terms = get_terms(array('taxonomy' => 'wcp_context', 'hide_empty' => false, 'number' => 1,
            'meta_query' => array(array('key' => 'wcp_ref_type', 'value' => 'wcp_heading'), array('key' => 'wcp_ref_id', 'value' => $heading_id, 'type' => 'NUMERIC'))));
        return (!is_wp_error($terms) && !empty($terms)) ? (int) $terms[0]->term_id : 0;
    }

    private function find_child_heading_by_title($page_id, $heading_title) {
        $heading_title = sanitize_text_field($heading_title);
        if (!$page_id || $heading_title === '') {
            return 0;
        }

        $headings = get_posts(array(
            'post_type'      => 'wcp_heading',
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'orderby'        => 'menu_order',
            'order'          => 'ASC',
            'meta_query'     => array(
                array('key' => '_wcp_parent_type', 'value' => 'page'),
                array('key' => '_wcp_parent_id', 'value' => (int) $page_id),
            ),
        ));

        foreach ($headings as $heading) {
            if (strcasecmp($heading->post_title, $heading_title) === 0) {
                return (int) $heading->ID;
            }
        }

        return 0;
    }

    /**
     * Find a heading with this title under this page, creating it if absent.
     * Returns the heading's wcp_context term id directly (what every caller
     * actually needs), or 0 on failure.
     */
    private function find_or_create_heading($page_id, $heading_title) {
        $heading_id = $this->find_child_heading_by_title($page_id, $heading_title);

        if (!$heading_id) {
            $next_menu_order = WCP_Post_Types::next_heading_menu_order('page', $page_id);
            $heading_id = wp_insert_post(array(
                'post_type'    => 'wcp_heading',
                'post_title'   => sanitize_text_field($heading_title),
                'post_content' => '',
                'post_status'  => 'publish',
                'post_author'  => get_current_user_id() ?: 1,
                'menu_order'   => $next_menu_order,
            ));
            if (is_wp_error($heading_id)) {
                return 0;
            }
            update_post_meta($heading_id, '_wcp_parent_type', 'page');
            update_post_meta($heading_id, '_wcp_parent_id', $page_id);
            // The initial auto-sync (save_post, fired inside wp_insert_post above)
            // runs before the parent meta above exists, so it doesn't know the
            // real parent yet — sync again now that it does.
            WCP_Taxonomy_Sync::instance()->sync_heading_to_taxonomy($heading_id, get_post($heading_id), true);
            WCP_Post_Types::mark_creator($heading_id, 'copilot');
        }

        return $this->heading_context_term_id((int) $heading_id);
    }

    private function item_titles_for_term($term_id, $limit = 30) {
        if (!$term_id) {
            return array();
        }
        $ids = get_posts(array('post_type' => 'post', 'post_status' => 'publish', 'posts_per_page' => $limit, 'fields' => 'ids',
            'tax_query' => array(array('taxonomy' => 'wcp_context', 'field' => 'term_id', 'terms' => $term_id, 'include_children' => false))));
        return array_map('get_the_title', $ids);
    }

    private function build_structure_snapshot($page_id, $page_term_id) {
        $lines = array();
        $valid = array();
        $page  = get_post($page_id);
        $lines[] = 'PAGE: ' . ($page ? $page->post_title : '');

        $pl = $this->item_titles_for_term($page_term_id);
        $lines[] = 'PAGE-LEVEL ITEMS:' . (empty($pl) ? ' (none)' : '');
        foreach ($pl as $t) {
            $lines[] = '  - ' . $t;
        }

        $headings = get_posts(array('post_type' => 'wcp_heading', 'post_status' => 'publish', 'posts_per_page' => -1,
            'orderby' => 'menu_order', 'order' => 'ASC',
            'meta_query' => array(array('key' => '_wcp_parent_type', 'value' => 'page'), array('key' => '_wcp_parent_id', 'value' => $page_id))));
        foreach ($headings as $h) {
            $tid = $this->heading_context_term_id($h->ID);
            if (!$tid) {
                continue;
            }
            $valid[] = $tid;
            $lines[] = 'HEADING [id:' . $tid . ']: ' . $h->post_title;
            foreach ($this->item_titles_for_term($tid) as $t) {
                $lines[] = '  - ' . $t;
            }
        }

        return array(implode("\n", $lines), $valid);
    }

    /**
     * Generate sub-page proposals under the current page.
     * AI guardrail: pages are proposals only — never written directly.
     */
    public function generate_pages($prompt, $page_id, $context_mode = 'page', $selected_pages = array(), $conversation_id = null, $item_count = 0) {
        $user_id = get_current_user_id();
        if (!$user_id) {
            return new WP_Error('auth_error', 'User not authenticated');
        }

        $context_builder = WCP_Context_Builder::instance();
        $context_data = $context_builder->build_context_by_mode($page_id, $context_mode, array(
            'selected_pages' => $selected_pages,
            'query' => $prompt,
            'include_items' => true,
            'item_limit' => 200,
            'limits' => array(
                'max_chars_per_item' => 100000,
                'max_chars_page_summary' => 100000
            )
        ));

        $prompt_builder = WCP_Prompt_Builder::instance();
        $system_prompt = $prompt_builder->build_system_prompt('generate-pages', $page_id, $item_count);
        $user_message = $prompt_builder->build_user_message($prompt, $context_data);

        $conversation_history = array();
        if ($conversation_id) {
            $conversations_manager = WCP_Conversations_Manager::instance();
            $messages = $conversations_manager->get_messages($conversation_id, WCP_Conversations_Manager::AI_HISTORY_LIMIT);
            foreach ($messages as $msg) {
                $conversation_history[] = array('role' => $msg['role'], 'content' => $msg['content']);
            }
        }

        $ai_client = WCP_AI_Client::instance();
        $response = $ai_client->request_with_conversation($system_prompt, $user_message, $conversation_history, 8192, 90);

        if (is_wp_error($response)) {
            return $response;
        }

        if ($conversation_id) {
            $conversations_manager = WCP_Conversations_Manager::instance();
            $conversations_manager->add_message($conversation_id, 'user', $prompt);
        }

        if (($response['stop_reason'] ?? null) === 'max_tokens') {
            return new WP_Error(
                'response_truncated',
                'The AI response was cut off before it finished (too much content requested at once). Try again with a narrower request.'
            );
        }

        $parsed = $this->parse_json_response($response['content']);
        if (is_wp_error($parsed)) {
            return $parsed;
        }

        if (isset($parsed['title'])) {
            $parsed = array($parsed);
        }

        if (empty($parsed) || !is_array($parsed)) {
            return new WP_Error('invalid_response', 'AI did not return any pages');
        }

        $proposals = array();
        $batch_id = wp_generate_uuid4();

        foreach ($parsed as $index => $page) {
            if (empty($page['title'])) {
                continue;
            }

            $proposal_id = wp_generate_uuid4();
            $proposal = array(
                'proposal_id'    => $proposal_id,
                'batch_id'       => $batch_id,
                'index'          => $index,
                'action_type'    => 'generate_pages',
                'item'           => array(
                    'title'   => sanitize_text_field($page['title']),
                    'content' => isset($page['content']) ? $page['content'] : '',
                ),
                'conversation_id' => $conversation_id,
                'page_id'        => $page_id,
                'created_at'     => current_time('mysql'),
            );

            set_transient('wcp_proposal_' . $proposal_id, $proposal, HOUR_IN_SECONDS);
            $proposals[] = $proposal;
        }

        set_transient('wcp_batch_' . $batch_id, array(
            'proposal_ids'    => array_column($proposals, 'proposal_id'),
            'page_id'         => $page_id,
            'conversation_id' => $conversation_id,
        ), HOUR_IN_SECONDS);

        if ($conversation_id) {
            $conversations_manager = WCP_Conversations_Manager::instance();
            $count = count($proposals);
            $conversations_manager->add_message($conversation_id, 'assistant',
                "Proposed {$count} sub-page(s) for your review",
                array('batch_id' => $batch_id)
            );
        }

        $logger = WCP_AI_Logger::instance();
        $logger->log_action(array(
            'action_type'     => 'generate_pages',
            'user_id'         => $user_id,
            'model'           => $response['model'],
            'prompt'          => $prompt,
            'input_context'   => json_encode(array('context_mode' => $context_mode, 'page_id' => $page_id)),
            'output_snapshot' => json_encode($parsed),
            'context_post_id' => $page_id,
            'accepted_items'  => array(),
            'dismissed_items' => array(),
        ));

        return array(
            'outcome'   => 'create_items',
            'proposals' => $proposals,
            'batch_id'  => $batch_id,
            'metadata'  => array('model' => $response['model'], 'tokens' => $response['usage'] ?? null),
        );
    }

    /**
     * Execute proposal (accept items and create posts)
     *
     * @param string $proposal_id Proposal ID
     * @param array $accepted_items Array of item indices to accept
     * @return array|WP_Error Created post IDs or error
     */
    public function execute_proposal($proposal_id, $accepted_items = array()) {
        // Get current user
        $user_id = get_current_user_id();
        if (!$user_id) {
            return new WP_Error('auth_error', 'User not authenticated');
        }

        // Get proposal from transient
        $proposal = get_transient('wcp_proposal_' . $proposal_id);

        if (!$proposal) {
            return new WP_Error('proposal_not_found', 'Proposal not found or expired. ID: ' . $proposal_id);
        }

        $created_posts = array();
        $debug_info = array();
        $page_id = $proposal['page_id'] ?? 0;

        // Ownership check — one chokepoint for both the single-proposal
        // (decide_proposals) and batch (handle_batch_decision) callers.
        // The target ID is read from the STORED proposal (captured when the
        // proposal was created), never from the current request — the whole
        // point of a proposal is that the write target was fixed at
        // creation time, so checking a request-supplied ID here would
        // validate the wrong object and defeat this entirely.
        //
        // Item-targeting actions check the actual item being edited/nested
        // under — its real author, not whatever page/heading context
        // surfaced it (an item can belong to multiple Pages/Headings; being
        // able to see it in a context you own does not make it yours).
        // Everything else (new heading/page/item) targets the page_id it
        // attaches to. page_id === 0 is a legitimate "site-wide" sentinel
        // elsewhere in this codebase — nothing to own, skip rather than
        // erroring on the coarse edit_posts gate's own territory.
        $proposal_action_type = $proposal['action_type'] ?? '';
        $auth_target_id = null;
        if ($proposal_action_type === 'edit_item' || $proposal_action_type === 'associate_item') {
            $auth_target_id = (int) ($proposal['item_id'] ?? 0);
        } elseif (!empty($proposal['parent_item_id'])) {
            // Nesting under an item: the write target is that item, so check its owner.
            $auth_target_id = (int) $proposal['parent_item_id'];
        } elseif ($proposal_action_type !== 'extract_memories') {
            $auth_target_id = (int) $page_id;
        }
        if ($auth_target_id) {
            $auth = WCP_REST_Auth::require_object($auth_target_id, 'edit_post');
            if (is_wp_error($auth)) {
                return $auth;
            }
        }

        // Find related items (find_related_items): ADD the heading's context
        // term to an existing item. Additive only — the item's other
        // contexts are preserved. Both IDs come from the stored proposal.
        if ($proposal_action_type === 'associate_item') {
            $item_id = (int) ($proposal['item_id'] ?? 0);
            $term_id = (int) ($proposal['context_term_id'] ?? 0);
            $item    = get_post($item_id);
            $term    = get_term($term_id, 'wcp_context');
            if (!$item || $item->post_type !== 'post' || !$term || is_wp_error($term)) {
                delete_transient('wcp_proposal_' . $proposal_id);
                return new WP_Error('invalid_proposal', 'Item or heading no longer exists');
            }
            $current = wp_get_post_terms($item_id, 'wcp_context', array('fields' => 'ids'));
            if (is_wp_error($current)) {
                return $current;
            }
            $current = array_map('intval', $current);
            if (!in_array($term_id, $current, true)) {
                $set = wp_set_post_terms($item_id, array_merge($current, array($term_id)), 'wcp_context');
                if (is_wp_error($set)) {
                    return $set;
                }
            }
            delete_transient('wcp_proposal_' . $proposal_id);
            return array(
                'created_posts' => array(),
                'updated_posts' => array($item_id),
                'message'       => 'Item added to heading',
            );
        }

        // Get or create context term for this page
        $terms = get_terms(array(
            'taxonomy' => 'wcp_context',
            'hide_empty' => false,
            'meta_query' => array(
                array('key' => 'wcp_ref_type', 'value' => 'page'),
                array('key' => 'wcp_ref_id', 'value' => $page_id),
            ),
        ));

        $context_term_id = null;
        if (!empty($terms) && !is_wp_error($terms)) {
            $context_term_id = $terms[0]->term_id;
        }

        // Soft heading routing: proposals may name a preferred child heading
        // (for example suggest-topics -> Objectives, gaps -> Gaps, found
        // references -> References). find_or_create_heading() creates it if the
        // page doesn't have it yet (e.g. an older page predating a template
        // change) rather than silently falling back to page-level context.
        if (!empty($proposal['target_heading'])) {
            $target_heading_term_id = $this->find_or_create_heading($page_id, $proposal['target_heading']);
            if ($target_heading_term_id) {
                $context_term_id = $target_heading_term_id;
                $debug_info['target_heading'] = $proposal['target_heading'];
            }
        }

        // Exact heading chosen at proposal time (generate_items): a term id
        // validated against the page's headings when the proposal was built.
        if (!empty($proposal['target_term_id'])) {
            $context_term_id = (int) $proposal['target_term_id'];
            $debug_info['target_term_id'] = $context_term_id;
        }

        // Check if this is a memory proposal
        if (isset($proposal['action_type']) && $proposal['action_type'] === 'extract_memories') {
            $memory_data = $proposal['memory'];
            $conversation_id = $proposal['conversation_id'] ?? null;

            $memory_manager = WCP_Memory_Manager::instance();
            $post_id = $memory_manager->save_memory($memory_data, $conversation_id);

            if (is_wp_error($post_id)) {
                return $post_id;
            }

            $created_posts[] = $post_id;

            // Delete proposal transient
            delete_transient('wcp_proposal_' . $proposal_id);

            return array(
                'created_posts' => $created_posts,
                'message' => 'Memory saved successfully',
                'debug' => array('memory_id' => $post_id)
            );
        }

        // Handle heading proposals
        if (isset($proposal['action_type']) && $proposal['action_type'] === 'generate_headings') {
            $heading_title = $proposal['item']['title'] ?? '';
            if (empty($heading_title)) {
                return new WP_Error('invalid_proposal', 'Heading proposal is missing a title');
            }

            $heading_id = wp_insert_post(array(
                'post_type'    => 'wcp_heading',
                'post_title'   => sanitize_text_field($heading_title),
                'post_content' => '',
                'post_status'  => 'publish',
                'post_author'  => $user_id,
                'menu_order'   => WCP_Post_Types::next_heading_menu_order('page', $page_id),
            ));

            if (is_wp_error($heading_id)) {
                return $heading_id;
            }

            WCP_Post_Types::mark_creator($heading_id, 'copilot');

            // Link heading to its parent page
            update_post_meta($heading_id, '_wcp_parent_type', 'page');
            update_post_meta($heading_id, '_wcp_parent_id', $page_id);

            // Taxonomy sync fires automatically via save_post hook

            delete_transient('wcp_proposal_' . $proposal_id);

            return array(
                'created_posts' => array($heading_id),
                'message'       => 'Heading created successfully',
                'debug'         => array('heading_id' => $heading_id),
            );
        }

        // Handle page proposals — create as child of the context page
        if (isset($proposal['action_type']) && $proposal['action_type'] === 'generate_pages') {
            $page_title = $proposal['item']['title'] ?? '';
            if (empty($page_title)) {
                return new WP_Error('invalid_proposal', 'Page proposal is missing a title');
            }

            $new_page_id = wp_insert_post(array(
                'post_type'    => 'page',
                'post_title'   => sanitize_text_field($page_title),
                'post_content' => wp_kses_post($proposal['item']['content'] ?? ''),
                'post_status'  => 'publish',
                'post_author'  => $user_id,
                'post_parent'  => $page_id,
            ));

            if (is_wp_error($new_page_id)) {
                return $new_page_id;
            }

            WCP_Post_Types::mark_creator($new_page_id, 'copilot');

            // Apply parent page template if one exists (AI guardrail: template manager owns this)
            $template_manager = WCP_Page_Template_Manager::instance();
            $template = $template_manager->get_template($page_id);
            if ($template) {
                $template_manager->apply_template($new_page_id, $template);
            }

            delete_transient('wcp_proposal_' . $proposal_id);

            return array(
                'created_posts' => array($new_page_id),
                'message'       => 'Page created successfully',
                'debug'         => array('page_id' => $new_page_id, 'parent_id' => $page_id),
            );
        }

        // Handle "import PDF reference" proposals — creates a new paper page
        // under Researcher Mode's Library (inheriting the paper template's
        // headings via the existing page-template save_post hook), files the
        // summary item under that page's own "Summary" heading, and — if
        // invoked from a page other than Library itself — also associates
        // the item with that origin page under a "References" heading there
        // (multi-context: the item keeps BOTH associations, it isn't moved).
        if (isset($proposal['action_type']) && $proposal['action_type'] === 'import_pdf_reference') {
            $paper_title = $proposal['paper_title'] ?? ($proposal['item']['title'] ?? '');
            if (empty($paper_title)) {
                return new WP_Error('invalid_proposal', 'PDF reference proposal is missing a title');
            }

            $library_id = WCP_Researcher_Mode::instance()->get_library_page_id();
            if (!$library_id) {
                return new WP_Error('no_library', 'Researcher mode\'s Library page could not be found. Enable Researcher mode in Settings first.');
            }

            $new_page_id = wp_insert_post(array(
                'post_type'    => 'page',
                'post_title'   => sanitize_text_field($paper_title),
                'post_content' => '', // empty so the page-template save_post hook applies Library's paper template
                'post_status'  => 'publish',
                'post_author'  => $user_id,
                'post_parent'  => $library_id,
            ));
            if (is_wp_error($new_page_id)) {
                return $new_page_id;
            }
            WCP_Post_Types::mark_creator($new_page_id, 'copilot');

            $summary_term_id = $this->find_or_create_heading($new_page_id, 'Summary');

            $item_id = wp_insert_post(array(
                'post_type'    => 'post',
                'post_title'   => sanitize_text_field($proposal['item']['title'] ?? $paper_title),
                'post_content' => wp_kses_post($proposal['item']['content'] ?? ''),
                'post_status'  => 'publish',
                'post_author'  => $user_id,
            ));
            if (is_wp_error($item_id)) {
                return $item_id;
            }
            WCP_Post_Types::mark_creator($item_id, 'copilot');
            wp_set_post_terms($item_id, array('reference'), 'item_type');
            if ($summary_term_id) {
                wp_set_post_terms($item_id, array($summary_term_id), 'wcp_context');
            }

            // Cross-link to the page this was invoked from (if any, and if it
            // isn't Library itself) under a "References" heading there —
            // appended, not replacing the Library association just set above.
            $origin_page_id = (int) ($proposal['origin_page_id'] ?? 0);
            if ($origin_page_id && $origin_page_id !== $library_id) {
                $sources_term_id = $this->find_or_create_heading($origin_page_id, 'References');
                if ($sources_term_id) {
                    $current_terms = wp_get_post_terms($item_id, 'wcp_context', array('fields' => 'ids'));
                    if (!is_wp_error($current_terms) && !in_array($sources_term_id, $current_terms, true)) {
                        wp_set_post_terms($item_id, array_merge($current_terms, array($sources_term_id)), 'wcp_context');
                    }
                }
            }

            if (!empty($proposal['source']) && is_array($proposal['source'])) {
                $source_url = $proposal['source']['attachment_url'] ?? '';
                if ($source_url) {
                    update_post_meta($item_id, '_wcp_source_url', esc_url_raw($source_url));
                }
                update_post_meta($item_id, '_wcp_source_type', sanitize_key($proposal['source']['type'] ?? ''));
                update_post_meta($item_id, '_wcp_source_filename', sanitize_text_field($proposal['source']['filename'] ?? ''));
                update_post_meta($item_id, '_wcp_source_attachment_id', (int) ($proposal['source']['attachment_id'] ?? 0));
                update_post_meta($item_id, '_wcp_source_attachment_url', esc_url_raw($proposal['source']['attachment_url'] ?? ''));
            }

            delete_transient('wcp_proposal_' . $proposal_id);

            return array(
                'created_posts' => array($new_page_id, $item_id),
                'message'       => 'Created "' . $paper_title . '" in Library with a Summary item'
                    . ($origin_page_id && $origin_page_id !== $library_id ? ', linked to References on this page' : ''),
                'debug'         => array('library_id' => $library_id, 'paper_page_id' => $new_page_id, 'item_id' => $item_id, 'origin_page_id' => $origin_page_id),
            );
        }

        // Handle item edit proposals — updates an existing post rather than
        // creating one. AI guardrail: only reached once the user accepts.
        if (isset($proposal['action_type']) && $proposal['action_type'] === 'edit_item') {
            $item_id = (int) ($proposal['item_id'] ?? 0);
            $new     = isset($proposal['item']) ? $proposal['item'] : array();

            if (!$item_id || get_post_type($item_id) !== 'post') {
                return new WP_Error('invalid_proposal', 'Edit proposal refers to a missing item');
            }

            // Stale-write guard (Brainstorm edits carry the post_modified they were
            // based on): refuse rather than overwrite changes made since.
            if (!empty($proposal['base_modified']) && get_post_field('post_modified_gmt', $item_id) !== $proposal['base_modified']) {
                delete_transient('wcp_proposal_' . $proposal_id);
                return new WP_Error('stale_proposal', 'This item changed since the suggestion was made — run it again.');
            }

            $update = array(
                'ID'           => $item_id,
                'post_title'   => sanitize_text_field($new['title'] ?? get_the_title($item_id)),
                'post_content' => wp_kses_post($new['content'] ?? ''),
            );

            $updated = wp_update_post($update, true);
            if (is_wp_error($updated)) {
                return $updated;
            }

            // Move under a heading: swap the item's heading context term(s) for the
            // target's, keeping any page-level/other terms. Only runs once accepted.
            if (!empty($proposal['move_to']['term_id'])) {
                $target_term = (int) $proposal['move_to']['term_id'];
                $current     = wp_get_post_terms($item_id, 'wcp_context');
                $keep        = array();
                if (!is_wp_error($current)) {
                    foreach ($current as $t) {
                        if (get_term_meta($t->term_id, 'wcp_ref_type', true) !== 'wcp_heading') {
                            $keep[] = (int) $t->term_id;
                        }
                    }
                }
                $keep[] = $target_term;
                wp_set_post_terms($item_id, array_values(array_unique($keep)), 'wcp_context');
            }

            delete_transient('wcp_proposal_' . $proposal_id);

            return array(
                'created_posts' => array(),
                'updated_posts' => array($item_id),
                'message'       => 'Item updated successfully',
                'debug'         => array('item_id' => $item_id),
            );
        }

        // Handle both single and multiple item proposals
        $item = isset($proposal['item']) ? $proposal['item'] : null;

        // Enrich web-search-sourced references at accept time (not
        // proposal time — most candidates get discarded, so only fetching
        // full text for the ones actually kept avoids paying that cost for
        // free): re-summarise from the source's full extracted text instead
        // of the short highlight snippet the initial search used. Falls
        // back to the original shallow content on any failure — enrichment
        // is a quality upgrade, not something that should block accepting
        // the reference at all.
        if ($item && ($item['source_type'] ?? '') === 'web_search' && ($item['provider'] ?? 'exa') !== 'openalex' && !empty($item['url']) && ($item['summary_style'] ?? '') !== 'full') {
            // "Summarise content" items already carry a full-text-grounded
            // long-form summary from proposal time — re-running the short
            // relevance-style synthesis here would overwrite it.
            $full_text = WCP_Exa_Client::instance()->get_full_text($item['url']);
            if (!is_wp_error($full_text)) {
                $topic = $item['topic'] ?? get_the_title($page_id);
                $summaries = $this->research_synthesize_finding_summaries(
                    array(array('title' => $item['title'], 'url' => $item['url'], 'snippet' => mb_substr($full_text, 0, 12000))),
                    $topic
                );
                // Excerpts here are verified against the full text (up to 12,000
                // chars) inside the synthesis call. If none verify, keep the
                // proposal-time content rather than overwriting it.
                if (!empty($summaries[0]['excerpts'])) {
                    $domain = wp_parse_url($item['url'], PHP_URL_HOST) ?: $item['url'];
                    // Tag-stripped by format_finding_summary(); sanitize_textarea_field
                    // keeps the "> " blockquote markers.
                    $summary = sanitize_textarea_field($this->format_finding_summary($summaries[0]));
                    // Preserve the original content's trailing Source/Provenance
                    // lines — just replace the excerpt body above them.
                    $rest = preg_replace('/^.*?(\n\nSource:)/s', '$1', $item['content'], 1);
                    $item['content'] = $summary . ($rest !== $item['content'] ? $rest : "\n\nSource: {$domain} — {$item['url']}");

                    // Refresh the split field too — excerpts drawn from the full
                    // text are richer than the proposal-time snippet ones, so the
                    // two-item split (item-level Find References) should use them.
                    $item['summary_content'] = $summary;
                }
            }
        }

        // Find References results become their own Library paper page + Summary
        // item, the same way import_pdf_reference works — a web reference gets
        // a real place to live, not just a bullet under a heading.
        //
        // Item-level Find References (a specific item triggered the search)
        // additionally splits the AI summary into two items instead of one:
        // a general "Summary" (filed only on the Library page) and a second
        // item — what the source actually says about the topic that prompted
        // the search — nested as a real subitem of the triggering item. Page-
        // level Find References keeps the original single-item behaviour
        // (one item, cross-linked to both the Library page and the project's
        // References heading via wcp_context), since there's no single
        // triggering item to nest a topic-item under.
        if ($item && ($item['source_type'] ?? '') === 'web_search' && !empty($item['title']) && !empty($item['content'])) {
            $library_id = WCP_Researcher_Mode::instance()->get_library_page_id();
            if (!$library_id) {
                return new WP_Error('no_library', 'Researcher mode\'s Library page could not be found. Enable Researcher mode in Settings first.');
            }

            $paper_title = $item['title'];
            $domain = !empty($item['url']) ? (wp_parse_url($item['url'], PHP_URL_HOST) ?: $item['url']) : '';
            $source_line = !empty($item['url']) ? "\n\nSource: {$domain} — {$item['url']}" : '';
            $source_url_key = !empty($item['url']) ? esc_url_raw($item['url']) : '';

            // Dedup by source URL — the same reference can legitimately turn
            // up again from a different search (page-level and item-level
            // searches overlapping, or the same URL found twice), and should
            // land on the SAME Library page rather than spawning a duplicate.
            $new_page_id = 0;
            $page_already_existed = false;
            if ($source_url_key) {
                $existing_pages = get_posts(array(
                    'post_type'      => 'page',
                    'post_parent'    => $library_id,
                    'meta_key'       => '_wcp_source_url',
                    'meta_value'     => $source_url_key,
                    'posts_per_page' => 1,
                    'post_status'    => 'any',
                ));
                if (!empty($existing_pages)) {
                    $new_page_id = $existing_pages[0]->ID;
                    $page_already_existed = true;
                }
            }

            if (!$new_page_id) {
                $new_page_id = wp_insert_post(array(
                    'post_type'    => 'page',
                    'post_title'   => sanitize_text_field($paper_title),
                    'post_content' => '', // empty so the page-template save_post hook applies Library's paper template
                    'post_status'  => 'publish',
                    'post_author'  => $user_id,
                    'post_parent'  => $library_id,
                ));
                if (is_wp_error($new_page_id)) {
                    return $new_page_id;
                }
                WCP_Post_Types::mark_creator($new_page_id, 'copilot');
                if ($source_url_key) {
                    update_post_meta($new_page_id, '_wcp_source_url', $source_url_key);
                }
            }

            // "Summarise content" items live under their own "Full summary"
            // heading, separate from the default "Summary" (describe
            // relevance) heading — both can coexist on the same paper page.
            $is_full_summary = ($item['summary_style'] ?? '') === 'full';
            $summary_heading_name = $is_full_summary ? 'Full summary' : 'Summary';
            $summary_term_id = $this->find_or_create_heading($new_page_id, $summary_heading_name);
            $created_posts = $page_already_existed ? array() : array($new_page_id);

            // Summary item — created once per page (per heading). If the page
            // already existed, reuse its existing Summary/Full-summary item
            // rather than adding a second, near-identical one under the same
            // heading.
            $summary_item_id = 0;
            if ($page_already_existed && $summary_term_id) {
                $existing_summary_items = get_posts(array(
                    'post_type'      => 'post',
                    'posts_per_page' => 1,
                    'post_status'    => 'any',
                    'tax_query'      => array(array('taxonomy' => 'wcp_context', 'field' => 'term_id', 'terms' => $summary_term_id)),
                ));
                if (!empty($existing_summary_items)) {
                    $summary_item_id = $existing_summary_items[0]->ID;
                }
            }

            if (!$summary_item_id) {
                // The reference item holds the verbatim excerpts (+ glosses),
                // not a "why it's relevant" blurb. Falls back to the combined
                // content so this never ships a blank item. $item['content']
                // already ends in its own "Source:" line, so only the
                // summary_content path needs $source_line appended.
                //
                // No wp_kses_post() here: the text was tag-stripped when it was
                // built (sanitize_textarea_field), and kses would rewrite the
                // "> " blockquote markers as "&gt;", breaking the markdown.
                $summary_body = !empty($item['summary_content']) ? $item['summary_content'] . $source_line : $item['content'];
                $summary_item_id = wp_insert_post(array(
                    'post_type'    => 'post',
                    'post_title'   => sanitize_text_field($paper_title),
                    'post_content' => $summary_body,
                    'post_status'  => 'publish',
                    'post_author'  => $user_id,
                ));
                if (is_wp_error($summary_item_id)) {
                    return $summary_item_id;
                }
                WCP_Post_Types::mark_creator($summary_item_id, 'copilot');
                wp_set_post_terms($summary_item_id, array('reference'), 'item_type');
                if ($summary_term_id) {
                    wp_set_post_terms($summary_item_id, array($summary_term_id), 'wcp_context');
                }
                if ($source_url_key) {
                    update_post_meta($summary_item_id, '_wcp_source_url', $source_url_key);
                }
                update_post_meta($summary_item_id, '_wcp_source_type', 'web_search');
                $created_posts[] = $summary_item_id;
            }

            $parent_item_id_for_ref = (int) ($proposal['parent_item_id'] ?? 0);

            if ($parent_item_id_for_ref && !empty($item['summary_content'])) {
                // Dedup scoped to (triggering item, source URL) — the same
                // source can still get its own topic item under a DIFFERENT
                // triggering item (that's a legitimate, separate association),
                // just not a second one under the same item.
                $existing_topic_item = false;

                // Writing-mode phrase: find-or-create the phrase item here, at accept
                // time (never at highlight/search time), as a child of the paragraph.
                $phrase_item_id = 0;
                $phrase_text = trim((string) ($proposal['phrase'] ?? ''));
                if ($phrase_text !== '') {
                    // The reference→phrase link is a wcp-graph edge; fail closed
                    // before writing anything if that add-on isn't active.
                    if (!class_exists('WCPG_Graph_Repository')) {
                        return new WP_Error('graph_missing', 'Saving a reference against a phrase needs the Work Copilot Graph plugin (wcp-graph) to be active.', array('status' => 400));
                    }
                    $phrase_item_id = $this->find_or_create_phrase_item($parent_item_id_for_ref, $phrase_text, (int) ($proposal['phrase_start'] ?? 0), $user_id);
                }

                if ($source_url_key) {
                    // With a phrase, the same source may attach to a different phrase
                    // of the same paragraph, so dedup keys on (paragraph, URL, phrase).
                    $existing_subitems = get_posts(array(
                        'post_type'      => 'post',
                        'post_parent'    => $parent_item_id_for_ref,
                        'posts_per_page' => -1,
                        'post_status'    => 'any',
                        'fields'         => 'ids',
                        'meta_query'     => array(
                            array('key' => '_wcp_source_url', 'value' => $source_url_key),
                        ),
                    ));
                    foreach ($existing_subitems as $existing_id) {
                        $linked_anchors = $this->reference_anchor_ids($existing_id);
                        // Phrase save: a duplicate only if this source is already
                        // linked to THIS phrase. Plain save: only if it has no phrase link.
                        if ($phrase_item_id ? in_array($phrase_item_id, $linked_anchors, true) : empty($linked_anchors)) {
                            $existing_topic_item = true;
                            break;
                        }
                    }
                }

                if (!$existing_topic_item) {
                    $topic_item_id = wp_insert_post(array(
                        'post_type'    => 'post',
                        'post_title'   => sanitize_text_field($paper_title),
                        // Not wp_kses_post(): summary_content is already tag-stripped,
                        // and kses would turn the "> " blockquote markers into "&gt;".
                        'post_content' => $item['summary_content'] . $source_line,
                        'post_status'  => 'publish',
                        'post_author'  => $user_id,
                        'post_parent'  => $parent_item_id_for_ref,
                    ));
                    if (!is_wp_error($topic_item_id)) {
                        WCP_Post_Types::mark_creator($topic_item_id, 'copilot');
                        // A 'note', not 'reference' — this item is this
                        // source's bearing on the specific triggering item,
                        // not the reference record itself (that's the
                        // Summary item, on the Library page).
                        wp_set_post_terms($topic_item_id, array('note'), 'item_type');
                        $parent_context_ids = wp_get_post_terms($parent_item_id_for_ref, 'wcp_context', array('fields' => 'ids'));
                        if (!is_wp_error($parent_context_ids) && !empty($parent_context_ids)) {
                            wp_set_post_terms($topic_item_id, $parent_context_ids, 'wcp_context');
                        }
                        if ($source_url_key) {
                            update_post_meta($topic_item_id, '_wcp_source_url', $source_url_key);
                        }
                        update_post_meta($topic_item_id, '_wcp_source_type', 'web_search');
                        // The topic item is filed under the triggering item's page,
                        // not the Library, so remember its paper page for the
                        // "View in Library" link.
                        update_post_meta($topic_item_id, '_wcp_library_page_id', (int) $new_page_id);
                        if ($phrase_item_id) {
                            // Edge direction is always reference → anchor ("this source
                            // discusses that phrase"); the inverse is read from the
                            // anchor's inbound edges, never stored twice.
                            $edge = WCPG_Graph_Repository::instance()->add_edge($topic_item_id, 'discusses', $phrase_item_id);
                            if (is_wp_error($edge)) {
                                // Without the link this topic item is an orphan
                                // the user never asked for, and reporting success
                                // would hide that the phrase got no reference.
                                // Remove it and fail; the Library page and
                                // Summary item stay (they are valid on their
                                // own), so a retry only redoes this step.
                                wp_delete_post($topic_item_id, true);
                                return new WP_Error(
                                    'phrase_link_failed',
                                    sprintf(
                                        '"%s" was added to the Library, but could not be linked to the phrase "%s": %s',
                                        $paper_title,
                                        (string) get_post_meta($phrase_item_id, '_wcp_anchor_text', true),
                                        $edge->get_error_message()
                                    )
                                );
                            }
                            $debug_info['edge_id'] = $edge['id'];
                        }
                        $created_posts[] = $topic_item_id;
                    }
                }
            } elseif ($context_term_id) {
                // Page-level Find References: original single-item cross-link
                // behaviour — associate the Summary item with the project's
                // References heading too (multi-context, not moved).
                $current_terms = wp_get_post_terms($summary_item_id, 'wcp_context', array('fields' => 'ids'));
                if (!is_wp_error($current_terms) && !in_array($context_term_id, $current_terms, true)) {
                    wp_set_post_terms($summary_item_id, array_merge($current_terms, array($context_term_id)), 'wcp_context');
                }
            }

            delete_transient('wcp_proposal_' . $proposal_id);

            if (empty($created_posts)) {
                $message = '"' . $paper_title . '" already exists in Library — nothing new to add.';
            } elseif ($page_already_existed) {
                $message = 'Added to the existing "' . $paper_title . '" Library page'
                    . (in_array($topic_item_id ?? 0, $created_posts, true) ? ', with a topic item under the source' : '.');
            } else {
                $message = 'Created "' . $paper_title . '" in Library'
                    . (count($created_posts) > 2 ? ', with a Summary item and a topic item under the source' : ' with a Summary item');
            }

            return array(
                'created_posts' => $created_posts,
                'message'       => $message,
                'debug'         => array('library_id' => $library_id, 'paper_page_id' => $new_page_id, 'page_already_existed' => $page_already_existed, 'created_posts' => $created_posts),
            );
        }

        // Debug: log what we found
        $debug_info['proposal_id'] = $proposal_id;
        $debug_info['has_item'] = !empty($item);
        $debug_info['item_keys'] = $item ? array_keys($item) : array();
        $debug_info['has_title'] = !empty($item['title']);
        $debug_info['has_content'] = !empty($item['content']);

        if (!empty($item['title']) && !empty($item['content'])) {
            $parent_item_id = (int) ($proposal['parent_item_id'] ?? 0);

            $insert_args = array(
                'post_type' => 'post',
                'post_title' => sanitize_text_field($item['title']),
                'post_content' => wp_kses_post($item['content']),
                'post_status' => 'publish',
                'post_author' => $user_id,
            );
            if ($parent_item_id) {
                $insert_args['post_parent'] = $parent_item_id;
            }
            $post_id = wp_insert_post($insert_args);

            if (!is_wp_error($post_id)) {
                WCP_Post_Types::mark_creator($post_id, 'copilot');

                if ($parent_item_id) {
                    // Nests as a real subitem of the item that produced this
                    // proposal (e.g. found references) — inherits that
                    // item's own context rather than the page/target_heading
                    // resolution above, matching /items/create's existing
                    // post_parent-inheritance convention.
                    $parent_context_ids = wp_get_post_terms($parent_item_id, 'wcp_context', array('fields' => 'ids'));
                    if (!is_wp_error($parent_context_ids) && !empty($parent_context_ids)) {
                        wp_set_post_terms($post_id, $parent_context_ids, 'wcp_context');
                    }
                } elseif ($context_term_id) {
                    // Add to context if term exists
                    wp_set_post_terms($post_id, array($context_term_id), 'wcp_context');
                }

                // Set item type if provided
                if (!empty($item['item_type'])) {
                    wp_set_post_terms($post_id, array($item['item_type']), 'item_type');
                }

                // Set tags if provided by proposal-generating actions (research chips,
                // generic generate flows, etc.). Existing flows that omit tags are unchanged.
                if (!empty($item['tags']) && is_array($item['tags'])) {
                    wp_set_post_terms($post_id, array_map('sanitize_text_field', $item['tags']), 'post_tag');
                }

                // Populate the same _wcp_source_url field the Raindrop/CSV
                // importers and section-duplication already use — it's read
                // by item-row.php to render the ↗ source-link icon, so any
                // item with a real source URL gets that UI for free.
                $source_url = $item['url'] ?? ($proposal['source']['attachment_url'] ?? '');
                if ($source_url) {
                    update_post_meta($post_id, '_wcp_source_url', esc_url_raw($source_url));
                }
                // Items that carry their own source_type (e.g. research_find_references'
                // web results) but no top-level proposal['source'] block still need
                // _wcp_source_type set — used to distinguish PDF vs web sources in the UI.
                if (!empty($item['source_type'])) {
                    update_post_meta($post_id, '_wcp_source_type', sanitize_key($item['source_type']));
                }

                // Preserve source/provenance metadata for accepted AI proposals
                // (e.g. uploaded PDF summaries) without changing the ItemPost model.
                if (!empty($proposal['source']) && is_array($proposal['source'])) {
                    update_post_meta($post_id, '_wcp_source_type', sanitize_key($proposal['source']['type'] ?? ''));
                    update_post_meta($post_id, '_wcp_source_filename', sanitize_text_field($proposal['source']['filename'] ?? ''));
                    update_post_meta($post_id, '_wcp_source_attachment_id', (int) ($proposal['source']['attachment_id'] ?? 0));
                    update_post_meta($post_id, '_wcp_source_attachment_url', esc_url_raw($proposal['source']['attachment_url'] ?? ''));
                    update_post_meta($post_id, '_wcp_source_char_count', (int) ($proposal['source']['char_count'] ?? 0));
                    update_post_meta($post_id, '_wcp_source_truncated', !empty($proposal['source']['truncated']) ? '1' : '0');
                }

                $created_posts[] = $post_id;
                $debug_info['post_created'] = $post_id;
            } else {
                $debug_info['insert_error'] = $post_id->get_error_message();
            }
        } else {
            $debug_info['skip_reason'] = 'Missing title or content';
        }

        // Delete proposal transient
        delete_transient('wcp_proposal_' . $proposal_id);

        // Update AI action log with accepted items
        global $wpdb;
        $table = $wpdb->prefix . 'wcp_ai_actions';

        // Find recent action for this proposal (within last hour).
        // 'generate-multiple' is a proposal-level label only; generate_items()
        // logs it under action_type 'generate_items', so the search must remap.
        // Actions added since (e.g. summarize_pdf_document) log under their own
        // exact action_type and must NOT be remapped, or this lookup can never
        // match the row it's trying to backfill accepted_items onto.
        $action_type_search = $proposal_action_type;
        if (empty($action_type_search) || $proposal_action_type === 'generate-multiple') {
            $action_type_search = 'generate_items';
        }

        $action = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $table
            WHERE context_post_id = %d
            AND action_type = %s
            AND timestamp > DATE_SUB(NOW(), INTERVAL 1 HOUR)
            ORDER BY timestamp DESC LIMIT 1",
            $page_id,
            $action_type_search
        ));

        if ($action) {
            $wpdb->update(
                $table,
                array('accepted_items' => json_encode($created_posts)),
                array('id' => $action->id),
                array('%s'),
                array('%d')
            );
        }

        return array(
            'created_posts' => $created_posts,
            'message' => sprintf('Created %d item(s)', count($created_posts)),
            'debug' => $debug_info
        );
    }

    /**
     * Parse JSON from AI response (handles markdown code blocks)
     *
     * @param string $response AI response text
     * @return array|WP_Error Parsed JSON or error
     */
    public function parse_json_response($response) {
        $original = $response;

        // Remove markdown code blocks if present
        $response = preg_replace('/```json\s*/i', '', $response);
        $response = preg_replace('/```\s*/', '', $response);
        $response = trim($response);

        // Try to find JSON array first (for generate-multiple)
        $json_start_array = strpos($response, '[');
        $json_start_object = strpos($response, '{');

        if ($json_start_array === false && $json_start_object === false) {
            return new WP_Error('no_json', 'No JSON found in response. Raw: ' . substr($original, 0, 200), array('raw' => $original));
        }

        // Determine if we're looking for array or object
        $is_array = ($json_start_array !== false && ($json_start_object === false || $json_start_array < $json_start_object));

        if ($is_array) {
            // Extract array - find matching closing bracket
            $json_text = substr($response, $json_start_array);
            // Find the last ] in the response
            $last_bracket = strrpos($json_text, ']');
            if ($last_bracket !== false) {
                $json_text = substr($json_text, 0, $last_bracket + 1);
            }
        } else {
            // Extract object - find matching closing brace
            $json_text = substr($response, $json_start_object);
            $last_brace = strrpos($json_text, '}');
            if ($last_brace !== false) {
                $json_text = substr($json_text, 0, $last_brace + 1);
            }
        }

        // Clean up common issues
        $json_text = preg_replace('/,\s*([}\]])/', '$1', $json_text); // Remove trailing commas

        // Decode JSON
        $parsed = json_decode($json_text, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            // AI responses (e.g. multi-line Gherkin/BDD statements) often contain raw
            // newlines/tabs inside string values, which is invalid JSON. Escape them
            // without touching whitespace that's actually between tokens.
            $json_text = $this->escape_raw_control_chars_in_json_strings($json_text);
            $parsed = json_decode($json_text, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                // Last resort: strip any remaining control characters entirely.
                $json_text = preg_replace('/[\x00-\x1F\x7F]/u', '', $json_text);
                $parsed = json_decode($json_text, true);

                if (json_last_error() !== JSON_ERROR_NONE) {
                    return new WP_Error(
                        'json_parse_error',
                        'Failed to parse JSON: ' . json_last_error_msg() . '. Extract attempted: ' . substr($json_text, 0, 100)
                    );
                }
            }
        }

        return $parsed;
    }

    /**
     * Escape raw newline/tab/carriage-return characters that appear inside
     * JSON string literals, leaving structural whitespace (between tokens)
     * untouched. This fixes the common case where an AI response embeds a
     * literal line break in a string value instead of using \n.
     *
     * @param string $json_text Candidate JSON text
     * @return string JSON text with control chars inside strings escaped
     */
    private function escape_raw_control_chars_in_json_strings($json_text) {
        $result = '';
        $in_string = false;
        $escaped = false;
        $len = strlen($json_text);

        for ($i = 0; $i < $len; $i++) {
            $char = $json_text[$i];

            if ($in_string) {
                if ($escaped) {
                    $result .= $char;
                    $escaped = false;
                    continue;
                }

                if ($char === '\\') {
                    $result .= $char;
                    $escaped = true;
                    continue;
                }

                if ($char === '"') {
                    $in_string = false;
                    $result .= $char;
                    continue;
                }

                if ($char === "\n") {
                    $result .= '\\n';
                    continue;
                }
                if ($char === "\r") {
                    $result .= '\\r';
                    continue;
                }
                if ($char === "\t") {
                    $result .= '\\t';
                    continue;
                }

                $result .= $char;
                continue;
            }

            if ($char === '"') {
                $in_string = true;
            }
            $result .= $char;
        }

        return $result;
    }

    /**
     * Extract memories from conversation
     *
     * @param string $conversation_id Conversation ID
     * @return array|WP_Error Result with memory proposals or error
     */
    public function extract_memories_action($conversation_id) {
        $memory_manager = WCP_Memory_Manager::instance();
        return $memory_manager->extract_memories($conversation_id);
    }

    /**
     * Summarize page content for compact context representation
     *
     * @param int $page_id Page ID to summarize
     * @return array|WP_Error Result with summary or error
     */
    public function summarize_page($page_id) {
        // Get current user
        $user_id = get_current_user_id();
        if (!$user_id) {
            return new WP_Error('auth_error', 'User not authenticated');
        }

        // Get page
        $page = get_post($page_id);
        if (!$page || $page->post_type !== 'page') {
            return new WP_Error('invalid_page', 'Invalid page ID');
        }

        // Get page headings for structural context (with error handling)
        $heading_titles = array();
        try {
            $headings_query = new WP_Query(array(
                'post_type' => 'wcp_heading',
                'post_status' => 'publish',
                'posts_per_page' => 20, // Limit for performance
                'meta_query' => array(
                    'relation' => 'AND',
                    array('key' => '_wcp_parent_id', 'value' => $page_id, 'compare' => '='),
                    array('key' => '_wcp_parent_type', 'value' => 'page', 'compare' => '=')
                ),
                'orderby' => 'menu_order',
                'order' => 'ASC',
                'fields' => 'ids'
            ));

            if (!is_wp_error($headings_query) && !empty($headings_query->posts)) {
                foreach ($headings_query->posts as $heading_id) {
                    $heading = get_post($heading_id);
                    if ($heading) {
                        $heading_titles[] = $heading->post_title;
                    }
                }
            }
        } catch (Exception $e) {
            error_log('WCP: Error getting headings for summarization: ' . $e->getMessage());
        }

        // Build prompt
        $prompt_builder = WCP_Prompt_Builder::instance();
        $system_prompt = "You are a summarization assistant. Create a concise summary (500-1000 characters) that captures the key themes, objectives, and purpose of the page content. Focus on what's important for understanding the context, not every detail.";

        $user_message = "Page Title: {$page->post_title}\n\n";
        if (!empty($heading_titles)) {
            $user_message .= "Page Structure (Headings):\n- " . implode("\n- ", $heading_titles) . "\n\n";
        }
        $user_message .= "Page Content:\n{$page->post_content}\n\n";
        $user_message .= "Please provide a 500-1000 character summary of this page.";

        // Call AI
        $ai_client = WCP_AI_Client::instance();
        $response = $ai_client->request_with_conversation(
            $system_prompt,
            $user_message,
            array(), // No conversation history
            1000,    // Max tokens for summary
            90
        );

        if (is_wp_error($response)) {
            return $response;
        }

        $summary = trim($response['content']);

        // Enforce max length
        if (strlen($summary) > 1000) {
            $summary = substr($summary, 0, 997) . '...';
        }

        // Save summary to page meta
        update_post_meta($page_id, '_wcp_page_compact_summary', $summary);
        update_post_meta($page_id, '_wcp_summary_generated_at', current_time('mysql'));

        // Log AI action
        $logger = WCP_AI_Logger::instance();
        $logger->log_action(array(
            'action_type' => 'summarize_page',
            'user_id' => $user_id,
            'model' => $response['model'],
            'prompt' => 'Summarize page: ' . $page->post_title,
            'input_context' => json_encode(array(
                'page_title' => $page->post_title,
                'content_length' => strlen($page->post_content),
                'heading_count' => count($heading_titles)
            )),
            'output_snapshot' => $summary,
            'context_post_id' => $page_id,
            'accepted_items' => array(),
            'dismissed_items' => array()
        ));

        return array(
            'success' => true,
            'summary' => $summary,
            'generated_at' => current_time('mysql'),
            'metadata' => array(
                'model' => $response['model'],
                'tokens' => $response['usage'] ?? null,
                'original_length' => strlen($page->post_content),
                'summary_length' => strlen($summary)
            )
        );
    }

    /**
     * Plan a goal: understand the user's intent and propose action items.
     * AI guardrail: nothing is written to the database here — caller handles creation.
     *
     * @param string $goal_description What the user wants to achieve
     * @param int    $page_id          Page providing context (mission, existing work)
     * @return array|WP_Error { understanding, action_items, action_id }
     */
    public function plan_goal( $goal_description, $page_id ) {
        $user_id = get_current_user_id();
        if ( ! $user_id ) {
            return new WP_Error( 'auth_error', 'User not authenticated' );
        }

        $context_builder = WCP_Context_Builder::instance();
        $item_char_limit = 100000;
        $context_data    = $context_builder->build_hierarchical_context( $page_id, array(
            'include_items' => true,
            'item_limit'    => 200,
            'limits'        => array(
                'max_chars_per_item'      => $item_char_limit,
                'max_chars_page_summary'  => 100000,
            ),
        ) );

        // Detect which items were truncated so the UI can warn the user
        $truncated_items = array();
        foreach ( $context_data['items'] as $item ) {
            $len = strlen( wp_strip_all_tags( $item['content'] ) );
            if ( $len > $item_char_limit ) {
                $truncated_items[] = array(
                    'title'      => $item['title'],
                    'actual_len' => $len,
                    'limit'      => $item_char_limit,
                );
            }
        }

        $prompt_builder = WCP_Prompt_Builder::instance();
        $system_prompt  = $prompt_builder->build_system_prompt( 'plan-goal', $page_id );
        $user_message   = $prompt_builder->build_user_message( $goal_description, $context_data );

        $ai_client = WCP_AI_Client::instance();
        $response  = $ai_client->request_with_conversation( $system_prompt, $user_message, array(), 2048, 60 );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $parsed = $this->parse_json_response( $response['content'] );
        if ( is_wp_error( $parsed ) ) {
            return $parsed;
        }

        if ( empty( $parsed['understanding'] ) || empty( $parsed['action_items'] ) ) {
            return new WP_Error( 'invalid_response', 'AI did not return a valid goal plan' );
        }

        $logger    = WCP_AI_Logger::instance();
        $action_id = $logger->log_action( 'plan_goal', array(
            'model'          => $response['model'] ?? WCP_AI_Client::instance()->effective_model(),
            'prompt'         => $goal_description,
            'input_context'  => $context_data,
            'output'         => $parsed,
            'context_post_id' => $page_id,
        ) );

        return array(
            'success'         => true,
            'understanding'   => sanitize_textarea_field( $parsed['understanding'] ),
            'action_items'    => array_values( array_filter( array_map( function( $item ) {
                $title = sanitize_text_field( $item['title'] ?? '' );
                if ( empty( $title ) ) return null;
                return array(
                    'title'   => $title,
                    'content' => sanitize_textarea_field( $item['content'] ?? '' ),
                );
            }, (array) $parsed['action_items'] ) ) ),
            'action_id'       => $action_id,
            'truncated_items' => $truncated_items,
        );
    }

    /**
     * Route an 'auto' action by detecting intent from the prompt via keyword matching.
     * Returns an array: ['action' => string, 'item_count' => int]
     */
    public function auto_route( $prompt ) {
        $lower = mb_strtolower( $prompt );

        // Extract explicit item count from prompt ("generate 5 items", "create 3 tasks")
        $item_count = 0;
        if ( preg_match( '/\b(\d+)\s+(?:items?|tasks?|headings?|pages?|sub-?pages?)\b/i', $prompt, $m ) ) {
            $item_count = (int) $m[1];
        }

        if ( preg_match( '/\b(rewrite|re-write)\b.*\b(page|content)\b|\b(rewrite|re-write)\s+this\b/i', $lower ) ) {
            return array( 'action' => 'rewrite_content', 'item_count' => 0 );
        }
        if ( preg_match( '/\b(append|add to|extend|add content)\b.*\b(page|content)\b/i', $lower ) ) {
            return array( 'action' => 'append_content', 'item_count' => 0 );
        }
        if ( preg_match( '/\b(generate|create|suggest|add|produce)\b.{0,30}\b(headings?|sections?)\b/i', $lower ) ) {
            return array( 'action' => 'generate_headings', 'item_count' => $item_count );
        }
        if ( preg_match( '/\b(generate|create|suggest|add|produce)\b.{0,30}\b(sub-?pages?|child pages?)\b/i', $lower ) ) {
            return array( 'action' => 'generate_pages', 'item_count' => $item_count );
        }
        if ( preg_match( '/\b(generate|create|suggest|add|produce)\b.{0,30}\b(items?|tasks?|notes?|actions?)\b/i', $lower ) ) {
            return array( 'action' => 'generate_items', 'item_count' => $item_count );
        }

        return array( 'action' => 'chat', 'item_count' => 0 );
    }

    /**
     * Rewrite the page's post_content based on the user's instruction.
     * Returns a content proposal stored in a transient (human-in-the-loop).
     */
    public function rewrite_page_content( $prompt, $page_id, $context_mode = 'page', $selected_pages = array() ) {
        $page = get_post( $page_id );
        if ( ! $page ) return new WP_Error( 'not_found', 'Page not found' );

        $context_builder = WCP_Context_Builder::instance();
        $context_data = $context_builder->build_context_by_mode( $page_id, $context_mode, array(
            'selected_pages' => $selected_pages,
            'query' => $prompt,
            'include_items' => true,
            'item_limit'    => 200,
        ) );

        $prompt_builder = WCP_Prompt_Builder::instance();
        $system_prompt  = $prompt_builder->build_system_prompt( 'rewrite_content', $page_id );

        $existing = $page->post_content ? "\n\nCurrent page content:\n" . wp_strip_all_tags( $page->post_content ) : '';
        $user_message = $prompt_builder->build_user_message( $prompt . $existing, $context_data );

        $ai_client = WCP_AI_Client::instance();
        $response  = $ai_client->request_with_conversation( $system_prompt, $user_message, array(), 4096, 90 );
        if ( is_wp_error( $response ) ) return $response;

        $proposal_id = wp_generate_uuid4();
        set_transient( 'wcp_content_proposal_' . $proposal_id, array(
            'mode'    => 'rewrite',
            'page_id' => $page_id,
            'content' => $response['content'],
        ), HOUR_IN_SECONDS );

        $logger = WCP_AI_Logger::instance();
        $action_id = $logger->log_action( 'rewrite_content', $prompt, array( 'page_id' => $page_id ), $response['content'] );

        return array(
            'outcome'     => 'content_proposal',
            'mode'        => 'rewrite',
            'proposal_id' => $proposal_id,
            'content'     => $response['content'],
            'action_id'   => $action_id,
        );
    }

    /**
     * Generate content to append to the page's post_content.
     * Returns a content proposal stored in a transient (human-in-the-loop).
     */
    public function append_page_content( $prompt, $page_id, $context_mode = 'page', $selected_pages = array() ) {
        $page = get_post( $page_id );
        if ( ! $page ) return new WP_Error( 'not_found', 'Page not found' );

        $context_builder = WCP_Context_Builder::instance();
        $context_data = $context_builder->build_context_by_mode( $page_id, $context_mode, array(
            'selected_pages' => $selected_pages,
            'query' => $prompt,
            'include_items' => true,
            'item_limit'    => 200,
        ) );

        $prompt_builder = WCP_Prompt_Builder::instance();
        $system_prompt  = $prompt_builder->build_system_prompt( 'append_content', $page_id );

        $existing = $page->post_content ? "\n\nExisting page content:\n" . wp_strip_all_tags( $page->post_content ) : '';
        $user_message = $prompt_builder->build_user_message( $prompt . $existing, $context_data );

        $ai_client = WCP_AI_Client::instance();
        $response  = $ai_client->request_with_conversation( $system_prompt, $user_message, array(), 4096, 90 );
        if ( is_wp_error( $response ) ) return $response;

        $proposal_id = wp_generate_uuid4();
        set_transient( 'wcp_content_proposal_' . $proposal_id, array(
            'mode'    => 'append',
            'page_id' => $page_id,
            'content' => $response['content'],
        ), HOUR_IN_SECONDS );

        $logger = WCP_AI_Logger::instance();
        $action_id = $logger->log_action( 'append_content', $prompt, array( 'page_id' => $page_id ), $response['content'] );

        return array(
            'outcome'     => 'content_proposal',
            'mode'        => 'append',
            'proposal_id' => $proposal_id,
            'content'     => $response['content'],
            'action_id'   => $action_id,
        );
    }

    /**
     * Actions the intent router may suggest, with the chip label shown to the user.
     * Deliberately excludes anything that cannot run from a bare typed prompt
     * (file imports, modals, onboarding, and actions needing item_ids/heading_id).
     *
     * @param bool $embedded True for the site-level (homepage) widget.
     * @return array id => array('label' => string, 'desc' => string)
     */
    private function route_intent_menu( $embedded ) {
        if ( $embedded ) {
            return array(
                'web_search'          => array( 'label' => 'Web search', 'desc' => 'Search the web for current information and answer.' ),
                'taxonomy_outline'    => array( 'label' => 'Taxonomy outline', 'desc' => 'Outline the whole corpus structure.' ),
                'mission_priorities'  => array( 'label' => '5 things for my mission', 'desc' => 'Pick the most important things to work on against the mission.' ),
                'weekly_summary'      => array( 'label' => 'What happened this week', 'desc' => 'Summarise the last 7 days of activity.' ),
            );
        }

        $menu = array(
            'web_search'         => array( 'label' => 'Web search', 'desc' => 'Search the web for current information and answer.' ),
            'generate_items'     => array( 'label' => 'Generate items', 'desc' => 'Draft new items (tasks, notes) on this page as proposals to accept.' ),
            'generate_structure' => array( 'label' => 'Generate structure', 'desc' => 'Draft headings and items together for this page.' ),
            'generate_pages'     => array( 'label' => 'Create sub-pages', 'desc' => 'Draft new sub-pages under this page.' ),
            'rewrite_content'    => array( 'label' => 'Edit page', 'desc' => "Rewrite this page's own content." ),
            'append_content'     => array( 'label' => 'Append to page', 'desc' => "Draft text to add to this page's content." ),
            'edit_items'         => array( 'label' => 'Edit items', 'desc' => 'Review and rework existing items on this page.' ),
            'fetch_posts'        => array( 'label' => 'Fetch posts', 'desc' => 'Query the database by criteria (date range, item type, task status, e.g. recent incomplete tasks) and answer from the matching posts.' ),
            'fetch_structure'    => array( 'label' => 'Fetch structure', 'desc' => 'Answer questions about the page/heading structure.' ),
        );

        if ( class_exists( 'WCP_Researcher_Mode' ) && WCP_Researcher_Mode::is_active() ) {
            $menu['research_list_references'] = array( 'label' => 'List refs/claims', 'desc' => 'List the references and claims on this research page.' );
            $menu['research_suggest_topics']  = array( 'label' => 'Suggest topics', 'desc' => 'Suggest sub-topics or sub-questions for this research space.' );
            $menu['research_identify_gaps']   = array( 'label' => 'Identify gaps', 'desc' => 'Identify gaps in the research headings and items.' );
            $menu['research_find_references'] = array( 'label' => 'Find references', 'desc' => 'Search for new references to support this research.' );
        }

        if ( class_exists( 'WCPD_Delegation_Manager' ) && get_option( 'wcpd_enabled' ) === '1' ) {
            $menu['agent_review'] = array( 'label' => 'Agent review', 'desc' => 'Hand the context to the Hermes agent for review.' );
        }

        return $menu;
    }

    /**
     * Intent router: suggest which action(s) best serve a free-text prompt sent with
     * no chip selected. GUARDRAIL: suggestion only — nothing runs and nothing is
     * written until the user clicks a suggested action.
     *
     * @return array|WP_Error {outcome:'intent_suggestion'|'intent_none', ...}
     */
    public function route_intent( $prompt, $page_id, $embedded = false ) {
        if ( ! get_current_user_id() ) return new WP_Error( 'auth_error', 'User not authenticated' );

        $menu = $this->route_intent_menu( $embedded );

        $menu_text = '';
        foreach ( $menu as $id => $entry ) {
            $menu_text .= "- {$id}: {$entry['desc']}\n";
        }

        $system_prompt = WCP_Prompt_Builder::instance()->build_system_prompt( 'route_intent', $page_id );
        $user_message  = "Action menu:\n{$menu_text}\nUser request: {$prompt}";

        $response = WCP_AI_Client::instance()->request_with_conversation( $system_prompt, $user_message, array(), 256 );
        if ( is_wp_error( $response ) ) return $response;

        $parsed = $this->parse_json_response( $response['content'] );
        if ( is_wp_error( $parsed ) ) return $parsed;

        // Keep only ids that are actually in the menu offered for this context.
        $suggestions = array();
        foreach ( (array) ( $parsed['suggestions'] ?? array() ) as $s ) {
            $id = is_array( $s ) ? ( $s['action'] ?? '' ) : '';
            if ( ! isset( $menu[ $id ] ) || isset( $suggestions[ $id ] ) ) continue;
            $suggestions[ $id ] = array(
                'action' => $id,
                'label'  => $menu[ $id ]['label'],
                'reason' => sanitize_text_field( (string) ( $s['reason'] ?? '' ) ),
            );
            if ( count( $suggestions ) >= 2 ) break;
        }
        $suggestions = array_values( $suggestions );

        WCP_AI_Logger::instance()->log_action( 'route_intent', array(
            'model'           => $response['model'] ?? '',
            'prompt'          => $prompt,
            'input_context'   => array( 'page_id' => $page_id, 'embedded' => (bool) $embedded, 'menu' => array_keys( $menu ) ),
            'output'          => $suggestions,
            'context_post_id' => $page_id,
        ) );

        if ( empty( $suggestions ) ) {
            return array( 'outcome' => 'intent_none' );
        }

        return array(
            'outcome'     => 'intent_suggestion',
            'prompt'      => $prompt,
            'suggestions' => $suggestions,
        );
    }

    /**
     * "Fetch posts": interpret the prompt, run the query, and answer — all in one step.
     */
    public function fetch_posts_auto( $prompt, $page_id, $conversation_id = null ) {
        $interpret = $this->fetch_posts_interpret( $prompt, $page_id, $conversation_id );
        if ( is_wp_error( $interpret ) ) return $interpret;
        return $this->fetch_posts_execute( $interpret['fetch_id'], $conversation_id );
    }

    /**
     * Interpret the natural language prompt into structured query params via a lightweight
     * AI call. Stores params in a transient keyed by fetch_id.
     */
    public function fetch_posts_interpret( $prompt, $page_id, $conversation_id = null ) {
        $user_id = get_current_user_id();
        if ( ! $user_id ) return new WP_Error( 'auth_error', 'User not authenticated' );

        $prompt_builder = WCP_Prompt_Builder::instance();
        $system_prompt  = $prompt_builder->build_system_prompt( 'fetch_interpret', $page_id );

        $ai_client = WCP_AI_Client::instance();
        $response  = $ai_client->request_with_conversation( $system_prompt, "User request: {$prompt}", array(), 256 );
        if ( is_wp_error( $response ) ) return $response;

        $params = $this->parse_json_response( $response['content'] );
        if ( is_wp_error( $params ) ) return $params;

        // Ensure limit has a sensible default
        if ( empty( $params['limit'] ) || (int) $params['limit'] < 1 ) {
            $params['limit'] = 10;
        }
        $params['limit'] = min( (int) $params['limit'], 100 );

        $fetch_id = wp_generate_uuid4();
        set_transient( 'wcp_fetch_' . $fetch_id, array(
            'params'  => $params,
            'prompt'  => $prompt,
            'page_id' => $page_id,
        ), 10 * MINUTE_IN_SECONDS );

        return array(
            'outcome'  => 'fetch_confirmation',
            'fetch_id' => $fetch_id,
            'params'   => $params,
        );
    }

    /**
     * Phase 2 of "Fetch posts": run the confirmed query deterministically, then answer
     * the original prompt using the fetched posts as context.
     */
    public function fetch_posts_execute( $fetch_id, $conversation_id = null ) {
        $user_id = get_current_user_id();
        if ( ! $user_id ) return new WP_Error( 'auth_error', 'User not authenticated' );

        $stored = get_transient( 'wcp_fetch_' . $fetch_id );
        if ( ! $stored ) return new WP_Error( 'expired', 'Fetch session expired — please try again' );

        delete_transient( 'wcp_fetch_' . $fetch_id );
        $params  = $stored['params'];
        $prompt  = $stored['prompt'];
        $page_id = $stored['page_id'];

        // Build WP_Query args from extracted params
        $args = array(
            'post_type'      => 'post',
            'post_status'    => 'publish',
            'posts_per_page' => (int) $params['limit'],
            'orderby'        => 'date',
            'order'          => 'DESC',
        );
        if ( ! empty( $params['date_from'] ) || ! empty( $params['date_to'] ) ) {
            $date_query = array( 'inclusive' => true );
            if ( ! empty( $params['date_from'] ) ) $date_query['after']  = $params['date_from'];
            if ( ! empty( $params['date_to'] ) )   $date_query['before'] = $params['date_to'];
            $args['date_query'] = array( $date_query );
        }
        if ( ! empty( $params['task_status'] ) ) {
            $args['tax_query'][] = array( 'taxonomy' => 'task_status', 'field' => 'slug', 'terms' => $params['task_status'] );
        }
        if ( ! empty( $params['item_type'] ) ) {
            $args['tax_query'][] = array( 'taxonomy' => 'item_type', 'field' => 'slug', 'terms' => $params['item_type'] );
        }
        if ( ! empty( $params['parent_page_id'] ) ) {
            $context_builder = WCP_Context_Builder::instance();
            // reuse helper: get context term for the page, then query items in that tree
            // We'll use the existing build_context_by_mode select path instead
            $args['tax_query'][] = array(
                'taxonomy' => 'wcp_context',
                'field'    => 'slug',
                'terms'    => get_terms( array(
                    'taxonomy' => 'wcp_context', 'hide_empty' => false,
                    'meta_query' => array( array( 'key' => 'wcp_ref_id', 'value' => (int) $params['parent_page_id'] ) ),
                    'fields' => 'slugs',
                ) ),
            );
        }

        $posts = get_posts( $args );

        // Build a context_data array the existing format_for_prompt understands
        $context_data = array(
            'pages'     => array(),
            'items'     => array(),
            'rag_items' => array(),
            'memories'  => array(),
            'limits'    => array( 'max_chars_per_item' => 2000, 'max_chars_page_summary' => 0 ),
        );
        foreach ( $posts as $p ) {
            $context_data['items'][] = array(
                'id'      => $p->ID,
                'title'   => $p->post_title,
                'content' => wp_strip_all_tags( $p->post_content ),
                'date'    => $p->post_date,
            );
        }

        $prompt_builder = WCP_Prompt_Builder::instance();
        $system_prompt  = $prompt_builder->build_system_prompt( 'chat', $page_id );
        $user_message   = $prompt_builder->build_user_message( $prompt, $context_data );

        $conversation_history = array();
        if ( $conversation_id ) {
            $mgr = WCP_Conversations_Manager::instance();
            foreach ( $mgr->get_messages( $conversation_id, WCP_Conversations_Manager::AI_HISTORY_LIMIT ) as $msg ) {
                $conversation_history[] = array( 'role' => $msg['role'], 'content' => $msg['content'] );
            }
        }

        $ai_client = WCP_AI_Client::instance();
        $response  = $ai_client->request_with_conversation( $system_prompt, $user_message, $conversation_history, 4096, 90 );
        if ( is_wp_error( $response ) ) return $response;

        if ( $conversation_id ) {
            $mgr = WCP_Conversations_Manager::instance();
            $mgr->add_message( $conversation_id, 'user', $prompt );
            $mgr->add_message( $conversation_id, 'assistant', $response['content'] );
        }

        return array(
            'outcome'      => 'chat',
            'message'      => $response['content'],
            'posts_fetched' => count( $posts ),
        );
    }

    /**
     * "Fetch structure": build the full page/heading taxonomy tree as context and answer
     * the user's structural question. No AI interpretation needed — deterministic.
     */
    public function fetch_structure_chat( $prompt, $conversation_id = null ) {
        $user_id = get_current_user_id();
        if ( ! $user_id ) return new WP_Error( 'auth_error', 'User not authenticated' );

        $contexts = WCP_Taxonomy_Sync::get_all_contexts();
        $tree_text = $this->format_context_tree( $contexts );

        $system_prompt = "You are a helpful assistant with access to the full page, subpage and heading structure of this knowledge base. Answer the user's question using the structure provided.";
        $user_message  = "User request: {$prompt}\n\n## Full Structure:\n\n{$tree_text}";

        $conversation_history = array();
        if ( $conversation_id ) {
            $mgr = WCP_Conversations_Manager::instance();
            foreach ( $mgr->get_messages( $conversation_id, WCP_Conversations_Manager::AI_HISTORY_LIMIT ) as $msg ) {
                $conversation_history[] = array( 'role' => $msg['role'], 'content' => $msg['content'] );
            }
        }

        $ai_client = WCP_AI_Client::instance();
        $response  = $ai_client->request_with_conversation( $system_prompt, $user_message, $conversation_history, 4096, 90 );
        if ( is_wp_error( $response ) ) return $response;

        if ( $conversation_id ) {
            $mgr = WCP_Conversations_Manager::instance();
            $mgr->add_message( $conversation_id, 'user', $prompt );
            $mgr->add_message( $conversation_id, 'assistant', $response['content'] );
        }

        return array( 'outcome' => 'chat', 'message' => $response['content'] );
    }

    /**
     * Recursively format the wcp_context taxonomy tree into an indented text outline.
     */
    private function format_context_tree( $terms, $parent_id = 0, $depth = 0 ) {
        $output = '';
        $indent = str_repeat( '  ', $depth );
        foreach ( $terms as $term ) {
            if ( (int) $term->parent !== $parent_id ) continue;
            $ref_type = get_term_meta( $term->term_id, 'wcp_ref_type', true );
            $label    = $ref_type === 'wcp_heading' ? "— {$term->name}" : $term->name;
            $output  .= "{$indent}{$label}\n";
            $output  .= $this->format_context_tree( $terms, $term->term_id, $depth + 1 );
        }
        return $output;
    }

    /**
     * Onboard action: gather context, summarise, greet, optionally suggest AI mission.
     * AI guardrail: nothing is written here — any mission suggestion is a proposal.
     *
     * @param int    $page_id         Current page ID
     * @param string $conversation_id Conversation ID (optional)
     * @return array|WP_Error
     */
    public function onboard( $page_id, $conversation_id = null ) {
        $user_id = get_current_user_id();
        if ( ! $user_id ) {
            return new WP_Error( 'auth_error', 'User not authenticated' );
        }

        $page = get_post( $page_id );
        if ( ! $page || $page->post_type !== 'page' ) {
            return new WP_Error( 'invalid_page', 'Invalid page ID' );
        }

        // Load missions
        $mission_loader  = WCP_Mission_Loader::instance();
        $global_mission  = $mission_loader->get_global_mission();
        $page_mission    = $mission_loader->get_page_objectives( $page_id );
        $has_page_mission = ! empty( trim( $page_mission ) );

        // Build a compact structure snapshot (same helper used by generate_structure)
        $page_term_id = $this->page_context_term_id( $page_id );
        list( $structure_snapshot, ) = $this->build_structure_snapshot( $page_id, $page_term_id );

        // Count items directly under this page
        $item_count = count( get_posts( array(
            'post_type'      => 'post',
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'tax_query'      => array( array(
                'taxonomy'         => 'wcp_context',
                'field'            => 'term_id',
                'terms'            => $page_term_id,
                'include_children' => true,
            ) ),
        ) ) );

        // System prompt
        $system_prompt  = "You are an AI assistant embedded in a personal work management system. ";
        $system_prompt .= "When asked to onboard onto a page, you:\n";
        $system_prompt .= "1. Briefly summarise what you understand about the global mission and the page's purpose.\n";
        $system_prompt .= "2. Note the page's current structure (headings, item count).\n";
        $system_prompt .= "3. Close with an open, helpful question.\n\n";
        $system_prompt .= "Keep the greeting to 100–200 words. Be direct and practical — not effusive.\n\n";
        $system_prompt .= "IMPORTANT rules for the JSON output:\n";
        $system_prompt .= "- Do NOT mention the mission proposal inside `greeting`. The UI will display it separately.\n";
        $system_prompt .= "- If no page AI mission is set (you will be told), you MUST provide a concise 2–4 sentence mission in `suggested_mission`. Never leave it null or empty in that case.\n";
        $system_prompt .= "- If a page AI mission already exists, set `suggested_mission` to null.\n\n";
        $system_prompt .= "Return ONLY valid JSON with no markdown fences: { \"greeting\": \"<greeting text>\", \"suggested_mission\": \"<proposed mission text or null>\" }";

        // User message
        $user_message  = "Page: {$page->post_title}\n\n";
        $user_message .= "Global mission:\n" . ( $global_mission ?: '(none set)' ) . "\n\n";
        $mission_status = $has_page_mission ? "SET:\n{$page_mission}" : "NOT SET — you must propose one in `suggested_mission`";
        $user_message .= "Page AI mission: {$mission_status}\n\n";

        // build_structure_snapshot() only covers headings/items, never the
        // page's own body — without this, pages that carry real prose in
        // post_content (e.g. Researcher Mode's Description/Objectives/
        // Context sections) look "empty" to onboard() even when they aren't.
        $page_body = $this->page_body_text( $page_id );
        if ( $page_body !== '' ) {
            $user_message .= "Page content:\n{$page_body}\n\n";
        }

        $user_message .= "Current structure:\n{$structure_snapshot}\n\n";
        $user_message .= "Total items on this page: {$item_count}\n\n";
        $user_message .= "Please onboard onto this page.";

        $ai_client = WCP_AI_Client::instance();
        $response  = $ai_client->request_with_conversation( $system_prompt, $user_message, array(), 800, 90 );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $parsed = $this->parse_json_response( $response['content'] );
        if ( is_wp_error( $parsed ) ) {
            // Regex fallback: AI may embed actual newlines in string values, breaking json_decode.
            // Capture the raw escaped content and re-decode it as a standalone JSON string.
            if ( preg_match( '/"greeting"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/s', $response['content'], $m ) ) {
                // Re-encode the captured fragment as a JSON string so json_decode handles \n etc.
                $raw = preg_replace( '/\r\n|\r|\n/', '\\n', $m[1] ); // normalise real newlines
                $greeting_text = json_decode( '"' . $raw . '"' );
                if ( $greeting_text === null ) {
                    $greeting_text = $m[1]; // last resort: keep as-is
                }
                $mission_text = null;
                if ( preg_match( '/"suggested_mission"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/s', $response['content'], $mm ) ) {
                    $raw_m = preg_replace( '/\r\n|\r|\n/', '\\n', $mm[1] );
                    $mission_text = json_decode( '"' . $raw_m . '"' ) ?: $mm[1];
                }
                $parsed = array(
                    'greeting'          => $greeting_text,
                    'suggested_mission' => $mission_text,
                );
            } else {
                $parsed = array( 'greeting' => $response['content'], 'suggested_mission' => null );
            }
        }

        $greeting          = isset( $parsed['greeting'] ) ? $parsed['greeting'] : $response['content'];
        $suggested_mission = ( ! $has_page_mission && ! empty( $parsed['suggested_mission'] ) )
            ? sanitize_textarea_field( $parsed['suggested_mission'] )
            : null;

        // Log action
        $logger = WCP_AI_Logger::instance();
        $logger->log_action( array(
            'action_type'     => 'onboard',
            'user_id'         => $user_id,
            'model'           => $response['model'],
            'prompt'          => 'onboard',
            'input_context'   => json_encode( array( 'page_id' => $page_id, 'has_page_mission' => $has_page_mission ) ),
            'output_snapshot' => $greeting,
            'context_post_id' => $page_id,
            'accepted_items'  => array(),
            'dismissed_items' => array(),
        ) );

        if ( $conversation_id ) {
            $mgr = WCP_Conversations_Manager::instance();
            $mgr->add_message( $conversation_id, 'user', 'onboard' );
            $mgr->add_message( $conversation_id, 'assistant', $greeting );
        }

        return array(
            'outcome'           => 'onboard',
            'message'           => $greeting,
            'suggested_mission' => $suggested_mission,
            'has_page_mission'  => $has_page_mission,
            'metadata'          => array( 'model' => $response['model'] ),
        );
    }

    /**
     * Get version for debugging
     */
    public static function get_version() {
        return '1.2.0';
    }
}
