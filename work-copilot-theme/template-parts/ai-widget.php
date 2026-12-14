<?php
/**
 * AI Widget Template
 *
 * Floating AI assistant widget for frontend pages
 * Updated: 2 action buttons, context selector, prompt chips
 */

// Only show if user is logged in and AI is enabled
if (!is_user_logged_in() || !get_option('wcp_ai_enabled', false)) {
    return;
}

// Embedded mode: a site-wide instance (e.g. the homepage "Chat" tab) with no
// single page — passed in via get_template_part(..., array('embedded' => true)).
$embedded = !empty($args['embedded']);

// Item mode (Brainstorm): the widget on a single item's View post screen, with
// Brainstorm chips and a conversation keyed on the item itself.
$item_id   = !empty($args['item_id']) ? (int) $args['item_id'] : 0;
$item_mode = !$embedded && $item_id > 0 && get_post_type($item_id) === 'post';

if ($embedded) {
    $page_id = 0;
} elseif ($item_mode) {
    $page_id = wcp_theme_item_primary_page_id($item_id); // for mission context; may be 0
} else {
    // Get current page ID
    global $post;
    $page_id = ($post && $post->post_type === 'page') ? $post->ID : 0;

    if (!$page_id) {
        return; // Only show on pages (the embedded instance covers the homepage)
    }
}

// Research chips are surfaced only through Build 0's researcher-mode flag.
$researcher_mode_enabled = class_exists('WCP_Researcher_Mode')
    ? (bool) get_option(WCP_Researcher_Mode::OPTION_ACTIVE, false)
    : (bool) get_option('wcp_researcher_mode_active', false);

// Get saved prompts
$saved_prompts = get_option('wcp_saved_prompts', array());
if (empty($saved_prompts)) {
    $saved_prompts = array(
        array('label' => 'Summarise', 'prompt' => 'Summarise this page and its items'),
        array('label' => 'Important', 'prompt' => 'What are the most important items here?'),
        array('label' => 'Next Steps', 'prompt' => 'Suggest next steps based on this context'),
    );
}
?>

<div id="wcp-ai-widget" class="wcp-ai-widget<?php echo $embedded ? ' wcp-ai-widget--embedded' : ($item_mode ? ' wcp-ai-widget--item' : ' minimized'); ?>">
    <!-- Floating toggle button (when minimized) — not used in embedded mode -->
    <button type="button" class="wcp-ai-toggle" aria-label="Open AI Assistant">
        <span class="dashicons dashicons-format-chat"></span>
    </button>

    <!-- Widget container -->
    <div class="wcp-ai-container">
        <!-- Header -->
        <div class="wcp-ai-header">
            <div class="wcp-ai-header-left">
                <button type="button" class="wcp-ai-expand" aria-label="Expand to full screen">
                    <span class="dashicons dashicons-fullscreen-alt"></span>
                </button>
                <h3><?php echo $item_mode ? esc_html(sprintf(__('Brainstorm: %s', 'work-copilot'), wp_trim_words(get_the_title($item_id), 6, '…'))) : __('AI Assistant', 'work-copilot'); ?></h3>
            </div>
            <div class="wcp-ai-header-actions">
                <button type="button" class="wcp-ai-minimize" aria-label="Minimize">
                    <span class="dashicons dashicons-minus"></span>
                </button>
                <button type="button" class="wcp-ai-close" aria-label="Close">
                    <span class="dashicons dashicons-no-alt"></span>
                </button>
            </div>
        </div>

        <!-- Conversation view -->
        <div class="wcp-ai-conversation">
            <div class="wcp-ai-messages">
                <!-- Messages will be inserted here by JavaScript -->
            </div>
        </div>

        <!-- Content proposal panel (rewrite / append) -->
        <div class="wcp-ai-content-proposal-panel" style="display:none;">
            <div class="wcp-ai-approval-header">
                <h4 class="wcp-ai-content-proposal-title"></h4>
                <p class="description"><?php _e('Review the proposed content before accepting.', 'work-copilot'); ?></p>
            </div>
            <div class="wcp-ai-content-proposal-preview"></div>
            <div class="wcp-ai-approval-actions">
                <button type="button" class="wcp-ai-content-accept-btn button button-primary"><?php _e('Accept', 'work-copilot'); ?></button>
                <button type="button" class="wcp-ai-content-dismiss-btn button"><?php _e('Dismiss', 'work-copilot'); ?></button>
            </div>
        </div>

        <!-- Approval panel (shown when proposals need approval) -->
        <div class="wcp-ai-approval-panel" style="display: none;">
            <div class="wcp-ai-approval-header">
                <h4 class="wcp-ai-approval-title"><?php _e('Review AI Suggestions', 'work-copilot'); ?></h4>
                <p class="description wcp-ai-approval-description"><?php _e('Select the items you want to create, then click Create Selected.', 'work-copilot'); ?></p>
            </div>
            <div class="wcp-ai-proposals">
                <!-- Proposals will be inserted here by JavaScript -->
                <!-- Each proposal card will have this structure:
                <div class="wcp-ai-proposal-card selected" data-proposal-id="...">
                    <label class="wcp-proposal-checkbox">
                        <input type="checkbox" checked>
                    </label>
                    <h5>Item Title</h5>
                    <div class="wcp-ai-proposal-content">Content...</div>
                    <div class="wcp-ai-proposal-meta">Type: task</div>
                </div>
                -->
            </div>
            <div class="wcp-ai-approval-actions">
                <button type="button" class="wcp-ai-accept-btn button button-primary">
                    <span class="wcp-ai-accept-label"><?php _e('Create Selected', 'work-copilot'); ?></span>
                </button>
                <button type="button" class="wcp-ai-dismiss-btn button">
                    <?php _e('Dismiss All', 'work-copilot'); ?>
                </button>
            </div>
        </div>
        <!-- Bottom dock: page picker, chips, then the composer card (textarea + toolbar) -->
        <div class="wcp-ai-input-area wcp-ai-dock">
            <!-- Page picker (shown when context mode is 'select') -->
            <div class="wcp-ai-page-picker" style="display: none;">
                <div class="wcp-ai-page-picker-header">
                    <input type="text" id="wcp-ai-page-search" placeholder="<?php _e('Search pages...', 'work-copilot'); ?>">
                </div>
                <div class="wcp-ai-page-list">
                    <!-- Pages will be loaded by JavaScript -->
                </div>
                <div class="wcp-ai-selected-pages">
                    <span class="wcp-ai-selected-label"><?php _e('Selected:', 'work-copilot'); ?></span>
                    <span class="wcp-ai-pagepicker-count">0</span>
                </div>
            </div>


            <?php if ($item_mode) : ?>
            <!-- Brainstorm chips: one click = one mode, run against this item. Results come
                 back as proposals (or a display-only reply); nothing is written until accepted.
                 Text typed in the box below is passed along as an optional steer. -->
            <div class="wcp-ai-brainstorm-chips">
                <div class="wcp-ai-brainstorm-section">
                    <span class="wcp-ai-brainstorm-section-label"><?php _e('Develop', 'work-copilot'); ?></span>
                    <button type="button" class="wcp-ai-brainstorm-chip" data-mode="riff" title="<?php esc_attr_e('Alternative angles, variations and adjacent ideas, as subitems', 'work-copilot'); ?>"><?php _e('Riff on item', 'work-copilot'); ?></button>
                    <button type="button" class="wcp-ai-brainstorm-chip" data-mode="expand" title="<?php esc_attr_e('Build out the description', 'work-copilot'); ?>"><?php _e('Make comprehensive', 'work-copilot'); ?></button>
                    <button type="button" class="wcp-ai-brainstorm-chip" data-mode="research" title="<?php esc_attr_e('Search the web; propose description additions with citations, plus subitems', 'work-copilot'); ?>"><?php _e('Web research', 'work-copilot'); ?></button>
                </div>
                <div class="wcp-ai-brainstorm-section">
                    <span class="wcp-ai-brainstorm-section-label"><?php _e('Stress-test', 'work-copilot'); ?></span>
                    <button type="button" class="wcp-ai-brainstorm-chip" data-mode="questions" title="<?php esc_attr_e('Unknowns, assumptions to test, what to find out', 'work-copilot'); ?>"><?php _e('Open questions & gaps', 'work-copilot'); ?></button>
                    <button type="button" class="wcp-ai-brainstorm-chip" data-mode="challenge" title="<?php esc_attr_e('Risks, counter-arguments and failure modes', 'work-copilot'); ?>"><?php _e('Challenge it', 'work-copilot'); ?></button>
                </div>
                <div class="wcp-ai-brainstorm-section">
                    <span class="wcp-ai-brainstorm-section-label"><?php _e('Position', 'work-copilot'); ?></span>
                    <button type="button" class="wcp-ai-brainstorm-chip" data-mode="mission_fit" title="<?php esc_attr_e('How this serves your goal and mission, and what is missing', 'work-copilot'); ?>"><?php _e('Goal & mission fit', 'work-copilot'); ?></button>
                </div>
            </div>
            <?php else : ?>
            <!-- Action toggles — select one to set the intent for the next send -->
            <div class="wcp-ai-action-chips">
                <?php if ($embedded) : ?>
            
                <button type="button" class="wcp-ai-action-chip wcp-ai-action-chip--canned" data-action="taxonomy_outline" data-prompt="Give me a taxonomy outline of the corpus."><?php _e('Taxonomy outline', 'work-copilot'); ?></button>
                <button type="button" class="wcp-ai-action-chip wcp-ai-action-chip--canned" data-action="mission_priorities" data-prompt="Give me the 5 most important things I can work on to move the needle against my mission."><?php _e('5 things for my mission', 'work-copilot'); ?></button>
                <button type="button" class="wcp-ai-action-chip wcp-ai-action-chip--canned" data-action="weekly_summary" data-prompt="Summarise what happened in the last week."><?php _e('What happened this week', 'work-copilot'); ?></button>
                <?php else : ?>
                <button type="button" class="wcp-ai-action-chip wcp-ai-action-chip--onboard" data-action="onboard"><?php _e('Onboard', 'work-copilot'); ?></button>
                <button type="button" class="wcp-ai-action-chip" data-action="automode" title="<?php esc_attr_e('The assistant plans, then chains read/propose steps. You approve the plan first.', 'work-copilot'); ?>"><?php _e('Automode', 'work-copilot'); ?></button>
                <button type="button" class="wcp-ai-action-chip" data-action="web_search"><?php _e('Web search', 'work-copilot'); ?></button>
                <button type="button" class="wcp-ai-action-chip" data-action="generate_items"><?php _e('Generate items', 'work-copilot'); ?></button>
                <button type="button" class="wcp-ai-action-chip" data-action="generate_structure"><?php _e('Generate structure', 'work-copilot'); ?></button>
                <button type="button" class="wcp-ai-action-chip" data-action="import_document"><?php _e('Import document', 'work-copilot'); ?></button>
                <input type="file" id="wcp-ai-document-upload" accept=".md,text/markdown" style="display:none;">
                <?php $wcp_pdf_summary_enabled = function_exists('wcp_feature') && wcp_feature('pdf_summary'); ?>
                <?php if ($researcher_mode_enabled && $wcp_pdf_summary_enabled) : ?>
                <button type="button" class="wcp-ai-action-chip" data-action="import_pdf_reference"><?php _e('Import PDF reference', 'work-copilot'); ?></button>
                <input type="file" id="wcp-ai-pdf-reference-upload" accept=".pdf,application/pdf" style="display:none;">
                <?php endif; ?>
                <button type="button" class="wcp-ai-action-chip" data-action="generate_pages"><?php _e('Create sub-pages', 'work-copilot'); ?></button>
                <button type="button" class="wcp-ai-action-chip" data-action="create_goal"><?php _e('Create goal', 'work-copilot'); ?></button>
                <button type="button" class="wcp-ai-action-chip" data-action="rewrite_content"><?php _e('Edit page', 'work-copilot'); ?></button>
                <button type="button" class="wcp-ai-action-chip" data-action="append_content"><?php _e('Append to page', 'work-copilot'); ?></button>
                <button type="button" class="wcp-ai-action-chip" data-action="edit_items"><?php _e('Edit items', 'work-copilot'); ?></button>
                <button type="button" class="wcp-ai-action-chip" data-action="fetch_posts"><?php _e('Fetch posts', 'work-copilot'); ?></button>
                <button type="button" class="wcp-ai-action-chip" data-action="fetch_structure"><?php _e('Fetch structure', 'work-copilot'); ?></button>
                <?php if ($researcher_mode_enabled) : ?>
                <button type="button" class="wcp-ai-action-chip" data-action="research_list_references"><?php _e('List refs/claims', 'work-copilot'); ?></button>
                <button type="button" class="wcp-ai-action-chip wcp-ai-action-chip--canned" data-action="research_suggest_topics" data-prompt="Suggest useful sub-topics or sub-questions for this research space."><?php _e('Suggest topics', 'work-copilot'); ?></button>
                <button type="button" class="wcp-ai-action-chip wcp-ai-action-chip--canned" data-action="research_identify_gaps" data-prompt="Identify gaps in the research headings and items on this page, and propose additional topics"><?php _e('Identify gaps', 'work-copilot'); ?></button>
                <button type="button" class="wcp-ai-action-chip" data-action="research_find_references"><?php _e('Find references', 'work-copilot'); ?></button>
                <?php endif; ?>
                <?php if (class_exists('WCPD_Delegation_Manager') && get_option('wcpd_enabled') === '1') : ?>
                <button type="button" class="wcp-ai-action-chip" data-action="agent_review"><?php _e('Agent review', 'work-copilot'); ?></button>
                <?php endif; ?>
                <?php endif; ?>
            </div>
            <?php endif; ?>



            <!-- Input area -->
            <div class="wcp-ai-input-wrapper wcp-ai-composer">
                <textarea
                    id="wcp-ai-prompt"
                    class="wcp-ai-prompt"
                    rows="3"
                    placeholder="<?php echo $item_mode ? esc_attr__('Ask about this item, or type a steer and then click a chip…', 'work-copilot') : esc_attr__('Ask a question or describe what you need...', 'work-copilot'); ?>"
                ></textarea>
                <div class="wcp-ai-composer-bar">
                    <?php if ($embedded) : ?>
                    <!-- Ask / Web search: the same two intent toggles as before, shown as a segmented control in the composer -->
                    <div class="wcp-ai-mode-seg" role="group" aria-label="<?php esc_attr_e('Mode', 'work-copilot'); ?>">
                        <button type="button" class="wcp-ai-action-chip" data-action="chat_qa"><?php _e('Ask anything', 'work-copilot'); ?></button>
                        <button type="button" class="wcp-ai-action-chip" data-action="web_search"><?php _e('Web search', 'work-copilot'); ?></button>
                        <button type="button" class="wcp-ai-action-chip" data-action="automode" title="<?php esc_attr_e('The assistant plans, then chains read/propose steps. You approve the plan first.', 'work-copilot'); ?>"><?php _e('Automode', 'work-copilot'); ?></button>
                    </div>
                    <?php endif; ?>

                    <!-- Context selector -->
                <div class="wcp-ai-context-selector">
                    <label><?php _e('Context:', 'work-copilot'); ?></label>
                    <select id="wcp-ai-context-mode" class="wcp-ai-context-dropdown"<?php echo $item_mode ? ' disabled' : ''; ?>>
                        <?php if ($item_mode) : ?>
                        <option value="item"><?php echo esc_html(sprintf(__('This item: %s', 'work-copilot'), get_the_title($item_id))); ?></option>
                        <?php endif; ?>
                        <?php if (!$embedded && !$item_mode) : ?>
                        <option value="page"><?php echo esc_html(sprintf(__('This Page: %s', 'work-copilot'), get_the_title($page_id))); ?></option>
                        <?php endif; ?>
                        <?php if (!$item_mode) : ?>
                        <option value="corpus"<?php selected($embedded); ?>><?php _e('Entire Corpus (RAG)', 'work-copilot'); ?></option>
                        <option value="select"><?php _e('Select Pages...', 'work-copilot'); ?></option>
                        <option value="auto"><?php _e('Let assistant choose', 'work-copilot'); ?></option>
                        <?php endif; ?>
                    </select>
                </div>


                <!-- Mission indicator -->
                <div class="wcp-ai-mission-indicator">
                    <button type="button" class="wcp-mission-toggle" title="<?php esc_attr_e('Mission', 'work-copilot'); ?>">
                        <span class="wcp-mission-label"><?php _e('Mission:', 'work-copilot'); ?></span>
                        <span class="wcp-mission-source"><?php _e('Loading...', 'work-copilot'); ?></span>
                        <span class="dashicons dashicons-arrow-down"></span>
                    </button>
                    <div class="wcp-mission-content" style="display: none;">
                        <div class="wcp-mission-text"></div>
                    </div>
                </div>


                    <!-- Right-hand group (model + save/send): wraps as one unit on narrow panels -->
                    <div class="wcp-ai-bar-end">
                        <!-- Model selector -->
                    <div class="wcp-ai-model-selector">
                        <select id="wcp-ai-model">
                            <?php
                            // Options come from the plugin's model registry, with the
                            // site default (WP Copilot → Settings) preselected.
                            $wcp_models        = class_exists('WCP_AI_Client') ? WCP_AI_Client::models() : array();
                            $wcp_default_model = class_exists('WCP_AI_Client') ? WCP_AI_Client::default_model() : '';
                            foreach ($wcp_models as $wcp_model_id => $wcp_model) :
                                $wcp_model_label = !empty($wcp_model['short_label']) ? $wcp_model['short_label'] : $wcp_model_id;
                                ?>
                                <option value="<?php echo esc_attr($wcp_model_id); ?>"<?php selected($wcp_default_model, $wcp_model_id); ?>><?php echo esc_html($wcp_model_label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>


                        <div class="wcp-ai-input-actions">
                            <button type="button" id="wcp-ai-save-prompt" class="wcp-ai-save-btn" title="<?php _e('Save as chip', 'work-copilot'); ?>">
                            <span class="dashicons dashicons-star-empty"></span>
                        </button>
                        <button type="button" id="wcp-ai-send" class="wcp-ai-send-btn" aria-label="<?php esc_attr_e('Send', 'work-copilot'); ?>">
                            <span class="dashicons dashicons-arrow-up-alt2"></span>
                            <?php _e('Send', 'work-copilot'); ?>
                        </button>
                    </div>
                    </div>
                </div>
            </div>

            <div class="wcp-ai-loading" style="display: none;">
                <span class="spinner is-active"></span>
                <span class="wcp-ai-loading-text"><?php _e('AI is thinking...', 'work-copilot'); ?></span>
            </div>
        </div>

    </div>
</div>

<!-- Save prompt modal -->
<div id="wcp-ai-save-modal" class="wcp-ai-modal" style="display: none;">
    <div class="wcp-ai-modal-content">
        <h4><?php _e('Save Prompt', 'work-copilot'); ?></h4>
        <input type="text" id="wcp-ai-save-label" placeholder="<?php _e('Chip label (short)', 'work-copilot'); ?>" maxlength="20">
        <div class="wcp-ai-modal-actions">
            <button type="button" id="wcp-ai-save-confirm" class="button button-primary"><?php _e('Save', 'work-copilot'); ?></button>
            <button type="button" id="wcp-ai-save-cancel" class="button"><?php _e('Cancel', 'work-copilot'); ?></button>
        </div>
    </div>
</div>

<script type="text/javascript">
    // Pass data to JavaScript
    var wcpAiWidgetData = {
        pageId: <?php echo absint($page_id); ?>,
        pageName: <?php echo wp_json_encode($embedded ? '' : get_the_title($page_id)); ?>,
        embedded: <?php echo $embedded ? 'true' : 'false'; ?>,
        mode: <?php echo wp_json_encode($item_mode ? 'item' : 'page'); ?>,
        itemId: <?php echo (int) ($item_mode ? $item_id : 0); ?>,
        itemTitle: <?php echo wp_json_encode($item_mode ? get_the_title($item_id) : ''); ?>,
        restUrl: <?php echo wp_json_encode(rest_url('work-copilot/v1')); ?>,
        delegationRestUrl: <?php echo wp_json_encode(rest_url('wcp-delegation/v1')); ?>,
        delegationEnabled: <?php echo (class_exists('WCPD_Delegation_Manager') && get_option('wcpd_enabled') === '1') ? 'true' : 'false'; ?>,
        pdfSummaryEnabled: <?php echo (function_exists('wcp_feature') && wcp_feature('pdf_summary')) ? 'true' : 'false'; ?>,
        nonce: <?php echo wp_json_encode(wp_create_nonce('wp_rest')); ?>
    };
</script>
