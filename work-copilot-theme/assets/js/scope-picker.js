/**
 * WCPScopePicker — an instance-scoped page/sub-page scope selector.
 *
 * Same page tree (GET /pages/list) and the same markup/CSS classes as the
 * AI Assistant widget's "Select pages" context picker (ai-widget.js), but
 * with state and event handlers bound to its own container, so several can
 * live on one page (e.g. one per heading AI panel) without interfering with
 * the widget or each other.
 *
 * Usage:
 *   var picker = new WCPScopePicker($container, {
 *       initial: [{ page_id: 12, include_children: true }],
 *       showIncludeItems: false
 *   });
 *   picker.getSelection(); // [{page_id, include_children, include_items}]
 */
(function($) {
    'use strict';

    var pagesCache = null;     // shared across instances — one fetch per page load
    var pagesRequest = null;

    function fetchPages() {
        if (pagesCache) {
            return $.Deferred().resolve(pagesCache).promise();
        }
        if (!pagesRequest) {
            pagesRequest = $.ajax({
                url: wcpThemeData.restUrl + '/pages/list',
                method: 'GET',
                beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); }
            }).then(function(response) {
                pagesCache = (response && response.success) ? response.pages : [];
                return pagesCache;
            });
        }
        return pagesRequest;
    }

    function esc(s) {
        return $('<span>').text(s == null ? '' : s).html();
    }

    function WCPScopePicker($container, opts) {
        opts = opts || {};
        this.$el = $container;
        this.showIncludeItems = !!opts.showIncludeItems;
        this.selected = (opts.initial || []).map(function(p) {
            return {
                page_id: parseInt(p.page_id, 10),
                include_children: !!p.include_children,
                include_items: p.include_items !== false
            };
        });
        this.titles = {};
        this.render();
        this.bind();
        this.load();
    }

    WCPScopePicker.prototype.render = function() {
        this.$el.addClass('wcp-scope-picker').html(
            '<div class="wcp-scope-picker-summary"></div>' +
            '<div class="wcp-ai-page-picker-header"><input type="text" class="wcp-scope-picker-search" placeholder="Search pages…"></div>' +
            '<div class="wcp-ai-page-list wcp-scope-picker-list"><p class="wcp-scope-picker-loading">Loading pages…</p></div>'
        );
    };

    WCPScopePicker.prototype.load = function() {
        var self = this;
        fetchPages().then(function(pages) {
            self.pages = pages || [];
            self.indexTitles(self.pages);
            self.renderTree();
            self.renderSummary();
        });
    };

    WCPScopePicker.prototype.indexTitles = function(pages) {
        var self = this;
        pages.forEach(function(p) {
            self.titles[p.id] = p.title;
            if (p.children && p.children.length) { self.indexTitles(p.children); }
        });
    };

    // Client-side filter: keep a node if it or any descendant matches, so
    // sub-pages stay reachable under their parents while searching.
    WCPScopePicker.prototype.filterTree = function(pages, q) {
        var self = this;
        if (!q) { return pages; }
        var out = [];
        pages.forEach(function(p) {
            var kids = self.filterTree(p.children || [], q);
            if (p.title.toLowerCase().indexOf(q) !== -1 || kids.length) {
                out.push($.extend({}, p, { children: kids, _forceOpen: kids.length > 0 }));
            }
        });
        return out;
    };

    WCPScopePicker.prototype.isSelected = function(id) {
        return this.selected.some(function(p) { return p.page_id === id; });
    };

    WCPScopePicker.prototype.getEntry = function(id) {
        return this.selected.find(function(p) { return p.page_id === id; });
    };

    // True if any selected page sits somewhere below this node — used to
    // open the tree down to the pre-selected pages.
    WCPScopePicker.prototype.hasSelectedDescendant = function(page) {
        var self = this;
        return (page.children || []).some(function(c) {
            return self.isSelected(c.id) || self.hasSelectedDescendant(c);
        });
    };

    WCPScopePicker.prototype.treeHtml = function(pages, level) {
        var self = this;
        var html = '<ul class="wcp-page-tree' + (level === 0 ? ' root' : '') + '"' + (level > 0 ? ' style="display:none;"' : '') + '>';
        pages.forEach(function(page) {
            var hasChildren = page.children && page.children.length > 0;
            var open = hasChildren && (page._forceOpen || self.hasSelectedDescendant(page));
            var entry = self.getEntry(page.id);

            html += '<li class="wcp-page-tree-item" data-page-id="' + page.id + '">';
            html += hasChildren
                ? '<span class="wcp-tree-toggle" data-expanded="' + (open ? 'true' : 'false') + '">' + (open ? '▼' : '▶') + '</span>'
                : '<span class="wcp-tree-spacer"></span>';
            html += '<label class="wcp-page-checkbox"><input type="checkbox" value="' + page.id + '"' + (entry ? ' checked' : '') + '>' + esc(page.title) + '</label>';
            html += '<div class="wcp-page-options" style="display:' + (entry ? 'block' : 'none') + ';">';
            html += '<label><input type="checkbox" class="include-children"' + (entry && entry.include_children ? ' checked' : '') + '> Include sub-pages</label>';
            if (self.showIncludeItems) {
                html += '<label><input type="checkbox" class="include-items"' + (entry && entry.include_items ? ' checked' : '') + '> Include items</label>';
            }
            html += '</div>';
            if (hasChildren) {
                var sub = self.treeHtml(page.children, level + 1);
                html += open ? sub.replace(' style="display:none;"', '') : sub;
            }
            html += '</li>';
        });
        return html + '</ul>';
    };

    WCPScopePicker.prototype.renderTree = function() {
        var q = (this.$el.find('.wcp-scope-picker-search').val() || '').trim().toLowerCase();
        var pages = this.filterTree(this.pages || [], q);
        this.$el.find('.wcp-scope-picker-list').html(
            pages.length ? this.treeHtml(pages, 0) : '<p class="wcp-scope-picker-empty">No pages match.</p>'
        );
    };

    WCPScopePicker.prototype.renderSummary = function() {
        var self = this;
        var $s = this.$el.find('.wcp-scope-picker-summary');
        if (!this.selected.length) {
            $s.html('<span class="wcp-scope-picker-label">Scope:</span> <em>all items (no pages selected)</em>');
            return;
        }
        var parts = this.selected.map(function(p) {
            return esc(self.titles[p.page_id] || ('Page ' + p.page_id)) + (p.include_children ? ' <span class="wcp-scope-picker-sub">+ sub-pages</span>' : '');
        });
        $s.html('<span class="wcp-scope-picker-label">Scope:</span> ' + parts.join(', '));
    };

    WCPScopePicker.prototype.bind = function() {
        var self = this;
        var $el = this.$el;

        $el.on('input', '.wcp-scope-picker-search', function() {
            clearTimeout(self.searchTimer);
            self.searchTimer = setTimeout(function() { self.renderTree(); }, 150);
        });

        $el.on('change', '.wcp-page-checkbox input', function() {
            var id = parseInt($(this).val(), 10);
            var $opts = $(this).closest('.wcp-page-tree-item').find('> .wcp-page-options');
            if ($(this).is(':checked')) {
                if (!self.isSelected(id)) {
                    self.selected.push({ page_id: id, include_children: true, include_items: true });
                    $opts.find('.include-children').prop('checked', true);
                    $opts.find('.include-items').prop('checked', true);
                }
                $opts.slideDown(100);
            } else {
                self.selected = self.selected.filter(function(p) { return p.page_id !== id; });
                $opts.slideUp(100);
            }
            self.renderSummary();
        });

        $el.on('change', '.wcp-page-options input', function() {
            var id = parseInt($(this).closest('.wcp-page-tree-item').data('page-id'), 10);
            var entry = self.getEntry(id);
            if (!entry) { return; }
            var key = $(this).hasClass('include-children') ? 'include_children' : 'include_items';
            entry[key] = $(this).is(':checked');
            self.renderSummary();
        });

        $el.on('click', '.wcp-tree-toggle', function() {
            var $t = $(this);
            var $ul = $t.closest('.wcp-page-tree-item').find('> ul');
            if ($t.data('expanded') === true || $t.data('expanded') === 'true') {
                $ul.slideUp(100);
                $t.text('▶').data('expanded', false);
            } else {
                $ul.slideDown(100);
                $t.text('▼').data('expanded', true);
            }
        });
    };

    WCPScopePicker.prototype.getSelection = function() {
        return this.selected.map(function(p) { return $.extend({}, p); });
    };

    window.WCPScopePicker = WCPScopePicker;
})(jQuery);
