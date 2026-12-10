<?php
/**
 * Template for displaying Pages with ItemPosts
 * Simplified clean layout
 */

get_header();
?>

<div class="wcp-page-content">

    <?php
    $page_id = 0;
    $headings = array();

    while (have_posts()) :
        the_post();

        $page_id = get_the_ID();
        $headings = wcp_theme_get_page_headings($page_id);
    ?>

    <!-- Page Header: Breadcrumb + Title (outside of any container box) -->
    <header class="wcp-page-header-clean">
        <?php
        // Display breadcrumbs (only if page has parents)
        $breadcrumbs = wcp_theme_get_page_breadcrumbs(get_the_ID());
        if (count($breadcrumbs) > 1) {
            include(locate_template('template-parts/breadcrumbs.php'));
        }
        ?>

        <h1 class="wcp-page-title-clean"><?php the_title(); ?></h1>
    </header>

    <?php
    // "Referenced in" — for a paper page under Researcher Mode's Library,
    // list the projects whose Sources heading cross-links to this paper's
    // items (multi-context association, not a copy).
    $_referenced_in = array();
    if (class_exists('WCP_Researcher_Mode') && function_exists('wcp_theme_get_paper_referenced_in')) {
        $_library_id = WCP_Researcher_Mode::instance()->get_library_page_id();
        if ($_library_id && (int) get_post($page_id)->post_parent === (int) $_library_id) {
            $_referenced_in = wcp_theme_get_paper_referenced_in($page_id);
        }
    }
    ?>
    <?php if (!empty($_referenced_in)) : ?>
    <section class="wcp-referenced-in-section">
        <h2><?php _e('Referenced in', 'work-copilot-theme'); ?></h2>
        <ul class="wcp-referenced-in-list">
            <?php foreach ($_referenced_in as $_project) : ?>
                <li class="wcp-referenced-in-item">
                    <a href="<?php echo esc_url($_project['url']); ?>"><?php echo esc_html($_project['title']); ?></a>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>

    <?php if (!empty($headings)) : ?>
    <nav class="wcp-page-toc" aria-label="<?php esc_attr_e('Page table of contents', 'work-copilot-theme'); ?>">
        <div class="wcp-page-toc-label"><?php _e('Contents', 'work-copilot-theme'); ?></div>
        <ul class="wcp-page-toc-list">
            <?php foreach ($headings as $heading) : ?>
                <li>
                    <a href="#wcp-heading-<?php echo esc_attr($heading->ID); ?>">
                        <?php echo esc_html($heading->post_title); ?>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    </nav>
    <?php endif; ?>

    <!-- Page Content — click [edit] to change it in place (logged-in editors); read-only box only when there is content -->
    <?php
    $_can_edit_page = current_user_can('edit_post', $page_id);
    $_raw_content   = get_post_field('post_content', $page_id);
    $_page_mission  = get_post_meta($page_id, '_wcp_ai_page_mission', true);
    ?>
    <?php if ($_raw_content || $_can_edit_page) : ?>
    <div class="wcp-page-content-box wcp-inline-edit" data-section="page-content" data-field="content" data-page-id="<?php echo esc_attr($page_id); ?>">
        <div class="wcp-section-header">
            <span class="wcp-section-label">Page content</span>
            <?php if ($_raw_content) : ?>
            <button type="button" class="wcp-toggle-section wcp-edit-link"
                    data-section="page-content"
                    data-page-id="<?php echo esc_attr($page_id); ?>">hide</button>
            <?php endif; ?>
            <?php if ($_can_edit_page) : ?><button type="button" class="wcp-inline-edit-btn wcp-edit-link">[edit]</button><?php endif; ?>
        </div>
        <div class="wcp-section-body">
            <div class="wcp-inline-edit-display<?php echo $_raw_content ? '' : ' wcp-page-notes-empty'; ?>">
                <?php
                if ($_raw_content) {
                    echo apply_filters('the_content', $_raw_content);
                } else {
                    echo '<span class="wcp-inline-edit-placeholder">Add page content…</span>';
                }
                ?>
            </div>
            <?php if ($_can_edit_page) : ?>
            <div class="wcp-inline-edit-editor" style="display:none;">
                <textarea class="wcp-inline-edit-textarea wcp-form-control" rows="10"><?php echo esc_textarea($_raw_content); ?></textarea>
                <div class="wcp-page-notes-actions">
                    <button type="button" class="wcp-inline-edit-save wcp-btn wcp-btn-primary wcp-btn-sm">Save</button>
                    <button type="button" class="wcp-inline-edit-cancel wcp-edit-link">cancel</button>
                    <span class="wcp-inline-edit-status"></span>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($_can_edit_page) : ?>
    <!-- AI mission: private steering text for the AI on this page; editors only -->
    <div class="wcp-page-content-box wcp-inline-edit wcp-page-mission-box" data-section="page-mission" data-field="mission" data-page-id="<?php echo esc_attr($page_id); ?>">
        <div class="wcp-section-header">
            <span class="wcp-section-label">AI mission</span>
            <button type="button" class="wcp-inline-edit-btn wcp-edit-link">[edit]</button>
        </div>
        <div class="wcp-section-body">
            <div class="wcp-inline-edit-display<?php echo $_page_mission ? '' : ' wcp-page-notes-empty'; ?>">
                <?php echo $_page_mission ? nl2br(esc_html($_page_mission)) : '<span class="wcp-inline-edit-placeholder">Set an AI mission for this page…</span>'; ?>
            </div>
            <div class="wcp-inline-edit-editor" style="display:none;">
                <textarea class="wcp-inline-edit-textarea wcp-form-control" rows="5"><?php echo esc_textarea($_page_mission); ?></textarea>
                <div class="wcp-page-notes-actions">
                    <button type="button" class="wcp-inline-edit-save wcp-btn wcp-btn-primary wcp-btn-sm">Save</button>
                    <button type="button" class="wcp-inline-edit-cancel wcp-edit-link">cancel</button>
                    <span class="wcp-inline-edit-status"></span>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php
    endwhile;

    // Show child pages if any
    $child_pages = get_pages(array(
        'parent'      => $page_id,
        'post_status' => 'publish',
        'sort_column' => 'menu_order',
        'sort_order'  => 'ASC',
    ));
    ?>

    <?php if (!empty($child_pages)) : ?>
    <section class="wcp-subpages-section">
        <h2><?php _e('Sub-pages', 'work-copilot-theme'); ?></h2>
        <ul class="wcp-subpages-list">
            <?php foreach ($child_pages as $child_page) : ?>
                <li class="wcp-subpage-item">
                    <a href="<?php echo esc_url(get_permalink($child_page->ID)); ?>">
                        <?php echo esc_html($child_page->post_title); ?>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>

    <!-- Items Section -->
    <section class="wcp-items-section">

        <!-- Filter toolbar -->
        <div class="wcp-items-toolbar">
            <div class="wcp-filter-group" role="group" aria-label="Filter items">
                <button type="button" class="wcp-filter-btn active" data-filter="all">All items</button>
                <button type="button" class="wcp-filter-btn" data-filter="tasks">All tasks</button>
                <button type="button" class="wcp-filter-btn" data-filter="open">Open tasks</button>
                <button type="button" class="wcp-filter-btn" data-filter="note">All notes</button>
                <button type="button" class="wcp-filter-btn" data-filter="spec">All specs</button>
                <?php if (function_exists('wcp_researcher_mode_enabled') && wcp_researcher_mode_enabled()) : ?>
                <button type="button" class="wcp-filter-btn" data-filter="reference">All references</button>
                <?php endif; ?>
            </div>
            <button type="button" class="wcp-sort-priority wcp-edit-link" title="Sort by priority">sort by priority</button>
            <button type="button" class="wcp-sort-due-date wcp-edit-link" title="Sort by due date">sort by due date</button>
            <button type="button" class="wcp-sort-created wcp-edit-link" title="Sort by created date (newest first)">sort by created</button>
            <button type="button" class="wcp-toggle-descriptions wcp-edit-link" title="Toggle descriptions">descriptions</button>
            <button type="button" class="wcp-toggle-actions wcp-edit-link" title="Toggle item actions">actions</button>
            <button type="button" id="wcp-select-mode-btn" class="wcp-edit-link" data-page-id="<?php echo esc_attr($page_id); ?>">select</button>
            <button type="button" id="wcp-btn-export-md" class="wcp-edit-link" title="Export page as Markdown">export as .md</button>
            <form id="wcp-export-md-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:none;">
                <input type="hidden" name="action" value="wcp_export_page_md">
                <input type="hidden" name="page_id" value="<?php echo esc_attr($page_id); ?>">
                <?php wp_nonce_field('wcp_export_page_md_' . $page_id); ?>
            </form>
            <button type="button" id="wcp-btn-page-slideshow" class="wcp-edit-link" data-page-id="<?php echo esc_attr($page_id); ?>" title="View this page as a slideshow">[slides]</button>
            <button type="button" id="wcp-btn-page-storymap" class="wcp-edit-link" data-page-id="<?php echo esc_attr($page_id); ?>" title="View this page as a story map: headings as columns, with release lines">[story map]</button>
            <button type="button" id="wcp-toggle-tags" class="wcp-edit-link" title="Show tags used on this page">[tags]</button>
            <?php if (get_option('wcp_ai_enabled', false)) : ?>
            <button type="button" id="wcp-page-ai-btn" class="wcp-edit-link" title="AI actions">[ai]</button>
            <?php endif; ?>
        </div>

        <?php $wcp_page_all_tags = wcp_theme_get_page_all_tags($page_id); ?>
        <!-- Page-level tag filter panel: every tag used by any item rendered on
             this page (page-level, heading, pinned — subitems included), each
             clickable to narrow the page to just items carrying it. Combines
             (AND) with the type filter above via the same applyPageFilters()
             pass in theme.js. -->
        <div id="wcp-page-tags-panel" style="display:none;">
            <?php if (empty($wcp_page_all_tags)) : ?>
                <p class="wcp-page-tags-empty">No tags used on this page.</p>
            <?php else : ?>
                <?php foreach ($wcp_page_all_tags as $wcp_tag) : ?>
                    <button type="button" class="wcp-pill wcp-pill-tag wcp-page-tag-filter" data-tag="<?php echo esc_attr($wcp_tag['name']); ?>"><?php echo esc_html($wcp_tag['name']); ?> (<?php echo (int) $wcp_tag['count']; ?>)</button>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <?php if (get_option('wcp_ai_enabled', false)) : ?>
        <!-- Page-level AI actions: rolls down a strip of chips, each expanding
             a prompt field (mirrors the item-level AI panel). Self-contained —
             requests, reviews, and creates the result directly on the page,
             without opening the AI Assistant chat widget. -->
        <div id="wcp-page-ai-panel" class="wcp-page-ai-panel" style="display:none;" data-page-id="<?php echo esc_attr($page_id); ?>">
            <div class="wcp-page-ai-chips">
                <button type="button" class="wcp-page-ai-chip" data-action="generate_structure">Generate structure</button>
                <button type="button" class="wcp-page-ai-chip" data-action="iterate_items">Iterate items</button>
                <button type="button" class="wcp-page-ai-chip" data-action="spot_gaps">Spot gaps</button>
                <button type="button" class="wcp-page-ai-chip" data-action="brainstorm_subitems">Brainstorm subitems</button>
            </div>
            <form class="wcp-page-ai-prompt-form" style="display:none;">
                <textarea class="wcp-page-ai-prompt-input wcp-form-control" rows="3" placeholder="Describe the headings and items to generate…"></textarea>
                <div class="wcp-page-ai-prompt-actions">
                    <button type="submit" class="wcp-btn wcp-btn-primary wcp-btn-sm">Generate</button>
                    <button type="button" class="wcp-page-ai-prompt-cancel wcp-edit-link">cancel</button>
                </div>
            </form>
            <div class="wcp-page-ai-result" style="display:none;"></div>
        </div>
        <?php endif; ?>

        <?php
        $page_context_term = wcp_theme_get_page_context_term($page_id);
        $page_context_id   = $page_context_term ? $page_context_term->term_id : 0;
        $page_only_items   = wcp_theme_get_page_only_items($page_id);

        // Context term IDs that belong to this page or its headings — suppress these
        // from item context pills since they're already implied by the page structure.
        $local_context_ids = $page_context_id ? array($page_context_id) : array();
        foreach ($headings as $_h) {
            $_ht = wcp_theme_get_heading_context_term($_h->ID);
            if ($_ht) $local_context_ids[] = $_ht->term_id;
        }
        ?>

        <!-- Brainstorm before/after: the "before" wrapper is always present and
             inert (full-width, single column) — only .wcp-brainstorm-active on
             the section switches to the 2-col split. Wrapping the existing
             markup here (rather than moving it via JS) avoids re-parenting
             elements SortableJS/select-mode are already bound to. -->
        <div class="wcp-brainstorm-before">

        <!-- Pinned items — lifted to the top of the page -->
        <?php $pinned_items = wcp_theme_get_page_pinned_items($page_id); ?>
        <?php if (!empty($pinned_items)) : ?>
        <div class="wcp-pinned-items">
            <?php foreach ($pinned_items as $item) :
                $item_types    = wp_get_post_terms($item->ID, 'item_type', array('fields' => 'names'));
                $priorities    = wp_get_post_terms($item->ID, 'priority', array('fields' => 'names'));
                $task_statuses = wp_get_post_terms($item->ID, 'task_status', array('fields' => 'slugs'));
                $item_tags     = wp_get_post_terms($item->ID, 'post_tag', array('fields' => 'names'));
                // Show the heading/page it's pinned from, but not the page's own term.
                $item_contexts = array_values(array_map(
                    function($t) { return $t->name; },
                    array_filter(
                        wp_get_post_terms($item->ID, 'wcp_context'),
                        function($t) use ($page_context_id) { return $t->term_id != $page_context_id; }
                    )
                ));
            ?>
                <?php include(locate_template('template-parts/item-row.php')); ?>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- Page-level items (not under any heading) -->
        <div class="wcp-items-list" data-context-id="<?php echo esc_attr($page_context_id); ?>">
            <?php foreach ($page_only_items as $item) :
                wcp_theme_render_item_tree( $item, 0, $local_context_ids, $page_id );
            endforeach; ?>
        </div>

        <!-- Quick-add item at page level -->
        <?php if ($page_context_id) : ?>
            <?php include(locate_template('template-parts/quick-add-item.php')); ?>
        <?php endif; ?>

        <!-- Headings with their items -->
        <div id="wcp-headings-sortable" data-page-id="<?php echo esc_attr($page_id); ?>">
        <?php foreach ($headings as $heading) :
            $heading_id      = $heading->ID;
            $items           = wcp_theme_get_heading_items($heading_id);
            $heading_term    = wcp_theme_get_heading_context_term($heading_id);
            $heading_context_id = $heading_term ? $heading_term->term_id : 0;
            $is_goal         = get_post_meta($heading_id, '_wcp_is_goal', true) === '1';
        ?>
            <div class="wcp-heading-group<?php echo $is_goal ? ' wcp-goal-group' : ''; ?>" data-heading-id="<?php echo esc_attr($heading_id); ?>">
                <h3 id="wcp-heading-<?php echo esc_attr($heading_id); ?>" class="wcp-heading-title-simple">
                    <span class="wcp-heading-drag-handle" title="Drag to reorder">⠿</span>
                    <button type="button" class="wcp-heading-collapse-toggle" data-heading-id="<?php echo esc_attr($heading_id); ?>" aria-expanded="true" title="Collapse items">▾</button>
                    <?php if ($is_goal) : ?>
                        <span class="wcp-goal-badge">Goal</span>
                    <?php endif; ?>
                    <span class="wcp-heading-title-text" data-heading-id="<?php echo esc_attr($heading_id); ?>"><?php echo esc_html($heading->post_title); ?></span>
                    <input class="wcp-heading-title-input" type="text" style="display:none;" value="<?php echo esc_attr($heading->post_title); ?>" data-heading-id="<?php echo esc_attr($heading_id); ?>">
                    <button type="button" class="wcp-heading-toggle-descriptions wcp-edit-link" data-heading-id="<?php echo esc_attr($heading_id); ?>" title="Toggle descriptions for this section">[desc]</button>
                    <?php if (get_option('wcp_ai_enabled', false)) : ?>
                    <button type="button" class="wcp-heading-ai-btn wcp-edit-link" data-heading-id="<?php echo esc_attr($heading_id); ?>" title="AI actions for this section">[ai]</button>
                    <?php endif; ?>
                    <button type="button" class="wcp-heading-export-md wcp-edit-link" data-heading-id="<?php echo esc_attr($heading_id); ?>" title="Export this section as Markdown">[export]</button>
                    <button type="button" class="wcp-heading-slideshow wcp-edit-link" data-heading-id="<?php echo esc_attr($heading_id); ?>" title="View this section as a slideshow">[slides]</button>
                    <button type="button" class="wcp-heading-storymap wcp-edit-link" data-heading-id="<?php echo esc_attr($heading_id); ?>" title="View this section as a story map: items as columns, sub-items as cards">[story map]</button>
                    <button type="button" class="wcp-heading-duplicate wcp-edit-link" data-heading-id="<?php echo esc_attr($heading_id); ?>" title="Duplicate this section, resetting task statuses">[duplicate]</button>
                    <button type="button" class="wcp-heading-delete wcp-edit-link" data-heading-id="<?php echo esc_attr($heading_id); ?>">[delete]</button>
                </h3>
                <?php if ($is_goal && !empty($heading->post_content)) : ?>
                    <div class="wcp-goal-description"><?php echo wpautop(esc_html($heading->post_content)); ?></div>
                <?php endif; ?>

                <form class="wcp-heading-export-md-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:none;" data-heading-id="<?php echo esc_attr($heading_id); ?>">
                    <input type="hidden" name="action" value="wcp_export_heading_md">
                    <input type="hidden" name="heading_id" value="<?php echo esc_attr($heading_id); ?>">
                    <?php wp_nonce_field('wcp_export_heading_md_' . $heading_id); ?>
                </form>

                <?php if (get_option('wcp_ai_enabled', false)) : ?>
                <!-- Heading-level AI actions: identical panel/chips to the page-level
                     one (#wcp-page-ai-panel above), reusing its classes so the shared
                     jQuery handlers in theme.js apply unchanged — data-heading-id is
                     what tells those handlers to scope the request to this section
                     instead of the whole page. -->
                <div class="wcp-page-ai-panel wcp-heading-ai-panel" style="display:none;" data-page-id="<?php echo esc_attr($page_id); ?>" data-heading-id="<?php echo esc_attr($heading_id); ?>">
                    <div class="wcp-page-ai-chips">
                        <button type="button" class="wcp-page-ai-chip" data-action="generate_structure">Generate structure</button>
                        <button type="button" class="wcp-page-ai-chip" data-action="iterate_items">Iterate items</button>
                        <button type="button" class="wcp-page-ai-chip" data-action="spot_gaps">Spot gaps</button>
                <button type="button" class="wcp-page-ai-chip" data-action="brainstorm_subitems">Brainstorm subitems</button>
                        <button type="button" class="wcp-page-ai-chip" data-action="find_related_items" title="Find existing items elsewhere that belong under this heading">Find related items</button>
                    </div>
                    <form class="wcp-page-ai-prompt-form" style="display:none;">
                        <!-- Scope picker for find_related_items only (WCPScopePicker,
                             scope-picker.js) — initialised lazily on first use. -->
                        <div class="wcp-related-scope" style="display:none;"></div>
                        <textarea class="wcp-page-ai-prompt-input wcp-form-control" rows="3" placeholder="Describe the items to generate…"></textarea>
                        <div class="wcp-page-ai-prompt-actions">
                            <button type="submit" class="wcp-btn wcp-btn-primary wcp-btn-sm">Generate</button>
                            <button type="button" class="wcp-page-ai-prompt-cancel wcp-edit-link">cancel</button>
                        </div>
                    </form>
                    <div class="wcp-page-ai-result" style="display:none;"></div>
                </div>
                <?php endif; ?>

                <div class="wcp-heading-body">
                    <div class="wcp-items-list" data-context-id="<?php echo esc_attr($heading_context_id); ?>">
                        <?php foreach ($items as $item) :
                            wcp_theme_render_item_tree( $item, 0, $local_context_ids, $page_id );
                        endforeach; ?>
                    </div>

                    <!-- Quick-add item under this heading -->
                    <?php if ($heading_context_id) :
                        $page_context_id = $heading_context_id; // reuse partial
                        include(locate_template('template-parts/quick-add-item.php'));
                        $page_context_id = $page_context_term ? $page_context_term->term_id : 0; // restore
                    endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
        </div><!-- #wcp-headings-sortable -->

        </div><!-- .wcp-brainstorm-before -->
        <div class="wcp-brainstorm-after" style="display:none;"></div>

        <!-- Dynamic listings -->
        <?php
        $dynamic_listings = json_decode(get_post_meta($page_id, '_wcp_dynamic_listings', true) ?: '[]', true);
        foreach ($dynamic_listings as $listing) :
            include locate_template('template-parts/dynamic-listing.php');
        endforeach;
        ?>

        <!-- Add new heading / goal / subpage / dynamic list -->
        <div class="wcp-add-heading-wrap">
            <button type="button" id="wcp-btn-new-heading" class="wcp-edit-link">+ new heading</button>
            <button type="button" id="wcp-btn-new-goal" class="wcp-edit-link" data-page-id="<?php echo esc_attr($page_id); ?>">+ new goal</button>
            <button type="button" id="wcp-btn-new-subpage" class="wcp-edit-link" data-page-id="<?php echo esc_attr($page_id); ?>">+ new subpage</button>
            <button type="button" id="wcp-btn-new-dynamic-listing" class="wcp-edit-link" data-page-id="<?php echo esc_attr($page_id); ?>">+ dynamic list</button>
            <form id="wcp-create-subpage-form" style="display:none;">
                <input type="hidden" name="page_id" value="<?php echo esc_attr($page_id); ?>">
                <input type="text" name="title" required placeholder="<?php esc_attr_e('Subpage title...', 'work-copilot-theme'); ?>" class="wcp-form-control wcp-quick-title">
                <button type="submit" class="wcp-btn wcp-btn-primary wcp-btn-sm"><?php _e('Create subpage', 'work-copilot-theme'); ?></button>
                <button type="button" id="wcp-btn-cancel-subpage" class="wcp-edit-link"><?php _e('cancel', 'work-copilot-theme'); ?></button>
                <span class="wcp-quick-status"></span>
            </form>
            <form id="wcp-create-heading-form" style="display:none;">
                <input type="hidden" name="page_id" value="<?php echo esc_attr($page_id); ?>">
                <input type="text" name="title" required placeholder="<?php esc_attr_e('Heading title...', 'work-copilot-theme'); ?>" class="wcp-form-control wcp-quick-title">
                <button type="submit" class="wcp-btn wcp-btn-primary wcp-btn-sm"><?php _e('Create heading', 'work-copilot-theme'); ?></button>
                <button type="button" id="wcp-btn-cancel-heading" class="wcp-edit-link"><?php _e('cancel', 'work-copilot-theme'); ?></button>
                <span class="wcp-quick-status"></span>
            </form>
            <form id="wcp-create-dynamic-listing-form" style="display:none;">
                <input type="hidden" name="page_id" value="<?php echo esc_attr($page_id); ?>">
                <input type="text" name="title" required placeholder="<?php esc_attr_e('List title, e.g. Open tasks', 'work-copilot-theme'); ?>" class="wcp-form-control wcp-quick-title">
                <select name="item_type" class="wcp-inline-select">
                    <option value=""><?php _e('Any type', 'work-copilot-theme'); ?></option>
                    <option value="task"><?php _e('Task', 'work-copilot-theme'); ?></option>
                    <option value="note"><?php _e('Note', 'work-copilot-theme'); ?></option>
                    <option value="learning"><?php _e('Learning', 'work-copilot-theme'); ?></option>
                    <option value="spec"><?php _e('Spec', 'work-copilot-theme'); ?></option>
                </select>
                <select name="task_status" class="wcp-inline-select wcp-dl-status-select">
                    <option value=""><?php _e('Any status', 'work-copilot-theme'); ?></option>
                    <option value="to-do"><?php _e('To do', 'work-copilot-theme'); ?></option>
                    <option value="in-progress"><?php _e('In progress', 'work-copilot-theme'); ?></option>
                    <option value="done"><?php _e('Done', 'work-copilot-theme'); ?></option>
                </select>
                <select name="parent_page_id" class="wcp-inline-select wcp-dl-page-select">
                    <option value=""><?php _e('All pages', 'work-copilot-theme'); ?></option>
                    <?php
                    $all_pages = get_posts(array('post_type' => 'page', 'post_status' => 'publish', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC'));
                    foreach ($all_pages as $p) :
                    ?>
                        <option value="<?php echo esc_attr($p->ID); ?>"><?php echo esc_html($p->post_title); ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="wcp-btn wcp-btn-primary wcp-btn-sm"><?php _e('Add list', 'work-copilot-theme'); ?></button>
                <button type="button" id="wcp-btn-cancel-dynamic-listing" class="wcp-edit-link"><?php _e('cancel', 'work-copilot-theme'); ?></button>
                <span class="wcp-quick-status"></span>
            </form>
        </div>

        <!-- Selection mode: create goal from selected items -->
        <div id="wcp-selection-bar" style="display:none;" data-page-id="<?php echo esc_attr($page_id); ?>">
            <span id="wcp-selection-count">0 items selected</span>
            <?php if (get_option('wcp_ai_enabled', false)) : ?>
            <button type="button" id="wcp-iterate-selected-btn" class="wcp-btn wcp-btn-primary wcp-btn-sm" disabled>Iterate selected</button>
            <?php endif; ?>
            <button type="button" id="wcp-goal-from-selected-btn" class="wcp-btn wcp-btn-primary wcp-btn-sm" disabled>Create goal from selected</button>
            <button type="button" id="wcp-delete-selected-btn" class="wcp-btn wcp-btn-danger wcp-btn-sm" disabled>Delete selected</button>
            <button type="button" id="wcp-selection-cancel-btn" class="wcp-edit-link">cancel</button>
        </div>

        <!-- Goal creation modal -->
        <div id="wcp-goal-modal" style="display:none;" aria-modal="true" role="dialog">
            <div class="wcp-modal-overlay">
                <div class="wcp-modal-box">

                    <!-- Step 1: describe the goal -->
                    <div id="wcp-goal-step-1">
                        <h2><?php _e('Create a Goal', 'work-copilot-theme'); ?></h2>
                        <p><?php _e('Describe what you want to achieve:', 'work-copilot-theme'); ?></p>
                        <textarea id="wcp-goal-description" rows="4" class="wcp-form-control" placeholder="<?php esc_attr_e('e.g. Launch the new product landing page by end of month', 'work-copilot-theme'); ?>"></textarea>
                        <div class="wcp-modal-actions">
                            <button type="button" id="wcp-goal-plan-btn" class="wcp-btn wcp-btn-primary"><?php _e('Plan with AI', 'work-copilot-theme'); ?></button>
                            <button type="button" class="wcp-goal-cancel wcp-edit-link"><?php _e('Cancel', 'work-copilot-theme'); ?></button>
                        </div>
                        <p class="wcp-goal-step1-status" style="display:none;"></p>
                    </div>

                    <!-- Step 2: review AI plan -->
                    <div id="wcp-goal-step-2" style="display:none;">
                        <h2><?php _e('Review Goal Plan', 'work-copilot-theme'); ?></h2>

                        <div class="wcp-form-group">
                            <label><?php _e('Goal title', 'work-copilot-theme'); ?></label>
                            <input type="text" id="wcp-goal-title" class="wcp-form-control" placeholder="<?php esc_attr_e('Short goal title', 'work-copilot-theme'); ?>">
                        </div>

                        <div class="wcp-form-group">
                            <label><?php _e('AI understanding — edit if needed', 'work-copilot-theme'); ?></label>
                            <textarea id="wcp-goal-understanding" rows="3" class="wcp-form-control"></textarea>
                        </div>

                        <p id="wcp-goal-truncation-warning" class="wcp-goal-truncation-warning" style="display:none;"></p>

                        <div class="wcp-form-group">
                            <label><?php _e('Action items (uncheck any you don\'t want)', 'work-copilot-theme'); ?></label>
                            <ul id="wcp-goal-action-items" class="wcp-goal-items-list"></ul>
                        </div>

                        <div class="wcp-modal-actions">
                            <button type="button" id="wcp-goal-create-btn" class="wcp-btn wcp-btn-primary"><?php _e('Create Goal', 'work-copilot-theme'); ?></button>
                            <button type="button" class="wcp-goal-cancel wcp-edit-link"><?php _e('Cancel', 'work-copilot-theme'); ?></button>
                        </div>
                        <p class="wcp-goal-step2-status" style="display:none;"></p>
                    </div>

                </div>
            </div>
        </div>

    </section>

    <!-- Page Notes (bottom, collapsible) -->
    <?php $page_notes = get_post_meta($page_id, '_wcp_page_notes', true); ?>
    <div class="wcp-page-notes-wrap" data-page-id="<?php echo esc_attr($page_id); ?>">
        <div class="wcp-section-header">
            <span class="wcp-section-label">Notes</span>
            <button type="button" class="wcp-toggle-section wcp-edit-link"
                    data-section="page-notes"
                    data-page-id="<?php echo esc_attr($page_id); ?>">hide</button>
            <button type="button" class="wcp-page-notes-edit wcp-edit-link">[edit]</button>
        </div>
        <div class="wcp-section-body">
            <div class="wcp-page-notes-display<?php echo $page_notes ? '' : ' wcp-page-notes-empty'; ?>">
                <?php echo $page_notes ? nl2br( esc_html( $page_notes ) ) : '<span class="wcp-page-notes-placeholder">Add notes…</span>'; ?>
            </div>
            <div class="wcp-page-notes-editor" style="display:none;">
                <textarea class="wcp-page-notes-textarea wcp-form-control" rows="4"><?php echo esc_textarea($page_notes); ?></textarea>
                <div class="wcp-page-notes-actions">
                    <button type="button" class="wcp-page-notes-save wcp-btn wcp-btn-primary wcp-btn-sm">Save</button>
                    <button type="button" class="wcp-page-notes-cancel wcp-edit-link">cancel</button>
                    <span class="wcp-page-notes-status"></span>
                </div>
            </div>
        </div>
    </div>

</div><!-- .wcp-page-content -->

<?php
get_footer();
