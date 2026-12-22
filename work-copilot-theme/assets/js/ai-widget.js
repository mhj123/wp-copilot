/**
 * AI Widget JavaScript
 *
 * Handles conversation UI, AJAX calls, and approval flow
 * Updated: Action buttons, context modes, prompt chips
 */

(function($) {
    'use strict';

    const AIWidget = {
        conversationId: null,
        currentProposals: [],
        currentBatchId: null,
        currentContentProposal: null,
        currentAction: 'chat',
        contextMode: 'page',
        selectedPages: [],
        pagesCache: null,
        // Empty = let the server use the site default. Set from the picker,
        // whose options and preselection come from the plugin's model registry.
        selectedModel: '',
        thinkingBudget: 0,
        contextsFlat: null,

        /**
         * Initialize widget
         */
        init: function() {
            // Embedded (site-wide, e.g. the homepage "Chat" tab) instances have
            // no single page, so default to corpus context rather than 'page'.
            // The <select> already renders with 'corpus' pre-selected server-side
            // (ai-widget.php); this keeps the JS-side state in sync with it.
            if (wcpAiWidgetData.embedded) {
                this.contextMode = 'corpus';
            }
            // Item mode (Brainstorm, single item): chat context is the item itself,
            // and the widget starts open beside the item.
            if (wcpAiWidgetData.mode === 'item') {
                this.contextMode = 'item';
                this.openWidget();
            }
            this.bindEvents();
            this.initConversation();
            this.fetchActiveMission();
            this.fetchContexts();
        },

        /**
         * Fetch and flatten the context tree once, for the save-as-item picker.
         * Produces this.contextsFlat = [{term_id, name, path, ref_type, ref_id}].
         */
        fetchContexts: function() {
            $.ajax({
                url: wcpAiWidgetData.restUrl + '/contexts/tree',
                method: 'GET',
                headers: { 'X-WP-Nonce': wcpAiWidgetData.nonce },
                success: (response) => {
                    if (response && response.success) {
                        const flat = [];
                        const walk = (nodes, prefix) => {
                            (nodes || []).forEach((n) => {
                                const path = prefix ? prefix + ' › ' + n.name : n.name;
                                flat.push({
                                    term_id: n.term_id,
                                    name: n.name,
                                    path: path,
                                    ref_type: n.ref_type,
                                    ref_id: parseInt(n.ref_id, 10) || 0
                                });
                                walk(n.children, path);
                            });
                        };
                        walk(response.tree, '');
                        this.contextsFlat = flat;
                    }
                }
            });
        },

        /**
         * Term id of the current page's context, if resolvable from the tree.
         */
        currentPageContext: function() {
            if (!this.contextsFlat) { return null; }
            return this.contextsFlat.find(
                (c) => c.ref_type === 'page' && c.ref_id === wcpAiWidgetData.pageId
            ) || null;
        },

        /**
         * Bind UI events
         */
        bindEvents: function() {
            // Toggle widget
            $(document).on('click', '.wcp-ai-toggle', () => {
                this.openWidget();
            });

            $(document).on('click', '.wcp-ai-minimize', () => {
                this.minimizeWidget();
            });

            $(document).on('click', '.wcp-ai-close', () => {
                this.closeWidget();
            });

            $(document).on('click', '.wcp-ai-expand', () => {
                this.toggleExpandWidget();
            });

            // Action buttons
            $(document).on('click', '.wcp-ai-action-btn', (e) => {
                const action = $(e.currentTarget).data('action');
                this.setAction(action);
            });

            // Context mode change
            $(document).on('change', '#wcp-ai-context-mode', (e) => {
                this.setContextMode($(e.target).val());
            });

            // Model selector
            this.selectedModel = $('#wcp-ai-model').val() || '';
            $(document).on('change', '#wcp-ai-model', (e) => {
                this.selectedModel = $(e.target).val();
            });

            // Save assistant message as item
            $(document).on('click', '.wcp-ai-msgsave-open', (e) => {
                e.preventDefault();
                this.openSaveForm($(e.currentTarget).closest('.wcp-ai-message'));
            });

            $(document).on('click', '.wcp-ai-msgsave-cancel', (e) => {
                e.preventDefault();
                const $msg = $(e.currentTarget).closest('.wcp-ai-message');
                $msg.find('.wcp-ai-msgsave-form').remove();
                $msg.find('.wcp-ai-msgsave-open').show();
            });

            $(document).on('click', '.wcp-ai-msgsave-confirm', (e) => {
                e.preventDefault();
                this.submitSaveForm($(e.currentTarget).closest('.wcp-ai-message'));
            });

            // Save form: mode switch
            $(document).on('click', '.wcp-ai-msgsave-mode', (e) => {
                e.preventDefault();
                const $btn = $(e.currentTarget);
                const $form = $btn.closest('.wcp-ai-msgsave-form');
                $form.find('.wcp-ai-msgsave-mode').removeClass('active');
                $btn.addClass('active');
                const mode = $btn.data('mode');
                // Title/content only apply to single-item modes
                $form.find('.wcp-ai-msgsave-titlefield').toggle(mode !== 'multiple');
                $form.find('.wcp-ai-msgsave-multinote').toggle(mode === 'multiple');
            });

            // Save form: type change toggles conditional fields
            $(document).on('change', '.wcp-ai-msgsave-type', (e) => {
                const $form = $(e.currentTarget).closest('.wcp-ai-msgsave-form');
                this.updateSaveFormConditional($form);
            });

            // Save form: add a context chip from the dropdown
            $(document).on('change', '.wcp-ai-msgsave-ctx-add', (e) => {
                const $sel = $(e.currentTarget);
                const termId = parseInt($sel.val(), 10);
                if (!termId) { return; }
                const name = $sel.find('option:selected').text().trim();
                this.addChip($sel.closest('.wcp-ai-msgsave-ctx').find('.wcp-ai-msgsave-chips'), termId, name, 'ctx');
                $sel.val('');
            });

            // Save form: add a tag chip
            $(document).on('keydown', '.wcp-ai-msgsave-tag-input', (e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    const $input = $(e.currentTarget);
                    const val = $input.val().trim();
                    if (val) {
                        this.addChip($input.closest('.wcp-ai-msgsave-tags').find('.wcp-ai-msgsave-chips'), val, val, 'tag');
                        $input.val('');
                    }
                }
            });

            // Save form: remove a chip
            $(document).on('click', '.wcp-ai-msgsave-chip-remove', (e) => {
                e.preventDefault();
                $(e.currentTarget).closest('.wcp-ai-msgsave-chip').remove();
            });

            // Page search
            $(document).on('input', '#wcp-ai-page-search', (e) => {
                this.searchPages($(e.target).val());
            });

            // Page selection. Tree handlers are scoped to the widget's own
            // picker: the same tree markup is reused by WCPScopePicker
            // (scope-picker.js) elsewhere on the page, which keeps its own state.
            $(document).on('change', '.wcp-ai-page-picker .wcp-page-checkbox input', (e) => {
                this.togglePageSelection(
                    parseInt($(e.target).val()),
                    $(e.target).is(':checked')
                );
            });

            // Tree toggle
            $(document).on('click', '.wcp-ai-page-picker .wcp-tree-toggle', (e) => {
                const $toggle = $(e.target);
                const $item = $toggle.closest('.wcp-page-tree-item');
                const expanded = $toggle.data('expanded');

                if (expanded) {
                    $item.find('> ul').slideUp();
                    $toggle.text('▶').data('expanded', false);
                } else {
                    $item.find('> ul').slideDown();
                    $toggle.text('▼').data('expanded', true);
                }
            });

            // Page options change
            $(document).on('change', '.wcp-ai-page-picker .wcp-page-options input', (e) => {
                const $item = $(e.target).closest('.wcp-page-tree-item');
                const pageId = parseInt($item.data('page-id'));
                const option = $(e.target).hasClass('include-children') ? 'include_children' : 'include_items';
                const checked = $(e.target).is(':checked');

                this.updatePageOption(pageId, option, checked);
            });

            // Action chips — toggle exclusive selection
            $(document).on('click', '.wcp-ai-action-chip', (e) => {
                const $chip = $(e.currentTarget);
                const action = $chip.data('action');
                if (action === 'create_goal') {
                    // Delegate to the existing goal modal on the page
                    this.minimizeWidget();
                    $('#wcp-btn-new-goal').trigger('click');
                    return;
                }
                if (action === 'onboard') {
                    // Fires immediately — no user prompt needed
                    this.runOnboard();
                    return;
                }
                if (action === 'chat_qa') {
                    // "Ask anything" — reset to plain chat and let the user type.
                    $('.wcp-ai-action-chip').removeClass('active');
                    this.currentAction = 'chat_qa';
                    $('#wcp-ai-prompt').focus();
                    return;
                }
                if (action === 'import_document') {
                    // Needs a file, not a typed prompt — open the file picker
                    // instead of focusing the textarea.
                    $('.wcp-ai-action-chip').removeClass('active');
                    $('#wcp-ai-document-upload').trigger('click');
                    return;
                }
                if (action === 'import_pdf_reference') {
                    $('.wcp-ai-action-chip').removeClass('active');
                    $('#wcp-ai-pdf-reference-upload').trigger('click');
                    return;
                }
                if ($chip.hasClass('wcp-ai-action-chip--canned')) {
                    // Site-level canned-prompt chips (taxonomy outline, mission
                    // priorities, weekly summary) fire immediately with a fixed
                    // prompt — no textarea step needed.
                    this.runCannedAction(action, $chip.data('prompt'));
                    return;
                }
                if ($chip.hasClass('active')) {
                    $chip.removeClass('active');
                    this.currentAction = 'chat';
                } else {
                    $('.wcp-ai-action-chip').removeClass('active');
                    $chip.addClass('active');
                    this.currentAction = action;
                }
            });

            // Automode plan card / progress card
            $(document).on('click', '.wcp-ai-auto-run', (e) => { this.startAutoRun($(e.currentTarget).closest('.wcp-ai-auto-card')); });
            $(document).on('click', '.wcp-ai-auto-cancel-plan', (e) => { $(e.currentTarget).closest('.wcp-ai-auto-card').remove(); });
            $(document).on('click', '.wcp-ai-auto-stop', (e) => {
                if (this.autoRun) {
                    this.autoRun.stopped = true;
                    $(e.currentTarget).prop('disabled', true);
                    this.autoRun.$prog.find('.wcp-ai-auto-status').text(' Stopping after this step…');
                }
            });

            // Save-as-mission offer — rendered dynamically after onboard
            $(document).on('click', '.wcp-ai-save-mission-btn', () => {
                this.saveSuggestedMission();
            });

            // Document import — Markdown is split into structure on the current page.
            $(document).on('change', '#wcp-ai-document-upload', (e) => {
                this.importDocument(e.target.files[0]);
                $(e.target).val(''); // allow re-selecting the same file next time
            });

            // PDF reference import — separate action: creates a paper page under
            // Researcher Mode's Library with a Summary item, not an item on this page.
            $(document).on('change', '#wcp-ai-pdf-reference-upload', (e) => {
                this.importPdfReference(e.target.files[0]);
                $(e.target).val('');
            });

            // Send message
            $(document).on('click', '#wcp-ai-send', () => {
                this.sendMessage();
            });

            // Enter key in textarea
            $(document).on('keydown', '#wcp-ai-prompt', (e) => {
                if (e.key === 'Enter' && !e.shiftKey) {
                    e.preventDefault();
                    this.sendMessage();
                }
            });

            // Brainstorm chips (item mode): one click runs one mode against the item.
            $(document).on('click', '.wcp-ai-brainstorm-chip', (e) => {
                const $chip = $(e.currentTarget);
                this.runBrainstorm($chip.data('mode'), $chip.text().trim());
            });

            // Find references — confirm/cancel the derived (or edited) query
            $(document).on('click', '.wcp-ai-query-search', (e) => {
                const $msg = $(e.currentTarget).closest('.wcp-ai-query-confirm');
                const query = $msg.find('.wcp-ai-query-input').val().trim();
                if (!query) { return; }
                // One output style per search: verbatim excerpts (the server's
                // include_relevance path) or a condensed long-form summary
                // (include_summary). Exactly one is sent.
                const style = $msg.find('.wcp-ai-query-style').val() === 'summary' ? 'summary' : 'excerpts';
                const includeRelevance = style === 'excerpts';
                const includeSummary = style === 'summary';
                const instruction = $msg.data('instruction');
                const provider = $msg.find('.wcp-ai-query-provider').val() || 'exa';
                try { localStorage.setItem('wcpRefProvider', provider); } catch (err) {}
                try { localStorage.setItem('wcpRefStyle', style); } catch (err) {}
                $msg.remove();
                this.runReferenceSearch(instruction, query, includeRelevance, includeSummary, provider);
            });
            $(document).on('click', '.wcp-ai-query-cancel', (e) => {
                $(e.currentTarget).closest('.wcp-ai-query-confirm').remove();
            });

            // Save prompt
            $(document).on('click', '#wcp-ai-save-prompt', () => {
                this.showSavePromptModal();
            });

            $(document).on('click', '#wcp-ai-save-confirm', () => {
                this.savePrompt();
            });

            $(document).on('click', '#wcp-ai-save-cancel', () => {
                this.hideSavePromptModal();
            });

            // Approval actions
            $(document).on('click', '.wcp-ai-accept-btn', () => {
                this.acceptProposals();
            });

            $(document).on('click', '.wcp-ai-dismiss-btn', () => {
                this.dismissProposals();
            });

            // Content proposal actions
            $(document).on('click', '.wcp-ai-content-accept-btn', () => {
                this.acceptContentProposal();
            });

            $(document).on('click', '.wcp-ai-content-dismiss-btn', () => {
                this.dismissContentProposal();
            });

            // Proposal checkbox change
            $(document).on('change', '.wcp-proposal-checkbox input', (e) => {
                this.updateProposalSelection(e.target);
            });

            // Structure proposal: new-heading checkbox cascades to its child items.
            $(document).on('change', '.wcp-struct-heading-cb', (e) => {
                const $cb = $(e.target);
                const on = $cb.is(':checked');
                $cb.closest('.wcp-struct-group').find('.wcp-struct-item-cb')
                    .prop('disabled', !on).prop('checked', on);
            });
            $(document).on('click', '.wcp-struct-create', () => this.acceptStructure());
            $(document).on('click', '.wcp-struct-dismiss', () => this.dismissStructure());

            // Mission toggle
            $(document).on('click', '.wcp-mission-toggle', () => {
                $('.wcp-mission-content').slideToggle();
                $('.wcp-mission-toggle .dashicons').toggleClass('dashicons-arrow-down dashicons-arrow-up');
            });
        },

        /**
         * Set current action — kept for any legacy callers, now always 'auto'
         */
        setAction: function(action) {
            this.currentAction = 'auto';
        },

        /**
         * Set context mode
         */
        setContextMode: function(mode) {
            this.contextMode = mode;

            // Show/hide page picker
            if (mode === 'select') {
                $('.wcp-ai-page-picker').slideDown();
                this.loadPages();
            } else {
                $('.wcp-ai-page-picker').slideUp();
                this.selectedPages = [];
                this.updateSelectedCount();
            }
        },

        /**
         * Load pages for picker
         */
        loadPages: function(search = '') {
            if (this.pagesCache && !search) {
                this.renderPageList(this.pagesCache);
                return;
            }

            $.ajax({
                url: wcpAiWidgetData.restUrl + '/pages/list',
                method: 'GET',
                beforeSend: (xhr) => {
                    xhr.setRequestHeader('X-WP-Nonce', wcpAiWidgetData.nonce);
                },
                data: { search: search },
                success: (response) => {
                    if (response.success) {
                        if (!search) {
                            this.pagesCache = response.pages;
                        }
                        this.renderPageList(response.pages);
                    }
                }
            });
        },

        /**
         * Search pages
         */
        searchPages: function(query) {
            clearTimeout(this.searchTimeout);
            this.searchTimeout = setTimeout(() => {
                this.loadPages(query);
            }, 300);
        },

        /**
         * Render page list (hierarchical tree)
         */
        renderPageList: function(pages) {
            const $list = $('.wcp-ai-page-list');
            $list.empty();
            $list.append(this.renderPageTree(pages, 0));
        },

        /**
         * Render hierarchical page tree
         */
        renderPageTree: function(pages, level = 0) {
            let html = '<ul class="wcp-page-tree' + (level === 0 ? ' root' : '') + '">';

            pages.forEach(page => {
                const hasChildren = page.children && page.children.length > 0;
                const isSelected = this.isPageSelected(page.id);

                html += '<li class="wcp-page-tree-item" data-page-id="' + page.id + '">';

                if (hasChildren) {
                    html += '<span class="wcp-tree-toggle" data-expanded="false">▶</span>';
                } else {
                    html += '<span class="wcp-tree-spacer"></span>';
                }

                html += '<label class="wcp-page-checkbox">';
                html += '<input type="checkbox" value="' + page.id + '"' + (isSelected ? ' checked' : '') + '>';
                html += this.escapeHtml(page.title);
                html += '</label>';

                html += '<div class="wcp-page-options" style="display:' + (isSelected ? 'block' : 'none') + ';">';
                html += '<label><input type="checkbox" class="include-children"' + (this.getPageOption(page.id, 'include_children') ? ' checked' : '') + '> Include sub-pages</label>';
                html += '<label><input type="checkbox" class="include-items"' + (this.getPageOption(page.id, 'include_items') ? ' checked' : '') + '> Include items</label>';
                html += '</div>';

                if (hasChildren) {
                    html += this.renderPageTree(page.children, level + 1);
                }

                html += '</li>';
            });

            html += '</ul>';
            return html;
        },

        /**
         * Check if page is selected
         */
        isPageSelected: function(pageId) {
            return this.selectedPages.some(p => p.page_id === pageId);
        },

        /**
         * Get page option value
         */
        getPageOption: function(pageId, option) {
            const page = this.selectedPages.find(p => p.page_id === pageId);
            return page && page[option];
        },

        /**
         * Toggle page selection
         */
        togglePageSelection: function(pageId, selected) {
            const $item = $('.wcp-ai-page-picker .wcp-page-tree-item[data-page-id="' + pageId + '"]');
            const $options = $item.find('> .wcp-page-options');

            if (selected) {
                if (!this.isPageSelected(pageId)) {
                    this.selectedPages.push({
                        page_id: pageId,
                        include_children: false,
                        include_items: true
                    });
                }
                $options.slideDown();
            } else {
                this.selectedPages = this.selectedPages.filter(p => p.page_id !== pageId);
                $options.slideUp();
            }
            this.updateSelectedCount();
        },

        /**
         * Update page option
         */
        updatePageOption: function(pageId, option, value) {
            const page = this.selectedPages.find(p => p.page_id === pageId);
            if (page) {
                page[option] = value;
            }
        },

        /**
         * Update selected pages count
         */
        updateSelectedCount: function() {
            $('.wcp-ai-pagepicker-count').text(this.selectedPages.length);
        },

        /**
         * Show save prompt modal
         */
        showSavePromptModal: function() {
            const prompt = $('#wcp-ai-prompt').val().trim();
            if (!prompt) {
                return;
            }
            $('#wcp-ai-save-label').val('');
            $('#wcp-ai-save-modal').fadeIn(200);
        },

        /**
         * Hide save prompt modal
         */
        hideSavePromptModal: function() {
            $('#wcp-ai-save-modal').fadeOut(200);
        },

        /**
         * Save prompt as chip
         */
        savePrompt: function() {
            const label = $('#wcp-ai-save-label').val().trim();
            const prompt = $('#wcp-ai-prompt').val().trim();

            if (!label || !prompt) {
                return;
            }

            $.ajax({
                url: wcpAiWidgetData.restUrl + '/prompts',
                method: 'POST',
                beforeSend: (xhr) => {
                    xhr.setRequestHeader('X-WP-Nonce', wcpAiWidgetData.nonce);
                },
                data: { label: label, prompt: prompt },
                success: (response) => {
                    if (response.success) {
                        this.hideSavePromptModal();
                        this.refreshPromptChips(response.prompts);
                    } else {
                        alert(response.message || 'Failed to save prompt');
                    }
                },
                error: () => {
                    alert('Failed to save prompt');
                }
            });
        },


        /**
         * Initialize conversation
         */
        initConversation: function() {
            $.ajax({
                url: wcpAiWidgetData.restUrl + '/ai/conversations/init',
                method: 'POST',
                beforeSend: (xhr) => {
                    xhr.setRequestHeader('X-WP-Nonce', wcpAiWidgetData.nonce);
                },
                data: {
                    // Item mode keeps one conversation per item (keyed on the item's post ID).
                    page_id: wcpAiWidgetData.mode === 'item' ? wcpAiWidgetData.itemId : wcpAiWidgetData.pageId
                },
                success: (response) => {
                    if (response.success) {
                        this.conversationId = response.conversation_id;
                        this.loadMessages(response.messages);
                    } else {
                        this.showError(response.message || 'Failed to initialize conversation');
                    }
                },
                error: (xhr) => {
                    this.showError('Connection error: ' + xhr.statusText);
                }
            });
        },

        /**
         * Load messages into conversation view
         */
        loadMessages: function(messages) {
            const $container = $('.wcp-ai-messages');
            $container.empty();

            if (messages.length === 0) {
                $container.append(
                    '<div class="wcp-ai-message wcp-ai-message-system">' +
                    '<div class="wcp-ai-message-content">' +
                    'Start a conversation by asking a question or selecting a prompt chip.' +
                    '</div></div>'
                );
                return;
            }

            messages.forEach((msg) => {
                this.appendMessage(msg.role, msg.content, msg.metadata);
            });

            this.scrollToBottom();
        },

        /**
         * Append message to conversation.
         * metadata.source === 'hermes' marks a delegation-review reply, which
         * is stored with role 'assistant' (model-valid) but labelled "Hermes".
         */
        appendMessage: function(role, content, metadata) {
            const $container = $('.wcp-ai-messages');
            const isHermes = metadata && metadata.source === 'hermes';
            const className = isHermes ? 'wcp-ai-message-hermes' : 'wcp-ai-message-' + role;

            const $bubble = $('<div>').addClass('wcp-ai-message-content');
            if ((role === 'assistant' || isHermes) && typeof window.wcpSafeMarkdown === 'function') {
                // Sanitised: replies can carry text from web results, PDFs and imports.
                $bubble.html(window.wcpSafeMarkdown(content));
            } else {
                $bubble.text(content);
            }

            const $message = $('<div>')
                .addClass('wcp-ai-message')
                .addClass(className)
                .append($bubble);

            if (isHermes) {
                $message.prepend($('<div>').addClass('wcp-ai-message-label').text('Hermes'));
            }

            // Assistant (and Hermes) messages can be saved into the corpus
            if (role === 'assistant' || isHermes) {
                $message.data('raw', content);
                $message.append(
                    $('<div>').addClass('wcp-ai-msgsave').append(
                        $('<a>')
                            .attr('href', '#')
                            .addClass('wcp-ai-msgsave-open')
                            .text('Save as item')
                    )
                );
            }

            $container.append($message);
            this.scrollToBottom();
        },

        /**
         * Suggest an item title from message text: first sentence, cleaned of
         * markdown punctuation, capped at 80 chars.
         */
        suggestTitle: function(text) {
            let t = String(text).replace(/[#*_`>\[\]|]/g, ' ').replace(/\s+/g, ' ').trim();
            const dot = t.indexOf('. ');
            if (dot > 20) {
                t = t.slice(0, dot);
            }
            if (t.length > 80) {
                t = t.slice(0, 77) + '…';
            }
            return t;
        },

        /**
         * Append a labelled chip (context or tag) to a chip container.
         * kind 'ctx' stores a numeric term id; kind 'tag' stores the name.
         */
        addChip: function($container, value, label, kind) {
            // Avoid duplicates
            let dup = false;
            $container.find('.wcp-ai-msgsave-chip').each(function() {
                if (String($(this).data('value')) === String(value)) { dup = true; }
            });
            if (dup) { return; }
            $container.append(
                $('<span>').addClass('wcp-ai-msgsave-chip').addClass('wcp-ai-msgsave-chip-' + kind)
                    .attr('data-value', value)
                    .attr('data-kind', kind)
                    .text(label + ' ')
                    .append($('<a>').attr('href', '#').addClass('wcp-ai-msgsave-chip-remove').html('&times;'))
            );
        },

        /**
         * Show/hide type-conditional fields (task status/due, spec status).
         */
        updateSaveFormConditional: function($form) {
            const type = $form.find('.wcp-ai-msgsave-type').val();
            $form.find('.wcp-ai-msgsave-taskfields').toggle(type === 'task');
            $form.find('.wcp-ai-msgsave-specfields').toggle(type === 'spec');
        },

        /**
         * Open the inline save form on a message
         */
        openSaveForm: function($msg) {
            if ($msg.find('.wcp-ai-msgsave-form').length) {
                return;
            }
            $msg.find('.wcp-ai-msgsave-open').hide();

            const raw = $msg.data('raw') || $msg.find('.wcp-ai-message-content').text();

            const opt = (val, label, sel) =>
                $('<option>').val(val).text(label).prop('selected', !!sel);

            // Mode selector
            const $modes = $('<div>').addClass('wcp-ai-msgsave-modes')
                .append($('<button>').attr('type', 'button').addClass('wcp-ai-msgsave-mode active').attr('data-mode', 'verbatim').text('Verbatim'))
                .append($('<button>').attr('type', 'button').addClass('wcp-ai-msgsave-mode').attr('data-mode', 'summary').text('AI summary'))
                .append($('<button>').attr('type', 'button').addClass('wcp-ai-msgsave-mode').attr('data-mode', 'multiple').text('Multiple items'));

            // Title (full width, labelled)
            const $titleField = $('<div>').addClass('wcp-ai-msgsave-titlefield')
                .append($('<label>').addClass('wcp-ai-msgsave-label').text('Item title'))
                .append($('<input>').attr('type', 'text').addClass('wcp-ai-msgsave-title')
                    .attr('placeholder', 'Item title').val(this.suggestTitle(raw)));
            const $multiNote = $('<div>').addClass('wcp-ai-msgsave-multinote')
                .text('Titles are generated per item.').hide();

            // Type (usual order); no default selection
            const $type = $('<select>').addClass('wcp-ai-msgsave-type')
                .append(opt('', 'type', true))
                .append(opt('task', 'task'))
                .append(opt('note', 'note'))
                .append(opt('learning', 'learning'))
                .append(opt('spec', 'spec'))
                .append(opt('memory', 'memory'));

            // Task-only: status + due date
            const $taskFields = $('<span>').addClass('wcp-ai-msgsave-taskfields').hide()
                .append($('<select>').addClass('wcp-ai-msgsave-status')
                    .append(opt('to-do', 'to do', true))
                    .append(opt('in-progress', 'in progress'))
                    .append(opt('done', 'done')))
                .append($('<input>').attr('type', 'date').addClass('wcp-ai-msgsave-due').attr('title', 'Due date'));

            // Spec-only: status
            const $specFields = $('<span>').addClass('wcp-ai-msgsave-specfields').hide()
                .append($('<select>').addClass('wcp-ai-msgsave-specstatus')
                    .append(opt('draft', 'draft', true))
                    .append(opt('review', 'review'))
                    .append(opt('final', 'final')));

            const $pinned = $('<label>').addClass('wcp-ai-msgsave-pin')
                .append($('<input>').attr('type', 'checkbox').addClass('wcp-ai-msgsave-pinned'))
                .append(document.createTextNode(' pin'));

            const $grid = $('<div>').addClass('wcp-ai-msgsave-grid')
                .append($type).append($taskFields).append($specFields).append($pinned);

            // Contexts
            const $ctxChips = $('<span>').addClass('wcp-ai-msgsave-chips');
            const $ctxAdd = $('<select>').addClass('wcp-ai-msgsave-ctx-add')
                .append(opt('', '+ context'));
            (this.contextsFlat || []).forEach((c) => {
                $ctxAdd.append($('<option>').val(c.term_id).text(c.path));
            });
            const $ctx = $('<div>').addClass('wcp-ai-msgsave-ctx')
                .append($('<label>').addClass('wcp-ai-msgsave-label').text('Contexts'))
                .append($ctxChips)
                .append($ctxAdd);

            // Tags
            const $tagChips = $('<span>').addClass('wcp-ai-msgsave-chips');
            const $tags = $('<div>').addClass('wcp-ai-msgsave-tags')
                .append($('<label>').addClass('wcp-ai-msgsave-label').text('Tags'))
                .append($tagChips)
                .append($('<input>').attr('type', 'text').addClass('wcp-ai-msgsave-tag-input')
                    .attr('placeholder', 'add tag + Enter').attr('autocomplete', 'off'));

            const $actions = $('<div>').addClass('wcp-ai-msgsave-actions')
                .append($('<button>').attr('type', 'button').addClass('wcp-ai-msgsave-confirm').text('Save'))
                .append($('<button>').attr('type', 'button').addClass('wcp-ai-msgsave-cancel').text('Cancel'));

            const $form = $('<div>').addClass('wcp-ai-msgsave-form')
                .append($modes)
                .append($titleField)
                .append($multiNote)
                .append($grid)
                .append($ctx)
                .append($tags)
                .append($actions);

            $msg.find('.wcp-ai-msgsave').append($form);

            // Pre-select the current page as a context chip
            const pageCtx = this.currentPageContext();
            if (pageCtx) {
                this.addChip($ctxChips, pageCtx.term_id, pageCtx.name, 'ctx');
            }

            $form.find('.wcp-ai-msgsave-title').trigger('focus');
        },

        /**
         * Submit the inline save form.
         * Note: this is a user-initiated save of visible AI output — the click
         * is the acceptance, so no proposal round-trip (still logged server-side).
         */
        submitSaveForm: function($msg) {
            const $form = $msg.find('.wcp-ai-msgsave-form');
            const mode = $form.find('.wcp-ai-msgsave-mode.active').data('mode') || 'verbatim';
            const title = $form.find('.wcp-ai-msgsave-title').val().trim();
            const itemType = $form.find('.wcp-ai-msgsave-type').val();
            const raw = $msg.data('raw') || $msg.find('.wcp-ai-message-content').text();

            if (mode === 'verbatim' && !title) {
                $form.find('.wcp-ai-msgsave-title').trigger('focus');
                return;
            }

            const contextIds = $form.find('.wcp-ai-msgsave-ctx .wcp-ai-msgsave-chip').map(function() {
                return parseInt($(this).data('value'), 10);
            }).get();
            const tags = $form.find('.wcp-ai-msgsave-tags .wcp-ai-msgsave-chip').map(function() {
                return $(this).data('value');
            }).get();

            const data = {
                mode: mode,
                title: title,
                content: raw,
                item_type: itemType,
                task_status: $form.find('.wcp-ai-msgsave-status').val(),
                spec_status: $form.find('.wcp-ai-msgsave-specstatus').val(),
                due_date: $form.find('.wcp-ai-msgsave-due').val(),
                pinned: $form.find('.wcp-ai-msgsave-pinned').is(':checked') ? '1' : '',
                model: this.selectedModel,
                page_id: wcpAiWidgetData.pageId,
                conversation_id: this.conversationId,
                context_ids: contextIds,
                tags: tags
            };

            $form.find('button').prop('disabled', true);
            if (mode !== 'verbatim') {
                $form.find('.wcp-ai-msgsave-confirm').text('Working…');
            }

            $.ajax({
                url: wcpAiWidgetData.restUrl + '/ai/messages/save-as-item',
                method: 'POST',
                beforeSend: (xhr) => {
                    xhr.setRequestHeader('X-WP-Nonce', wcpAiWidgetData.nonce);
                },
                data: data,
                success: (response) => {
                    if (response.success) {
                        const count = response.count || 1;
                        const $done = $('<span>').addClass('wcp-ai-msgsave-done')
                            .text(count > 1
                                ? ('Saved ' + count + ' items ')
                                : (response.item_type ? ('Saved as ' + response.item_type + ' ') : 'Saved '));
                        if (count === 1 && response.view_url) {
                            $done.append($('<a>').attr('href', response.view_url).attr('target', '_blank').text('view'));
                        }
                        $msg.find('.wcp-ai-msgsave').empty().append($done);
                    } else {
                        $form.find('button').prop('disabled', false);
                        $form.find('.wcp-ai-msgsave-confirm').text('Save');
                        this.showError(response.message || 'Failed to save item');
                    }
                },
                error: (xhr) => {
                    $form.find('button').prop('disabled', false);
                    $form.find('.wcp-ai-msgsave-confirm').text('Save');
                    const msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : xhr.statusText;
                    this.showError('Save failed: ' + msg);
                }
            });
        },

        /**
         * Send message to AI
         */
        sendMessage: function(opts) {
            opts = opts || {};
            const prompt = $('#wcp-ai-prompt').val().trim();

            if (!prompt) {
                return;
            }

            // No chip selected (and not a re-send from a suggestion): ask the
            // router which action fits. Suggestion only — the user picks.
            const route = wcpAiWidgetData.mode !== 'item' && !opts.skipRoute && this.currentAction === 'chat' && prompt.split(/\s+/).length >= 3;

            // Clear input and show loading
            $('#wcp-ai-prompt').val('');
            this.showLoading(true, this.buildLoadingMessage(route ? 'route_intent' : this.currentAction));
            $('.wcp-ai-send-btn').prop('disabled', true);

            // Append user message immediately (not again on a suggestion re-send)
            if (!opts.skipEcho) {
                this.appendMessage('user', prompt);
            }

            // Agent review — hand the selected context to Hermes instead of the
            // in-app AI. Hermes replies asynchronously; its feedback lands in
            // this conversation (labelled "Hermes") next time the widget opens.
            if (this.currentAction === 'agent_review') {
                this.sendAgentReview(prompt);
                return;
            }

            // Automode — plan first (no side effects), the user approves, then steps run.
            if (this.currentAction === 'automode') {
                this.currentAction = 'chat';
                $('.wcp-ai-action-chip').removeClass('active');
                this.runAutoPlan(prompt);
                return;
            }

            // Find references — derive the Exa query from the typed
            // instruction first and let the user review/edit it before any
            // search actually runs, rather than searching immediately.
            if (this.currentAction === 'research_find_references') {
                $('.wcp-ai-send-btn').prop('disabled', false);
                this.currentAction = 'chat';
                $('.wcp-ai-action-chip').removeClass('active');
                this.requestReferenceQuery(prompt);
                return;
            }

            // Build request data
            const data = {
                action_type: route ? 'route_intent' : this.currentAction,
                embedded: wcpAiWidgetData.embedded ? 1 : 0,
                prompt: prompt,
                page_id: wcpAiWidgetData.pageId,
                conversation_id: this.conversationId,
                context_mode: this.contextMode,
                model: this.selectedModel,
                thinking_budget: this.thinkingBudget
            };

            if (this.contextMode === 'select') {
                data.selected_pages = this.selectedPages;
            }
            if (wcpAiWidgetData.mode === 'item') {
                data.item_id = wcpAiWidgetData.itemId;
            }

            $.ajax({
                url: wcpAiWidgetData.restUrl + '/ai/actions/execute',
                method: 'POST',
                beforeSend: (xhr) => {
                    xhr.setRequestHeader('X-WP-Nonce', wcpAiWidgetData.nonce);
                },
                data: data,
                success: (response) => {
                    this.showLoading(false);
                    $('.wcp-ai-send-btn').prop('disabled', false);
                    // Reset action chip selection after each send
                    $('.wcp-ai-action-chip').removeClass('active');
                    this.currentAction = 'chat';

                    if (response.success) {
                        this.handleActionResult(response.result);
                    } else {
                        this.showError(response.message || 'Action failed');
                    }
                },
                error: (xhr) => {
                    this.showLoading(false);
                    $('.wcp-ai-send-btn').prop('disabled', false);
                    this.showError('Connection error: ' + xhr.statusText);
                }
            });
        },

        /**
         * Brainstorm (item mode): run one mode against the current item. The chat
         * box is an optional steer. Results are proposals (or a display-only
         * reply) rendered through the usual handlers; nothing is written until
         * the user accepts in the approval panel.
         */
        runBrainstorm: function(mode, label) {
            if (!mode || wcpAiWidgetData.mode !== 'item') { return; }
            const steer = $('#wcp-ai-prompt').val().trim();
            $('#wcp-ai-prompt').val('');
            this.appendMessage('user', label + (steer ? ' — ' + steer : ''));
            this.showLoading(true, mode === 'research' ? 'Searching the web and reading sources…' : 'Brainstorming…');
            $('.wcp-ai-brainstorm-chip').prop('disabled', true);

            $.ajax({
                url: wcpAiWidgetData.restUrl + '/ai/actions/execute',
                method: 'POST',
                beforeSend: (xhr) => {
                    xhr.setRequestHeader('X-WP-Nonce', wcpAiWidgetData.nonce);
                },
                data: {
                    action_type: 'brainstorm_item',
                    brainstorm_mode: mode,
                    item_id: wcpAiWidgetData.itemId,
                    prompt: steer || '(none)',
                    page_id: wcpAiWidgetData.pageId,
                    conversation_id: this.conversationId,
                    context_mode: 'item',
                    model: this.selectedModel,
                    thinking_budget: this.thinkingBudget
                },
                success: (response) => {
                    this.showLoading(false);
                    $('.wcp-ai-brainstorm-chip').prop('disabled', false);
                    if (response.success) {
                        if (response.result && response.result.message && response.result.outcome !== 'chat') {
                            this.appendMessage('assistant', response.result.message);
                        }
                        this.handleActionResult(response.result);
                    } else {
                        this.showError(response.message || 'Brainstorm failed');
                    }
                },
                error: (xhr) => {
                    this.showLoading(false);
                    $('.wcp-ai-brainstorm-chip').prop('disabled', false);
                    this.showError('Connection error: ' + xhr.statusText);
                }
            });
        },

        /**
         * Send the selected context to Hermes for review.
         * Reuses the same context selection (mode + selected pages) gathered
         * for the in-app AI. Feedback is delivered later into this conversation.
         */
        sendAgentReview: function(instruction) {
            if (!wcpAiWidgetData.delegationEnabled) {
                this.showLoading(false);
                $('.wcp-ai-send-btn').prop('disabled', false);
                this.showError('Agent review is not enabled.');
                return;
            }

            const data = {
                conversation_id: this.conversationId,
                page_id: wcpAiWidgetData.pageId,
                context_mode: this.contextMode,
                instruction: instruction
            };

            if (this.contextMode === 'select') {
                data.selected_pages = this.selectedPages;
            }

            $.ajax({
                url: wcpAiWidgetData.delegationRestUrl + '/reviews',
                method: 'POST',
                beforeSend: (xhr) => {
                    xhr.setRequestHeader('X-WP-Nonce', wcpAiWidgetData.nonce);
                },
                data: data,
                success: (response) => {
                    this.showLoading(false);
                    $('.wcp-ai-send-btn').prop('disabled', false);
                    $('.wcp-ai-action-chip').removeClass('active');
                    this.currentAction = 'chat';

                    if (response.success) {
                        this.appendMessage('system', 'Sent to Hermes for review — feedback will appear here when ready.');
                    } else {
                        this.showError(response.message || 'Failed to send review to Hermes');
                    }
                },
                error: (xhr) => {
                    this.showLoading(false);
                    $('.wcp-ai-send-btn').prop('disabled', false);
                    this.showError('Connection error: ' + xhr.statusText);
                }
            });
        },

        /**
         * Find references, step 1: derive the Exa search query from the
         * typed instruction without searching yet.
         */
        requestReferenceQuery: function(instruction) {
            this.showLoading(true, 'Working out a search query…');
            $.ajax({
                url: wcpAiWidgetData.restUrl + '/ai/actions/execute',
                method: 'POST',
                beforeSend: (xhr) => {
                    xhr.setRequestHeader('X-WP-Nonce', wcpAiWidgetData.nonce);
                },
                data: {
                    action_type: 'derive_reference_query',
                    prompt: instruction,
                    page_id: wcpAiWidgetData.pageId
                },
                success: (response) => {
                    this.showLoading(false);
                    if (!response.success) {
                        this.showError(response.message || 'Could not derive a search query');
                        return;
                    }
                    this.renderQueryConfirm(instruction, response.result.query);
                },
                error: (xhr) => {
                    this.showLoading(false);
                    this.showError('Connection error: ' + xhr.statusText);
                }
            });
        },

        /**
         * Intent router result: offer the suggested action(s) as buttons. Nothing
         * runs until the user clicks; clicking re-sends the stored prompt as if
         * the matching chip had been selected.
         */
        showIntentSuggestions: function(result) {
            const self = this;
            const prompt = result.prompt;
            const $message = $('<div>').addClass('wcp-ai-message wcp-ai-message-assistant wcp-ai-intent-suggestions');
            $message.append($('<div>').addClass('wcp-ai-message-content').text('This looks like a job for:'));

            const rerun = function(action) {
                $message.remove();
                self.currentAction = action;
                $('.wcp-ai-action-chip').removeClass('active')
                    .filter('[data-action="' + action + '"]').addClass('active');
                $('#wcp-ai-prompt').val(prompt);
                self.sendMessage({ skipRoute: true, skipEcho: true });
            };

            const $list = $('<div>').addClass('wcp-ai-intent-options');
            (result.suggestions || []).forEach(function(s) {
                $list.append(
                    $('<div>').addClass('wcp-ai-intent-option')
                        .append($('<button>').attr('type', 'button').addClass('wcp-btn wcp-btn-primary wcp-btn-sm').text(s.label)
                            .on('click', function() { rerun(s.action); }))
                        .append($('<span>').addClass('wcp-ai-intent-reason').text(' ' + (s.reason || '')))
                );
            });
            $list.append(
                $('<div>').addClass('wcp-ai-intent-option')
                    .append($('<button>').attr('type', 'button').addClass('wcp-edit-link').text('Just answer as chat')
                        .on('click', function() { rerun('chat_qa'); }))
            );
            $message.append($list);

            $('.wcp-ai-messages').append($message);
            this.scrollToBottom();
        },

        /**
         * Find references, step 2: show the derived query for review/editing
         * before it's actually sent to Exa.
         */
        getSavedRefProvider: function() {
            try { return localStorage.getItem('wcpRefProvider') || 'exa'; } catch (err) { return 'exa'; }
        },

        getSavedRefStyle: function() {
            try { return localStorage.getItem('wcpRefStyle') === 'summary' ? 'summary' : 'excerpts'; } catch (err) { return 'excerpts'; }
        },

        renderQueryConfirm: function(instruction, query) {
            const $container = $('.wcp-ai-messages');
            const $message = $('<div>').addClass('wcp-ai-message wcp-ai-message-assistant wcp-ai-query-confirm');
            $message.data('instruction', instruction);
            $message.append($('<div>').addClass('wcp-ai-message-content').text('Search query (edit if needed):'));
            $message.append($('<textarea>').addClass('wcp-ai-query-input').attr('rows', 2).val(query));
            $message.append(
                $('<div>').addClass('wcp-ai-query-options')
                    .append($('<label>').addClass('wcp-ai-query-option').text('Search with ')
                        .append($('<select>').addClass('wcp-ai-query-provider')
                            .append($('<option>').val('exa').text('Exa — web'))
                            .append($('<option>').val('exa_papers').text('Exa — papers'))
                            .append($('<option>').val('openalex').text('OpenAlex — keyword'))
                            .append($('<option>').val('openalex_semantic').text('OpenAlex — semantic'))
                            .val(this.getSavedRefProvider())))
            );
            $message.append(
                $('<div>').addClass('wcp-ai-query-options')
                    .append($('<label>').addClass('wcp-ai-query-option').text('Output ')
                        .append($('<select>').addClass('wcp-ai-query-style')
                            .attr('title', 'Verbatim excerpts: the source’s own relevant passages, each with a one-line gloss. Long-form summary: a condensed, topic-focused summary of the source.')
                            .append($('<option>').val('excerpts').text('Verbatim excerpts'))
                            .append($('<option>').val('summary').text('Long-form summary'))
                            .val(this.getSavedRefStyle())))
            );
            $message.append(
                $('<div>').addClass('wcp-ai-query-actions')
                    .append($('<button>').attr('type', 'button').addClass('wcp-btn wcp-btn-primary wcp-btn-sm wcp-ai-query-search').text('Search'))
                    .append(' ')
                    .append($('<button>').attr('type', 'button').addClass('wcp-edit-link wcp-ai-query-cancel').text('cancel'))
            );
            $container.append($message);
            this.scrollToBottom();
            $message.find('.wcp-ai-query-input').trigger('focus');
        },

        /**
         * Find references, step 3: run the actual search (Exa or OpenAlex) with the
         * (possibly edited) query, bypassing re-derivation server-side.
         *
         * The picker sends exactly one of these two true:
         * @param {boolean} includeRelevance Verbatim excerpts per finding
         *   (quotes with one-line glosses). Server param name is historical.
         * @param {boolean} includeSummary   A condensed, topic-focused
         *   long-form summary of each finding's full content instead.
         */
        runReferenceSearch: function(instruction, query, includeRelevance, includeSummary, provider) {
            this.showLoading(true, 'Searching for references…');
            const data = {
                action_type: 'research_find_references',
                prompt: instruction,
                query: query,
                include_relevance: includeRelevance ? '1' : '',
                include_summary: includeSummary ? '1' : '',
                provider: provider || 'exa',
                page_id: wcpAiWidgetData.pageId,
                conversation_id: this.conversationId,
                context_mode: this.contextMode,
                model: this.selectedModel,
                thinking_budget: this.thinkingBudget
            };
            if (this.contextMode === 'select') {
                data.selected_pages = this.selectedPages;
            }
            $.ajax({
                url: wcpAiWidgetData.restUrl + '/ai/actions/execute',
                method: 'POST',
                beforeSend: (xhr) => {
                    xhr.setRequestHeader('X-WP-Nonce', wcpAiWidgetData.nonce);
                },
                data: data,
                success: (response) => {
                    this.showLoading(false);
                    if (response.success) {
                        this.handleActionResult(response.result);
                    } else {
                        this.showError(response.message || 'Action failed');
                    }
                },
                error: (xhr) => {
                    this.showLoading(false);
                    this.showError('Connection error: ' + xhr.statusText);
                }
            });
        },

        /**
         * Import a markdown document — read client-side and split into
         * headings/items on the current page. Reuses handleActionResult()
         * for the returned create_structure proposal.
         */
        importDocument: function(file) {
            if (!file) { return; }

            this.appendMessage('user', 'Imported document: ' + file.name);
            this.showLoading(true, 'Reading your document and splitting it into headings and items...');

            const reader = new FileReader();
            reader.onload = (e) => {
                $.ajax({
                    url: wcpAiWidgetData.restUrl + '/ai/documents/split-markdown',
                    method: 'POST',
                    beforeSend: (xhr) => {
                        xhr.setRequestHeader('X-WP-Nonce', wcpAiWidgetData.nonce);
                    },
                    data: {
                        markdown_content: e.target.result,
                        page_id: wcpAiWidgetData.pageId,
                        conversation_id: this.conversationId
                    },
                    success: (response) => {
                        this.showLoading(false);
                        this.currentAction = 'chat';
                        if (response.success) {
                            this.handleActionResult(response);
                        } else {
                            this.showError(response.message || 'Could not import document');
                        }
                    },
                    error: (xhr) => {
                        this.showLoading(false);
                        this.showError('Connection error: ' + xhr.statusText);
                    }
                });
            };
            reader.onerror = () => {
                this.showLoading(false);
                this.showError('Could not read the file — please try again.');
            };
            reader.readAsText(file);
        },

        /**
         * Import a PDF as a Library reference — separate from importDocument():
         * this creates a new paper page under Researcher Mode's Library with a
         * Summary item proposal, not an item on the current page. Reuses the
         * existing PDF upload endpoint; the server-side behavior is what
         * differs (see summarize_pdf_document()'s import_pdf_reference proposal).
         */
        importPdfReference: function(file) {
            if (!file) { return; }

            this.appendMessage('user', 'Uploaded PDF: ' + file.name);
            this.showLoading(true, 'Uploading PDF and asking Claude to draft a Library reference...');

            const data = new FormData();
            data.append('pdf', file);
            data.append('page_id', wcpAiWidgetData.pageId);
            data.append('conversation_id', this.conversationId || '');
            data.append('model', this.selectedModel);
            data.append('thinking_budget', this.thinkingBudget);

            $.ajax({
                url: wcpAiWidgetData.restUrl + '/ai/documents/summarize-pdf',
                method: 'POST',
                beforeSend: (xhr) => { xhr.setRequestHeader('X-WP-Nonce', wcpAiWidgetData.nonce); },
                data: data,
                processData: false,
                contentType: false,
                success: (response) => {
                    this.showLoading(false);
                    this.currentAction = 'chat';
                    if (response.success) {
                        this.handleActionResult(response);
                    } else {
                        this.showError(response.message || 'Could not import PDF reference');
                    }
                },
                error: (xhr) => {
                    this.showLoading(false);
                    const msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : xhr.statusText;
                    this.showError('PDF import failed: ' + msg);
                }
            });
        },

        /**
         * Handle action result
         */
        // "Let assistant choose": tell the user exactly which pages the assistant loaded
        // (and what it couldn't), so its context choice is never invisible.
        showContextLoaded: function(cl) {
            if (!cl) return;
            let text;
            if (cl.fallback) {
                text = 'Couldn’t choose pages automatically (' + (cl.message || 'unknown reason') + ') — used the default context instead.';
            } else {
                const titles = (cl.pages || []).map(function(p) { return p.title; });
                text = 'Context chosen by the assistant: ' + (titles.length ? titles.join(', ') : 'no pages') + '.';
                if (cl.reason) text += ' Why: ' + cl.reason;
                if (cl.dropped) text += ' (' + cl.dropped + ' suggested page' + (cl.dropped === 1 ? '' : 's') + ' skipped: invalid or over the ' + 8 + '-page limit.)';
                if (cl.outline_truncated) text += ' The page outline was cut off at ' + cl.outline_total + ' pages, so some pages weren’t considered.';
            }
            this.appendMessage('system', text);
        },

        handleActionResult: function(result) {
            if (result && result.metadata && result.metadata.context_loaded) {
                this.showContextLoaded(result.metadata.context_loaded);
            }
            if (result.outcome === 'onboard') {
                let message = result.message || '';
                // Safety net: PHP JSON parsing can fail if the AI embeds actual newlines
                // in string values. Try JSON.parse first; fall back to regex extraction.
                if (message.trim().startsWith('{') || message.trim().startsWith('```')) {
                    const clean = message.replace(/```json\s*/gi, '').replace(/```\s*/g, '').trim();
                    try {
                        const p = JSON.parse(clean);
                        if (p && p.greeting) {
                            message = p.greeting;
                            if (!result.suggested_mission && p.suggested_mission) {
                                result.suggested_mission = p.suggested_mission;
                            }
                        }
                    } catch (e) {
                        // JSON invalid (likely unescaped newlines) — extract with regex
                        const m = clean.match(/"greeting"\s*:\s*"((?:[^"\\]|\\[\s\S])*)"/);
                        if (m) {
                            message = m[1]
                                .replace(/\\n/g, '\n')
                                .replace(/\\t/g, '\t')
                                .replace(/\\"/g, '"')
                                .replace(/\\\\/g, '\\');
                        }
                        const ms = clean.match(/"suggested_mission"\s*:\s*"((?:[^"\\]|\\[\s\S])*)"/);
                        if (ms && !result.suggested_mission) {
                            result.suggested_mission = ms[1]
                                .replace(/\\n/g, '\n')
                                .replace(/\\"/g, '"');
                        }
                    }
                }
                this.appendMessage('assistant', message);
                if (result.suggested_mission) {
                    this.showMissionOffer(result.suggested_mission);
                }
                return;
            }
            if (result.outcome === 'intent_suggestion') {
                this.showIntentSuggestions(result);
                return;
            }
            if (result.outcome === 'chat') {
                this.appendMessage('assistant', result.message);
                // Automatic memory extraction disabled — it fired unprompted after
                // every reply, which read as forced/clunky. extractMemories() is
                // still here, just no longer auto-called; wire it to an explicit
                // user action (e.g. a "remember this" button) if this comes back.
            } else if (result.outcome === 'create_items') {
                this.currentBatchId = result.batch_id || null;
                this.showProposals(result.proposals);
            } else if (result.outcome === 'edit_items') {
                this.currentBatchId = result.batch_id || null;
                this.showEditProposals(result.proposals);
            } else if (result.outcome === 'create_structure') {
                this.currentBatchId = result.batch_id || null;
                this.showStructureProposal(result.plan || {});
            } else if (result.outcome === 'create_memories') {
                this.currentBatchId = result.batch_id || null;
                this.showMemoryProposals(result.proposals);
            } else if (result.outcome === 'content_proposal') {
                this.showContentProposal(result);
            }
        },

        showContentProposal: function(result) {
            this.currentContentProposal = result;
            const label = result.mode === 'rewrite' ? 'Proposed page rewrite' : 'Content to append';
            $('.wcp-ai-content-proposal-title').text(label);
            $('.wcp-ai-content-proposal-preview').html(
                $('<div class="wcp-content-proposal-text">').text(result.content)
            );
            $('.wcp-ai-content-proposal-panel').show();
        },

        acceptContentProposal: function() {
            if (!this.currentContentProposal) return;
            const proposal = this.currentContentProposal;
            const $btn = $('.wcp-ai-content-accept-btn');
            $btn.prop('disabled', true).text('Saving…');

            $.ajax({
                url: wcpAiWidgetData.restUrl + '/pages/' + wcpAiWidgetData.pageId + '/content/accept',
                method: 'POST',
                beforeSend: (xhr) => { xhr.setRequestHeader('X-WP-Nonce', wcpAiWidgetData.nonce); },
                data: { proposal_id: proposal.proposal_id },
                success: () => {
                    this.dismissContentProposal();
                    this.appendMessage('assistant', 'Page content updated. Reloading…');
                    setTimeout(() => window.location.reload(), 1200);
                },
                error: () => {
                    $btn.prop('disabled', false).text('Accept');
                    this.showError('Could not save — please try again.');
                }
            });
        },

        dismissContentProposal: function() {
            this.currentContentProposal = null;
            $('.wcp-ai-content-proposal-panel').hide();
            $('.wcp-ai-content-proposal-preview').empty();
        },

        /**
         * Show proposals for approval (supports multiple)
         */
        showProposals: function(proposals) {
            if (!proposals || proposals.length === 0) {
                return;
            }

            this.currentProposals = proposals;
            this.proposalMode = 'create';
            const $container = $('.wcp-ai-proposals');
            $container.empty();

            $('.wcp-ai-approval-title').text('Review AI Suggestions');
            $('.wcp-ai-approval-description').text('Select the items you want to create, then click Create Selected.');
            $('.wcp-ai-accept-label').text('Create Selected');

            // Mixed batches (e.g. Brainstorm web research: a description addition
            // plus subitems) need a label that fits both kinds of card.
            const hasEdits = proposals.some((p) => p.action_type === 'edit_item');
            if (hasEdits) {
                $('.wcp-ai-approval-title').text('Review Brainstorm Suggestions');
                $('.wcp-ai-approval-description').text('Select what you want to apply, then click Apply Selected.');
                $('.wcp-ai-accept-label').text('Apply Selected');
            }

            proposals.forEach((proposal, index) => {
                const item = proposal.item;

                // A suggested change to an existing item's description. Shows only
                // the part being ADDED when the new text extends the old one, else
                // the full replacement.
                if (proposal.action_type === 'edit_item') {
                    const oldText = ((proposal.original && proposal.original.content) || '').trim();
                    const newText = (item.content || '').trim();
                    const appended = oldText !== '' && newText.indexOf(oldText) === 0;
                    const shown = appended ? newText.slice(oldText.length).trim() : newText;
                    const $editCard = $('<div>')
                        .addClass('wcp-ai-proposal-card selected')
                        .attr('data-proposal-id', proposal.proposal_id)
                        .append(
                            $('<label>').addClass('wcp-proposal-checkbox').append(
                                $('<input>').attr('type', 'checkbox').prop('checked', true).val(proposal.proposal_id)
                            ),
                            $('<h5>').text((appended ? 'Add to description: ' : 'New description: ') + item.title),
                            typeof window.wcpSafeMarkdown === 'function'
                                ? $('<div>').addClass('wcp-ai-proposal-content').html(window.wcpSafeMarkdown(shown))
                                : $('<div>').addClass('wcp-ai-proposal-content').text(shown)
                        );
                    $container.append($editCard);
                    return;
                }

                const $proposalCard = $('<div>')
                    .addClass('wcp-ai-proposal-card selected')
                    .attr('data-proposal-id', proposal.proposal_id)
                    .append(
                        $('<label>')
                            .addClass('wcp-proposal-checkbox')
                            .append(
                                $('<input>')
                                    .attr('type', 'checkbox')
                                    .prop('checked', true)
                                    .val(proposal.proposal_id)
                            ),
                        $('<h5>').text(item.title),
                        proposal.target_heading_title ? $('<div>')
                            .addClass('wcp-ai-proposal-meta')
                            .append($('<strong>').text('Under heading: '), document.createTextNode(proposal.target_heading_title)) : '',
                        proposal.parent_title ? $('<div>')
                            .addClass('wcp-ai-proposal-meta')
                            .append($('<strong>').text('Subitem of: '), document.createTextNode(proposal.parent_title)) : '',
                        item.url ? $('<a>')
                            .addClass('wcp-ai-proposal-source')
                            .attr({ href: item.url, target: '_blank', rel: 'noopener' })
                            .text(item.domain || item.url) : '',
                        (item.meta && Object.keys(item.meta).length) ? $('<div>')
                            .addClass('wcp-ai-proposal-meta')
                            .text([item.meta.authors, item.meta.venue, item.meta.year,
                                   item.meta.cited_by !== undefined ? 'cited by ' + item.meta.cited_by : '',
                                   item.meta.is_oa ? 'open access' : ''].filter(Boolean).join(' · ')) : '',
                        // Web-search references carry markdown (verbatim excerpts as
                        // blockquotes), so show them as saved. wcpSafeMarkdown runs
                        // marked + DOMPurify; everything else stays plain text.
                        (item.source_type === 'web_search' && typeof window.wcpSafeMarkdown === 'function')
                            ? $('<div>').addClass('wcp-ai-proposal-content').html(window.wcpSafeMarkdown(item.content || ''))
                            : $('<div>').addClass('wcp-ai-proposal-content').text(item.content),
                        item.item_type ? $('<div>')
                            .addClass('wcp-ai-proposal-meta')
                            .html('<strong>Type:</strong> ' + item.item_type) : ''
                    );

                $container.append($proposalCard);
            });

            $('.wcp-ai-approval-panel').slideDown();

            // Append system message
            const itemWord = proposals.length === 1 ? 'item' : 'items';
            this.appendMessage('assistant', `I've generated ${proposals.length} ${itemWord} for your review. Select the ones you want to create.`);
        },

        /**
         * Show proposed title/description edits to existing items for
         * approval (supports multiple). Mirrors showProposals() but renders
         * a before/after diff and reuses the same approval panel, checkbox
         * markup, and accept/dismiss wiring — only the labels differ.
         */
        showEditProposals: function(proposals) {
            if (!proposals || proposals.length === 0) {
                return;
            }

            this.currentProposals = proposals;
            this.proposalMode = 'edit';
            const $container = $('.wcp-ai-proposals');
            $container.empty();

            $('.wcp-ai-approval-title').text('Review Proposed Edits');
            $('.wcp-ai-approval-description').text('Select the edits you want to apply, then click Apply Selected.');
            $('.wcp-ai-accept-label').text('Apply Selected');

            proposals.forEach((proposal) => {
                const orig = proposal.original || {};
                const next = proposal.item || {};
                const titleChanged = orig.title !== next.title;
                const contentChanged = (orig.content || '') !== (next.content || '');

                const $proposalCard = $('<div>')
                    .addClass('wcp-ai-proposal-card selected')
                    .attr('data-proposal-id', proposal.proposal_id)
                    .append(
                        $('<label>')
                            .addClass('wcp-proposal-checkbox')
                            .append(
                                $('<input>')
                                    .attr('type', 'checkbox')
                                    .prop('checked', true)
                                    .val(proposal.proposal_id)
                            )
                    );

                if (proposal.move_to && proposal.move_to.title) {
                    $proposalCard.append(
                        $('<div>').addClass('wcp-ai-proposal-content').text('Move under heading: ' + proposal.move_to.title)
                    );
                }

                if (titleChanged) {
                    $proposalCard.append(
                        $('<div>').addClass('wcp-ai-proposal-diff')
                            .append($('<span>').addClass('wcp-ai-proposal-old').text(orig.title))
                            .append($('<h5>').text(next.title))
                    );
                } else {
                    $proposalCard.append($('<h5>').text(next.title));
                }

                if (contentChanged && orig.content) {
                    $proposalCard.append(
                        $('<div>').addClass('wcp-ai-proposal-content wcp-ai-proposal-old').text(orig.content)
                    );
                }
                if (next.content || contentChanged) {
                    $proposalCard.append(
                        $('<div>').addClass('wcp-ai-proposal-content').text(next.content || '(description cleared)')
                    );
                }

                $container.append($proposalCard);
            });

            $('.wcp-ai-approval-panel').slideDown();

            const itemWord = proposals.length === 1 ? 'item' : 'items';
            this.appendMessage('assistant', `I've proposed edits to ${proposals.length} ${itemWord}. Review and apply the ones you want.`);
        },

        /**
         * Render a structure proposal: new headings (with their child items),
         * "under <existing heading>" groups, and page-level items — each row a
         * checkbox. Unchecking a new heading disables its child items.
         */
        showStructureProposal: function(plan) {
            const esc = (s) => $('<span>').text(s == null ? '' : s).html();
            const $c = $('.wcp-ai-proposals');
            let html = '<div class="wcp-struct">';

            (plan.new_headings || []).forEach((h) => {
                html += '<div class="wcp-struct-group">';
                html += '<label class="wcp-struct-row wcp-struct-heading">'
                    + '<input type="checkbox" class="wcp-struct-heading-cb" data-ref="' + esc(h.ref) + '" data-proposal-id="' + esc(h.proposal_id) + '" checked> '
                    + '<span class="wcp-struct-badge">+ heading</span> ' + esc(h.title) + '</label>';
                (h.items || []).forEach((it) => {
                    html += '<label class="wcp-struct-row wcp-struct-item wcp-struct-child" data-ref="' + esc(h.ref) + '">'
                        + '<input type="checkbox" class="wcp-struct-item-cb" data-proposal-id="' + esc(it.proposal_id) + '" checked> '
                        + '<span class="wcp-struct-type">' + esc(it.item_type) + '</span> ' + esc(it.title) + '</label>';
                });
                html += '</div>';
            });

            (plan.existing_groups || []).forEach((g) => {
                html += '<div class="wcp-struct-group"><div class="wcp-struct-grouplabel">under ' + esc(g.title) + '</div>';
                (g.items || []).forEach((it) => {
                    html += '<label class="wcp-struct-row wcp-struct-item">'
                        + '<input type="checkbox" class="wcp-struct-item-cb" data-proposal-id="' + esc(it.proposal_id) + '" checked> '
                        + '<span class="wcp-struct-type">' + esc(it.item_type) + '</span> ' + esc(it.title) + '</label>';
                });
                html += '</div>';
            });

            if ((plan.page_items || []).length) {
                html += '<div class="wcp-struct-group"><div class="wcp-struct-grouplabel">page level</div>';
                plan.page_items.forEach((it) => {
                    html += '<label class="wcp-struct-row wcp-struct-item">'
                        + '<input type="checkbox" class="wcp-struct-item-cb" data-proposal-id="' + esc(it.proposal_id) + '" checked> '
                        + '<span class="wcp-struct-type">' + esc(it.item_type) + '</span> ' + esc(it.title) + '</label>';
                });
                html += '</div>';
            }

            html += '<div class="wcp-struct-actions">'
                + '<button type="button" class="button button-primary wcp-struct-create">Create selected</button> '
                + '<button type="button" class="button wcp-struct-dismiss">Dismiss</button>'
                + '</div></div>';

            $c.html(html);
            // This panel reuses the approval container but supplies its own buttons.
            $('.wcp-ai-approval-panel .wcp-ai-approval-actions').hide();
            $('.wcp-ai-approval-panel').slideDown();
            this.appendMessage('assistant', 'Proposed a structure update — review and create what you want.');
        },

        acceptStructure: function() {
            const headingIds = $('.wcp-struct-heading-cb:checked').map(function() { return $(this).data('proposal-id'); }).get();
            const itemIds = $('.wcp-struct-item-cb:checked').filter(function() { return !$(this).prop('disabled'); }).map(function() { return $(this).data('proposal-id'); }).get();
            if (!headingIds.length && !itemIds.length) { this.showError('Nothing selected.'); return; }

            const $btn = $('.wcp-struct-create');
            $btn.prop('disabled', true).text('Creating…');

            $.ajax({
                url: wcpAiWidgetData.restUrl + '/ai/structure/accept',
                method: 'POST',
                contentType: 'application/json',
                data: JSON.stringify({ batch_id: this.currentBatchId, heading_ids: headingIds, item_ids: itemIds }),
                beforeSend: (xhr) => { xhr.setRequestHeader('X-WP-Nonce', wcpAiWidgetData.nonce); },
                success: (r) => {
                    if (r.success) {
                        this.appendMessage('system', 'Created ' + r.created_headings + ' heading(s) and ' + r.created_items + ' item(s).');
                        this.dismissStructure();
                        setTimeout(() => location.reload(), 700);
                    } else {
                        $btn.prop('disabled', false).text('Create selected');
                        this.showError(r.message || 'Could not create structure.');
                    }
                },
                error: () => {
                    $btn.prop('disabled', false).text('Create selected');
                    this.showError('Connection error.');
                }
            });
        },

        dismissStructure: function() {
            $('.wcp-ai-proposals').empty();
            $('.wcp-ai-approval-panel').slideUp();
            $('.wcp-ai-approval-panel .wcp-ai-approval-actions').show();
        },

        /**
         * Update proposal checkbox selection
         */
        updateProposalSelection: function(checkbox) {
            const $card = $(checkbox).closest('.wcp-ai-proposal-card');
            if ($(checkbox).is(':checked')) {
                $card.addClass('selected');
            } else {
                $card.removeClass('selected');
            }
        },

        /**
         * Get selected proposal IDs
         */
        getSelectedProposalIds: function() {
            const ids = [];
            $('.wcp-proposal-checkbox input:checked').each(function() {
                ids.push($(this).val());
            });
            return ids;
        },

        /**
         * Accept selected proposals
         */
        acceptProposals: function() {
            const selectedIds = this.getSelectedProposalIds();

            if (selectedIds.length === 0) {
                alert(this.proposalMode === 'edit' ? 'Please select at least one edit to apply.' : 'Please select at least one item to create.');
                return;
            }

            const $btn = $('.wcp-ai-accept-btn');
            const $label = $btn.find('.wcp-ai-accept-label');
            const originalLabel = $label.text();
            $btn.prop('disabled', true);
            $label.text('Creating…');

            const data = {
                decision: 'accept',
                selected_proposal_ids: selectedIds
            };

            // Use batch_id if available, otherwise fall back to single proposal
            if (this.currentBatchId) {
                data.batch_id = this.currentBatchId;
            } else if (this.currentProposals.length > 0) {
                data.proposal_id = this.currentProposals[0].proposal_id;
            }

            $.ajax({
                url: wcpAiWidgetData.restUrl + '/ai/proposals/decide',
                method: 'POST',
                beforeSend: (xhr) => {
                    xhr.setRequestHeader('X-WP-Nonce', wcpAiWidgetData.nonce);
                },
                data: data,
                success: (response) => {
                    if (response.success) {
                        $('.wcp-ai-approval-panel').slideUp();
                        this.currentProposals = [];
                        this.currentBatchId = null;

                        const createdCount = response.created_posts ? response.created_posts.length : 0;
                        const updatedCount = response.updated_posts ? response.updated_posts.length : 0;
                        this.appendMessage('system', response.message || 'Done.');

                        // Automode can produce several approval batches; show the next one.
                        if (this.autoBatchQueue && this.autoBatchQueue.length) {
                            this.showNextAutoBatch();
                            return;
                        }

                        // Optionally reload page to show new/updated items
                        const totalCount = createdCount + updatedCount;
                        if (totalCount > 0) {
                            setTimeout(() => {
                                if (confirm(`${response.message} Would you like to reload the page to see the changes?`)) {
                                    window.location.reload();
                                }
                            }, 1000);
                        }
                    } else {
                        $btn.prop('disabled', false);
                        $label.text(originalLabel);
                        this.showError(response.message || 'Failed to create items');
                    }
                },
                error: (xhr) => {
                    $btn.prop('disabled', false);
                    $label.text(originalLabel);
                    this.showError('Connection error: ' + xhr.statusText);
                }
            });
        },

        /**
         * Dismiss all proposals
         */
        dismissProposals: function() {
            const data = {
                decision: 'dismiss'
            };

            // Use batch_id if available, otherwise fall back to single proposal
            if (this.currentBatchId) {
                data.batch_id = this.currentBatchId;
            } else if (this.currentProposals.length > 0) {
                data.proposal_id = this.currentProposals[0].proposal_id;
            }

            $.ajax({
                url: wcpAiWidgetData.restUrl + '/ai/proposals/decide',
                method: 'POST',
                beforeSend: (xhr) => {
                    xhr.setRequestHeader('X-WP-Nonce', wcpAiWidgetData.nonce);
                },
                data: data,
                success: (response) => {
                    if (response.success) {
                        $('.wcp-ai-approval-panel').slideUp();
                        this.currentProposals = [];
                        this.currentBatchId = null;
                        this.appendMessage('system', 'All proposals dismissed.');
                        if (this.autoBatchQueue && this.autoBatchQueue.length) {
                            this.showNextAutoBatch();
                        }
                    } else {
                        this.showError(response.message || 'Failed to dismiss proposals');
                    }
                },
                error: (xhr) => {
                    this.showError('Connection error: ' + xhr.statusText);
                }
            });
        },

        /**
         * Automode (plan → approve → step loop → honest report).
         * The server drives nothing on its own: the browser asks for one step at a
         * time, so progress is live and Stop works between steps. Every write the
         * agent makes is only a proposal, shown in the normal approval panel.
         */
        autoBatchQueue: [],
        autoRun: null,

        autoAjax: function(path, data) {
            return $.ajax({
                url: wcpAiWidgetData.restUrl + '/ai/auto/' + path,
                method: 'POST',
                beforeSend: (xhr) => { xhr.setRequestHeader('X-WP-Nonce', wcpAiWidgetData.nonce); },
                data: Object.assign({ model: this.selectedModel, thinking_budget: this.thinkingBudget }, data)
            });
        },

        autoErrorText: function(xhr) {
            return (xhr && xhr.responseJSON && xhr.responseJSON.message) || ('Request failed (HTTP ' + (xhr ? xhr.status : 0) + ')');
        },

        runAutoPlan: function(prompt) {
            this.showLoading(true, 'Drafting a plan…');
            this.autoAjax('plan', {
                prompt: prompt,
                page_id: wcpAiWidgetData.pageId,
                conversation_id: this.conversationId
            }).done((resp) => {
                this.showLoading(false);
                $('.wcp-ai-send-btn').prop('disabled', false);
                if (!resp || !resp.success) { this.showError((resp && resp.message) || 'Could not draft a plan.'); return; }
                this.renderAutoPlan(resp.result);
            }).fail((xhr) => {
                this.showLoading(false);
                $('.wcp-ai-send-btn').prop('disabled', false);
                this.showError(this.autoErrorText(xhr));
            });
        },

        renderAutoPlan: function(plan) {
            const $msg = $('<div>').addClass('wcp-ai-message wcp-ai-message-assistant wcp-ai-auto-card').data('run-id', plan.run_id);
            $msg.append($('<div>').addClass('wcp-ai-auto-title').text('Automode plan'));
            $msg.append($('<div>').addClass('wcp-ai-auto-meta').text('Scope: ' + plan.scope + ' · up to ' + plan.max_steps + ' steps · results are proposals only.'));
            $msg.append($('<textarea>').addClass('wcp-ai-auto-plan-input').attr({ rows: Math.min(10, plan.plan.length + 1), 'aria-label': 'Plan — one step per line' }).val(plan.plan.join('\n')));
            $msg.append($('<div>').addClass('wcp-ai-auto-hint').text('One step per line — edit, remove or add steps before running.'));
            if (plan.unavailable && plan.unavailable.length) {
                const names = plan.unavailable.map(function(u) { return u.tool + ' (' + u.reason + ')'; }).join('; ');
                $msg.append($('<div>').addClass('wcp-ai-auto-warn').text('Unavailable: ' + names));
            }
            $msg.append($('<div>').addClass('wcp-ai-auto-actions')
                .append($('<button>').attr('type', 'button').addClass('wcp-btn wcp-btn-primary wcp-btn-sm wcp-ai-auto-run').text('Run plan'))
                .append(' ')
                .append($('<button>').attr('type', 'button').addClass('wcp-edit-link wcp-ai-auto-cancel-plan').text('cancel')));
            $('.wcp-ai-messages').append($msg);
            this.scrollToBottom();
        },

        startAutoRun: function($card) {
            const runId = $card.data('run-id');
            const lines = $card.find('.wcp-ai-auto-plan-input').val().split('\n')
                .map(function(l) { return l.replace(/^\s*(?:[-*•]|\d+[.)])\s*/, '').trim(); })
                .filter(Boolean);
            if (!lines.length) { return; }

            // Replace the plan card with a live progress card.
            const $prog = $('<div>').addClass('wcp-ai-message wcp-ai-message-assistant wcp-ai-auto-card wcp-ai-auto-progress');
            $prog.append($('<div>').addClass('wcp-ai-auto-title').text('Automode running'));
            $prog.append($('<ol>').addClass('wcp-ai-auto-steps'));
            $prog.append($('<div>').addClass('wcp-ai-auto-actions')
                .append($('<button>').attr('type', 'button').addClass('wcp-btn wcp-btn-sm wcp-ai-auto-stop').text('Stop'))
                .append($('<span>').addClass('wcp-ai-auto-status').text(' Working…')));
            $card.replaceWith($prog);
            this.scrollToBottom();

            this.autoRun = { id: runId, stopped: false, $prog: $prog, first: true, plan: lines };
            $('.wcp-ai-send-btn').prop('disabled', true);
            this.autoStep();
        },

        autoStep: function() {
            const run = this.autoRun;
            if (!run) { return; }
            if (run.stopped) { this.autoCancel(); return; }
            const data = { run_id: run.id };
            if (run.first) { data.plan_override = run.plan; run.first = false; }

            this.autoAjax('step', data).done((resp) => {
                if (!resp || !resp.success) { this.autoFail((resp && resp.message) || 'Step failed.'); return; }
                const r = resp.result;
                if (r.done) { this.autoFinish(r); return; }
                const st = r.step;
                const $li = $('<li>').addClass(st.ok ? 'is-ok' : 'is-fail');
                $li.append($('<strong>').text(st.tool.replace(/_/g, ' ')));
                $li.append($('<span>').text(' — ' + st.summary));
                if (st.why) { $li.append($('<div>').addClass('wcp-ai-auto-why').text(st.why)); }
                run.$prog.find('.wcp-ai-auto-steps').append($li);
                this.scrollToBottom();
                this.autoStep();
            }).fail((xhr) => {
                this.autoFail(this.autoErrorText(xhr));
            });
        },

        autoCancel: function() {
            const run = this.autoRun;
            this.autoAjax('cancel', { run_id: run.id }).done((resp) => {
                if (resp && resp.success && resp.result && resp.result.report) { this.autoFinish(resp.result); }
                else { this.autoFail('Stopped.'); }
            }).fail((xhr) => { this.autoFail(this.autoErrorText(xhr)); });
        },

        autoFail: function(msg) {
            if (this.autoRun) {
                this.autoRun.$prog.find('.wcp-ai-auto-status').text(' Stopped.');
                this.autoRun.$prog.find('.wcp-ai-auto-stop').remove();
            }
            this.autoRun = null;
            $('.wcp-ai-send-btn').prop('disabled', false);
            this.showError(msg);
        },

        autoFinish: function(result) {
            if (this.autoRun) {
                this.autoRun.$prog.find('.wcp-ai-auto-title').text('Automode ' + (result.reason === 'cancelled' ? 'stopped' : 'finished'));
                this.autoRun.$prog.find('.wcp-ai-auto-actions').remove();
            }
            this.autoRun = null;
            $('.wcp-ai-send-btn').prop('disabled', false);
            if (result.answer) { this.appendMessage('assistant', result.answer); }
            this.appendMessage('assistant', result.report_text);
            this.autoBatchQueue = (result.batches || []).slice();
            this.showNextAutoBatch();
        },

        showNextAutoBatch: function() {
            const b = this.autoBatchQueue.shift();
            if (!b) { return; }
            const left = this.autoBatchQueue.length;
            this.appendMessage('system', 'Review the proposals below' + (left ? ' (' + left + ' more set' + (left === 1 ? '' : 's') + ' to follow)' : '') + '. Nothing is changed until you accept.');
            this.handleActionResult({ outcome: b.outcome, proposals: b.proposals, plan: b.plan, batch_id: b.batch_id });
        },

        /**
         * Widget controls
         */
        openWidget: function() {
            $('#wcp-ai-widget').removeClass('minimized closed');
            $('body').addClass('wcp-ai-panel-open');
        },

        minimizeWidget: function() {
            $('#wcp-ai-widget').addClass('minimized').removeClass('closed expanded');
            $('body').removeClass('wcp-ai-panel-open wcp-ai-panel-expanded');
        },

        closeWidget: function() {
            $('#wcp-ai-widget').addClass('closed').removeClass('minimized expanded');
            $('body').removeClass('wcp-ai-panel-open wcp-ai-panel-expanded');
        },

        toggleExpandWidget: function() {
            const $widget = $('#wcp-ai-widget').toggleClass('expanded');
            const expanded = $widget.hasClass('expanded');
            $('body').toggleClass('wcp-ai-panel-expanded', expanded);
            $('.wcp-ai-expand')
                .attr('aria-label', expanded ? 'Collapse to side panel' : 'Expand to full screen')
                .find('.dashicons')
                .toggleClass('dashicons-fullscreen-alt', !expanded)
                .toggleClass('dashicons-fullscreen-exit-alt', expanded);
        },

        /**
         * Show loading state, optionally with a message describing what's
         * actually happening (defaults to the generic fallback text baked
         * into the template).
         */
        showLoading: function(show, message) {
            if (show) {
                $('.wcp-ai-loading-text').text(message || 'AI is thinking...');
                $('.wcp-ai-loading').show();
            } else {
                $('.wcp-ai-loading').hide();
            }
        },

        // Per-action_type verb phrase for the loading message. Anything not
        // listed here falls back to a generic "Working on it".
        AI_LOADING_VERBS: {
            chat: 'Reading',
            chat_qa: 'Reading',
            coaching: 'Reading',
            coaching_dialogue: 'Reading',
            web_search: 'Searching the web and reading',
            taxonomy_outline: 'Reading your site structure',
            mission_priorities: 'Reading recent items against your mission',
            weekly_summary: 'Reading items from the last 7 days',
            generate_structure: 'Reading and drafting headings and items',
            generate_headings: 'Reading and drafting headings',
            generate_items: 'Reading and drafting items',
            generate_pages: 'Drafting sub-pages',
            rewrite_content: 'Reading and rewriting page content',
            append_content: 'Reading and drafting content to append',
            edit_items: 'Reading and reviewing items',
            iterate_items: 'Reading and reworking items',
            spot_gaps: 'Reading items to spot gaps',
            fetch_posts: 'Fetching posts',
            fetch_structure: 'Reading page structure',
            auto: 'Figuring out the best way to help',
            route_intent: 'Working out the best way to help'
        },

        // Per-action_type item cap, mirroring the server-side constants in
        // class-ai-actions.php. Only actions with a meaningfully-informative
        // cap are listed; omitted actions don't get a constraint clause.
        AI_LOADING_ITEM_LIMITS: {
            expand_draft: 10
        },

        /**
         * Flatten this.pagesCache's nested {id, title, children} tree into a
         * flat id -> title lookup map. Cheap enough to rebuild on demand
         * rather than maintaining a second cache.
         */
        flattenPagesCache: function(pages, out) {
            out = out || {};
            (pages || []).forEach((page) => {
                out[page.id] = page.title;
                if (page.children && page.children.length) {
                    this.flattenPagesCache(page.children, out);
                }
            });
            return out;
        },

        /**
         * Build a short, honest description of what's about to happen for a
         * given action_type, using only data already available client-side
         * (this.contextMode, this.selectedPages, wcpAiWidgetData.pageName).
         * No live counts — those aren't known until the response returns.
         */
        buildLoadingMessage: function(actionType) {
            const verb = this.AI_LOADING_VERBS[actionType] || 'Working on it';
            let scope;

            if (this.contextMode === 'select') {
                const titleMap = this.flattenPagesCache(this.pagesCache);
                const titles = (this.selectedPages || [])
                    .map((sel) => titleMap[sel.page_id])
                    .filter(Boolean);
                scope = titles.length
                    ? 'from ' + this.selectedPages.length + ' selected page' + (this.selectedPages.length === 1 ? '' : 's') + ' (' + titles.join(', ') + ')'
                    : 'from ' + (this.selectedPages || []).length + ' selected page' + ((this.selectedPages || []).length === 1 ? '' : 's');
            } else if (this.contextMode === 'corpus') {
                scope = 'across your entire site';
            } else {
                scope = 'on this page' + (wcpAiWidgetData.pageName ? ' (' + wcpAiWidgetData.pageName + ')' : '');
            }

            let message = verb + ' ' + scope + '...';
            const limit = this.AI_LOADING_ITEM_LIMITS[actionType];
            if (limit) {
                message = verb + ' ' + scope + ' (up to ' + limit + ' items)...';
            }
            return message;
        },

        /**
         * Show error message
         */
        showError: function(message) {
            this.appendMessage('system', 'Error: ' + message);
        },

        /**
         * Scroll conversation to bottom
         */
        scrollToBottom: function() {
            const $conversation = $('.wcp-ai-conversation');
            $conversation.scrollTop($conversation[0].scrollHeight);
        },

        /**
         * Escape HTML
         */
        escapeHtml: function(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        },

        /**
         * Fetch active mission for current page
         */
        fetchActiveMission: function() {
            $.ajax({
                url: wcpAiWidgetData.restUrl + '/mission/active',
                method: 'GET',
                headers: { 'X-WP-Nonce': wcpAiWidgetData.nonce },
                data: {
                    page_id: wcpAiWidgetData.currentPageId
                },
                success: (response) => {
                    if (response.success) {
                        $('.wcp-mission-source').text(response.source);
                        $('.wcp-mission-text').text(response.mission_text || 'No mission defined');
                    }
                },
                error: () => {
                    $('.wcp-mission-source').text('Error loading');
                }
            });
        },

        /**
         * Extract memories from current conversation
         */
        extractMemories: function() {
            $.ajax({
                url: wcpAiWidgetData.restUrl + '/ai/memories/extract',
                method: 'POST',
                headers: { 'X-WP-Nonce': wcpAiWidgetData.nonce },
                data: {
                    conversation_id: this.conversationId
                },
                success: (response) => {
                    if (response.success && response.outcome === 'create_memories' && response.proposals && response.proposals.length > 0) {
                        this.currentBatchId = response.batch_id;
                        this.showMemoryProposals(response.proposals);
                    }
                    // Silently ignore if no memories found
                }
            });
        },

        /**
         * Show memory proposals for approval
         */
        showMemoryProposals: function(proposals) {
            this.currentProposals = proposals;

            const $container = $('.wcp-ai-proposals');
            $container.empty();

            proposals.forEach(proposal => {
                const memory = proposal.memory;
                const $card = $('<div>')
                    .addClass('wcp-ai-proposal-card wcp-memory-proposal selected')
                    .attr('data-proposal-id', proposal.proposal_id)
                    .append(
                        $('<label>').addClass('wcp-proposal-checkbox').append(
                            $('<input>').attr('type', 'checkbox').prop('checked', true).val(proposal.proposal_id)
                        ),
                        $('<h5>').text(memory.title),
                        $('<div>').addClass('wcp-ai-proposal-content').text(memory.content),
                        $('<div>').addClass('wcp-ai-proposal-meta')
                            .html('<strong>Type:</strong> ' + memory.type + ' | <strong>Confidence:</strong> ' + memory.confidence + '%')
                    );

                $container.append($card);
            });

            $('.wcp-ai-approval-panel').slideDown();
            this.appendMessage('assistant', 'I extracted ' + proposals.length + ' memory(s) from our conversation. Review and accept the ones you want to keep.');
        },

        /**
         * Fire the onboard action immediately (no user prompt required)
         */
        runOnboard: function() {
            this.showLoading(true, 'Reviewing this page and drafting an intro...');
            $('.wcp-ai-action-chip').removeClass('active');

            $.ajax({
                url: wcpAiWidgetData.restUrl + '/ai/onboard',
                method: 'POST',
                beforeSend: (xhr) => {
                    xhr.setRequestHeader('X-WP-Nonce', wcpAiWidgetData.nonce);
                },
                data: {
                    page_id: wcpAiWidgetData.pageId,
                    conversation_id: this.conversationId
                },
                success: (response) => {
                    this.showLoading(false);
                    if (response.success) {
                        this.handleActionResult(response);
                    } else {
                        this.showError(response.message || 'Onboard failed');
                    }
                },
                error: (xhr) => {
                    this.showLoading(false);
                    this.showError('Connection error: ' + xhr.statusText);
                }
            });
        },

        /**
         * Fire a canned, fixed-prompt site-level action immediately (taxonomy
         * outline, mission priorities, weekly summary) — same request shape as
         * sendMessage(), just without the textarea step.
         */
        runCannedAction: function(actionType, promptText) {
            $('.wcp-ai-action-chip').removeClass('active');
            this.showLoading(true, this.buildLoadingMessage(actionType));
            this.appendMessage('user', promptText);

            const data = {
                action_type: actionType,
                prompt: promptText,
                page_id: wcpAiWidgetData.pageId,
                conversation_id: this.conversationId,
                context_mode: this.contextMode,
                model: this.selectedModel,
                thinking_budget: this.thinkingBudget
            };

            // Canned/chip actions previously ignored the user's page
            // selection in 'select' mode — only sendMessage() sent it. Match
            // that behavior so the loading message's claimed scope is accurate.
            if (this.contextMode === 'select') {
                data.selected_pages = this.selectedPages;
            }

            $.ajax({
                url: wcpAiWidgetData.restUrl + '/ai/actions/execute',
                method: 'POST',
                beforeSend: (xhr) => {
                    xhr.setRequestHeader('X-WP-Nonce', wcpAiWidgetData.nonce);
                },
                data: data,
                success: (response) => {
                    this.showLoading(false);
                    if (response.success) {
                        this.handleActionResult(response.result);
                    } else {
                        this.showError(response.message || 'Action failed');
                    }
                },
                error: (xhr) => {
                    this.showLoading(false);
                    this.showError('Connection error: ' + xhr.statusText);
                }
            });
        },

        /**
         * Show a mission-save offer after onboard suggests a mission
         */
        showMissionOffer: function(suggestedMission) {
            const $textarea = $('<textarea>')
                .addClass('wcp-ai-mission-offer-editor')
                .val(suggestedMission)
                .attr('rows', 4);

            const $offer = $('<div>').addClass('wcp-ai-mission-offer')
                .append(
                    $('<p>').addClass('wcp-ai-mission-offer-text')
                        .text('No AI mission is set for this page. Edit and save:'),
                    $textarea,
                    $('<div>').addClass('wcp-ai-mission-offer-actions')
                        .append(
                            $('<button>').addClass('wcp-ai-save-mission-btn button button-primary')
                                .text('Save as AI Mission'),
                            $('<button>').addClass('wcp-ai-dismiss-mission-btn button')
                                .text('Dismiss')
                        )
                );

            $('.wcp-ai-messages').append($offer);
            this.scrollToBottom();

            $(document).one('click', '.wcp-ai-dismiss-mission-btn', () => {
                $offer.remove();
            });
        },

        /**
         * Save the mission offer textarea value to the page
         */
        saveSuggestedMission: function() {
            const mission = $('.wcp-ai-mission-offer-editor').val().trim();
            if (!mission) return;
            const $btn = $('.wcp-ai-save-mission-btn');
            $btn.prop('disabled', true).text('Saving…');

            $.ajax({
                url: wcpAiWidgetData.restUrl + '/pages/' + wcpAiWidgetData.pageId + '/mission/append',
                method: 'POST',
                beforeSend: (xhr) => {
                    xhr.setRequestHeader('X-WP-Nonce', wcpAiWidgetData.nonce);
                },
                data: { text: mission },
                success: (response) => {
                    if (response.success) {
                        $('.wcp-ai-mission-offer').remove();
                        this.appendMessage('assistant', 'AI mission saved for this page.');
                        // Refresh mission indicator
                        this.fetchActiveMission();
                    } else {
                        $btn.prop('disabled', false).text('Save as AI Mission');
                        this.showError(response.message || 'Could not save mission');
                    }
                },
                error: () => {
                    $btn.prop('disabled', false).text('Save as AI Mission');
                    this.showError('Could not save — please try again.');
                }
            });
        }
    };

    // Exposed so other scripts (e.g. the page-level "AI actions" panel in
    // theme.js) can drive the widget — set an action, open it, and send a
    // prompt through the same conversation/approval pipeline — instead of
    // duplicating the request + proposal-rendering logic.
    window.WcpAIWidget = AIWidget;

    // Initialize on document ready
    $(document).ready(() => {
        AIWidget.init();
    });

})(jQuery);
