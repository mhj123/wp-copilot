<?php
/**
 * WP Copilot Theme Functions
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Best-effort repair for text where JSON escape sequences (\n, \n\n, \uXXXX)
 * lost their leading backslash before reaching WordPress — a known Hermes
 * agent encoding bug (external to this repo, see HERMES-INTEGRATION.md),
 * where "\n\nCore" arrives as literal "nnCore" and "—" as "u2014".
 *
 * Only repairs patterns that couldn't plausibly occur in real prose: a bare
 * "u" followed by exactly 4 hex digits (real words never do this), and a
 * bare "n"/"nn" glued directly against punctuation with no surrounding
 * whitespace (real prose always has a space there). Ordinary text is left
 * untouched.
 *
 * @param string $text
 * @return string
 */
function wcp_theme_repair_escaped_text($text) {
    if (!is_string($text) || $text === '') {
        return $text;
    }

    // \uXXXX with the backslash stripped
    $text = preg_replace_callback('/u([0-9a-fA-F]{4})/', function($m) {
        return mb_convert_encoding(pack('n', hexdec($m[1])), 'UTF-8', 'UTF-16BE');
    }, $text);

    // \n\n and \n with the backslash stripped — only where glued directly to
    // punctuation with no space, which real prose never does.
    $text = preg_replace('/([.:;])nn(?=[A-Z0-9\-])/', "$1\n\n", $text);
    $text = preg_replace('/([.:;])n(?=[A-Z0-9\-])/', "$1\n", $text);

    return $text;
}

// Theme setup
function wcp_theme_setup() {
    // Add default posts and comments RSS feed links to head
    add_theme_support('automatic-feed-links');

    // Let WordPress manage the document title
    add_theme_support('title-tag');

    // Enable support for Post Thumbnails
    add_theme_support('post-thumbnails');

    // Switch default core markup to output valid HTML5
    add_theme_support('html5', array(
        'search-form',
        'comment-form',
        'comment-list',
        'gallery',
        'caption',
    ));

    // Add theme support for selective refresh for widgets
    add_theme_support('customize-selective-refresh-widgets');
}
add_action('after_setup_theme', 'wcp_theme_setup');

add_filter('document_title_parts', function($title) {
    if (is_singular()) {
        $title['title'] = get_the_ID();
        unset($title['tagline']);
    }
    return $title;
});

add_filter('admin_title', function($admin_title) {
    global $post;
    if ($post && $post->post_title) {
        $admin_title = str_replace($post->post_title, $post->ID, $admin_title);
    }
    return $admin_title;
});


// Enqueue scripts and styles
function wcp_theme_scripts() {
    // Main theme stylesheet
    wp_enqueue_style('wcp-theme-style', get_stylesheet_uri(), array(), '1.2.0');

    // Custom theme styles — filemtime()-versioned so edits always bust the
    // browser cache without needing a manual version bump (see workspace-ui.css).
    wp_enqueue_style('wcp-theme-custom', get_template_directory_uri() . '/assets/css/theme.css', array(), filemtime(get_template_directory() . '/assets/css/theme.css'));

    // SortableJS for drag-to-reorder. Bundled locally (MIT) — see
    // assets/js/vendor/Sortable.LICENSE.txt.
    wp_enqueue_script('sortablejs', get_template_directory_uri() . '/assets/js/vendor/Sortable.min.js', array(), '1.15.2', true);

    // Markdown renderer — used to render item titles/descriptions, independent
    // of whether AI features are enabled (content may have been AI-generated
    // earlier and still needs to render correctly). Bundled locally (MIT) —
    // see assets/js/vendor/marked.LICENSE.md.
    wp_enqueue_script('marked', get_template_directory_uri() . '/assets/js/vendor/marked.min.js', array(), '12.0.0', true);

    // marked does not sanitise, and what it renders is not trusted (AI output
    // can carry text from web results, PDFs and imports). Every render goes
    // through DOMPurify via window.wcpSafeMarkdown() — see safe-markdown.js.
    // Bundled locally (Apache-2.0 / MPL-2.0) — see assets/js/vendor/purify.LICENSE.txt.
    wp_enqueue_script('dompurify', get_template_directory_uri() . '/assets/js/vendor/purify.min.js', array(), '3.2.6', true);
    wp_enqueue_script('wcp-safe-markdown', get_template_directory_uri() . '/assets/js/safe-markdown.js', array('marked', 'dompurify'), filemtime(get_template_directory() . '/assets/js/safe-markdown.js'), true);

    // Theme JavaScript — filemtime()-versioned, same reasoning as theme.css above.
    wp_enqueue_script('wcp-scope-picker', get_template_directory_uri() . '/assets/js/scope-picker.js', array('jquery'), filemtime(get_template_directory() . '/assets/js/scope-picker.js'), true);
    wp_enqueue_script('wcp-theme-js', get_template_directory_uri() . '/assets/js/theme.js', array('jquery', 'sortablejs', 'wcp-safe-markdown', 'wcp-scope-picker'), filemtime(get_template_directory() . '/assets/js/theme.js'), true);

    // Quick-jump palette (Cmd/Ctrl+K). Logged-in only — it navigates the
    // workspace, so there's no reason to ship the page index to visitors.
    if (is_user_logged_in()) {
        wp_enqueue_script('wcp-quick-jump', get_template_directory_uri() . '/assets/js/quick-jump.js', array('wcp-theme-js'), filemtime(get_template_directory() . '/assets/js/quick-jump.js'), true);
    }

    // Slideshow view (page/heading, full-screen presentation). Logged-in
    // only, same reasoning as quick-jump above.
    if (is_user_logged_in()) {
        wp_enqueue_style('wcp-slideshow', get_template_directory_uri() . '/assets/css/slideshow.css', array(), filemtime(get_template_directory() . '/assets/css/slideshow.css'));
        wp_enqueue_script('wcp-slideshow', get_template_directory_uri() . '/assets/js/slideshow.js', array('wcp-theme-js'), filemtime(get_template_directory() . '/assets/js/slideshow.js'), true);
    }

    // Story map view (page/heading board with release lines). Logged-in only,
    // and only where the plugin class that serves it is present.
    if (is_user_logged_in() && class_exists('WCP_Story_Map')) {
        wp_enqueue_style('wcp-story-map', get_template_directory_uri() . '/assets/css/story-map.css', array(), filemtime(get_template_directory() . '/assets/css/story-map.css'));
        wp_enqueue_script('wcp-story-map', get_template_directory_uri() . '/assets/js/story-map.js', array('wcp-theme-js', 'sortablejs'), filemtime(get_template_directory() . '/assets/js/story-map.js'), true);
    }

    // Voice capture (floating mic + capture sheet); only for users who can use it.
    if (is_user_logged_in() && class_exists('WCP_Voice') && WCP_Voice::is_available() && current_user_can('edit_posts')) {
        wp_enqueue_style('wcp-voice', get_template_directory_uri() . '/assets/css/voice.css', array(), filemtime(get_template_directory() . '/assets/css/voice.css'));
        wp_enqueue_script('wcp-voice', get_template_directory_uri() . '/assets/js/voice.js', array('wcp-theme-js'), filemtime(get_template_directory() . '/assets/js/voice.js'), true);
    }

    // PptxGenJS (slideshow "Export .pptx"): ~470KB, so it is NOT enqueued — slideshow.js
    // loads it on demand from this URL the first time the user exports. MIT licensed,
    // see assets/js/vendor/pptxgenjs.LICENSE.txt.
    $pptx_url = get_template_directory_uri() . '/assets/js/vendor/pptxgen.bundle.js';

    // Localize script with data
    $theme_data = array(
        'pptxUrl' => $pptx_url,
        'restUrl' => rest_url('work-copilot/v1'),
        'delegationRestUrl' => rest_url('wcp-delegation/v1'),
        'nonce' => wp_create_nonce('wp_rest'),
        'homeUrl' => home_url(),
        'adminUrl' => admin_url(),
        'isLoggedIn' => is_user_logged_in(),
        'pageId' => get_queried_object_id(),
        // Brainstorm "Link related items" writes wcp-graph edges, so it needs that plugin.
        'graphEnabled' => class_exists('WCPG_Graph_Repository'),
        'graphRestUrl' => rest_url('wcp-graph/v1'),
        // Voice capture needs the plugin's transcribe endpoint + an OpenAI key.
        'voiceEnabled' => is_user_logged_in() && class_exists('WCP_Voice') && WCP_Voice::is_available() && current_user_can('edit_posts'),
    );

    // Voice capture on a page: save the recording into that page's context.
    if (is_page() && class_exists('WCP_Taxonomy_Sync')) {
        $voice_term = WCP_Taxonomy_Sync::instance()->get_term_for_ref('page', get_queried_object_id());
        if ($voice_term && !is_wp_error($voice_term)) {
            $theme_data['voiceContext'] = array('termId' => (int) $voice_term->term_id, 'name' => html_entity_decode(get_the_title(get_queried_object_id())));
        }
    }

    // The whole page list, for instant client-side filtering in the quick-jump
    // palette — a few KB for ~70 pages, which beats a round trip per keystroke.
    if (is_user_logged_in()) {
        $theme_data['jumpPages'] = wcp_theme_get_flat_page_index();
    }

    wp_localize_script('wcp-theme-js', 'wcpThemeData', $theme_data);
}
add_action('wp_enqueue_scripts', 'wcp_theme_scripts');

// Load after the plugin's front-end stylesheet, when that stylesheet is used.
// This is presentation-only: item behaviour and all REST interactions stay intact.
function wcp_theme_workspace_ui() {
    $dependencies = array('wcp-theme-style', 'wcp-theme-custom');
    if (wp_style_is('work-copilot-public', 'registered')) {
        $dependencies[] = 'work-copilot-public';
    }
    wp_enqueue_style('wcp-workspace-ui', get_template_directory_uri() . '/assets/css/workspace-ui.css', $dependencies, '1.0.' . filemtime(get_template_directory() . '/assets/css/workspace-ui.css'));
}
add_action('wp_enqueue_scripts', 'wcp_theme_workspace_ui', 100);

// MJPM v2 site skin ("MJPM Chat Redesign v2"): warm cream surfaces, terracotta
// accent, light sidebar, dark pill buttons. Loaded after every other theme and
// plugin stylesheet and mostly re-points the --wcp-* tokens, so it is
// presentation only. The AI widget has its own skin (ai-widget-v2.css), which
// shares these fonts. Fonts load from Google Fonts as the design specifies, and
// the skin falls back to system fonts if they don't.
function wcp_theme_v2_skin() {
    wp_enqueue_style(
        'wcp-v2-fonts',
        'https://fonts.googleapis.com/css2?family=Instrument+Sans:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap',
        array(),
        null
    );
    $path = get_template_directory() . '/assets/css/theme-v2.css';
    wp_enqueue_style(
        'wcp-theme-v2',
        get_template_directory_uri() . '/assets/css/theme-v2.css',
        array('wcp-workspace-ui', 'wcp-v2-fonts'),
        file_exists($path) ? filemtime($path) : false
    );
}
add_action('wp_enqueue_scripts', 'wcp_theme_v2_skin', 110);

/**
 * Return a stable pastel accent for the top-level page that owns the current
 * view. Descendants inherit it, so a user keeps a visual sense of place while
 * moving through a deep page tree. No page IDs or manually maintained colour
 * map are required.
 */
function wcp_theme_section_accent() {
    $page_id = is_page() ? get_queried_object_id() : 0;
    if (!$page_id) {
        return 'hsl(252 82% 62%)';
    }

    $ancestors = get_post_ancestors($page_id);
    $top_id = !empty($ancestors) ? (int) end($ancestors) : (int) $page_id;
    // A golden-angle sequence distributes adjacent IDs across distinct hues.
    // fmod() (not %) since 137.508 is non-integer — PHP 8.1+ deprecates the
    // modulo operator's implicit float-to-int coercion.
    $hue = (int) fmod($top_id * 137.508, 360);

    return sprintf('hsl(%d 68%% 54%%)', $hue);
}

// Get hierarchical page tree
function wcp_theme_get_page_tree($parent_id = 0) {
    $args = array(
        'post_type' => 'page',
        'post_parent' => $parent_id,
        'orderby' => 'menu_order title',
        'order' => 'ASC',
        'posts_per_page' => -1,
        'post_status' => 'publish',
    );

    return get_posts($args);
}

// Return array of ancestor page IDs for a given page (parent, grandparent, …)
function wcp_theme_get_page_ancestors($page_id) {
    $ancestors = array();
    $p = get_post($page_id);
    while ($p && $p->post_parent) {
        $ancestors[] = (int) $p->post_parent;
        $p = get_post($p->post_parent);
    }
    return $ancestors;
}

/**
 * Flat index of every published page, for the Cmd/Ctrl+K quick-jump palette.
 *
 * Deliberately does NOT reuse wcp_theme_get_page_tree() recursively the way
 * wcp_theme_build_page_nav() does: that issues one query per page, and this runs
 * on every page load. One query, grouped by parent in memory, then walked
 * depth-first — so ordering matches the sidebar (parent immediately followed
 * by its own children, each level sorted by menu_order/title) rather than a
 * single flat alphabetical sort across every page regardless of parent, which
 * would interleave a page with its own children in the palette's default view.
 *
 * @return array List of array{id:int, title:string, path:string[], url:string}
 *               where `path` is ancestor titles, root first, excluding the page.
 */
function wcp_theme_get_flat_page_index() {
    $pages = get_posts(array(
        'post_type'      => 'page',
        'post_status'    => 'publish',
        'posts_per_page' => -1,
        'orderby'        => 'menu_order title',
        'order'          => 'ASC',
    ));

    $by_parent = array();
    foreach ($pages as $page) {
        $by_parent[(int) $page->post_parent][] = $page;
    }

    $index = array();

    // Depth-first walk from the roots, mirroring wcp_theme_get_page_tree()'s
    // per-level ordering without its per-node query.
    $walk = function ($parent_id, $path, $depth) use (&$walk, &$by_parent, &$index) {
        if ($depth > 20 || empty($by_parent[$parent_id])) {
            return; // guards a corrupted post_parent cycle; real nesting never nears this
        }
        foreach ($by_parent[$parent_id] as $page) {
            $index[] = array(
                'id'    => (int) $page->ID,
                'title' => $page->post_title,
                'path'  => $path,
                'url'   => get_permalink($page->ID),
            );
            $walk((int) $page->ID, array_merge($path, array($page->post_title)), $depth + 1);
        }
    };
    $walk(0, array(), 0);

    return $index;
}

// Recursively build collapsible page navigation.
// Subpages are hidden by default; ancestors of the current page are pre-expanded.
function wcp_theme_build_page_nav($parent_id = 0, $current_page_id = 0, $depth = 0, $open_ids = array()) {
    $pages = wcp_theme_get_page_tree($parent_id);
    if (empty($pages)) return '';

    $output = '<ul class="wcp-page-list">';

    foreach ($pages as $page) {
        $is_current  = ($page->ID === $current_page_id);
        $is_open     = $is_current || in_array($page->ID, $open_ids);
        $children    = wcp_theme_build_page_nav($page->ID, $current_page_id, $depth + 1, $open_ids);
        $has_children = !empty($children);

        $classes = array();
        if ($is_current)  $classes[] = 'current-page';

        $output .= '<li' . ($classes ? ' class="' . implode(' ', $classes) . '"' : '') . '>';
        $output .= '<div class="wcp-nav-row">';

        if ($has_children) {
            $output .= '<button type="button" class="wcp-nav-toggle" data-page-id="' . $page->ID . '" aria-expanded="' . ($is_open ? 'true' : 'false') . '">'
                     . ($is_open ? '▾' : '▸') . '</button>';
        } else {
            $output .= '<span class="wcp-nav-toggle-spacer"></span>';
        }

        $output .= '<a href="' . esc_url(get_permalink($page->ID)) . '">' . esc_html($page->post_title) . '</a>';
        $output .= '</div>';

        if ($has_children) {
            $output .= '<div class="wcp-nav-children"' . (!$is_open ? ' style="display:none;"' : '') . '>';
            $output .= $children;
            $output .= '</div>';
        }

        $output .= '</li>';
    }

    $output .= '</ul>';
    return $output;
}

// Get context term for a page
// Memoized per request: this is looked up repeatedly for the same page
// (page.php, get_page_pinned_items(), get_page_only_items()) and each lookup
// is an unindexed meta_query — caching avoids re-running it every time.
function wcp_theme_get_page_context_term($page_id) {
    static $cache = array();

    if (array_key_exists($page_id, $cache)) {
        return $cache[$page_id];
    }

    $terms = get_terms(array(
        'taxonomy' => 'wcp_context',
        'hide_empty' => false,
        'meta_query' => array(
            array('key' => 'wcp_ref_type', 'value' => 'page'),
            array('key' => 'wcp_ref_id', 'value' => $page_id),
        ),
    ));

    return $cache[$page_id] = (!empty($terms) ? $terms[0] : null);
}

// Get items for a page
/**
 * tax_query clause that excludes Done tasks. Done items are hidden everywhere in
 * the frontend UI (they remain findable in WP Admin). NOT IN also keeps every
 * post that has no task_status at all — info/learning/spec and open tasks.
 */
function wcp_theme_exclude_done_clause() {
    return array(
        'taxonomy' => 'task_status',
        'field'    => 'slug',
        'terms'    => array('done'),
        'operator' => 'NOT IN',
    );
}

/**
 * tax_query clause that excludes pinned items. Pinned items are lifted out of
 * their normal lists and shown in a "Pinned" block at the top of the page.
 */
function wcp_theme_exclude_pinned_clause() {
    return array(
        'taxonomy' => 'pinned',
        'field'    => 'slug',
        'terms'    => array('yes'),
        'operator' => 'NOT IN',
    );
}

/**
 * Pinned items for a page: those marked pinned within this page's own context
 * or any of its (live) heading contexts — the same scope the page renders.
 * Done tasks stay hidden even when pinned.
 */
function wcp_theme_get_page_pinned_items($page_id) {
    $page_term = wcp_theme_get_page_context_term($page_id);
    if (!$page_term) {
        return array();
    }

    $term_ids = array($page_term->term_id);
    foreach (wcp_theme_get_page_headings($page_id) as $heading) {
        $term = wcp_theme_get_heading_context_term($heading->ID);
        if ($term) {
            $term_ids[] = $term->term_id;
        }
    }

    return get_posts(array(
        'post_type'      => 'post',
        'post_status'    => 'publish',
        'post_parent'    => 0,
        'posts_per_page' => -1,
        'orderby'        => array('menu_order' => 'ASC', 'date' => 'DESC'),
        'tax_query'      => array(
            'relation' => 'AND',
            array(
                'taxonomy'         => 'wcp_context',
                'field'            => 'term_id',
                'terms'            => $term_ids,
                'include_children' => false,
            ),
            array(
                'taxonomy' => 'pinned',
                'field'    => 'slug',
                'terms'    => array('yes'),
            ),
            wcp_theme_exclude_done_clause(),
        ),
    ));
}

function wcp_theme_get_page_items($page_id, $filters = array()) {
    $context_term = wcp_theme_get_page_context_term($page_id);

    if (!$context_term) {
        return array();
    }

    // Get term and all descendants
    $term_ids = array($context_term->term_id);
    $children = get_term_children($context_term->term_id, 'wcp_context');
    if (!is_wp_error($children)) {
        $term_ids = array_merge($term_ids, $children);
    }

    $args = array(
        'post_type' => 'post',
        'posts_per_page' => -1,
        'tax_query' => array(
            array(
                'taxonomy' => 'wcp_context',
                'field' => 'term_id',
                'terms' => $term_ids,
            ),
        ),
        'orderby' => 'date',
        'order' => 'ASC',
    );

    $args['tax_query'][] = wcp_theme_exclude_done_clause();

    // Apply filters
    if (!empty($filters['item_type'])) {
        $args['tax_query'][] = array(
            'taxonomy' => 'item_type',
            'field' => 'slug',
            'terms' => $filters['item_type'],
        );
    }

    if (!empty($filters['priority'])) {
        $args['tax_query'][] = array(
            'taxonomy' => 'priority',
            'field' => 'slug',
            'terms' => $filters['priority'],
        );
    }

    return get_posts($args);
}

// Enqueue AI widget assets
function wcp_theme_enqueue_ai_widget() {
    if (is_admin() || !is_user_logged_in() || !get_option('wcp_ai_enabled', false)) {
        return;
    }

    // filemtime()-versioned so edits always bust the browser cache without
    // needing a manual version bump (same fix applied to theme.css/theme.js —
    // a stale hardcoded version here previously meant JS edits silently never
    // reached the browser until a hard refresh).
    $widget_css_path = get_template_directory() . '/assets/css/ai-widget.css';
    $widget_js_path  = get_template_directory() . '/assets/js/ai-widget.js';

    // Enqueue widget CSS
    wp_enqueue_style(
        'wcp-ai-widget',
        get_template_directory_uri() . '/assets/css/ai-widget.css',
        array(),
        file_exists($widget_css_path) ? filemtime($widget_css_path) : false
    );

    // MJPM v2 skin: loaded after ai-widget.css, it restyles all three widget
    // instances (Chat tab, page side panel, Brainstorm item mode) to the
    // "MJPM Chat Redesign v2" design. Presentation only. Fonts come from Google
    // Fonts (Instrument Sans for UI, JetBrains Mono for small labels), as the
    // design specifies; the skin falls back to system fonts if they don't load.
    $widget_v2_path = get_template_directory() . '/assets/css/ai-widget-v2.css';
    wp_enqueue_style(
        'wcp-ai-widget-v2',
        get_template_directory_uri() . '/assets/css/ai-widget-v2.css',
        array('wcp-ai-widget', 'wcp-v2-fonts'), // fonts are enqueued by wcp_theme_v2_skin()
        file_exists($widget_v2_path) ? filemtime($widget_v2_path) : false
    );

    // Markdown renderer is registered unconditionally in wcp_theme_scripts()
    // above — just declared as a dependency here.

    // Enqueue widget JavaScript
    wp_enqueue_script(
        'wcp-ai-widget',
        get_template_directory_uri() . '/assets/js/ai-widget.js',
        array('jquery', 'wcp-safe-markdown'),
        file_exists($widget_js_path) ? filemtime($widget_js_path) : false,
        true
    );
}
add_action('wp_enqueue_scripts', 'wcp_theme_enqueue_ai_widget');

// Include AI widget in footer
function wcp_theme_ai_widget_footer() {
    if (is_admin() || !is_user_logged_in() || !get_option('wcp_ai_enabled', false)) {
        return;
    }

    // The homepage renders its own embedded instance inside the "Chat" tab
    // (see index.php) — skip the floating one there to avoid two widget
    // instances sharing the same DOM ids on one page.
    if (is_front_page()) {
        return;
    }

    // Brainstorm mode (single item with ?brainstorm=1): the same widget in "item
    // mode" — Brainstorm chips and a per-item conversation instead of page chips.
    if (is_singular('post')) {
        $item_id = get_queried_object_id();
        if (!empty($_GET['brainstorm']) && $item_id && current_user_can('edit_post', $item_id)) {
            get_template_part('template-parts/ai-widget', null, array('item_id' => $item_id));
        }
        return; // never the page-mode widget on an item
    }

    get_template_part('template-parts/ai-widget');
}

/**
 * The page an item primarily belongs to (its first page context, or the page a
 * heading context hangs off) — used as the widget's page context for mission
 * lookups in Brainstorm mode. 0 when it has none.
 */
function wcp_theme_item_primary_page_id($item_id) {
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
add_action('wp_footer', 'wcp_theme_ai_widget_footer');

// Quick-jump palette markup (Cmd/Ctrl+K). Unlike the AI widget this has no
// feature-flag gate — navigation shouldn't depend on AI settings — and it is
// wanted on the front page too, so there's no is_front_page() skip.
function wcp_theme_quick_nav_footer() {
    if (is_admin() || !is_user_logged_in()) {
        return;
    }

    get_template_part('template-parts/quick-nav');
}
add_action('wp_footer', 'wcp_theme_quick_nav_footer');

// Add body classes
function wcp_theme_body_classes($classes) {
    if (is_page()) {
        $classes[] = 'wcp-page-view';
    }
    return $classes;
}
add_filter('body_class', 'wcp_theme_body_classes');

// Get Headings directly under a Page
function wcp_theme_get_page_headings($page_id) {
    return get_posts(array(
        'post_type' => 'wcp_heading',
        'posts_per_page' => -1,
        'orderby' => 'menu_order title',
        'order' => 'ASC',
        'meta_query' => array(
            array('key' => '_wcp_parent_type', 'value' => 'page'),
            array('key' => '_wcp_parent_id', 'value' => $page_id),
        ),
    ));
}

// Get context term for a Heading
// Memoized per request — see wcp_theme_get_page_context_term() above; same
// lookup is repeated once per heading across the pinned/page-only/main loops.
function wcp_theme_get_heading_context_term($heading_id) {
    static $cache = array();

    if (array_key_exists($heading_id, $cache)) {
        return $cache[$heading_id];
    }

    $terms = get_terms(array(
        'taxonomy' => 'wcp_context',
        'hide_empty' => false,
        'meta_query' => array(
            array('key' => 'wcp_ref_type', 'value' => 'wcp_heading'),
            array('key' => 'wcp_ref_id', 'value' => $heading_id),
        ),
    ));
    return $cache[$heading_id] = (!empty($terms) ? $terms[0] : null);
}

// Get items for a specific Heading
function wcp_theme_get_heading_items($heading_id) {
    $heading_term = wcp_theme_get_heading_context_term($heading_id);
    if (!$heading_term) return array();

    return get_posts(array(
        'post_type'      => 'post',
        'post_parent'    => 0,
        'posts_per_page' => -1,
        'tax_query' => array(
            array(
                'taxonomy' => 'wcp_context',
                'field' => 'term_id',
                'terms' => $heading_term->term_id,
            ),
            wcp_theme_exclude_done_clause(),
            wcp_theme_exclude_pinned_clause(),
        ),
        'orderby' => array('menu_order' => 'ASC', 'date' => 'ASC'),
    ));
}

// Get direct children of an item (subitems one level deep)
function wcp_theme_get_item_children( $item_id ) {
    return get_posts( array(
        'post_type'      => 'post',
        'post_status'    => 'publish',
        'post_parent'    => (int) $item_id,
        'posts_per_page' => -1,
        'orderby'        => array( 'menu_order' => 'ASC', 'date' => 'ASC' ),
    ) );
}

// Phrase anchors of a writing-mode paragraph: children carrying
// _wcp_anchor_text, each with the references linked to it. Those links are
// wcp-graph edges (reference --discusses--> anchor), read here from the anchor's
// inbound edges; without wcp-graph the lists are simply empty.
function wcp_theme_get_item_phrases( $item_id ) {
    $phrases = array();
    $children = get_posts( array(
        'post_type'      => 'post',
        'post_status'    => 'publish',
        'post_parent'    => (int) $item_id,
        'posts_per_page' => -1,
        'meta_key'       => '_wcp_anchor_text',
    ) );
    $graph = class_exists( 'WCPG_Graph_Repository' ) ? WCPG_Graph_Repository::instance() : null;
    foreach ( $children as $child ) {
        $refs = array();
        if ( $graph ) {
            $edges = $graph->edges_for_post( $child->ID );
            foreach ( $edges['inbound'] as $edge ) {
                if ( ! empty( $edge['derived'] ) ) { continue; } // contains/within structure, not references
                $refs[] = array(
                    'id'        => (int) $edge['subject_id'],
                    'title'     => (string) $edge['subject_title'],
                    'url'       => (string) get_post_meta( $edge['subject_id'], '_wcp_source_url', true ),
                    'predicate' => (string) $edge['predicate'],
                );
            }
        }
        $phrases[] = array(
            'id'    => $child->ID,
            'text'  => (string) get_post_meta( $child->ID, '_wcp_anchor_text', true ),
            'start' => (int) get_post_meta( $child->ID, '_wcp_anchor_start', true ),
            'refs'  => $refs,
        );
    }
    return $phrases;
}

// Render an item row and recursively render its children beneath it.
// $filter_context_ids: context term IDs that are already implied by the
// current page/heading and should be hidden from the context pill display.
function wcp_theme_render_item_tree( $item, $depth = 0, $filter_context_ids = array(), $page_id = 0 ) {
    $item_types    = wp_get_post_terms( $item->ID, 'item_type',   array( 'fields' => 'names' ) );
    $priorities    = wp_get_post_terms( $item->ID, 'priority',    array( 'fields' => 'names' ) );
    $task_statuses = wp_get_post_terms( $item->ID, 'task_status', array( 'fields' => 'slugs' ) );
    $item_tags     = wp_get_post_terms( $item->ID, 'post_tag',    array( 'fields' => 'names' ) );
    if ( empty( $filter_context_ids ) ) {
        $item_contexts = wp_get_post_terms( $item->ID, 'wcp_context', array( 'fields' => 'names' ) );
    } else {
        $item_contexts = array_values( array_map(
            function( $t ) { return $t->name; },
            array_filter(
                wp_get_post_terms( $item->ID, 'wcp_context' ),
                function( $t ) use ( $filter_context_ids ) { return ! in_array( $t->term_id, $filter_context_ids ); }
            )
        ) );
    }
    $children = wcp_theme_get_item_children( $item->ID );
    $_item_has_children = ! empty( $children );

    include locate_template( 'template-parts/item-row.php' );

    if ( $_item_has_children ) {
        echo '<div class="wcp-subitems-list" data-parent-id="' . esc_attr( $item->ID ) . '">';
        foreach ( $children as $child ) {
            wcp_theme_render_item_tree( $child, $depth + 1, $filter_context_ids, $page_id );
        }
        echo '</div>';
    }
}

// Get items belonging directly to a page — excludes items in child page contexts
// and items in live heading contexts (those render under their heading).
// Items in orphaned heading contexts (heading term exists, heading post doesn't) are included.
function wcp_theme_get_page_only_items($page_id) {
    $page_term = wcp_theme_get_page_context_term($page_id);
    if (!$page_term) return array();

    // Terms to include: the page's own term + any orphaned heading terms
    $include_term_ids = array($page_term->term_id);

    // Terms to always exclude: live heading terms (rendered in headings loop)
    $headings = wcp_theme_get_page_headings($page_id);
    $live_heading_term_ids = array();
    foreach ($headings as $heading) {
        $term = wcp_theme_get_heading_context_term($heading->ID);
        if ($term) $live_heading_term_ids[] = $term->term_id;
    }

    // Collect orphaned heading terms: direct children of the page's context term
    // that are not live heading terms. These are items from deleted headings and
    // should be "adopted" into the page level.
    // Note: child page terms are intentionally NOT excluded here. An item explicitly
    // assigned to both a parent page and a child page must appear on both.
    // The IN check on include_term_ids already ensures items appear only on pages
    // they were explicitly assigned to — no child-page NOT IN needed.
    $child_page_term_ids = array(); // still needed to detect orphaned vs child-page terms
    $child_pages = get_pages(array('parent' => $page_id, 'post_status' => 'publish'));
    foreach ($child_pages as $child) {
        $child_term = wcp_theme_get_page_context_term($child->ID);
        if ($child_term) $child_page_term_ids[] = $child_term->term_id;
    }

    $not_orphaned = array_merge($live_heading_term_ids, $child_page_term_ids);
    $direct_children = get_terms(array(
        'taxonomy'   => 'wcp_context',
        'parent'     => $page_term->term_id,
        'hide_empty' => false,
    ));
    if (!is_wp_error($direct_children)) {
        foreach ($direct_children as $child_term) {
            if (!in_array($child_term->term_id, $not_orphaned)) {
                $include_term_ids[] = $child_term->term_id;
            }
        }
    }

    // Only exclude items that have a live heading term — those belong under their
    // heading section, not at page level. Child page terms are NOT excluded so that
    // items assigned to multiple pages all appear where they were assigned.
    $tax_query = array(
        'relation' => 'AND',
        array(
            'taxonomy'         => 'wcp_context',
            'field'            => 'term_id',
            'terms'            => $include_term_ids,
            'include_children' => false, // don't bleed into subpage/subheading terms
        ),
    );

    if (!empty($live_heading_term_ids)) {
        $tax_query[] = array(
            'taxonomy' => 'wcp_context',
            'field'    => 'term_id',
            'terms'    => $live_heading_term_ids,
            'operator' => 'NOT IN',
        );
    }

    $tax_query[] = wcp_theme_exclude_done_clause();
    $tax_query[] = wcp_theme_exclude_pinned_clause();

    return get_posts(array(
        'post_type'      => 'post',
        'post_parent'    => 0,
        'posts_per_page' => -1,
        'tax_query'      => $tax_query,
        'orderby'        => array('menu_order' => 'ASC', 'date' => 'DESC'),
    ));
}

/**
 * Render a single item as a Markdown section: title, content/description,
 * source URL if present, and any subitems nested one heading level deeper
 * (capped at ###### so deep nesting stays valid Markdown). Item content
 * already carries markdown-style formatting where the AI/import flows write
 * it (bullets, **bold**, # headings) so it's used near-verbatim, just trimmed.
 */
function wcp_theme_item_to_markdown($item, $depth = 0, $base_level = 3) {
    $title      = trim($item->post_title);
    $content    = trim($item->post_content);
    $source_url = get_post_meta($item->ID, '_wcp_source_url', true);
    $level      = min($base_level + $depth, 6);

    $md = str_repeat('#', $level) . " {$title}\n\n";
    if ($content !== '') {
        $md .= $content . "\n\n";
    }
    if ($source_url) {
        $md .= "Source: {$source_url}\n\n";
    }

    foreach (wcp_theme_get_item_children($item->ID) as $child) {
        $md .= wcp_theme_item_to_markdown($child, $depth + 1, $base_level);
    }

    return $md;
}

/**
 * Render one heading's items (+ subitems, via wcp_theme_item_to_markdown's
 * own recursion) as Markdown, at the given heading level: 2 when nested
 * under a page export (page is #, heading is ##, items start at ###), 1
 * when the heading itself is the export's root (heading is #, items start
 * at ##). Includes the heading's own description too — goal headings carry
 * one in post_content.
 */
function wcp_theme_heading_to_markdown($heading, $level = 2) {
    $md = str_repeat('#', $level) . " {$heading->post_title}\n\n";

    $heading_content = trim(wp_strip_all_tags(apply_filters('the_content', $heading->post_content)));
    if ($heading_content !== '') {
        $md .= $heading_content . "\n\n";
    }

    foreach (wcp_theme_get_heading_items($heading->ID) as $item) {
        $md .= wcp_theme_item_to_markdown($item, 0, $level + 1);
    }

    return $md;
}

/**
 * Export a page's content, headings, and items (title, description, source
 * URL) to a Markdown document. Page-scoped, not a whole-corpus export —
 * see WCP_CSV_Exporter (wp-copilot plugin) for the site-wide equivalent.
 */
function wcp_theme_export_page_to_markdown($page_id) {
    $page = get_post($page_id);
    if (!$page || $page->post_type !== 'page') {
        return '';
    }

    $md = "# {$page->post_title}\n\n";

    $page_content = trim(wp_strip_all_tags(apply_filters('the_content', $page->post_content)));
    if ($page_content !== '') {
        $md .= $page_content . "\n\n";
    }

    foreach (wcp_theme_get_page_only_items($page_id) as $item) {
        $md .= wcp_theme_item_to_markdown($item);
    }

    foreach (wcp_theme_get_page_headings($page_id) as $heading) {
        $md .= wcp_theme_heading_to_markdown($heading, 2);
    }

    return $md;
}

/**
 * Export a single heading's own content, items, and subitems to a Markdown
 * document — the heading-level counterpart to wcp_theme_export_page_to_markdown().
 */
function wcp_theme_export_heading_to_markdown($heading_id) {
    $heading = get_post($heading_id);
    if (!$heading || $heading->post_type !== 'wcp_heading') {
        return '';
    }

    return wcp_theme_heading_to_markdown($heading, 1);
}

/**
 * Serve the Markdown export as a file download — same admin-post + raw
 * header()/exit pattern the plugin's CSV export already uses
 * (WCP_Admin::handle_export_csv()), just page-scoped and theme-side since
 * the underlying per-page heading/item query helpers above are theme-owned.
 */
function wcp_theme_handle_export_page_md() {
    $page_id = isset($_POST['page_id']) ? (int) $_POST['page_id'] : 0;
    $page    = $page_id ? get_post($page_id) : null;
    if (!$page || $page->post_type !== 'page') {
        wp_die(__('Invalid page.', 'work-copilot-theme'), '', array('response' => 404));
    }
    if (!current_user_can('edit_post', $page_id)) {
        wp_die(__('You do not have permission to export this page.', 'work-copilot-theme'), '', array('response' => 403));
    }
    check_admin_referer('wcp_export_page_md_' . $page_id);

    $markdown = wcp_theme_export_page_to_markdown($page_id);
    $filename = sanitize_title($page->post_title) . '.md';

    nocache_headers();
    header('Content-Type: text/markdown; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo $markdown;
    exit;
}
add_action('admin_post_wcp_export_page_md', 'wcp_theme_handle_export_page_md');

/**
 * Serve a single heading's Markdown export as a file download — the
 * heading-level counterpart to wcp_theme_handle_export_page_md().
 */
function wcp_theme_handle_export_heading_md() {
    $heading_id = isset($_POST['heading_id']) ? (int) $_POST['heading_id'] : 0;
    $heading    = $heading_id ? get_post($heading_id) : null;
    if (!$heading || $heading->post_type !== 'wcp_heading') {
        wp_die(__('Invalid heading.', 'work-copilot-theme'), '', array('response' => 404));
    }
    if (!current_user_can('edit_post', $heading_id)) {
        wp_die(__('You do not have permission to export this section.', 'work-copilot-theme'), '', array('response' => 403));
    }
    check_admin_referer('wcp_export_heading_md_' . $heading_id);

    $markdown = wcp_theme_export_heading_to_markdown($heading_id);
    $filename = sanitize_title($heading->post_title) . '.md';

    nocache_headers();
    header('Content-Type: text/markdown; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo $markdown;
    exit;
}
add_action('admin_post_wcp_export_heading_md', 'wcp_theme_handle_export_heading_md');

/**
 * Slideshow view — data builders.
 *
 * Produce a plain, serializable slide array for the read-only slideshow overlay:
 * array{title:string, body:string|null, bullets:array{text,level,checked}[]}[]
 *
 * Deliberately additive: reuses the existing wcp_theme_get_* query functions so
 * the slideshow's content scope (done/pinned filtering) matches the live page
 * exactly, and builds no new content model. `body` stays raw, unrendered
 * Markdown — the client renders it via marked.js, same as everywhere else item
 * descriptions are shown.
 */

/**
 * True/false for a task item's done state, null for anything else. Factored
 * out of item-row.php's inline $is_task/$is_done computation (lines 9-10) so
 * the slideshow can apply the same rule while walking items fresh, without
 * needing pre-fetched term arrays. item-row.php is left untouched.
 */
function wcp_theme_item_checked_state($item) {
    $types = wp_get_post_terms($item->ID, 'item_type', array('fields' => 'slugs'));
    if (is_wp_error($types) || empty($types) || $types[0] !== 'task') {
        return null;
    }
    $statuses = wp_get_post_terms($item->ID, 'task_status', array('fields' => 'slugs'));
    return !is_wp_error($statuses) && !empty($statuses) && $statuses[0] === 'done';
}

/**
 * Flatten an item's checklist (_wcp_subtasks) and real subitems into one
 * ordered, leveled bullet list.
 *
 * Rule: an item's own checklist entries are emitted first (their stored JSON
 * order — already the display order in item-row.php), then each direct
 * subitem, immediately followed by that subitem's own bullets one level
 * deeper. This is the same walk-then-recurse shape wcp_theme_render_item_tree()
 * already uses everywhere, just building a flat array with an explicit level
 * instead of nested HTML — so a checklist entry and a subitem both read as one
 * indent step under the item they belong to, checklist first.
 *
 * @param WP_Post $item
 * @param int     $level
 * @return array{text:string, level:int, checked:bool|null}[]
 */
function wcp_theme_item_to_slide_bullets($item, $level = 0) {
    $bullets = array();

    $subtasks = json_decode(get_post_meta($item->ID, '_wcp_subtasks', true) ?: '[]', true);
    if (is_array($subtasks)) {
        foreach ($subtasks as $entry) {
            $bullets[] = array(
                'text'    => isset($entry['title']) ? $entry['title'] : '',
                'level'   => $level,
                'checked' => !empty($entry['done']),
            );
        }
    }

    foreach (wcp_theme_get_item_children($item->ID) as $child) {
        $bullets[] = array(
            'text'    => $child->post_title,
            'level'   => $level,
            'checked' => wcp_theme_item_checked_state($child),
        );
        $bullets = array_merge($bullets, wcp_theme_item_to_slide_bullets($child, $level + 1));
    }

    return $bullets;
}

/**
 * Recursively tally an item's own post_tag terms, plus every subitem's,
 * into $counts by name. Mirrors wcp_theme_item_to_slide_bullets()'s walk
 * (wcp_theme_get_item_children() recursion) but collects tags instead of
 * bullets.
 */
function wcp_theme_tally_item_tags($item, &$counts) {
    $tags = wp_get_post_terms($item->ID, 'post_tag', array('fields' => 'names'));
    if (!is_wp_error($tags)) {
        foreach ($tags as $tag) {
            $counts[$tag] = isset($counts[$tag]) ? $counts[$tag] + 1 : 1;
        }
    }
    foreach (wcp_theme_get_item_children($item->ID) as $child) {
        wcp_theme_tally_item_tags($child, $counts);
    }
}

/**
 * Every distinct post_tag used by any item actually rendered on this page —
 * page-level items, every heading's items, pinned items, and their subitems
 * to any depth — with a count of how many items carry each.
 *
 * wcp_theme_get_page_only_items()/wcp_theme_get_heading_items() both exclude
 * pinned items (rendered in their own section elsewhere on the page, via
 * wcp_theme_get_page_pinned_items()) — walking only those two would silently
 * omit any tag that exists solely on a pinned item, so pinned items are
 * walked too. Done items stay excluded: they're genuinely not rendered
 * anywhere on the page.
 *
 * @return array{name:string, count:int}[] sorted by name
 */
function wcp_theme_get_page_all_tags($page_id) {
    $counts = array();

    foreach (wcp_theme_get_page_only_items($page_id) as $item) {
        wcp_theme_tally_item_tags($item, $counts);
    }

    foreach (wcp_theme_get_page_headings($page_id) as $heading) {
        foreach (wcp_theme_get_heading_items($heading->ID) as $item) {
            wcp_theme_tally_item_tags($item, $counts);
        }
    }

    foreach (wcp_theme_get_page_pinned_items($page_id) as $item) {
        wcp_theme_tally_item_tags($item, $counts);
    }

    ksort($counts, SORT_NATURAL | SORT_FLAG_CASE);

    $tags = array();
    foreach ($counts as $name => $count) {
        $tags[] = array('name' => $name, 'count' => $count);
    }
    return $tags;
}

/**
 * One slide for a single item — used by the heading-level deck, where each
 * item directly under the heading becomes its own slide.
 */
function wcp_theme_item_to_slide($item) {
    return array(
        'title'   => $item->post_title,
        'body'    => trim($item->post_content) !== '' ? $item->post_content : null,
        'bullets' => wcp_theme_item_to_slide_bullets($item, 0),
    );
}

/**
 * Item-level slides for a page deck: one slide for EVERY item (even empty ones,
 * flagged `empty` so the viewer can show a "to fill in" placeholder), tagged
 * kind=item so the viewer's "Item slides" toggle can filter them client-side.
 * $kicker is the heading/page title shown above the item title.
 */
function wcp_theme_items_to_detail_slides($items, $kicker) {
    $slides = array();
    foreach ($items as $item) {
        $slide = wcp_theme_item_to_slide($item);
        $slide['kind']   = 'item';
        $slide['kicker'] = $kicker;
        $slide['empty']  = $slide['body'] === null && empty($slide['bullets']);
        $slides[] = $slide;
    }
    return $slides;
}

/**
 * Page-level slideshow: an optional lead-in slide for page-only items (items
 * with no heading — otherwise silently missing from the deck), followed by
 * one slide per heading.
 */
function wcp_theme_get_page_slideshow_data($page_id) {
    $slides = array();

    $page_only_items = wcp_theme_get_page_only_items($page_id);
    if (!empty($page_only_items)) {
        $bullets = array();
        foreach ($page_only_items as $item) {
            $bullets[] = array(
                'text'    => $item->post_title,
                'level'   => 0,
                'checked' => wcp_theme_item_checked_state($item),
            );
            $bullets = array_merge($bullets, wcp_theme_item_to_slide_bullets($item, 1));
        }
        $page = get_post($page_id);
        $slides[] = array(
            'kind'    => 'heading',
            'title'   => $page ? $page->post_title : '',
            'body'    => null,
            'bullets' => $bullets,
        );
        $slides = array_merge($slides, wcp_theme_items_to_detail_slides($page_only_items, $page ? $page->post_title : ''));
    }

    foreach (wcp_theme_get_page_headings($page_id) as $heading) {
        $bullets = array();
        $heading_items = wcp_theme_get_heading_items($heading->ID);
        foreach ($heading_items as $item) {
            $bullets[] = array(
                'text'    => $item->post_title,
                'level'   => 0,
                'checked' => wcp_theme_item_checked_state($item),
            );
            $bullets = array_merge($bullets, wcp_theme_item_to_slide_bullets($item, 1));
        }
        $slides[] = array(
            'kind'    => 'heading',
            'title'   => $heading->post_title,
            'body'    => null,
            'bullets' => $bullets,
        );
        $slides = array_merge($slides, wcp_theme_items_to_detail_slides($heading_items, $heading->post_title));
    }

    return $slides;
}

/**
 * Heading-level slideshow: one slide per item directly under the heading,
 * each carrying its own description and its own subitems/checklist.
 */
function wcp_theme_get_heading_slideshow_data($heading_id) {
    $slides = array();
    foreach (wcp_theme_get_heading_items($heading_id) as $item) {
        $slides[] = wcp_theme_item_to_slide($item);
    }
    return $slides;
}

// Get breadcrumb trail for a Page
function wcp_theme_get_page_breadcrumbs($page_id) {
    $breadcrumbs = array();
    $current_page = get_post($page_id);

    if (!$current_page) {
        return $breadcrumbs;
    }

    // Build breadcrumb trail by walking up parent chain
    $trail = array();
    $current = $current_page;

    while ($current) {
        $trail[] = array(
            'id' => $current->ID,
            'title' => $current->post_title,
            'url' => get_permalink($current->ID),
        );

        if ($current->post_parent) {
            $current = get_post($current->post_parent);
        } else {
            $current = null;
        }
    }

    // Reverse to get root-to-current order
    return array_reverse($trail);
}

// Get breadcrumb trail for a Heading
function wcp_theme_get_heading_breadcrumbs($heading_id) {
    $breadcrumbs = array();
    $heading = get_post($heading_id);

    if (!$heading || $heading->post_type !== 'wcp_heading') {
        return $breadcrumbs;
    }

    // Get parent type and ID
    $parent_type = get_post_meta($heading_id, '_wcp_parent_type', true);
    $parent_id = get_post_meta($heading_id, '_wcp_parent_id', true);

    // Build parent breadcrumbs first
    if ($parent_type === 'page' && $parent_id) {
        $breadcrumbs = wcp_theme_get_page_breadcrumbs($parent_id);
    } elseif ($parent_type === 'wcp_heading' && $parent_id) {
        $breadcrumbs = wcp_theme_get_heading_breadcrumbs($parent_id);
    }

    // Add current heading
    $breadcrumbs[] = array(
        'id' => $heading->ID,
        'title' => $heading->post_title,
        'url' => null, // Headings don't have permalinks
        'type' => 'heading',
    );

    return $breadcrumbs;
}

// Get breadcrumb trail for an Item Post from its context terms
function wcp_theme_get_item_breadcrumbs($post_id) {
    // Subitems (post_parent pointing at another item) inherit their parent's
    // wcp_context terms, so the structural trail below is identical for both
    // — walk the post_parent chain separately and append each ancestor item
    // so a subitem's breadcrumb actually shows the item it's nested under,
    // not just the heading they both happen to share.
    $item_ancestors = array();
    $current = get_post($post_id);
    $guard = 0;
    while ($current && $current->post_parent && $current->post_type === 'post' && $guard++ < 20) {
        $parent = get_post($current->post_parent);
        if (!$parent || $parent->post_type !== 'post') {
            break;
        }
        $item_ancestors[] = array(
            'title' => $parent->post_title,
            'url'   => get_permalink($parent->ID),
        );
        $current = $parent;
    }
    $item_ancestors = array_reverse($item_ancestors);

    $context_terms = wp_get_post_terms($post_id, 'wcp_context');

    if (empty($context_terms) || is_wp_error($context_terms)) {
        return $item_ancestors;
    }

    // Use the first context term
    $term = $context_terms[0];

    // Get cached path from term meta
    $cached_path = get_term_meta($term->term_id, 'wcp_cached_path', true);
    $ref_type = get_term_meta($term->term_id, 'wcp_ref_type', true);
    $ref_id = get_term_meta($term->term_id, 'wcp_ref_id', true);

    // Build breadcrumbs from the referenced post (page or heading)
    if ($ref_type === 'page' && $ref_id) {
        return array_merge(wcp_theme_get_page_breadcrumbs($ref_id), $item_ancestors);
    } elseif ($ref_type === 'wcp_heading' && $ref_id) {
        return array_merge(wcp_theme_get_heading_breadcrumbs($ref_id), $item_ancestors);
    }

    return $item_ancestors;
}

/**
 * Resolve the URL of the page where an item is situated, anchored to the item
 * row (#wcp-item-<id>). Used by the dashboard so clicking a task lands on the
 * item in its page context — where it can be interacted with — rather than the
 * standalone single-item view. Falls back to the item permalink if unresolved.
 */
/**
 * Resolve the id of the page an item is situated on (walking up through any
 * nested headings). Returns 0 if it can't be resolved.
 */
function wcp_theme_get_item_page_id($item_id) {
    $terms = wp_get_post_terms($item_id, 'wcp_context');
    if (empty($terms) || is_wp_error($terms)) {
        return 0;
    }

    $ref_type = get_term_meta($terms[0]->term_id, 'wcp_ref_type', true);
    $ref_id   = (int) get_term_meta($terms[0]->term_id, 'wcp_ref_id', true);

    $guard = 0;
    while ($ref_type === 'wcp_heading' && $ref_id && $guard++ < 20) {
        $parent_type = get_post_meta($ref_id, '_wcp_parent_type', true);
        $ref_id      = (int) get_post_meta($ref_id, '_wcp_parent_id', true);
        $ref_type    = $parent_type;
    }

    return ($ref_type === 'page' && $ref_id) ? $ref_id : 0;
}

function wcp_theme_get_item_page_url($item_id) {
    $page_id = wcp_theme_get_item_page_id($item_id);
    return $page_id ? get_permalink($page_id) . '#wcp-item-' . $item_id : get_permalink($item_id);
}

/**
 * All structural locations an item belongs to: one breadcrumb trail per
 * wcp_context term it is assigned to (an item can live on several pages or
 * headings). Each trail is an array of {id, title, url}, root-to-leaf.
 */
function wcp_theme_get_item_context_paths($item_id) {
    $terms = wp_get_post_terms($item_id, 'wcp_context');
    if (empty($terms) || is_wp_error($terms)) {
        return array();
    }

    $paths = array();
    foreach ($terms as $term) {
        $ref_type = get_term_meta($term->term_id, 'wcp_ref_type', true);
        $ref_id   = (int) get_term_meta($term->term_id, 'wcp_ref_id', true);

        $trail = array();
        if ($ref_type === 'page' && $ref_id) {
            $trail = wcp_theme_get_page_breadcrumbs($ref_id);
        } elseif ($ref_type === 'wcp_heading' && $ref_id) {
            $trail = wcp_theme_get_heading_breadcrumbs($ref_id);
        }
        if (!empty($trail)) {
            $paths[] = $trail;
        }
    }
    return $paths;
}

/**
 * Resolve the id of the page a SPECIFIC context term belongs to (walking up
 * through any nested headings) — like wcp_theme_get_item_page_id() but for
 * an arbitrary term rather than always an item's first context. Returns 0
 * if unresolved.
 */
function wcp_theme_resolve_context_term_page_id($term_id) {
    $ref_type = get_term_meta($term_id, 'wcp_ref_type', true);
    $ref_id   = (int) get_term_meta($term_id, 'wcp_ref_id', true);

    $guard = 0;
    while ($ref_type === 'wcp_heading' && $ref_id && $guard++ < 20) {
        $parent_type = get_post_meta($ref_id, '_wcp_parent_type', true);
        $ref_id      = (int) get_post_meta($ref_id, '_wcp_parent_id', true);
        $ref_type    = $parent_type;
    }

    return ($ref_type === 'page' && $ref_id) ? $ref_id : 0;
}

/**
 * If this item belongs (via any of its wcp_context associations) to a page
 * that is itself a child of Researcher Mode's Library, return that paper
 * page's URL — used to render a "View in Library" link on cross-linked
 * items (e.g. a reference under a project's Sources heading). Returns ''
 * if none apply.
 */
function wcp_theme_get_item_library_paper_url($item_id, $exclude_page_id = 0) {
    if (!class_exists('WCP_Researcher_Mode')) {
        return '';
    }
    $library_id = WCP_Researcher_Mode::instance()->get_library_page_id();
    if (!$library_id) {
        return '';
    }

    // Item-level Find References topic items aren't filed under the paper
    // page, so they carry its ID directly.
    $paper_id = (int) get_post_meta($item_id, '_wcp_library_page_id', true);
    if ($paper_id && $paper_id !== (int) $exclude_page_id) {
        $paper = get_post($paper_id);
        if ($paper && $paper->post_status === 'publish' && (int) $paper->post_parent === (int) $library_id) {
            return get_permalink($paper_id);
        }
    }

    $terms = wp_get_post_terms($item_id, 'wcp_context');
    foreach ((is_wp_error($terms) ? array() : $terms) as $term) {
        $page_id = wcp_theme_resolve_context_term_page_id($term->term_id);
        if (!$page_id || $page_id === $exclude_page_id) {
            continue;
        }
        $page = get_post($page_id);
        if ($page && (int) $page->post_parent === (int) $library_id) {
            return get_permalink($page_id);
        }
    }

    // Topic items accepted before the meta existed: match by source URL.
    $source_url = get_post_meta($item_id, '_wcp_source_url', true);
    if ($source_url && get_post_meta($item_id, '_wcp_source_type', true) === 'web_search') {
        $match = get_posts(array('post_type' => 'page', 'post_parent' => $library_id, 'meta_key' => '_wcp_source_url', 'meta_value' => $source_url, 'posts_per_page' => 1, 'fields' => 'ids'));
        if (!empty($match) && (int) $match[0] !== (int) $exclude_page_id) {
            return get_permalink($match[0]);
        }
    }

    return '';
}

/**
 * For a paper page under Library: which OTHER pages (projects) reference
 * its items via multi-context association? De-duplicated, sorted by title.
 */
function wcp_theme_get_paper_referenced_in($paper_page_id) {
    if (!class_exists('WCP_Taxonomy_Sync')) {
        return array();
    }
    $paper_term = WCP_Taxonomy_Sync::instance()->get_term_for_ref('page', $paper_page_id);
    if (!$paper_term) {
        return array();
    }

    $paper_term_ids = array($paper_term->term_id);
    $children = get_term_children($paper_term->term_id, 'wcp_context');
    if (!is_wp_error($children)) {
        $paper_term_ids = array_merge($paper_term_ids, $children);
    }

    $item_ids = get_posts(array(
        'post_type'      => 'post',
        'post_status'    => 'publish',
        'posts_per_page' => -1,
        'fields'         => 'ids',
        'tax_query'      => array(array(
            'taxonomy' => 'wcp_context',
            'field'    => 'term_id',
            'terms'    => $paper_term_ids,
        )),
    ));

    $projects = array();
    foreach ($item_ids as $item_id) {
        $terms = wp_get_post_terms($item_id, 'wcp_context');
        if (is_wp_error($terms)) {
            continue;
        }
        foreach ($terms as $term) {
            if (in_array($term->term_id, $paper_term_ids, true)) {
                continue; // this paper's own context — not a cross-reference
            }
            $project_page_id = wcp_theme_resolve_context_term_page_id($term->term_id);
            if ($project_page_id && $project_page_id !== $paper_page_id && !isset($projects[$project_page_id])) {
                $projects[$project_page_id] = array(
                    'id'    => $project_page_id,
                    'title' => get_the_title($project_page_id),
                    'url'   => get_permalink($project_page_id),
                );
            }
        }
    }

    usort($projects, function ($a, $b) { return strcasecmp($a['title'], $b['title']); });
    return $projects;
}

// Run a dynamic listing query and return matching posts
function wcp_theme_query_dynamic_listing($listing) {
    $tax_query = array('relation' => 'AND');

    if (!empty($listing['item_type'])) {
        $tax_query[] = array(
            'taxonomy' => 'item_type',
            'field'    => 'slug',
            'terms'    => $listing['item_type'],
        );
    }

    if (!empty($listing['task_status'])) {
        $tax_query[] = array(
            'taxonomy' => 'task_status',
            'field'    => 'slug',
            'terms'    => $listing['task_status'],
        );
    } else {
        // Hide Done tasks unless this listing deliberately targets a status.
        $tax_query[] = wcp_theme_exclude_done_clause();
    }

    if (!empty($listing['parent_page_id'])) {
        $parent_term = wcp_theme_get_page_context_term((int) $listing['parent_page_id']);
        if ($parent_term) {
            $child_ids    = get_term_children($parent_term->term_id, 'wcp_context');
            $context_ids  = array_merge(array($parent_term->term_id), $child_ids ?: array());
            $tax_query[]  = array(
                'taxonomy' => 'wcp_context',
                'field'    => 'term_id',
                'terms'    => $context_ids,
                'operator' => 'IN',
            );
        }
    }

    return get_posts(array(
        'post_type'      => 'post',
        'post_status'    => 'publish',
        'posts_per_page' => 200,
        'orderby'        => 'date',
        'order'          => 'ASC',
        'tax_query'      => count($tax_query) > 1 ? $tax_query : array_slice($tax_query, 1),
    ));
}

// Anonymous access (front end, feeds, sitemaps, REST) is locked down by the
// plugin — see WCP_Privacy in wp-copilot/includes/class-privacy.php — so the
// lock holds whichever theme is active.
