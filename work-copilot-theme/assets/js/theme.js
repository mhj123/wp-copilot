jQuery(document).ready(function($) {

    // Load context tree for the form
    function loadContextTree($container, preselectedContextId) {
        $container = $container || $('#wcp-item-contexts');
        var currentPageId = $('input[name="page_id"]').val();

        $.ajax({
            url: wcpThemeData.restUrl + '/contexts/tree',
            method: 'GET',
            beforeSend: function(xhr) {
                xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce);
            },
            success: function(response) {
                if (response.success && response.tree) {
                    renderContextTree(response.tree, $container, currentPageId, preselectedContextId);
                } else {
                    $container.html('<p class="wcp-error">Failed to load contexts.</p>');
                }
            },
            error: function() {
                $container.html('<p class="wcp-error">Failed to load contexts.</p>');
            }
        });
    }

    function renderContextTree(tree, $container, currentPageId, preselectedContextId, level) {
        level = level || 0;

        if (level === 0) {
            $container.html('<ul class="wcp-context-tree"></ul>');
            $container = $container.find('ul');
        }

        tree.forEach(function(node) {
            var $li = $('<li>');

            // Check if this node corresponds to the current page or preselected context
            var isCurrentPage = (node.ref_type === 'page' && node.ref_id == currentPageId);
            var isPreselected = preselectedContextId && (node.term_id == preselectedContextId);

            var $label = $('<label>');
            var $checkbox = $('<input type="checkbox" name="contexts[]">')
                .val(node.term_id)
                .prop('checked', isCurrentPage || isPreselected); // Pre-select current page or heading

            var $name = $('<span class="context-name">').text(node.name);
            var $count = $('<span class="context-count">').text('(' + node.count + ')');

            $label.append($checkbox).append($name).append($count);
            $li.append($label);

            if (node.children && node.children.length > 0) {
                var $ul = $('<ul>');
                $li.append($ul);
                renderContextTree(node.children, $ul, currentPageId, preselectedContextId, level + 1);
            }

            $container.append($li);
        });
    }

    // ==========================================================================
    // Homepage structure tree
    // ==========================================================================

    function loadStructureTree() {
        var $container = $('#wcp-structure-tree');
        if (!$container.length) return;

        $.ajax({
            url: wcpThemeData.restUrl + '/contexts/tree',
            method: 'GET',
            beforeSend: function(xhr) {
                xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce);
            },
            success: function(response) {
                $container.empty();
                if (response.success && response.tree && response.tree.length) {
                    renderStructureTree(response.tree, $container);
                } else {
                    $container.html('<p class="wcp-tree-empty">No pages found. <a href="' + wcpThemeData.adminUrl + 'post-new.php?post_type=page">Create your first page</a>.</p>');
                }
            },
            error: function() {
                $container.html('<p class="wcp-error">Failed to load structure.</p>');
            }
        });
    }

    function renderStructureTree(nodes, $container, level) {
        level = level || 0;
        // Root level should only contain pages — orphaned heading terms have parent=0
        // in the taxonomy but belong under a page; skip them here.
        if (level === 0) {
            nodes = nodes.filter(function(n) { return n.ref_type === 'page'; });
        }
        var $ul = $('<ul class="wcp-tree-list">');

        nodes.forEach(function(node) {
            var hasChildren = node.children && node.children.length > 0;
            var $li = $('<li>').addClass('wcp-tree-node wcp-tree-node--' + node.ref_type);

            var $row = $('<div class="wcp-tree-row">');

            if (hasChildren) {
                var $toggle = $('<button class="wcp-tree-toggle" aria-expanded="false" aria-label="Expand">').html('<span class="wcp-tree-arrow">&#9654;</span>');
                $row.append($toggle);
            } else {
                $row.append($('<span class="wcp-tree-toggle-spacer">'));
            }

            if (node.ref_type === 'page') {
                var url = wcpThemeData.homeUrl + '/?page_id=' + node.ref_id;
                $row.append($('<a class="wcp-tree-label">').attr('href', url).text(node.name));
            } else {
                $row.append($('<span class="wcp-tree-label wcp-tree-label--heading">').text(node.name));
            }

            if (node.count > 0) {
                $row.append($('<span class="wcp-tree-count">').text(node.count));
            }

            $li.append($row);

            if (hasChildren) {
                var $children = $('<div class="wcp-tree-children">').hide();
                renderStructureTree(node.children, $children, level + 1);
                $li.append($children);

                $row.find('.wcp-tree-toggle').on('click', function() {
                    var expanded = $children.is(':visible');
                    $children.toggle();
                    $(this).attr('aria-expanded', !expanded)
                           .find('.wcp-tree-arrow').html(expanded ? '&#9654;' : '&#9660;');
                });
            }

            $ul.append($li);
        });

        $container.append($ul);
    }

    // ── Dashboard / Structure tab switching ──────────────────────────
    var structureLoaded = false;
    var recapLoaded = false;
    var landscapeLoaded = false;

    function switchDashTab(tab) {
        $('.wcp-dash-tab').removeClass('active');
        $('.wcp-dash-tab[data-tab="' + tab + '"]').addClass('active');
        $('.wcp-dash-panel').hide();
        $('#wcp-dash-panel-' + tab).show();
        localStorage.setItem('wcp_home_tab', tab);
        if (tab === 'structure' && !structureLoaded && wcpThemeData.isLoggedIn) {
            structureLoaded = true;
            loadStructureTree();
        }
        if (tab === 'today' && wcpThemeData.isLoggedIn) {
            loadToday(todayState.date);
        }
        if (tab === 'landscape' && wcpThemeData.isLoggedIn) {
            // Re-render on every show: the treemap is sized from the container's width.
            loadLandscape();
        }
        if (tab === 'recap' && !recapLoaded && wcpThemeData.isLoggedIn) {
            recapLoaded = true;
            loadRecapList(true);
        }
    }

    // ── Item rows on touch screens ───────────────────────────────────
    // Row controls are hover-revealed on desktop; phones have no hover, so a ⋯ button
    // toggles them (CSS shows them under .wcp-actions-open at narrow widths).
    $(document).on('click', '.wcp-row-more', function(e) {
        e.preventDefault();
        var $row = $(this).closest('.wcp-item-row');
        var open = !$row.hasClass('wcp-actions-open');
        $row.toggleClass('wcp-actions-open', open);
        $(this).attr('aria-expanded', open ? 'true' : 'false');
    });

    // ── Today tab ────────────────────────────────────────────────────
    // A day's plan: brain-dump, surfaced reminders/learnings, free calendar slots (each takes
    // free text and/or looked-up items) and page/subpage cards (recent items + AI summary and
    // next step, on demand, display-only). Notes/slots/cards autosave to one record per day.
    var todayState = { date: '', data: null, saveTimer: null, lookupTimer: null };

    function todayAjax(method, path, data) {
        var opts = { url: wcpThemeData.restUrl + path, method: method,
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); } };
        if (method === 'GET') { opts.data = data || {}; }
        else { opts.contentType = 'application/json'; opts.data = JSON.stringify(data || {}); }
        return $.ajax(opts);
    }

    function loadToday(date) {
        var $box = $('#wcp-today');
        todayAjax('GET', '/today', date ? { date: date } : {}).done(function(r) {
            todayState.date = r.date;
            todayState.data = r;
            renderToday();
        }).fail(function(xhr) {
            $box.html('<p class="wcp-dash-empty" style="color:#c0392b;"></p>').find('p').text(recapError(xhr));
        });
    }

    function todaySaveSoon() {
        $('#wcp-today-status').text('Saving…');
        clearTimeout(todayState.saveTimer);
        todayState.saveTimer = setTimeout(function() {
            var p = todayState.data.plan;
            todayAjax('POST', '/today/plan', { date: todayState.date, notes: p.notes, slots: p.slots, cards: p.cards })
                .done(function() { $('#wcp-today-status').text('Saved'); })
                .fail(function(xhr) { $('#wcp-today-status').text('Not saved: ' + recapError(xhr)); });
        }, 700);
    }

    function todayItemLink(it) {
        return $('<a class="wcp-td-item">').attr('href', wcpThemeData.homeUrl + '/?p=' + it.id).text(it.title);
    }

    function todayItemList(items, empty) {
        if (!items || !items.length) return $('<p class="wcp-dash-empty">').text(empty);
        var $ul = $('<ul class="wcp-td-list">');
        items.forEach(function(it) {
            var $li = $('<li>').append(todayItemLink(it));
            if (it.type) $li.append($('<span class="wcp-td-badge">').text(it.type));
            if (it.due) $li.append($('<span class="wcp-td-due' + (it.overdue ? ' is-overdue' : '') + '">').text((it.overdue ? 'overdue ' : 'due ') + it.due));
            else if (it.when) $li.append($('<span class="wcp-td-when">').text(it.when));
            if (it.excerpt) $li.append($('<small>').text(it.excerpt));
            $ul.append($li);
        });
        return $ul;
    }

    function renderToday() {
        var d = todayState.data, plan = d.plan, $box = $('#wcp-today').empty();

        // Header: date nav + save status
        var $nav = $('<div class="wcp-td-nav">');
        $nav.append($('<button type="button" class="wcp-btn wcp-td-day" data-shift="-1" aria-label="Previous day">‹</button>'));
        $nav.append($('<input type="date" id="wcp-td-date" aria-label="Plan date">').val(d.date));
        $nav.append($('<button type="button" class="wcp-btn wcp-td-day" data-shift="1" aria-label="Next day">›</button>'));
        if (!d.is_today) $nav.append($('<button type="button" class="wcp-btn wcp-td-day" data-shift="0">Today</button>'));
        $nav.append($('<span class="wcp-td-status" id="wcp-today-status">').text(''));
        $box.append($nav);

        // Row 1: brain-dump | surfaced
        var $top = $('<div class="wcp-td-top">');
        var $dump = $('<section class="wcp-td-card">').append($('<h3>').text('Brain dump'));
        $dump.append($('<textarea id="wcp-td-notes" rows="9" placeholder="Ideas, worries, things to remember, rough plan for the day…">').val(plan.notes));
        $dump.append($('<div class="wcp-td-actions">')
            .append($('<button type="button" class="wcp-btn" id="wcp-td-surface">').text('Find related items'))
            .append(wcpThemeData.voiceEnabled ? $('<button type="button" class="wcp-btn wcp-voice-btn" data-target="#wcp-td-notes">').text('🎙 Dictate') : '')
            .append($('<span class="wcp-td-hint">').text('Matches what you wrote to your notes and learnings')));
        $dump.append($('<div id="wcp-td-surfaced">'));
        $top.append($dump);

        var $side = $('<section class="wcp-td-card">').append($('<h3>').text('Reminders & learnings'));
        $side.append($('<h4>').text('Due & overdue')).append(todayItemList(d.reminders, 'No open tasks due.'));
        $side.append($('<h4>').text('Recent learnings')).append(todayItemList(d.learnings, 'No learnings yet.'));
        $side.append($('<h4>').text('Best practices')).append(todayItemList(d.practices, 'Nothing tagged “best practice”.'));
        $top.append($side);
        $box.append($top);

        // Row 2: schedule — events and free slots interleaved
        var $sched = $('<section class="wcp-td-card">').append($('<h3>').text('Schedule · free slots ' + d.work_hours[0] + '–' + d.work_hours[1]));
        var rows = [];
        d.events.forEach(function(e) { rows.push({ t: e.all_day ? '00:00' : e.start, ev: e }); });
        d.free_slots.forEach(function(sl) { rows.push({ t: sl.start, slot: sl }); });
        rows.sort(function(a, b) { return a.t < b.t ? -1 : a.t > b.t ? 1 : 0; });
        if (!rows.length) $sched.append($('<p class="wcp-dash-empty">').text(d.is_today ? 'No free slots left in working hours today.' : 'No free slots in working hours.'));
        rows.forEach(function(r) {
            if (r.ev) {
                $sched.append($('<div class="wcp-td-event">')
                    .append($('<span class="wcp-td-time">').text(r.ev.all_day ? 'All day' : r.ev.start + '–' + r.ev.end))
                    .append($('<span>').text(r.ev.title)));
            } else {
                $sched.append(todaySlotRow(r.slot, plan.slots[r.slot.key] || { text: '', items: [] }));
            }
        });
        $box.append($sched);

        // Row 3: page cards
        var $cards = $('<div class="wcp-td-cards">');
        for (var i = 0; i < d.card_count; i++) {
            $cards.append(todayCard(i, plan.cards[i] || 0));
        }
        $box.append($('<h3 class="wcp-td-h">').text('Focus areas'), $cards);
    }

    function todaySlotRow(slot, entry) {
        var $r = $('<div class="wcp-td-slot">').attr('data-key', slot.key);
        $r.append($('<span class="wcp-td-time">').text(slot.start + '–' + slot.end).append($('<small>').text(slot.minutes + ' min')));
        var $body = $('<div class="wcp-td-slot-body">');
        $body.append($('<input type="text" class="wcp-td-slot-text" placeholder="What will you do here?" maxlength="1000">').val(entry.text));
        var $chips = $('<div class="wcp-td-chips">');
        (entry.items || []).forEach(function(it) { $chips.append(todayChip(it)); });
        $body.append($chips);
        $body.append($('<div class="wcp-td-lookup">')
            .append($('<input type="search" class="wcp-td-lookup-q" placeholder="+ Look up an item…" autocomplete="off">'))
            .append($('<ul class="wcp-td-results" hidden>')));
        return $r.append($body);
    }

    function todayChip(it) {
        return $('<span class="wcp-td-chip">').attr('data-id', it.id)
            .append(todayItemLink(it))
            .append($('<button type="button" class="wcp-td-chip-x" aria-label="Remove">×</button>'));
    }

    function todayCard(idx, termId) {
        var $c = $('<section class="wcp-td-card wcp-td-area">').attr('data-idx', idx);
        var $sel = $('<select class="wcp-td-area-select" aria-label="Choose a page">').append($('<option value="0">').text('Choose a page…'));
        todayState.data.pages.forEach(function(o) {
            $sel.append($('<option>').val(o.term_id).text('  '.repeat(o.depth) + (o.depth ? '↳ ' : '') + o.name));
        });
        $sel.val(String(termId));
        $c.append($sel).append($('<div class="wcp-td-area-body">'));
        if (termId) loadTodayArea($c, termId);
        return $c;
    }

    function loadTodayArea($card, termId) {
        var $b = $card.find('.wcp-td-area-body').empty();
        if (!termId) return;
        $b.append($('<p class="wcp-dash-empty">').text('Loading…'));
        todayAjax('GET', '/today/area', { term_id: termId }).done(function(a) {
            $b.empty();
            var $h = $('<div class="wcp-td-area-stats">').text(a.total + ' items · ' + a.this_week + ' touched this week · ' + a.open_tasks + ' open tasks');
            if (a.url) $h.append($('<a class="wcp-td-open">').attr('href', a.url).text('Open page'));
            $b.append($h, todayItemList(a.recent, 'Nothing here yet.'));
            $b.append($('<button type="button" class="wcp-btn wcp-td-summarise">').attr('data-term', termId).text('Summarise & suggest next'));
            $b.append($('<div class="wcp-td-ai">'));
        }).fail(function(xhr) { $b.html('<p class="wcp-dash-empty" style="color:#c0392b;"></p>').find('p').text(recapError(xhr)); });
    }

    // Events
    $(document).on('change', '#wcp-td-date', function() { if (this.value) loadToday(this.value); });
    $(document).on('click', '.wcp-td-day', function() {
        var shift = parseInt($(this).data('shift'), 10), base = new Date(todayState.date + 'T12:00:00');
        if (shift === 0) { loadToday(''); return; }
        base.setDate(base.getDate() + shift);
        loadToday(base.getFullYear() + '-' + ('0' + (base.getMonth() + 1)).slice(-2) + '-' + ('0' + base.getDate()).slice(-2));
    });
    $(document).on('input', '#wcp-td-notes', function() { todayState.data.plan.notes = this.value; todaySaveSoon(); });

    $(document).on('click', '#wcp-td-surface', function() {
        var $btn = $(this), text = $('#wcp-td-notes').val().trim(), $out = $('#wcp-td-surfaced');
        if (!text) { $out.html('<p class="wcp-dash-empty">Write something first.</p>'); return; }
        $btn.prop('disabled', true).text('Searching…');
        todayAjax('POST', '/today/surface', { text: text }).done(function(r) {
            $out.empty();
            if (!r.success) { $out.append($('<p class="wcp-dash-empty">').text(r.message || 'Could not match.')); return; }
            $out.append($('<h4>').text('Related to your notes')).append(todayItemList(r.items, 'Nothing close enough.'));
        }).fail(function(xhr) { $out.empty().append($('<p class="wcp-dash-empty">').text(recapError(xhr))); })
          .always(function() { $btn.prop('disabled', false).text('Find related items'); });
    });

    function todaySlot(key) {
        var slots = todayState.data.plan.slots;
        if (Array.isArray(slots)) slots = todayState.data.plan.slots = {};
        return slots[key] || (slots[key] = { text: '', items: [] });
    }

    $(document).on('input', '.wcp-td-slot-text', function() {
        todaySlot($(this).closest('.wcp-td-slot').data('key')).text = this.value;
        todaySaveSoon();
    });

    $(document).on('input', '.wcp-td-lookup-q', function() {
        var $in = $(this), $res = $in.siblings('.wcp-td-results'), q = this.value.trim();
        clearTimeout(todayState.lookupTimer);
        if (q.length < 2) { $res.attr('hidden', true).empty(); return; }
        todayState.lookupTimer = setTimeout(function() {
            todayAjax('GET', '/today/lookup', { q: q }).done(function(r) {
                $res.empty();
                (r.items || []).forEach(function(it) {
                    $res.append($('<li>').append($('<button type="button" class="wcp-td-pick">').attr('data-id', it.id).text(it.title)));
                });
                if (!(r.items || []).length) $res.append($('<li class="wcp-td-none">').text('No matches'));
                $res.attr('hidden', false);
            });
        }, 250);
    });

    $(document).on('click', '.wcp-td-pick', function() {
        var $row = $(this).closest('.wcp-td-slot'), it = { id: $(this).data('id'), title: $(this).text() };
        var slot = todaySlot($row.data('key'));
        if (!slot.items.some(function(x) { return x.id === it.id; })) {
            slot.items.push(it);
            $row.find('.wcp-td-chips').append(todayChip(it));
            todaySaveSoon();
        }
        $row.find('.wcp-td-lookup-q').val('');
        $row.find('.wcp-td-results').attr('hidden', true).empty();
    });

    $(document).on('click', '.wcp-td-chip-x', function() {
        var $chip = $(this).closest('.wcp-td-chip'), id = $chip.data('id'), slot = todaySlot($chip.closest('.wcp-td-slot').data('key'));
        slot.items = slot.items.filter(function(x) { return x.id !== id; });
        $chip.remove();
        todaySaveSoon();
    });

    $(document).on('change', '.wcp-td-area-select', function() {
        var $card = $(this).closest('.wcp-td-area'), tid = parseInt(this.value, 10) || 0, cards = todayState.data.plan.cards;
        while (cards.length < todayState.data.card_count) cards.push(0);
        cards[$card.data('idx')] = tid;
        loadTodayArea($card, tid);
        todaySaveSoon();
    });

    $(document).on('click', '.wcp-td-summarise', function() {
        var $btn = $(this), $ai = $btn.siblings('.wcp-td-ai');
        $btn.prop('disabled', true).text('Thinking…');
        todayAjax('POST', '/today/area-summary', { term_id: $btn.data('term') }).done(function(r) {
            $ai.empty();
            if (r.summary) $ai.append($('<p class="wcp-td-summary">').text(r.summary));
            if (r.next && r.next.length) {
                $ai.append($('<h4>').text('Suggested next'));
                var $ol = $('<ol class="wcp-td-next">');
                r.next.forEach(function(n) { $ol.append($('<li>').append($('<b>').text(n.title)).append($('<small>').text(n.why))); });
                $ai.append($ol, $('<p class="wcp-td-hint">').text('Suggestions only — nothing has been changed.'));
            }
            if (r.message) $ai.append($('<p class="wcp-dash-empty">').text(r.message));
        }).fail(function(xhr) { $ai.empty().append($('<p class="wcp-dash-empty" style="color:#c0392b;">').text(recapError(xhr))); })
          .always(function() { $btn.prop('disabled', false).text('Summarise & suggest next'); });
    });

    // Close lookup popovers when clicking elsewhere
    $(document).on('click', function(e) {
        if (!$(e.target).closest('.wcp-td-lookup').length) $('.wcp-td-results').attr('hidden', true);
    });

    // ── Landscape tab ────────────────────────────────────────────────
    // Treemap of the context taxonomy: tile area = content (square-root compressed so
    // small areas stay visible), tile colour = items modified in the last 7 days.
    var landscapeData = null, landscapeOptions = [], landscapeScope = 0;

    function loadLandscape(force) {
        var $box = $('#wcp-landscape');
        if (landscapeData && !force) { renderLandscape(); return; }
        // jQuery appends `data` with ? or & as needed (plain-permalink REST URLs already contain a ?).
        $.ajax({
            url: wcpThemeData.restUrl + '/landscape',
            method: 'GET',
            data: landscapeScope ? { term_id: landscapeScope } : {},
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); }
        }).done(function(r) {
            landscapeData = r;
            if (!landscapeScope) landscapeOptions = r.options || [];
            renderLandscape();
        }).fail(function(xhr) {
            $box.html('<p class="wcp-dash-empty" style="color:#c0392b;"></p>').find('p').text(recapError(xhr));
        });
    }

    // Squarified treemap (Bruls et al.): lays `nodes` (each with .w weight) into rect r.
    function wcpTreemap(nodes, r) {
        var out = [], total = nodes.reduce(function(a, n) { return a + n.w; }, 0);
        if (!total || r.w <= 0 || r.h <= 0) return out;
        var scale = (r.w * r.h) / total;
        var items = nodes.slice().sort(function(a, b) { return b.w - a.w; }).map(function(n) { return { n: n, a: n.w * scale }; });
        var x = r.x, y = r.y, w = r.w, h = r.h;

        function worst(row, side) {
            var s = row.reduce(function(a, i) { return a + i.a; }, 0), mx = 0, mn = Infinity;
            row.forEach(function(i) { mx = Math.max(mx, i.a); mn = Math.min(mn, i.a); });
            return Math.max(side * side * mx / (s * s), (s * s) / (side * side * mn));
        }
        function place(row) {
            var s = row.reduce(function(a, i) { return a + i.a; }, 0), horiz = w >= h, side = horiz ? h : w, len = s / side, off = 0;
            row.forEach(function(i) {
                var t = i.a / len;
                out.push({ n: i.n, x: horiz ? x : x + off, y: horiz ? y + off : y, w: horiz ? len : t, h: horiz ? t : len });
                off += t;
            });
            if (horiz) { x += len; w -= len; } else { y += len; h -= len; }
        }
        var row = [];
        items.forEach(function(it) {
            var side = Math.min(w, h);
            if (row.length && worst(row.concat([it]), side) > worst(row, side)) { place(row); row = []; }
            row.push(it);
        });
        if (row.length) place(row);
        return out;
    }

    function wcpLandscapeHeat(recent, max) {
        if (!recent || !max) return 'var(--wcp-surface-muted, #f3efe8)';
        var pct = 18 + Math.round(62 * Math.sqrt(recent / max));
        return 'color-mix(in oklch, var(--wcp-accent, #c2562e) ' + pct + '%, var(--wcp-surface-muted, #f3efe8))';
    }

    function wcpNodeUrl(n) {
        return n.ref_type === 'page' && n.ref_id ? wcpThemeData.homeUrl + '/?page_id=' + n.ref_id : '';
    }

    function renderLandscape() {
        var d = landscapeData, $box = $('#wcp-landscape');
        var width = Math.max(320, Math.floor($box.width()) || 900);
        var height = width < 640 ? 420 : 560;
        var maxRecent = 0;
        (function walk(list) { list.forEach(function(n) { maxRecent = Math.max(maxRecent, n.recent); walk(n.children); }); })(d.tree);

        var $map = $('<div class="wcp-ls-map" role="img" aria-label="Treemap of pages and headings">').css({ height: height + 'px' });
        var HEAD = 18;

        function draw(nodes, rect, depth, $parent) {
            var live = nodes.filter(function(n) { return n.words > 0; }).map(function(n) { n.w = Math.sqrt(n.words); return n; });
            wcpTreemap(live, rect).forEach(function(t) {
                var n = t.n, url = wcpNodeUrl(n);
                var $t = $(url ? '<a class="wcp-ls-tile">' : '<div class="wcp-ls-tile">').css({
                    left: t.x + 'px', top: t.y + 'px', width: Math.max(0, t.w - 2) + 'px', height: Math.max(0, t.h - 2) + 'px',
                    background: wcpLandscapeHeat(n.recent, maxRecent)
                }).attr('title', n.name + ' — ' + n.items + ' items, ' + n.words.toLocaleString() + ' words, ' + n.recent + ' touched in the last 7 days');
                if (url) $t.attr('href', url);
                var roomy = t.w > 70 && t.h > 30;
                if (roomy) {
                    $('<span class="wcp-ls-label">').append($('<b>').text(n.name))
                        .append($('<i>').text(n.items + ' items' + (n.recent ? ' · ' + n.recent + ' this week' : ''))).appendTo($t);
                }
                $parent.append($t);
                var kids = n.children.filter(function(c) { return c.words > 0; });
                if (kids.length && depth < 2 && t.w > 90 && t.h > 70) {
                    var inner = { x: 3, y: roomy ? HEAD + 14 : 3, w: t.w - 8, h: t.h - (roomy ? HEAD + 14 : 3) - 5 };
                    var $inner = $('<div class="wcp-ls-inner">').appendTo($t);
                    draw(kids, inner, depth + 1, $inner);
                }
            });
        }
        draw(d.tree, { x: 0, y: 0, w: width, h: height }, 0, $map);

        var $legend = $('<div class="wcp-ls-legend">')
            .append($('<span>').text('Tile size = content (square-root scale)'))
            .append($('<span class="wcp-ls-ramp">').append($('<i>').text('quiet')).append($('<u>')).append($('<i>').text('most active this week')))
            .append(d.unfiled === null ? '' : $('<span>').text(d.unfiled + ' items not filed under any page'));

        var $sel = $('<select id="wcp-ls-scope" class="wcp-ls-scope" aria-label="Filter by page">')
            .append($('<option value="0">').text('All pages'));
        landscapeOptions.forEach(function(o) {
            $sel.append($('<option>').val(o.term_id).text('\u00a0\u00a0\u00a0'.repeat(o.depth) + (o.depth ? '\u21b3 ' : '') + o.name));
        });
        $sel.val(String(landscapeScope));
        var $filter = $('<div class="wcp-ls-filter">').append($('<label for="wcp-ls-scope">').text('Page')).append($sel);
        if (!d.tree.length) $map.append($('<p class="wcp-dash-empty">').text('No content under this page yet.'));

        function topList(key, title, sub) {
            var $c = $('<section class="wcp-ls-top">').append($('<h3>').text(title)).append($('<p class="wcp-ls-sub">').text(sub));
            var list = d.top[key] || [];
            if (!list.length) return $c.append($('<p class="wcp-dash-empty">').text('Nothing in this period.'));
            var $ol = $('<ol>');
            list.forEach(function(a) {
                var $li = $('<li>');
                var $name = a.ref_type === 'page' && a.ref_id ? $('<a>').attr('href', wcpThemeData.homeUrl + '/?page_id=' + a.ref_id) : $('<span>');
                $li.append($name.text(a.name));
                if (a.parent) $li.append($('<em>').text(' in ' + a.parent));
                $li.append($('<span class="wcp-ls-n">').text(a.touched + (a.touched === 1 ? ' item' : ' items')));
                $li.append($('<small>').text(a.titles.join(' · ')));
                $ol.append($li);
            });
            return $c.append($ol);
        }
        var $tops = $('<div class="wcp-ls-tops">')
            .append(topList('week', 'Last week', 'Past 7 days'))
            .append(topList('month', 'Last month', 'Excluding last week'))
            .append(topList('quarter', 'Last quarter', 'Excluding last month'));

        $box.empty().append($filter, $tops, $legend, $map);
    }

    $(document).on('change', '#wcp-ls-scope', function() {
        landscapeScope = parseInt($(this).val(), 10) || 0;
        loadLandscape(true);
    });

    var landscapeResize;
    $(window).on('resize', function() {
        if (!landscapeData || !$('#wcp-dash-panel-landscape').is(':visible')) return;
        clearTimeout(landscapeResize);
        landscapeResize = setTimeout(renderLandscape, 150);
    });

    // ── Recap tab ────────────────────────────────────────────────────
    // Recaps render inside a sandboxed iframe (scripts only, no same-origin) so the
    // snapshot's own styles/JS can't touch the theme. The iframe reports its height
    // via postMessage — the only channel a sandboxed frame has.
    function recapAjax(method, path, data) {
        return $.ajax({
            url: wcpThemeData.restUrl + path,
            method: method,
            contentType: 'application/json',
            data: data ? JSON.stringify(data) : undefined,
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); }
        });
    }

    function recapError(xhr) {
        return (xhr && xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'Connection error';
    }

    function showRecap(id) {
        var $viewer = $('#wcp-recap-viewer');
        $viewer.html('<p class="wcp-dash-empty">Loading&hellip;</p>');
        recapAjax('GET', '/recaps/' + id).done(function(r) {
            var iframe = document.createElement('iframe');
            iframe.className = 'wcp-recap-frame';
            iframe.setAttribute('sandbox', 'allow-scripts allow-top-navigation-by-user-activation');
            iframe.srcdoc = r.html;
            $viewer.empty().append(iframe);
            $('#wcp-recap-list li').removeClass('active').filter('[data-id="' + id + '"]').addClass('active');
        }).fail(function(xhr) {
            $viewer.html('<p class="wcp-dash-empty" style="color:#c0392b;"></p>').find('p').text(recapError(xhr));
        });
    }

    window.addEventListener('message', function(e) {
        var frame = $('.wcp-recap-frame')[0];
        if (!frame || e.source !== frame.contentWindow) return;
        var h = e.data && parseInt(e.data.wcpRecapHeight, 10);
        if (h > 0) frame.style.height = h + 'px';
    });

    function loadRecapList(openLatest) {
        var $list = $('#wcp-recap-list');
        recapAjax('GET', '/recaps').done(function(r) {
            var recaps = r.recaps || [];
            if (!recaps.length) {
                $list.html('<li class="wcp-dash-empty">No recaps yet — generate one above.</li>');
                if (openLatest) $('#wcp-recap-viewer').empty();
                return;
            }
            $list.empty();
            recaps.forEach(function(rc) {
                var t = rc.totals;
                var meta = t ? t.pages + ' pages · ' + t.items + ' items · ' + t.words.toLocaleString() + ' words' : '';
                var $li = $('<li>').attr('data-id', rc.id);
                $('<button type="button" class="wcp-recap-open">').attr('data-id', rc.id)
                    .append($('<strong>').text(rc.date))
                    .append($('<span>').text(meta + (rc.ai_used ? '' : ' · stats only'))).appendTo($li);
                $('<button type="button" class="wcp-edit-link wcp-recap-delete">').attr('data-id', rc.id).text('delete').appendTo($li);
                $list.append($li);
            });
            if (openLatest) showRecap(recaps[0].id);
        }).fail(function(xhr) {
            $list.html('<li class="wcp-dash-empty" style="color:#c0392b;"></li>').find('li').text(recapError(xhr));
        });
    }

    $(document).on('click', '#wcp-recap-generate', function() {
        var $btn = $(this), $status = $('#wcp-recap-status');
        $btn.prop('disabled', true).text('Generating…');
        $status.text('This can take up to a minute.').css('color', '');
        recapAjax('POST', '/recaps', {}).done(function(r) {
            $status.text(r.ai_error ? 'Saved with statistics only: ' + r.ai_error : '').css('color', r.ai_error ? '#a15f10' : '');
            loadRecapList(false);
            showRecap(r.id);
        }).fail(function(xhr) {
            $status.text(recapError(xhr)).css('color', '#c0392b');
        }).always(function() {
            $btn.prop('disabled', false).text('Generate new recap');
        });
    });

    $(document).on('click', '.wcp-recap-open', function() { showRecap($(this).data('id')); });

    $(document).on('click', '.wcp-recap-delete', function() {
        var id = $(this).data('id');
        if (!window.confirm('Delete this recap?')) return;
        recapAjax('DELETE', '/recaps/' + id).done(function() {
            if ($('#wcp-recap-list li.active').attr('data-id') == id) $('#wcp-recap-viewer').empty();
            loadRecapList(false);
        });
    });

    if ($('.wcp-dash-tab').length) {
        // Restore last-used tab
        var savedTab = localStorage.getItem('wcp_home_tab') || 'dashboard';
        switchDashTab(savedTab);

        $(document).on('click', '.wcp-dash-tab', function() {
            switchDashTab($(this).data('tab'));
        });
    } else if ($('#wcp-structure-tree').length && wcpThemeData.isLoggedIn) {
        // On non-homepage pages that embed the structure tree, load immediately
        if ($('#wcp-structure-tree').is(':visible')) {
            loadStructureTree();
            structureLoaded = true;
        }
    }

    // ==========================================================================
    // Dashboard — activity summary
    // ==========================================================================

    $(document).on('click', '#wcp-dash-summarise-btn', function() {
        var $btn  = $(this);
        var $area = $('#wcp-dash-activity-summary');
        var force = $btn.text().trim().indexOf('Refresh') !== -1;

        $btn.prop('disabled', true).text('Generating…');
        $area.html('<p class="wcp-dash-empty">Thinking…</p>');

        $.ajax({
            url: wcpThemeData.restUrl + '/dashboard/activity-summary',
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({ force: force }),
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(response) {
                $btn.prop('disabled', false).text('Refresh summary');
                if (response.success) {
                    var age = 'just now';
                    $area.html(
                        '<p class="wcp-dash-summary-text">' + response.summary.replace(/\n/g, '<br>') + '</p>'
                        + '<p class="wcp-dash-summary-meta">' + response.post_count + ' items created in the last 7 days</p>'
                    );
                    $('#wcp-dash-activity-card .wcp-dash-summary-age').text(age);
                } else {
                    $area.html('<p class="wcp-dash-empty" style="color:#c0392b;">' + (response.message || 'Failed to generate summary.') + '</p>');
                }
            },
            error: function() {
                $btn.prop('disabled', false).text('Refresh summary');
                $area.html('<p class="wcp-dash-empty" style="color:#c0392b;">Connection error — please try again.</p>');
            }
        });
    });

    // Calendar .ics upload
    $(document).on('change', '#wcp-cal-file-input', function() {
        var file = this.files[0];
        if (!file) return;
        var $status = $('#wcp-cal-upload-status');
        $status.text('Uploading…');
        var reader = new FileReader();
        reader.onload = function(e) {
            $.ajax({
                url: wcpThemeData.restUrl + '/calendar/import',
                method: 'POST',
                contentType: 'application/json',
                data: JSON.stringify({ ics_content: e.target.result }),
                beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
                success: function(response) {
                    if (response.success) {
                        $status.text('Imported ' + response.events_imported + ' events.');
                        setTimeout(function() { location.reload(); }, 800);
                    } else {
                        $status.text('Import failed.');
                    }
                },
                error: function() { $status.text('Upload error — please try again.'); }
            });
        };
        reader.readAsText(file);
    });

    // ==========================================================================
    // Quick-add item forms (page-level and per-heading)
    // ==========================================================================

    // Toggle quick-add form visibility
    $(document).on('click', '.wcp-btn-quick-add-item', function() {
        var $wrap = $(this).closest('.wcp-quick-add-wrap');
        var $form = $wrap.find('.wcp-quick-item-form');
        $form.slideToggle(150, function() {
            if ($form.is(':visible')) {
                $form.find('.wcp-quick-title').focus();
                // Lazy-load the context tree (once per form)
                var $ctx = $form.find('.wcp-form-contexts');
                if ($ctx.find('ul').length === 0) {
                    loadContextTree($ctx, $form.data('context-id'));
                }
            }
        });
    });

    // Rapid entry: after adding an item the page reloads to render the new row.
    // Reopen the same quick-add form, keep the chosen type, and put the cursor
    // in the title so another item of the same type can be added straight away.
    (function resumeQuickAdd() {
        var raw;
        try { raw = sessionStorage.getItem('wcpQuickAddResume'); } catch (e) { return; }
        if (!raw) { return; }
        try { sessionStorage.removeItem('wcpQuickAddResume'); } catch (e) {}
        var state;
        try { state = JSON.parse(raw); } catch (e) { return; }
        if (!state || !state.contextId) { return; }

        var $form = $('.wcp-quick-item-form[data-context-id="' + state.contextId + '"]').first();
        if (!$form.length) { return; }
        $form.show();
        if (state.itemType) { $form.find('select[name="item_type"]').val(state.itemType); }
        var $title = $form.find('.wcp-quick-title');
        if ($title.length && $title[0].scrollIntoView) { $title[0].scrollIntoView({ block: 'center' }); }
        $title.focus();
    })();

    // Toggle the page-association tree inside a quick-add form
    $(document).on('click', '.wcp-toggle-form-contexts', function() {
        $(this).next('.wcp-form-contexts').slideToggle(150);
    });

    // Cancel quick-add
    $(document).on('click', '.wcp-btn-cancel-quick', function() {
        var $form = $(this).closest('.wcp-quick-item-form');
        $form.slideUp(150)[0].reset();
        $form.find('.wcp-quick-status').text('');
    });

    // Submit quick-add item form
    $(document).on('submit', '.wcp-quick-item-form', function(e) {
        e.preventDefault();
        var $form = $(this);
        var $btn = $form.find('button[type="submit"]');
        var $status = $form.find('.wcp-quick-status');
        var contextId = $form.data('context-id');
        var title = $form.find('input[name="title"]').val().trim();

        if (!title) return;

        var tagsRaw = $form.find('input[name="tags"]').val().trim();
        var tags = tagsRaw ? tagsRaw.split(',').map(function(t) { return t.trim(); }).filter(Boolean) : [];

        // Collect checked contexts from the page-association tree; fall back to primary context
        var checkedContexts = $form.find('.wcp-form-contexts input[type="checkbox"]:checked').map(function() {
            return parseInt($(this).val(), 10);
        }).get();
        var contexts = checkedContexts.length > 0 ? checkedContexts : [parseInt(contextId, 10)];

        var data = {
            title: title,
            contexts: contexts,
            item_type: $form.find('select[name="item_type"]').val(),
            priority: $form.find('select[name="priority"]').val()
        };
        if (tags.length) data.tags = tags;
        if ($form.find('input[name="pinned"]').is(':checked')) data.pinned = 'yes';

        $btn.prop('disabled', true).text('Adding...');
        $status.removeClass('error').text('');

        $.ajax({
            url: wcpThemeData.restUrl + '/items/create',
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify(data),
            beforeSend: function(xhr) {
                xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce);
            },
            success: function(response) {
                if (response.success) {
                    // Rapid entry: remember this form + chosen type so that after
                    // the reload we reopen it, ready for the next item.
                    try {
                        sessionStorage.setItem('wcpQuickAddResume', JSON.stringify({
                            contextId: String($form.data('context-id')),
                            itemType: $form.find('select[name="item_type"]').val() || ''
                        }));
                    } catch (e) {}
                    location.reload();
                } else {
                    $status.addClass('error').text(response.message || 'Error');
                    $btn.prop('disabled', false).text('Add');
                }
            },
            error: function(xhr) {
                var msg = 'Error';
                if (xhr.responseJSON && xhr.responseJSON.message) msg = xhr.responseJSON.message;
                else if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.status) msg += ' ' + xhr.responseJSON.data.status;
                console.error('Quick-add error:', xhr.status, xhr.responseText);
                $status.addClass('error').text(msg);
                $btn.prop('disabled', false).text('Add');
            }
        });
    });

    // Item filtering — All items / All tasks / Open tasks, combined (AND) with
    // an optional tag filter from the [tags] panel. Both dimensions route
    // through this one pass so a type filter and a tag filter narrow the page
    // together rather than one silently overriding the other.
    function applyPageFilters() {
        var typeFilter = $('.wcp-filter-btn.active').data('filter');
        var tagFilter  = $('.wcp-page-tag-filter.active').data('tag'); // undefined = no tag selected

        $('.wcp-item-row').each(function() {
            var $row = $(this);
            var type   = $row.data('item-type');
            var status = $row.data('task-status');

            var typeShow;
            if (typeFilter === 'tasks') {
                typeShow = type === 'task';
            } else if (typeFilter === 'open') {
                typeShow = type === 'task' && status !== 'done';
            } else if (typeFilter === 'note') {
                typeShow = type === 'note';
            } else if (typeFilter === 'spec') {
                typeShow = type === 'spec';
            } else if (typeFilter === 'reference') {
                typeShow = type === 'reference';
            } else {
                typeShow = true;
            }

            var tagShow = true;
            if (tagFilter) {
                // Exact match against the row's tag list, not substring —
                // "SEO" must not match "SEO/GEO".
                var rowTags = ($row.data('tags') || '').toString().split(',');
                tagShow = rowTags.indexOf(tagFilter) !== -1;
            }

            $row.toggle(typeShow && tagShow);
        });

        // A heading with nothing left visible under the current filter
        // combination hides too, rather than sitting empty.
        $('.wcp-heading-group').each(function() {
            var $group = $(this);
            var anyVisible = $group.find('.wcp-item-row').filter(function() {
                return $(this).is(':visible');
            }).length > 0;
            $group.toggle(anyVisible);
        });
    }

    $(document).on('click', '.wcp-filter-btn', function() {
        var $btn = $(this);
        $btn.siblings('.wcp-filter-btn').removeClass('active');
        $btn.addClass('active');
        applyPageFilters();
    });

    // [tags] panel — toggle the pill list, same idiom as #wcp-page-ai-btn.
    $(document).on('click', '#wcp-toggle-tags', function() {
        $('#wcp-page-tags-panel').slideToggle(150);
    });

    // Clicking a tag pill filters the page to it; clicking the already-active
    // one deselects (standard toggle-filter expectation), showing all tags
    // for the current type filter again.
    $(document).on('click', '.wcp-page-tag-filter', function() {
        var $pill = $(this);
        var wasActive = $pill.hasClass('active');
        $('.wcp-page-tag-filter').removeClass('active');
        if (!wasActive) {
            $pill.addClass('active');
        }
        applyPageFilters();
    });

    // Done tasks are hidden from the frontend UI — once a task is marked done,
    // drop its row immediately (it won't return on reload; it's filtered server-
    // side and remains accessible in WP Admin).
    function wcpRemoveDoneRow($row) {
        $row.stop(true, true).fadeOut(250, function() { $(this).remove(); });
    }

    // Deep-link from the dashboard: when the URL carries #wcp-item-<id>, scroll
    // to that item and flash it so the user can find and interact with it.
    function wcpFocusHashItem() {
        var m = (window.location.hash || '').match(/^#wcp-item-(\d+)$/);
        if (!m) { return; }
        var $row = $('#wcp-item-' + m[1]);
        if (!$row.length) { return; }
        $row.show(); // override any active filter so the target is visible
        $('html, body').animate({ scrollTop: $row.offset().top - 80 }, 350);
        $row.addClass('wcp-item-highlight');
        setTimeout(function() { $row.removeClass('wcp-item-highlight'); }, 2500);
    }
    wcpFocusHashItem();

    // Toggle description visibility
    $(document).on('click', '.wcp-toggle-descriptions', function() {
        var $btn = $(this);
        var showing = $btn.hasClass('active');
        $btn.toggleClass('active', !showing);
        $('.wcp-items-section').toggleClass('wcp-show-descriptions', !showing);
    });

    // Per-heading description toggle — same mechanism as the page-level one
    // above, scoped to just this heading's items via .wcp-show-descriptions
    // on .wcp-heading-group instead of .wcp-items-section.
    $(document).on('click', '.wcp-heading-toggle-descriptions', function() {
        var $btn = $(this);
        var showing = $btn.hasClass('active');
        $btn.toggleClass('active', !showing);
        $btn.closest('.wcp-heading-group').toggleClass('wcp-show-descriptions', !showing);
    });

    // Per-item description toggle — overrides the section-level toggle
    // in both directions (wcp-desc-open / wcp-desc-closed classes).
    $(document).on('click', '.wcp-desc-toggle', function() {
        var $row = $(this).closest('.wcp-item-row');
        var visible = $row.children('.wcp-item-description').is(':visible');
        $row.toggleClass('wcp-desc-open', !visible).toggleClass('wcp-desc-closed', visible);
    });

    // Subitems toggle — the subitems list is a sibling of the row (rendered
    // right after it by wcp_theme_render_item_tree()), not nested inside it.
    $(document).on('click', '.wcp-subitems-toggle', function() {
        var $btn  = $(this);
        var $row  = $btn.closest('.wcp-item-row');
        var $list = $row.next('.wcp-subitems-list');
        if (!$list.length) { return; }
        $list.slideToggle(150);
        $btn.toggleClass('active');
    });

    // Actions toggle — hide non-essential row controls
    var actionsHidden = localStorage.getItem('wcp_actions_hidden') === '1';
    if (actionsHidden) {
        $('.wcp-items-section').addClass('wcp-hide-actions');
        $('.wcp-toggle-actions').addClass('active');
    }
    $(document).on('click', '.wcp-toggle-actions', function() {
        actionsHidden = !actionsHidden;
        $(this).toggleClass('active', actionsHidden);
        $('.wcp-items-section').toggleClass('wcp-hide-actions', actionsHidden);
        localStorage.setItem('wcp_actions_hidden', actionsHidden ? '1' : '0');
    });

    // Heading collapse toggle
    var COLLAPSE_KEY = 'wcp_collapsed_headings_' + (window.wcpThemeData && wcpThemeData.pageId ? wcpThemeData.pageId : '0');

    function getCollapsedSet() {
        try { return new Set(JSON.parse(localStorage.getItem(COLLAPSE_KEY) || '[]')); }
        catch(e) { return new Set(); }
    }

    function saveCollapsedSet(set) {
        try { localStorage.setItem(COLLAPSE_KEY, JSON.stringify(Array.from(set))); }
        catch(e) {}
    }

    // Restore collapsed state on load
    getCollapsedSet().forEach(function(hid) {
        var $group = $('.wcp-heading-group[data-heading-id="' + hid + '"]');
        if ($group.length) {
            $group.addClass('wcp-heading-collapsed');
            $group.find('.wcp-heading-collapse-toggle').attr('aria-expanded', 'false');
        }
    });

    $(document).on('click', '.wcp-heading-collapse-toggle', function(e) {
        e.stopPropagation();
        var $btn   = $(this);
        var hid    = $btn.data('heading-id');
        var $group = $btn.closest('.wcp-heading-group');
        var collapsed = $group.hasClass('wcp-heading-collapsed');
        var set    = getCollapsedSet();

        if (collapsed) {
            $group.removeClass('wcp-heading-collapsed');
            $btn.attr('aria-expanded', 'true');
            set.delete(String(hid));
        } else {
            $group.addClass('wcp-heading-collapsed');
            $btn.attr('aria-expanded', 'false');
            set.add(String(hid));
        }
        saveCollapsedSet(set);
    });

    // Inline heading title edit — click title text to edit
    $(document).on('click', '.wcp-heading-title-text', function() {
        var $span  = $(this);
        var $input = $span.siblings('.wcp-heading-title-input');
        $span.hide();
        $input.show().focus().select();
    });

    function saveHeadingTitle($input) {
        var headingId = $input.data('heading-id');
        var title     = $input.val().trim();
        var $span     = $input.siblings('.wcp-heading-title-text');
        if (!title) { $input.hide(); $span.show(); return; }
        $span.text(title).show();
        $input.hide();
        $.ajax({
            url: wcpThemeData.restUrl + '/headings/' + headingId + '/update',
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({ title: title }),
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); }
        });
    }

    $(document).on('blur', '.wcp-heading-title-input', function() { saveHeadingTitle($(this)); });
    $(document).on('keydown', '.wcp-heading-title-input', function(e) {
        if (e.key === 'Enter') { e.preventDefault(); saveHeadingTitle($(this)); }
        if (e.key === 'Escape') { $(this).hide().siblings('.wcp-heading-title-text').show(); }
    });

    // Render a raw Markdown string into an element (item descriptions may be
    // AI-generated Markdown — bullet lists, bold, etc. — and should render as
    // such rather than as an unbroken line of plain text). Falls back to
    // plain text if marked.js isn't loaded for some reason.
    function wcpRenderMarkdown($el, raw) {
        if (typeof window.wcpSafeMarkdown === 'function') {
            $el.html(window.wcpSafeMarkdown(raw || ''));
        } else {
            $el.text(raw || '');
        }
    }

    // Render every item description on the page as Markdown on load — the
    // server renders the raw text initially (data-raw), this upgrades it.
    // Same for the single-item page's main content area.
    $('.wcp-item-description[data-raw], .wcp-item-content[data-raw]').each(function() {
        var $el = $(this);
        wcpRenderMarkdown($el, $el.data('raw'));
    });

    // Inline item description edit — click description to edit
    $(document).on('click', '.wcp-item-description', function() {
        // Highlighting text ends in a click; that must not open the editor.
        var sel = window.getSelection();
        if (sel && !sel.isCollapsed && $.trim(sel.toString()) !== '') { return; }
        var $span  = $(this);
        var itemId = $span.data('item-id');
        var text   = String($span.data('raw') || '');
        var $ta    = $('<textarea class="wcp-item-description-edit wcp-form-control">')
                        .val(text).attr('rows', 3);
        $span.hide().after($ta);
        $ta.focus();

        function saveDesc() {
            var newVal = $ta.val().trim();
            $span.attr('data-raw', newVal).data('raw', newVal);
            $span.toggleClass('wcp-item-description-empty', !newVal);
            wcpRenderMarkdown($span, newVal);
            $span.show();
            $ta.remove();
            if (newVal !== text) {
                updateItem(itemId, { content: newVal });
                text = newVal;
            }
        }

        $ta.on('blur', saveDesc);
        $ta.on('keydown', function(e) {
            if (e.key === 'Escape') { $ta.val(text); saveDesc(); }
        });
    });

    var PRIORITY_ORDER = { 'critical': 0, 'high': 1, 'medium': 2, 'low': 3, '': 4 };

    function sortListByPriority($list) {
        var $rows = $list.children('.wcp-item-row').get();
        $rows.sort(function(a, b) {
            var pa = PRIORITY_ORDER[$(a).data('priority') || ''] ?? 4;
            var pb = PRIORITY_ORDER[$(b).data('priority') || ''] ?? 4;
            return pa - pb;
        });
        $.each($rows, function(i, row) { $list.append(row); });
    }

    $(document).on('click', '.wcp-sort-priority', function() {
        var $btn   = $(this);
        var active = $btn.hasClass('active');
        var scope  = $btn.data('scope');
        $btn.toggleClass('active', !active);
        if (!active) {
            if (scope === 'listing') {
                var listingId = $btn.data('listing-id');
                $('[data-listing-id="' + listingId + '"].wcp-dynamic-listing .wcp-items-list').each(function() {
                    sortListByPriority($(this));
                });
            } else {
                $('.wcp-items-section .wcp-items-list, .wcp-dynamic-listing .wcp-items-list').each(function() {
                    sortListByPriority($(this));
                });
            }
        } else {
            location.reload();
        }
    });

    // Sort items by due date within each items-list container
    function sortListByDueDate($list) {
        var $rows = $list.children('.wcp-item-row').get();
        $rows.sort(function(a, b) {
            var da = $(a).data('due-date') || '';
            var db = $(b).data('due-date') || '';
            // Items with a due date go first; among those, earliest first
            if (da && db) return da < db ? -1 : da > db ? 1 : 0;
            if (da) return -1;
            if (db) return 1;
            return 0;
        });
        $.each($rows, function(i, row) { $list.append(row); });
    }

    $(document).on('click', '.wcp-sort-due-date', function() {
        var $btn    = $(this);
        var active  = $btn.hasClass('active');
        var scope   = $btn.data('scope'); // 'listing' or undefined (page-wide)
        $btn.toggleClass('active', !active);
        if (!active) {
            if (scope === 'listing') {
                // Sort only within this dynamic listing
                var listingId = $btn.data('listing-id');
                $('[data-listing-id="' + listingId + '"].wcp-dynamic-listing .wcp-items-list').each(function() {
                    sortListByDueDate($(this));
                });
            } else {
                $('.wcp-items-section .wcp-items-list, .wcp-dynamic-listing .wcp-items-list').each(function() {
                    sortListByDueDate($(this));
                });
            }
        } else {
            location.reload();
        }
    });

    function sortListByCreated($list) {
        var $rows = $list.children('.wcp-item-row').get();
        $rows.sort(function(a, b) {
            var ca = parseInt($(a).data('created'), 10) || 0;
            var cb = parseInt($(b).data('created'), 10) || 0;
            if (ca !== cb) return cb - ca; // newest first
            // tiebreak by post ID — auto-incremented so reflects insertion order
            var ia = parseInt($(a).data('item-id'), 10) || 0;
            var ib = parseInt($(b).data('item-id'), 10) || 0;
            return ib - ia; // highest ID first
        });
        $.each($rows, function(i, row) { $list.append(row); });
    }

    $(document).on('click', '.wcp-sort-created', function() {
        var $btn   = $(this);
        var active = $btn.hasClass('active');
        var scope  = $btn.data('scope');
        $btn.toggleClass('active', !active);
        if (!active) {
            if (scope === 'listing') {
                var listingId = $btn.data('listing-id');
                $('[data-listing-id="' + listingId + '"].wcp-dynamic-listing .wcp-items-list').each(function() {
                    sortListByCreated($(this));
                });
            } else {
                $('.wcp-items-section .wcp-items-list, .wcp-dynamic-listing .wcp-items-list').each(function() {
                    sortListByCreated($(this));
                });
            }
        } else {
            location.reload();
        }
    });

    // Toggle semantic search panel
    $('#wcp-toggle-search').on('click', function() {
        var $panel = $('#wcp-search-panel');
        var $button = $(this);

        if ($panel.is(':visible')) {
            $panel.slideUp(300);
            $button.removeClass('active');
        } else {
            $panel.slideDown(300);
            $button.addClass('active');
            $('#wcp-semantic-search-input').focus();
        }
    });

    // Semantic search functionality
    function performSemanticSearch() {
        var query = $('#wcp-semantic-search-input').val().trim();
        var $resultsContainer = $('#wcp-search-results');
        var $searchBtn = $('#wcp-semantic-search-btn');

        if (!query) {
            $resultsContainer.html('<p class="wcp-search-empty">Please enter a search query.</p>');
            return;
        }

        $searchBtn.prop('disabled', true).text('Searching...');
        $resultsContainer.html('<p class="wcp-search-loading">Searching your notes...</p>');

        $.ajax({
            url: wcpThemeData.restUrl + '/search/semantic',
            method: 'POST',
            data: {
                query: query,
                limit: 10
            },
            beforeSend: function(xhr) {
                xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce);
            },
            success: function(response) {
                if (response.success && response.results && response.results.length > 0) {
                    renderSearchResults(response.results, query);
                } else if (response.success && response.results.length === 0) {
                    $resultsContainer.html(
                        '<div class="wcp-search-empty">' +
                        '<p>No results found for "' + escapeHtml(query) + '"</p>' +
                        '<p class="wcp-search-hint">Try different keywords or phrases.</p>' +
                        '</div>'
                    );
                } else {
                    $resultsContainer.html(
                        '<div class="wcp-search-error">' +
                        '<p>Error: ' + (response.message || 'Unknown error') + '</p>' +
                        '</div>'
                    );
                }
            },
            error: function(xhr, status, error) {
                var message = 'Search failed. Please try again.';
                if (xhr.responseJSON && xhr.responseJSON.message) {
                    message = xhr.responseJSON.message;
                }
                $resultsContainer.html(
                    '<div class="wcp-search-error"><p>' + escapeHtml(message) + '</p></div>'
                );
            },
            complete: function() {
                $searchBtn.prop('disabled', false).text('Search');
            }
        });
    }

    function renderSearchResults(results, query) {
        var html = '<div class="wcp-search-results-header">';
        html += '<h3>Found ' + results.length + ' result' + (results.length !== 1 ? 's' : '') + ' for "' + escapeHtml(query) + '"</h3>';
        html += '</div>';

        html += '<div class="wcp-search-results-list">';

        results.forEach(function(result) {
            var similarityPercent = Math.round(result.similarity * 100);
            var relevanceClass = similarityPercent >= 80 ? 'high' : (similarityPercent >= 60 ? 'medium' : 'low');

            html += '<article class="wcp-search-result wcp-relevance-' + relevanceClass + '">';
            html += '<div class="wcp-search-result-header">';
            html += '<h4><a href="' + result.view_url + '">' + escapeHtml(result.title) + '</a></h4>';
            html += '<span class="wcp-search-relevance" title="Relevance score">' + similarityPercent + '% match</span>';
            html += '</div>';

            if (result.content) {
                html += '<div class="wcp-search-result-content">' + escapeHtml(result.content) + '</div>';
            }

            html += '<div class="wcp-search-result-meta">';
            if (result.contexts && result.contexts.length > 0) {
                html += '<span class="wcp-search-context">📁 ' + escapeHtml(result.contexts.join(', ')) + '</span>';
            }
            html += '<a href="' + result.edit_url + '" class="wcp-search-edit-link">Edit →</a>';
            html += '</div>';

            html += '</article>';
        });

        html += '</div>';

        $('#wcp-search-results').html(html);
    }

    function escapeHtml(text) {
        var map = {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        };
        return text.replace(/[&<>"']/g, function(m) { return map[m]; });
    }

    // Semantic search button click
    $('#wcp-semantic-search-btn').on('click', function() {
        performSemanticSearch();
    });

    // Semantic search on Enter key
    $('#wcp-semantic-search-input').on('keypress', function(e) {
        if (e.which === 13) { // Enter key
            e.preventDefault();
            performSemanticSearch();
        }
    });

    // ==========================================================================
    // Inline Item Editing
    // ==========================================================================

    function updateItem(itemId, data) {
        return $.ajax({
            url: wcpThemeData.restUrl + '/items/' + itemId + '/update',
            method: 'POST',
            data: data,
            beforeSend: function(xhr) {
                xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce);
            }
        });
    }

    // Click title to edit inline
    // Open the quick-add form for the list a given item row sits in, focused —
    // so editing a title and pressing Enter flows straight into adding the next
    // item (same rapid-entry behaviour as the add form itself).
    function wcpOpenQuickAddForRow($row) {
        var contextId = $row.closest('.wcp-items-list').data('context-id');
        if (contextId == null || contextId === '') { return; }
        var $form = $('.wcp-quick-item-form[data-context-id="' + contextId + '"]').first();
        if (!$form.length) { return; }
        $form.show();
        $form.find('.wcp-quick-title').focus();
    }

    $(document).on('click', '.wcp-item-title', function() {
        var $title = $(this);
        var $row = $title.closest('.wcp-item-row');
        var $input = $row.find('.wcp-item-title-input');

        $title.hide();
        $row.addClass('wcp-editing-title');
        $input.show().focus().select();
    });

    // Save on Enter, cancel on Escape
    $(document).on('keydown', '.wcp-item-title-input', function(e) {
        if (e.which === 13) {
            e.preventDefault();
            $(this).data('wcpEnter', true); // flag so blur opens the next add form
            $(this).blur();
        } else if (e.which === 27) {
            var $input = $(this);
            var $row = $input.closest('.wcp-item-row');
            var $title = $row.find('.wcp-item-title');
            $input.val($title.text()).hide();
            $row.removeClass('wcp-editing-title');
            $title.show();
            $row.trigger('wcp:title-saved');
        } else if (e.which === 221 && (e.ctrlKey || e.metaKey)) {
            // Ctrl+] or Cmd+] — indent
            e.preventDefault();
            indentItem($(this).closest('.wcp-item-row'));
        } else if (e.which === 219 && (e.ctrlKey || e.metaKey)) {
            // Ctrl+[ or Cmd+[ — outdent
            e.preventDefault();
            outdentItem($(this).closest('.wcp-item-row'));
        } else if (e.which === 39) {
            var el = this;
            // Only jump to next field when cursor is at the very end with no active selection
            if (el.selectionStart === el.selectionEnd && el.selectionStart === el.value.length) {
                e.preventDefault();
                focusNextItemField($(this).closest('.wcp-item-row'));
            }
        }
    });

    function indentItem($row) {
        var $prev = $row.prevAll('.wcp-item-row').first();
        if (!$prev.length) return;

        var itemId   = parseInt($row.data('item-id'), 10);
        var parentId = parseInt($prev.data('item-id'), 10);
        var contexts = ($prev.data('context-ids') || '').toString().split(',').map(Number).filter(Boolean);
        var tags     = ($prev.data('tags') || '').toString().split(',').map(function(t){ return t.trim(); }).filter(Boolean);

        updateItem(itemId, { post_parent: parentId, contexts: contexts, tags: tags })
            .done(function() { location.reload(); });
    }

    function outdentItem($row) {
        var itemId   = parseInt($row.data('item-id'), 10);
        var parentId = parseInt($row.data('parent-id'), 10);
        if (!parentId) return;

        updateItem(itemId, { post_parent: 0 })
            .done(function() { location.reload(); });
    }

    function focusNextItemField($row) {
        var $fields = $row.find('select, input[type="date"]').filter(':visible');
        if ($fields.length) { $fields.first().focus(); }
    }

    // Save on blur
    $(document).on('blur', '.wcp-item-title-input', function() {
        var $input = $(this);
        var $row = $input.closest('.wcp-item-row');
        var $title = $row.find('.wcp-item-title');
        var itemId = $row.data('item-id');
        var newTitle = $input.val().trim();
        var viaEnter = $input.data('wcpEnter');
        $input.removeData('wcpEnter');

        if (!newTitle || newTitle === $title.text()) {
            $input.val($title.text()).hide();
            $row.removeClass('wcp-editing-title');
            $title.show();
            $row.trigger('wcp:title-saved');
            if (viaEnter) { wcpOpenQuickAddForRow($row); }
            return;
        }

        updateItem(itemId, { title: newTitle })
            .done(function(response) {
                if (response.success) {
                    $title.text(newTitle);
                }
            })
            .always(function() {
                $input.hide();
                $row.removeClass('wcp-editing-title');
                $title.show();
                $row.trigger('wcp:title-saved');
                if (viaEnter) { wcpOpenQuickAddForRow($row); }
            });
    });

    // Dropdown changes — save immediately
    $(document).on('change', '.wcp-task-checkbox', function() {
        var itemId = $(this).data('item-id');
        var done = $(this).is(':checked');
        var status = done ? 'done' : 'to-do';
        var $row = $(this).closest('.wcp-item-row');
        updateItem(itemId, { task_status: status });
        $row.find('.wcp-status-select').val(status);
        $row.toggleClass('wcp-task-done', done);
        $row.data('task-status', status);
        if (done) { wcpRemoveDoneRow($row); }
    });

    $(document).on('change', '.wcp-type-select', function() {
        var itemId = $(this).data('item-id');
        var type = $(this).val();
        updateItem(itemId, { item_type: type });
        var $row = $(this).closest('.wcp-item-row');
        var $statusSelect = $row.find('.wcp-status-select');
        var $specStatusSelect = $row.find('.wcp-spec-status-select');
        var $checkbox = $row.find('.wcp-task-checkbox');
        var $dueDate = $row.find('.wcp-due-date-input');
        $row.data('item-type', type);
        // Also stamp the DOM attribute: the atomic-type CSS (hide pin/prio/
        // subtask, hover-reveal actions) matches on [data-item-type], which
        // jQuery's .data() cache alone doesn't update.
        $row.attr('data-item-type', type);
        // Use .css('display', ...) rather than .show()/.hide(): jQuery's
        // show/hide set an explicit inline display value even when
        // "showing", which would permanently stick and override the
        // hover-reveal CSS for this control from then on. An empty string
        // clears the inline style so the stylesheet (hover-to-reveal)
        // governs again, matching how the server-rendered markup behaves.
        if (type === 'task') {
            $statusSelect.css('display', '');
            $checkbox.show();
            $dueDate.css('display', '');
            // Default status to 'to-do' if not already set
            if (!$statusSelect.val()) {
                $statusSelect.val('to-do');
                $row.data('task-status', 'to-do');
                updateItem(itemId, { task_status: 'to-do' });
            }
        } else {
            $statusSelect.css('display', 'none').val('');
            $checkbox.hide().prop('checked', false);
            $dueDate.css('display', 'none').val('');
            $row.removeClass('wcp-task-done');
            $row.data('task-status', '').data('due-date', '');
            updateItem(itemId, { task_status: '', due_date: '' });
        }
        if (type === 'spec') {
            $specStatusSelect.css('display', '');
            // Default spec status to 'draft' if not already set
            if (!$specStatusSelect.val()) {
                $specStatusSelect.val('draft');
                $row.data('spec-status', 'draft');
                updateItem(itemId, { spec_status: 'draft' });
            }
        } else {
            $specStatusSelect.css('display', 'none').val('');
            $row.data('spec-status', '');
            updateItem(itemId, { spec_status: '' });
        }
    });

    $(document).on('change', '.wcp-spec-status-select', function() {
        var itemId = $(this).data('item-id');
        var status = $(this).val();
        $(this).closest('.wcp-item-row').data('spec-status', status);
        updateItem(itemId, { spec_status: status });
    });

    $(document).on('change', '.wcp-due-date-input', function() {
        var $input = $(this);
        var itemId = $input.data('item-id');
        var date   = $input.val(); // Y-m-d or ''
        $input.closest('.wcp-item-row').data('due-date', date);
        updateItem(itemId, { due_date: date });
    });

    $(document).on('change', '.wcp-priority-select', function() {
        var itemId = $(this).data('item-id');
        var prio   = $(this).val();
        $(this).closest('.wcp-item-row').data('priority', prio);
        updateItem(itemId, { priority: prio });
    });

    // Pin / unpin — reload so the item moves into or out of the pinned block.
    $(document).on('change', '.wcp-pin-checkbox', function() {
        var $cb    = $(this);
        var itemId = $cb.data('item-id');
        var pinned = $cb.is(':checked') ? 'yes' : 'no';
        $cb.closest('.wcp-item-row').toggleClass('wcp-pinned', pinned === 'yes');
        updateItem(itemId, { pinned: pinned }).always(function() { location.reload(); });
    });

    $(document).on('change', '.wcp-status-select', function() {
        var itemId = $(this).data('item-id');
        var status = $(this).val();
        var $row = $(this).closest('.wcp-item-row');
        updateItem(itemId, { task_status: status });
        var done = status === 'done';
        $row.find('.wcp-task-checkbox').prop('checked', done);
        $row.toggleClass('wcp-task-done', done);
        $row.data('task-status', status);
        if (done) { wcpRemoveDoneRow($row); }
    });

    // Duplicate section (heading + all its items, task statuses reset to to-do)
    $(document).on('click', '.wcp-heading-duplicate', function() {
        var $btn      = $(this);
        var headingId = $btn.data('heading-id');

        if ($btn.prop('disabled')) return;
        $btn.prop('disabled', true).text('[duplicating…]');

        $.ajax({
            url: wcpThemeData.restUrl + '/headings/' + headingId + '/duplicate',
            method: 'POST',
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(response) {
                if (response.success) {
                    location.reload();
                } else {
                    alert('Could not duplicate section — please try again.');
                    $btn.prop('disabled', false).text('[duplicate]');
                }
            },
            error: function() {
                alert('Could not duplicate section — please try again.');
                $btn.prop('disabled', false).text('[duplicate]');
            }
        });
    });

    // Delete item
    $(document).on('click', '.wcp-heading-delete', function() {
        var $btn       = $(this);
        var headingId  = $btn.data('heading-id');
        var $group     = $btn.closest('.wcp-heading-group');

        if (!confirm('Delete this heading and all its items?')) return;

        $.ajax({
            url: wcpThemeData.restUrl + '/headings/' + headingId + '/delete',
            method: 'POST',
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(response) {
                if (response.success) $group.fadeOut(200, function() { $(this).remove(); });
            },
            error: function() { alert('Could not delete heading — please try again.'); }
        });
    });

    $(document).on('click', '.wcp-item-delete', function() {
        var $btn = $(this);
        var $row = $btn.closest('.wcp-item-row');
        var itemId = $btn.data('item-id');

        if (!confirm('Delete this item?')) return;

        $.ajax({
            url: wcpThemeData.restUrl + '/items/' + itemId + '/delete',
            method: 'POST',
            beforeSend: function(xhr) {
                xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce);
            },
            success: function(response) {
                if (response.success) {
                    $row.fadeOut(200, function() { $(this).remove(); });
                }
            }
        });
    });

    // ==========================================================================
    // Select mode — multi-select items → create goal from selected
    // ==========================================================================

    var selectMode = false;

    $(document).on('click', '#wcp-select-mode-btn', function() {
        selectMode = !selectMode;
        $(this).toggleClass('active', selectMode).text(selectMode ? 'done selecting' : 'select');
        $('.wcp-item-select-cb').toggle(selectMode);
        if (!selectMode) {
            $('.wcp-item-select-cb').prop('checked', false);
            $('#wcp-selection-bar').hide();
        } else {
            $('#wcp-selection-bar').show();
        }
    });

    // Page-level AI actions — toggle the chip strip
    $(document).on('click', '#wcp-page-ai-btn', function() {
        $('#wcp-page-ai-panel').slideToggle(150);
    });

    // Heading-level AI actions — same panel markup/classes as page-level,
    // just one per heading, toggled independently.
    $(document).on('click', '.wcp-heading-ai-btn', function() {
        $(this).closest('.wcp-heading-group').find('.wcp-heading-ai-panel').slideToggle(150);
    });

    // Export page as Markdown — a real form submit (native file download via
    // Content-Disposition), just triggered from a plain button so it matches
    // the [ai] button's styling/markup instead of a visually-inconsistent
    // <button type="submit">.
    $(document).on('click', '#wcp-btn-export-md', function() {
        document.getElementById('wcp-export-md-form').submit();
    });

    // Export a single heading as Markdown — same mechanism, one hidden form
    // per heading (each carries its own nonce).
    $(document).on('click', '.wcp-heading-export-md', function() {
        $(this).closest('.wcp-heading-group').find('.wcp-heading-export-md-form')[0].submit();
    });

    // Chip click reveals a prompt textarea for that action (mirrors the
    // item-level AI panel's "Freeform" reveal).
    var wcpPageAiPlaceholders = {
        generate_structure: 'Describe the headings and items to generate…',
        iterate_items: 'Describe how every item should be rewritten — any format, structure, tone, or example you want applied…',
        spot_gaps: 'Optional: describe what a complete set should cover, e.g. "This is an SEO plan — suggest missing headings and items" — leave blank to let the AI infer from the page mission.',
        brainstorm_subitems: 'Optional: how should each item be riffed on, e.g. "double-click on the items, to expand them out", "brainstorm additional ideas related to this", "turn these pain points into feature ideas" — leave blank to just brainstorm related ideas.'
    };

    // Heading-scoped wording — no "headings" language since generate_structure
    // at heading level only ever adds items under this one heading.
    var wcpHeadingAiPlaceholders = {
        generate_structure: 'Describe the items to generate under this heading…',
        iterate_items: 'Describe how every item under this heading should be rewritten — any format, structure, tone, or example you want applied…',
        spot_gaps: 'Optional: describe what this section should cover — leave blank to let the AI infer from context.',
        brainstorm_subitems: 'Optional: how should each item in this section be riffed on, e.g. "double-click on the items, to expand them out", "brainstorm additional ideas related to this", "turn these pain points into feature ideas" — leave blank to just brainstorm related ideas.',
        find_related_items: 'Optional: guidance on what counts as related, e.g. "only tasks", "anything about onboarding" — leave blank to let the AI judge from the heading.'
    };

    $(document).on('click', '.wcp-page-ai-chip', function() {
        var $chip  = $(this);
        var $panel = $chip.closest('.wcp-page-ai-panel');
        var $form  = $panel.find('.wcp-page-ai-prompt-form');
        var action = $chip.data('action');
        var placeholders = $panel.data('heading-id') ? wcpHeadingAiPlaceholders : wcpPageAiPlaceholders;

        $panel.find('.wcp-page-ai-chip').removeClass('active');
        $chip.addClass('active');
        $form.data('action', action).show();

        // find_related_items: show the scope picker (default: this page +
        // sub-pages) and relabel the submit button; other chips hide it.
        var $scope  = $form.find('.wcp-related-scope');
        var $submit = $form.find('button[type="submit"]');
        if (action === 'find_related_items' && $scope.length && window.WCPScopePicker) {
            if (!$scope.data('picker')) {
                $scope.data('picker', new WCPScopePicker($scope, {
                    initial: [{ page_id: $panel.data('page-id'), include_children: true }],
                    showIncludeItems: false
                }));
            }
            $scope.show();
            if (!$submit.data('orig-label')) { $submit.data('orig-label', $submit.text()); }
            $submit.text('Find');
        } else {
            $scope.hide();
            if ($submit.data('orig-label')) { $submit.text($submit.data('orig-label')); }
        }

        $form.find('.wcp-page-ai-prompt-input')
            .attr('placeholder', placeholders[action] || '')
            .focus();
    });

    $(document).on('click', '.wcp-page-ai-prompt-cancel', function() {
        var $panel = $(this).closest('.wcp-page-ai-panel');
        $panel.find('.wcp-page-ai-prompt-form').hide().find('.wcp-page-ai-prompt-input').val('');
        $panel.find('.wcp-related-scope').hide();
        $panel.find('.wcp-page-ai-chip').removeClass('active');
    });

    // Self-contained request → review → create flow: this never opens the
    // AI Assistant chat widget. Reuses the same REST actions the widget
    // calls (execute_action / structure/accept) — they're generic and don't
    // care which UI called them — but renders the proposal review and
    // handles accept/dismiss directly in this panel.
    $(document).on('submit', '.wcp-page-ai-prompt-form', function(e) {
        e.preventDefault();
        var $form   = $(this);
        var $panel  = $form.closest('.wcp-page-ai-panel');
        var $result = $panel.find('.wcp-page-ai-result');
        var action    = $form.data('action');
        var prompt    = $form.find('.wcp-page-ai-prompt-input').val().trim();
        var pageId    = $panel.data('page-id');
        var headingId = $panel.data('heading-id');
        if (!action) { return; }
        // spot_gaps' and brainstorm_subitems' textareas are optional —
        // execute_action() still requires a non-empty prompt, so fall back to
        // a default instruction rather than blocking submission. iterate_items'
        // instruction is required (it IS the transformation to apply), so an
        // empty prompt there just aborts the submit like every other action.
        if (!prompt) {
            if (action === 'spot_gaps') {
                prompt = '(no instruction specified)';
            } else if (action === 'brainstorm_subitems') {
                prompt = 'Brainstorm related ideas.';
            } else if (action !== 'find_related_items') {
                return;
            }
        }

        $result.show().html('<p class="wcp-page-ai-thinking">Thinking…</p>');

        var ajaxData = {
            action_type: action,
            prompt: prompt,
            page_id: pageId,
            context_mode: headingId ? 'heading' : 'page'
        };
        if (headingId) {
            ajaxData.heading_id = headingId;
        }
        if (action === 'find_related_items') {
            // Scope from the panel's picker; no pages selected = whole corpus.
            var picker = $form.find('.wcp-related-scope').data('picker');
            var scope  = picker ? picker.getSelection() : [];
            ajaxData.context_mode   = scope.length ? 'select' : 'corpus';
            ajaxData.selected_pages = scope;
            $form.find('.wcp-related-scope').hide();
        }

        $.ajax({
            url: wcpThemeData.restUrl + '/ai/actions/execute',
            method: 'POST',
            data: ajaxData,
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(response) {
                if (!response.success) {
                    $result.html('<p class="wcp-page-ai-error">' + (response.message || 'Action failed.') + '</p>');
                    return;
                }
                var result = response.result || {};
                if (result.outcome === 'create_structure') {
                    wcpRenderPageStructureProposal($result, result.batch_id, result.plan || {});
                } else if (result.outcome === 'find_related_items') {
                    wcpRenderRelatedItemsProposal($result, result.batch_id, result.proposals || [], result.message);
                } else if ((result.outcome === 'spot_gaps' || result.outcome === 'iterate_items' || result.outcome === 'brainstorm_subitems') && result.proposals && result.proposals.length) {
                    $result.hide().empty();
                    wcpRenderBrainstormAfter($('.wcp-brainstorm-after'), $('.wcp-items-section'), result.batch_id, result.proposals);
                } else {
                    $result.html('<p class="wcp-page-ai-error">Unexpected response from AI.</p>');
                }
            },
            error: function(xhr) {
                $result.html('<p class="wcp-page-ai-error">Connection error: ' + xhr.statusText + '</p>');
            }
        });

        $form.hide().find('.wcp-page-ai-prompt-input').val('');
        $('.wcp-page-ai-chip').removeClass('active');
    });

    // Render find_related_items proposals: existing items the AI thinks
    // belong under this heading. Opt-in — every row starts UNCHECKED; only
    // ticked rows are accepted, which adds this heading to the item's
    // Contexts (never removes any). Unticked rows are logged as dismissed.
    function wcpRenderRelatedItemsProposal($result, batchId, proposals, message) {
        var esc = function(s) { return $('<span>').text(s == null ? '' : s).html(); };
        if (!batchId || !proposals.length) {
            $result.html('<p class="wcp-page-ai-empty">' + esc(message || 'No related items found in this scope.') + '</p>');
            return;
        }
        var html = '<div class="wcp-related">'
                 + '<p class="wcp-related-intro">Tick the items to add under this heading. They keep their existing pages/headings.</p>'
                 + '<ul class="wcp-related-list">';
        proposals.forEach(function(p) {
            var item = p.item || {};
            html += '<li class="wcp-related-row"><label>'
                  + '<input type="checkbox" class="wcp-related-cb" data-proposal-id="' + esc(p.proposal_id) + '">'
                  + '<span class="wcp-related-body">'
                  + '<a class="wcp-related-title" href="' + esc(item.permalink || '#') + '" target="_blank" rel="noopener">' + esc(item.title) + '</a>'
                  + (p.reason ? '<span class="wcp-related-reason">' + esc(p.reason) + '</span>' : '')
                  + '<span class="wcp-related-location">currently under: ' + esc(p.current_contexts || '(unfiled)') + '</span>'
                  + '</span></label></li>';
        });
        html += '</ul><div class="wcp-related-actions">'
              + '<label class="wcp-related-all"><input type="checkbox" class="wcp-related-all-cb"> Select all</label>'
              + '<button type="button" class="wcp-btn wcp-btn-primary wcp-btn-sm wcp-related-accept-btn" disabled>Add selected to this heading</button>'
              + '<button type="button" class="wcp-edit-link wcp-related-dismiss-btn">dismiss</button>'
              + '</div></div>';
        $result.data('batch-id', batchId).html(html);
    }

    function wcpRelatedSyncButton($result) {
        var n = $result.find('.wcp-related-cb:checked').length;
        $result.find('.wcp-related-accept-btn').prop('disabled', !n)
            .text(n ? 'Add ' + n + ' to this heading' : 'Add selected to this heading');
    }

    $(document).on('change', '.wcp-page-ai-result .wcp-related-cb', function() {
        wcpRelatedSyncButton($(this).closest('.wcp-page-ai-result'));
    });

    $(document).on('change', '.wcp-page-ai-result .wcp-related-all-cb', function() {
        var $result = $(this).closest('.wcp-page-ai-result');
        $result.find('.wcp-related-cb').prop('checked', $(this).is(':checked'));
        wcpRelatedSyncButton($result);
    });

    $(document).on('click', '.wcp-related-accept-btn', function() {
        var $btn    = $(this);
        var $result = $btn.closest('.wcp-page-ai-result');
        var ids = $result.find('.wcp-related-cb:checked').map(function() { return $(this).data('proposal-id'); }).get();
        if (!ids.length) { return; }
        $btn.prop('disabled', true).text('Applying…');
        $.ajax({
            url: wcpThemeData.restUrl + '/ai/proposals/decide',
            method: 'POST',
            data: { batch_id: $result.data('batch-id'), decision: 'accept', selected_proposal_ids: ids },
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(response) {
                if (response.success) {
                    location.reload();
                } else {
                    wcpRelatedSyncButton($result);
                    alert(response.message || 'Could not apply changes.');
                }
            },
            error: function() {
                wcpRelatedSyncButton($result);
                alert('Connection error.');
            }
        });
    });

    $(document).on('click', '.wcp-related-dismiss-btn', function() {
        var $result = $(this).closest('.wcp-page-ai-result');
        var batchId = $result.data('batch-id');
        if (batchId) {
            $.ajax({
                url: wcpThemeData.restUrl + '/ai/proposals/decide',
                method: 'POST',
                data: { batch_id: batchId, decision: 'dismiss' },
                beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); }
            });
        }
        $result.removeData('batch-id').hide().empty();
    });

    // Render a structure proposal (new headings + placed items) for review,
    // mirroring ai-widget.js's showStructureProposal() but self-contained.
    function wcpRenderPageStructureProposal($result, batchId, plan) {
        var esc = function(s) { return $('<span>').text(s == null ? '' : s).html(); };
        var html = '<div class="wcp-struct">';

        (plan.new_headings || []).forEach(function(h) {
            html += '<div class="wcp-struct-group">';
            html += '<label class="wcp-struct-row wcp-struct-heading">'
                + '<input type="checkbox" class="wcp-struct-heading-cb" data-proposal-id="' + esc(h.proposal_id) + '" checked> '
                + '<span class="wcp-struct-badge">+ heading</span> ' + esc(h.title) + '</label>';
            (h.items || []).forEach(function(it) {
                html += '<label class="wcp-struct-row wcp-struct-item wcp-struct-child">'
                    + '<input type="checkbox" class="wcp-struct-item-cb" data-proposal-id="' + esc(it.proposal_id) + '" checked> '
                    + '<span class="wcp-struct-type">' + esc(it.item_type) + '</span> ' + esc(it.title) + '</label>';
            });
            html += '</div>';
        });

        (plan.existing_groups || []).forEach(function(g) {
            html += '<div class="wcp-struct-group"><div class="wcp-struct-grouplabel">under ' + esc(g.title) + '</div>';
            (g.items || []).forEach(function(it) {
                html += '<label class="wcp-struct-row wcp-struct-item">'
                    + '<input type="checkbox" class="wcp-struct-item-cb" data-proposal-id="' + esc(it.proposal_id) + '" checked> '
                    + '<span class="wcp-struct-type">' + esc(it.item_type) + '</span> ' + esc(it.title) + '</label>';
            });
            html += '</div>';
        });

        if ((plan.page_items || []).length) {
            html += '<div class="wcp-struct-group"><div class="wcp-struct-grouplabel">page level</div>';
            plan.page_items.forEach(function(it) {
                html += '<label class="wcp-struct-row wcp-struct-item">'
                    + '<input type="checkbox" class="wcp-struct-item-cb" data-proposal-id="' + esc(it.proposal_id) + '" checked> '
                    + '<span class="wcp-struct-type">' + esc(it.item_type) + '</span> ' + esc(it.title) + '</label>';
            });
            html += '</div>';
        }

        html += '<div class="wcp-struct-actions">'
            + '<button type="button" class="wcp-btn wcp-btn-primary wcp-btn-sm wcp-page-ai-create-btn">Create selected</button> '
            + '<button type="button" class="wcp-btn wcp-btn-sm wcp-page-ai-dismiss-btn">Dismiss</button>'
            + '</div></div>';

        $result.attr('data-batch-id', batchId).show().html(html);
    }

    // Render the "after" column: a mix of edit_item (rewrite, from Iterate)
    // and generate-multiple (new item, from Spot gaps) proposals — each
    // action only ever emits one of these two shapes, but the renderer
    // handles both generically. Activates the 2-col split view on
    // .wcp-items-section.
    function wcpRenderBrainstormAfter($after, $section, batchId, proposals) {
        var esc = function(s) { return $('<span>').text(s == null ? '' : s).html(); };

        var row = function(proposalId, badge, typeLabel, titleHtml) {
            return '<label class="wcp-struct-row">'
                + '<input type="checkbox" class="wcp-brainstorm-proposal-cb" data-proposal-id="' + esc(proposalId) + '" checked> '
                + (badge ? '<span class="wcp-struct-badge">' + esc(badge) + '</span> ' : '')
                + (typeLabel ? '<span class="wcp-struct-type">' + esc(typeLabel) + '</span> ' : '')
                + titleHtml + '</label>';
        };

        // Proposed description text per proposal — rendered as Markdown after the HTML is
        // inserted (via wcpRenderMarkdown, like every other description), not string-concatenated.
        var contents = {};
        var contentBlock = function(proposalId, content, origContent) {
            content = (content || '').trim();
            if (!content) { return ''; }
            contents[proposalId] = { next: content, prev: (origContent || '').trim() };
            return '<div class="wcp-struct-content" data-pid="' + esc(proposalId) + '"></div>';
        };

        var html = '<div class="wcp-brainstorm-after-inner"><h3 class="wcp-brainstorm-after-title">Proposed changes</h3>';

        // brainstorm_subitems tags each proposal with parent_title — group
        // those under a "under <parent>" label (like the structure proposal's
        // existing_groups) instead of the flat rows spot_gaps/iterate_items use.
        var parentGroups = {};
        var parentOrder = [];

        proposals.forEach(function(p) {
            if (p.action_type === 'edit_item') {
                var orig = p.original || {};
                var next = p.item || {};
                var titleHtml = (orig.title !== next.title)
                    ? '<s>' + esc(orig.title) + '</s> → <strong>' + esc(next.title) + '</strong>'
                    : esc(next.title);

                html += '<div class="wcp-struct-group">' + row(p.proposal_id, 'rewrite', '', titleHtml)
                    + contentBlock(p.proposal_id, next.content, orig.content) + '</div>';
            } else if (p.parent_title) {
                var subIt = p.item || {};
                if (!parentGroups[p.parent_title]) {
                    parentGroups[p.parent_title] = [];
                    parentOrder.push(p.parent_title);
                }
                parentGroups[p.parent_title].push(row(p.proposal_id, '+ new', subIt.item_type, esc(subIt.title)) + contentBlock(p.proposal_id, subIt.content));
            } else {
                // generate-multiple: a new top-level (gap) item.
                var it = p.item || {};
                html += '<div class="wcp-struct-group">' + row(p.proposal_id, '+ new', it.item_type, esc(it.title))
                    + contentBlock(p.proposal_id, it.content) + '</div>';
            }
        });

        parentOrder.forEach(function(parentTitle) {
            html += '<div class="wcp-struct-group"><div class="wcp-struct-grouplabel">under ' + esc(parentTitle) + '</div>'
                + parentGroups[parentTitle].join('') + '</div>';
        });

        html += '<div class="wcp-struct-actions">'
            + '<button type="button" class="wcp-btn wcp-btn-primary wcp-btn-sm wcp-brainstorm-accept-btn">Accept selected</button> '
            + '<button type="button" class="wcp-btn wcp-btn-sm wcp-brainstorm-cancel-btn">Cancel</button>'
            + '</div></div>';

        $after.attr('data-batch-id', batchId).html(html).show();
        $after.find('.wcp-struct-content').each(function() {
            var c = contents[$(this).data('pid')];
            if (!c) { return; }
            wcpRenderMarkdown($(this), c.next);
            // Show the replaced description too (collapsed) so it's clear what accepting overwrites.
            if (c.prev && c.prev !== c.next) {
                var $d = $('<details class="wcp-struct-prev"><summary>Current description</summary><div></div></details>');
                wcpRenderMarkdown($d.find('div'), c.prev);
                $(this).after($d);
            }
        });
        $section.addClass('wcp-brainstorm-active');
    }

    function wcpExitBrainstormMode() {
        $('.wcp-brainstorm-after').removeAttr('data-batch-id').hide().empty();
        $('.wcp-items-section').removeClass('wcp-brainstorm-active');
    }

    $(document).on('click', '.wcp-brainstorm-accept-btn', function() {
        var $btn       = $(this);
        var $after     = $btn.closest('.wcp-brainstorm-after');
        var batchId    = $after.data('batch-id');
        var selectedIds = $after.find('.wcp-brainstorm-proposal-cb:checked').map(function() { return $(this).data('proposal-id'); }).get();

        if (!selectedIds.length) { alert('Nothing selected.'); return; }

        $btn.prop('disabled', true).text('Applying…');

        $.ajax({
            url: wcpThemeData.restUrl + '/ai/proposals/decide',
            method: 'POST',
            data: { batch_id: batchId, decision: 'accept', selected_proposal_ids: selectedIds },
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(response) {
                if (response.success) {
                    location.reload();
                } else {
                    $btn.prop('disabled', false).text('Accept selected');
                    alert(response.message || 'Could not apply changes.');
                }
            },
            error: function() {
                $btn.prop('disabled', false).text('Accept selected');
                alert('Connection error.');
            }
        });
    });

    $(document).on('click', '.wcp-brainstorm-cancel-btn', function() {
        var batchId = $(this).closest('.wcp-brainstorm-after').data('batch-id');
        if (batchId) {
            $.ajax({
                url: wcpThemeData.restUrl + '/ai/proposals/decide',
                method: 'POST',
                data: { batch_id: batchId, decision: 'dismiss' },
                beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); }
            });
        }
        wcpExitBrainstormMode();
    });

    // New-heading checkbox cascades to its child items — if the heading
    // isn't being created, its items have nowhere to go either.
    $(document).on('change', '.wcp-page-ai-result .wcp-struct-heading-cb', function() {
        var $cb = $(this);
        var on  = $cb.is(':checked');
        $cb.closest('.wcp-struct-group').find('.wcp-struct-item-cb')
            .prop('disabled', !on).prop('checked', on);
    });

    $(document).on('click', '.wcp-page-ai-create-btn', function() {
        var $btn    = $(this);
        var $result = $btn.closest('.wcp-page-ai-result');
        var batchId = $result.data('batch-id');
        var headingIds = $result.find('.wcp-struct-heading-cb:checked').map(function() { return $(this).data('proposal-id'); }).get();
        var itemIds    = $result.find('.wcp-struct-item-cb:checked').filter(function() { return !$(this).prop('disabled'); }).map(function() { return $(this).data('proposal-id'); }).get();

        if (!headingIds.length && !itemIds.length) {
            alert('Nothing selected.');
            return;
        }

        $btn.prop('disabled', true).text('Creating…');

        $.ajax({
            url: wcpThemeData.restUrl + '/ai/structure/accept',
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({ batch_id: batchId, heading_ids: headingIds, item_ids: itemIds }),
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(response) {
                if (response.success) {
                    location.reload();
                } else {
                    $btn.prop('disabled', false).text('Create selected');
                    alert(response.message || 'Could not create structure.');
                }
            },
            error: function() {
                $btn.prop('disabled', false).text('Create selected');
                alert('Connection error.');
            }
        });
    });

    $(document).on('click', '.wcp-page-ai-dismiss-btn', function() {
        var $panel = $(this).closest('.wcp-page-ai-panel');
        $panel.find('.wcp-page-ai-result').hide().empty().removeAttr('data-batch-id');
        $panel.find('.wcp-page-ai-chip').removeClass('active');
    });

    $(document).on('change', '.wcp-item-select-cb', function() {
        var checked = $('.wcp-item-select-cb:checked');
        var n = checked.length;
        $('#wcp-selection-count').text(n + ' item' + (n !== 1 ? 's' : '') + ' selected');
        $('#wcp-goal-from-selected-btn').prop('disabled', n === 0);
        $('#wcp-delete-selected-btn').prop('disabled', n === 0);
        $('#wcp-iterate-selected-btn').prop('disabled', n === 0);
    });

    // Iterate — apply a transformation instruction to every selected item,
    // reviewed in the before/after split view (see wcpRenderBrainstormAfter).
    $(document).on('click', '#wcp-iterate-selected-btn', function() {
        var $btn    = $(this);
        var itemIds = $('.wcp-item-select-cb:checked').map(function() { return $(this).data('item-id'); }).get();
        if (!itemIds.length) { return; }
        var pageId = $('#wcp-selection-bar').data('page-id');
        var instruction = prompt('Describe how each selected item should be rewritten:') || '';
        if (instruction.trim() === '') { return; }

        $btn.prop('disabled', true).text('Iterating…');

        $.ajax({
            url: wcpThemeData.restUrl + '/ai/actions/execute',
            method: 'POST',
            data: {
                action_type: 'iterate_items',
                item_ids: itemIds,
                prompt: instruction,
                page_id: pageId
            },
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(response) {
                $btn.prop('disabled', false).text('Iterate selected');
                if (!response.success) {
                    alert(response.message || 'Iterate failed.');
                    return;
                }
                var result = response.result || {};
                if (result.outcome === 'iterate_items' && result.proposals && result.proposals.length) {
                    wcpRenderBrainstormAfter($('.wcp-brainstorm-after'), $('.wcp-items-section'), result.batch_id, result.proposals);
                    $('#wcp-selection-cancel-btn').trigger('click');
                } else {
                    alert('AI did not propose any changes.');
                }
            },
            error: function(xhr) {
                $btn.prop('disabled', false).text('Iterate selected');
                alert('Connection error: ' + xhr.statusText);
            }
        });
    });

    $(document).on('click', '#wcp-selection-cancel-btn', function() {
        selectMode = false;
        $('#wcp-select-mode-btn').removeClass('active').text('select');
        $('.wcp-item-select-cb').hide().prop('checked', false);
        $('#wcp-selection-bar').hide();
    });

    $(document).on('click', '#wcp-delete-selected-btn', function() {
        var $checked = $('.wcp-item-select-cb:checked');
        var n = $checked.length;
        if (!n) return;
        if (!confirm('Delete ' + n + ' selected item' + (n !== 1 ? 's' : '') + '? This cannot be undone from here.')) return;

        $checked.each(function() {
            var itemId = $(this).data('item-id');
            var $row   = $(this).closest('.wcp-item-row');
            $.ajax({
                url: wcpThemeData.restUrl + '/items/' + itemId + '/delete',
                method: 'POST',
                beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
                success: function(response) {
                    if (response && response.success) {
                        $row.fadeOut(200, function() { $(this).remove(); });
                    }
                }
            });
        });

        // Exit select mode (rows fade out as their requests return).
        $('#wcp-selection-cancel-btn').trigger('click');
    });

    $(document).on('click', '#wcp-goal-from-selected-btn', function() {
        var titles = $('.wcp-item-select-cb:checked').map(function() {
            return $(this).data('item-title');
        }).get();
        var description = 'Goal covering:\n' + titles.map(function(t) { return '- ' + t; }).join('\n');
        var pageId = $('#wcp-selection-bar').data('page-id');
        // Open goal modal with pre-filled description
        $('#wcp-goal-description').val(description);
        goalModal.open(pageId);
        // Exit select mode
        $('#wcp-selection-cancel-btn').trigger('click');
    });

    // ==========================================================================
    // Per-item AI actions
    // ==========================================================================

    // Render a {title, content} rewrite proposal with Accept/Dismiss — shared by
    // the "Improve phrasing" and "Freeform" item AI actions.
    function wcpRenderItemProposal($result, itemId, p) {
        var esc = function(s) { return $('<span>').text(s == null ? '' : s).html(); };
        $result.html(
            '<div class="wcp-item-ai-proposal">'
            + '<strong>' + esc(p.title) + '</strong>'
            + (p.content ? '<br><span style="color:#666;font-size:12px;">' + esc(p.content) + '</span>' : '')
            + '</div>'
            + '<div style="margin-top:6px;">'
            + '<button class="wcp-btn wcp-btn-primary wcp-btn-sm wcp-item-ai-accept" data-item-id="' + itemId + '" data-title="' + esc(p.title) + '" data-content="' + esc(p.content || '') + '">Accept</button>'
            + ' <button class="wcp-edit-link wcp-item-ai-dismiss">Dismiss</button>'
            + '</div>'
        );
    }

    // "Brainstorm description": show the proposed description rendered as Markdown;
    // Accept overwrites the item's existing description (nothing saved before that).
    function wcpRenderDescProposal($result, itemId, content) {
        $result.html(
            '<div class="wcp-item-ai-proposal wcp-desc-proposal-preview"></div>'
            + '<div style="margin-top:6px;">'
            + '<button class="wcp-btn wcp-btn-primary wcp-btn-sm wcp-desc-ai-accept" data-item-id="' + itemId + '">Accept (replaces description)</button>'
            + ' <button class="wcp-edit-link wcp-item-ai-dismiss">Dismiss</button>'
            + '</div>'
        );
        var $preview = $result.find('.wcp-desc-proposal-preview');
        $preview.data('raw', content);
        wcpRenderMarkdown($preview, content);
    }

    $(document).on('click', '.wcp-desc-ai-accept', function() {
        var $btn    = $(this);
        var id      = $btn.data('item-id');
        var content = $btn.closest('.wcp-item-ai-result').find('.wcp-desc-proposal-preview').data('raw') || '';
        updateItem(id, { content: content });
        var $desc = $btn.closest('.wcp-item-row').find('.wcp-item-description').first();
        if ($desc.length) {
            $desc.attr('data-raw', content).data('raw', content)
                 .toggleClass('wcp-item-description-empty', !content);
            wcpRenderMarkdown($desc, content);
        }
        $btn.closest('.wcp-item-ai-panel').slideUp(120);
    });

    // Shared by the "Search" button below (after query edit/confirm) — the
    // find_references_for_item chip no longer calls the actual search
    // directly, so this rendering can't stay inline in the generic chip
    // dispatch's success callback.
    // "Authors · Venue · Year · cited by N · Open access" from a finding's meta.
    function wcpRefMetaLine(m) {
        m = m || {};
        var parts = [];
        if (m.authors) { parts.push(m.authors); }
        if (m.venue)   { parts.push(m.venue); }
        if (m.year)    { parts.push(m.year); }
        if (m.cited_by !== undefined) { parts.push('cited by ' + m.cited_by); }
        if (m.is_oa)   { parts.push('open access'); }
        return parts.join(' · ');
    }

    function wcpRenderFriResults($result, r) {
        var proposals = r.proposals || [];
        if (!proposals.length) {
            $result.html('<em style="color:#888;font-size:12px;">No references found.</em>');
            return;
        }
        // Built as DOM nodes with .text()/.attr(), not concatenated HTML:
        // titles, snippets, abstracts and URLs come from the search provider
        // and the model, and a quote in any of them would otherwise break out
        // of an attribute.
        var $list = $('<ul class="wcp-fri-list" style="margin:0 0 8px;padding-left:16px;font-size:12px;list-style:none;">');
        proposals.forEach(function(p) {
            var it = p.item || {};
            var $label = $('<label>')
                .append($('<input type="checkbox" class="wcp-fri-cb" checked>').attr('data-proposal-id', p.proposal_id))
                .append(' ')
                .append($('<strong>').text(it.title || ''));
            if (it.url) {
                var $source = wcpSafeLink(it.url, it.domain || it.url);
                if ($source) {
                    $label.append(' — ').append($source.css('color', '#4a9eff'));
                }
            }
            var $li = $('<li style="margin-bottom:10px;">').append($label);

            var metaLine = wcpRefMetaLine(it.meta);
            if (metaLine) {
                $li.append($('<div style="margin:2px 0 0 20px;color:#666;">').text(metaLine));
            }

            // The excerpts (markdown blockquotes + glosses), minus the trailing
            // "Source:" line. Rendered as markdown; the short version is cut on
            // the RAW text, at a paragraph boundary where possible, so a quote
            // is never split mid-markdown.
            var desc = String(it.content || '').split(/\n\nSource:/)[0].trim();
            if (desc) {
                var short = desc;
                if (desc.length > 600) {
                    var paras = desc.split(/\n\n/);
                    short = paras[0];
                    for (var pi = 1; pi < paras.length && (short + '\n\n' + paras[pi]).length <= 600; pi++) {
                        short += '\n\n' + paras[pi];
                    }
                    if (short.length > 600) {
                        short = short.slice(0, 600).replace(/\s+\S*$/, '') + '…';
                    }
                }
                var $desc = $('<div class="wcp-fri-desc" style="margin:2px 0 0 20px;color:#444;">')
                    .data('full', desc)
                    .data('short', short);
                wcpFriShowDesc($desc, short, short !== desc ? 'more' : '');
                $li.append($desc);
            }
            $list.append($li);
        });
        $result.empty()
            .append($('<p style="font-size:12px;margin:0 0 6px;color:#555;">').text(r.message || 'Found references'))
            .append($list)
            .append($('<button type="button" class="wcp-btn wcp-btn-primary wcp-btn-sm wcp-fri-accept">Add selected</button>').attr('data-batch-id', r.batch_id))
            .append(' ')
            .append($('<button type="button" class="wcp-edit-link wcp-item-ai-dismiss">Dismiss</button>'));
    }

    // A link to an outside source, or null when the URL isn't plain http(s)
    // (a javascript: or data: URL from a search result must never be clickable).
    function wcpSafeLink(url, label) {
        if (!/^https?:\/\//i.test(String(url || ''))) {
            return null;
        }
        return $('<a target="_blank" rel="noopener noreferrer">').attr('href', url).text(label);
    }

    // Show a Find-references description as markdown, with an optional
    // more/less toggle link appended on its own line.
    function wcpFriShowDesc($d, raw, toggleLabel) {
        wcpRenderMarkdown($d, raw);
        if (toggleLabel) {
            $d.append($('<a href="#" class="wcp-fri-desc-toggle" style="color:#4a9eff;">').text(toggleLabel));
        }
    }

    $(document).on('click', '.wcp-fri-desc-toggle', function(e) {
        e.preventDefault();
        var $d = $(this).closest('.wcp-fri-desc');
        var expand = $(this).text() === 'more';
        wcpFriShowDesc($d, $d.data(expand ? 'full' : 'short'), expand ? 'less' : 'more');
    });

    // "Coach me" step 2: render the items/tasks extracted from the (possibly
    // edited) coaching text as a checkbox list, same shape as wcpRenderFriResults
    // above — a proposal batch the user reviews before anything is created.
    function wcpRenderCoachItems($result, r) {
        var proposals = r.proposals || [];
        if (!proposals.length) {
            $result.html('<em style="color:#888;font-size:12px;">No actionable items found in that feedback.</em>');
            return;
        }
        var rows = proposals.map(function(p) {
            var it = p.item || {};
            return '<li style="margin-bottom:4px;"><label>'
                + '<input type="checkbox" class="wcp-coach-cb" checked data-proposal-id="' + p.proposal_id + '"> '
                + '<strong>' + $('<span>').text(it.title || '').html() + '</strong>'
                + ' <span style="color:#888;">(' + $('<span>').text(it.item_type || 'task').html() + ')</span>'
                + '</label></li>';
        }).join('');
        $result.html(
            '<p style="font-size:12px;margin:0 0 6px;color:#555;">' + $('<span>').text(r.message || 'Proposed items').html() + '</p>'
            + '<ul class="wcp-coach-list" style="margin:0 0 8px;padding-left:16px;font-size:12px;list-style:none;">' + rows + '</ul>'
            + '<button type="button" class="wcp-btn wcp-btn-primary wcp-btn-sm wcp-coach-accept-items" data-batch-id="' + r.batch_id + '">Add selected</button>'
            + ' <button type="button" class="wcp-edit-link wcp-item-ai-dismiss">Dismiss</button>'
        );
    }

    $(document).on('click', '.wcp-item-ai-btn', function() {
        var $row   = $(this).closest('.wcp-item-row');
        var $panel = $row.find('.wcp-item-ai-panel');
        $panel.slideToggle(120);
        $row.find('.wcp-item-ai-result').hide().empty();
        $row.find('.wcp-item-ai-chip').removeClass('active');
    });

    $(document).on('click', '.wcp-item-ai-chip', function() {
        var $chip   = $(this);
        var action  = $chip.data('action');
        var $panel  = $chip.closest('.wcp-item-ai-panel');
        var itemId  = $panel.data('item-id');
        var $result = $panel.find('.wcp-item-ai-result');
        var $row    = $panel.closest('.wcp-item-row');

        $panel.find('.wcp-item-ai-chip').removeClass('active');
        $chip.addClass('active');

        if (action === 'to_goal') {
            // Pre-fill goal modal then close panel
            var pageId = $('input[name="page_id"]').first().val() || wcpThemeData && wcpThemeData.pageId;
            $.ajax({
                url: wcpThemeData.restUrl + '/items/' + itemId + '/ai',
                method: 'POST',
                contentType: 'application/json',
                data: JSON.stringify({ action: 'to_goal' }),
                beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
                success: function(r) {
                    if (r.success) {
                        $('#wcp-goal-description').val(r.description);
                        goalModal.open(pageId);
                        $panel.slideUp(120);
                    }
                }
            });
            return;
        }

        if (action === 'convert_to_item') {
            // No new backend needed — this is exactly the existing
            // outdent/un-nest operation (post_parent: 0).
            if (!confirm('Convert this to a top-level item? It will no longer be nested under its parent.')) {
                $chip.removeClass('active');
                return;
            }
            updateItem(itemId, { post_parent: 0 }).done(function() {
                location.reload();
            });
            return;
        }

        if (action === 'convert_to_heading') {
            if (!confirm('Convert this item into a heading? The item will be replaced by a heading with the same title — this cannot be undone.')) {
                $chip.removeClass('active');
                return;
            }
            $result.show().html('<em style="color:#aaa;font-size:12px;">Converting…</em>');
            $.ajax({
                url: wcpThemeData.restUrl + '/items/' + itemId + '/ai',
                method: 'POST',
                contentType: 'application/json',
                data: JSON.stringify({ action: 'convert_to_heading', page_id: $panel.data('page-id') }),
                beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
                success: function(r) {
                    if (r.success) {
                        location.reload();
                    } else {
                        $result.html('<em style="color:#c0392b;">' + (r.message || 'Could not convert to heading') + '</em>');
                    }
                },
                error: function(xhr) {
                    var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'Connection error';
                    $result.html('<em style="color:#c0392b;">' + msg + '</em>');
                }
            });
            return;
        }

        if (action === 'delegate') {
            $result.show().html(
                '<div class="wcp-delegation-form">'
                + '<textarea class="wcp-delegate-instruction" rows="3" placeholder="Instruction for the Hermes agent…"></textarea>'
                + '<input type="file" class="wcp-delegate-files" multiple>'
                + '<div style="margin-top:6px;">'
                + '<button type="button" class="wcp-btn wcp-btn-primary wcp-btn-sm wcp-delegate-send" data-item-id="' + itemId + '">Delegate</button>'
                + ' <button type="button" class="wcp-edit-link wcp-item-ai-dismiss">Cancel</button>'
                + '</div></div>'
            );
            $result.find('.wcp-delegate-instruction').focus();
            return;
        }

        if (action === 'action_plan_from_context') {
            var itemTitle = $row.find('.wcp-item-title').text().trim();
            var rawTags   = ($row.data('tags') || '').toString().trim();
            var tagWords  = rawTags ? rawTags.replace(/,/g, ' ') : '';
            var query     = itemTitle + (tagWords ? ' ' + tagWords : '');

            $result.show().html('<em style="color:#aaa;font-size:12px;">Searching knowledge base…</em>');

            $.ajax({
                url: wcpThemeData.restUrl + '/search/semantic',
                method: 'POST',
                contentType: 'application/json',
                data: JSON.stringify({ query: query, post_type: 'page', limit: 5 }),
                beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
                success: function(r) {
                    if (!r.success || !r.results || !r.results.length) {
                        $result.html('<em style="color:#888;font-size:12px;">No relevant pages found in your knowledge base.</em>');
                        return;
                    }
                    var items = r.results.map(function(p) {
                        var pct = Math.round(p.similarity * 100);
                        return '<li><label>'
                            + '<input type="checkbox" class="wcp-apc-page-cb" checked data-page-id="' + p.post_id + '"> '
                            + $('<span>').text(p.title).html()
                            + ' <span style="color:#aaa;font-size:10px;">(' + pct + '%)</span>'
                            + '</label></li>';
                    }).join('');
                    $result.html(
                        '<p style="font-size:12px;margin:0 0 6px;color:#555;">Relevant pages found:</p>'
                        + '<ul style="margin:0 0 8px;padding-left:16px;font-size:12px;list-style:none;">' + items + '</ul>'
                        + '<button type="button" class="wcp-btn wcp-btn-primary wcp-btn-sm wcp-apc-generate" data-item-id="' + itemId + '">Generate plan</button>'
                        + ' <button type="button" class="wcp-edit-link wcp-item-ai-dismiss">Cancel</button>'
                    );
                },
                error: function() { $result.html('<em style="color:#c0392b;">Search failed</em>'); }
            });
            return;
        }

        if (action === 'find_references_for_item') {
            // Derive the Exa search query from the item's own title/content
            // first and let the user review/edit it — the derived query can
            // read quite differently from the item text it came from — before
            // any search actually runs.
            // A highlighted phrase from a writing-mode paragraph (set just before
            // this chip is triggered) scopes the search to that phrase only.
            var fri = { phrase: '', start: 0 };
            if ($panel.data('phrase-fresh')) {
                fri.phrase = $panel.data('phrase') || '';
                fri.start  = $panel.data('phrase-start') || 0;
                $panel.removeData('phrase-fresh');
            }
            $result.show().html('<em style="color:#aaa;font-size:12px;">Deriving search query…</em>');
            $.ajax({
                url: wcpThemeData.restUrl + '/items/' + itemId + '/ai',
                method: 'POST',
                contentType: 'application/json',
                data: JSON.stringify({ action: 'find_references_query_preview', page_id: $panel.data('page-id'), phrase: fri.phrase, phrase_start: fri.start }),
                beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
                success: function(r) {
                    if (!r.success) { $result.html('<em style="color:#c0392b;">' + (r.message || 'Error') + '</em>'); return; }
                    $result.html(
                        '<p style="font-size:12px;margin:0 0 6px;color:#555;">Search query (edit if needed):</p>'
                        + '<textarea class="wcp-fri-query-input" rows="2" style="width:100%;box-sizing:border-box;font-size:12px;">' + $('<span>').text(r.query).html() + '</textarea>'
                        + '<div style="margin-top:6px;">'
                        + '<select class="wcp-fri-provider" style="font-size:12px;margin-right:6px;"><option value="exa">Exa — web</option><option value="exa_papers">Exa — papers</option><option value="openalex">OpenAlex — keyword</option><option value="openalex_semantic">OpenAlex — semantic</option></select>'
                        + '<button type="button" class="wcp-btn wcp-btn-primary wcp-btn-sm wcp-fri-search" data-item-id="' + itemId + '">Search</button>'
                        + ' <button type="button" class="wcp-edit-link wcp-item-ai-dismiss">Cancel</button>'
                        + '</div>'
                    );
                    $result.find('.wcp-fri-search').data({ phrase: fri.phrase, start: fri.start });
                    try { $result.find('.wcp-fri-provider').val(localStorage.getItem('wcpRefProvider') || 'exa'); } catch (err) {}
                    if (fri.phrase) {
                        $result.prepend($('<p style="font-size:12px;margin:0 0 6px;color:#555;">').append('About: ').append($('<strong>').text('“' + fri.phrase + '”')));
                    }
                    $result.find('.wcp-fri-query-input').focus();
                },
                error: function(xhr) {
                    var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'Connection error';
                    $result.html('<em style="color:#c0392b;">' + msg + '</em>');
                }
            });
            return;
        }

        if (action === 'freeform') {
            // Collect a freeform instruction first, then run on demand.
            $result.show().html(
                '<div class="wcp-item-ai-freeform">'
                + '<textarea class="wcp-freeform-prompt" rows="2" placeholder="What should the new description cover? — e.g. expand into 5 use cases with examples…"></textarea>'
                + '<div style="margin-top:6px;">'
                + '<button type="button" class="wcp-btn wcp-btn-primary wcp-btn-sm wcp-freeform-run" data-item-id="' + itemId + '">Run</button>'
                + ' <button type="button" class="wcp-edit-link wcp-item-ai-dismiss">Cancel</button>'
                + '</div></div>'
            );
            $result.find('.wcp-freeform-prompt').focus();
            return;
        }

        $result.show().html('<em style="color:#aaa;font-size:12px;">Thinking…</em>');

        var requestPayload = { action: action };
        if (action === 'find_references_for_item' || action === 'coach_item') {
            requestPayload.page_id = $panel.data('page-id');
        }

        $.ajax({
            url: wcpThemeData.restUrl + '/items/' + itemId + '/ai',
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify(requestPayload),
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(r) {
                if (!r.success) { $result.html('<em style="color:#c0392b;">Error</em>'); return; }

                if (action === 'improve_phrasing') {
                    wcpRenderItemProposal($result, itemId, r.proposal);
                } else if (action === 'suggest_subtasks') {
                    var items = r.subtasks.map(function(st) {
                        return '<li><label><input type="checkbox" class="wcp-ai-sub-cb" checked data-title="' + $('<span>').text(st).html() + '"> ' + $('<span>').text(st).html() + '</label></li>';
                    }).join('');
                    $result.html(
                        '<ul class="wcp-item-ai-subtask-list">' + items + '</ul>'
                        + '<button class="wcp-btn wcp-btn-primary wcp-btn-sm wcp-item-ai-add-subtasks" data-item-id="' + itemId + '">Add checked</button>'
                        + ' <button class="wcp-edit-link wcp-item-ai-dismiss">Dismiss</button>'
                    );
                } else if (action === 'action_plan') {
                    var html = '<ol class="wcp-action-plan-list">';
                    r.steps.forEach(function(step, i) {
                        html += '<li class="wcp-action-plan-step" data-index="' + i + '">'
                            + '<div class="wcp-ap-title-row">'
                            + '<input class="wcp-ap-title" type="text" value="' + $('<span>').text(step.title).html() + '">'
                            + '<button type="button" class="wcp-ap-remove wcp-edit-link">×</button>'
                            + '</div>'
                            + '<textarea class="wcp-ap-desc">' + $('<span>').text(step.description || '').html() + '</textarea>'
                            + '</li>';
                    });
                    html += '</ol>'
                        + '<div class="wcp-ap-actions">'
                        + '<button type="button" class="wcp-ap-add-step wcp-edit-link">+ add step</button>'
                        + '<button type="button" class="wcp-btn wcp-btn-primary wcp-btn-sm wcp-ap-accept" data-item-id="' + itemId + '">Add as subtasks</button>'
                        + '<button type="button" class="wcp-btn wcp-btn-sm wcp-ap-accept-items" data-item-id="' + itemId + '">Add as nested items</button>'
                        + '<button type="button" class="wcp-edit-link wcp-item-ai-dismiss">Dismiss</button>'
                        + '</div>';
                    $result.html(html);
                } else if (action === 'suggest_contexts') {
                    // Two checkbox lists: suggested pages/headings to ADD (ticked to start) and the item's
                    // current associations to REMOVE (unticked to start). Apply does both in one update.
                    var addIds    = r.context_ids || [];
                    var addLabels = r.context_paths || r.context_names || [];
                    var curIds    = r.current_ids || [];
                    var curLabels = r.current_paths || [];
                    var esc = function(t) { return $('<span>').text(t).html(); };
                    var html3 = '';
                    if (addIds.length) {
                        html3 += '<p class="wcp-ctx-suggest-head">Suggested — tick to add:</p><ul class="wcp-ctx-suggest-list">'
                            + addIds.map(function(id, i) {
                                return '<li><label class="wcp-ctx-suggest-row"><input type="checkbox" class="wcp-ctx-suggest-cb" checked data-id="' + id + '"> ' + esc(addLabels[i] || ('Context ' + id)) + '</label></li>';
                            }).join('') + '</ul>';
                    } else {
                        // Reachable: the model is told to return nothing rather than force a weak match, and
                        // pages the item already belongs to are not offered back.
                        html3 += '<p class="wcp-ctx-suggest-head">' + esc(r.message || 'No other pages or headings look like a clear match.') + '</p>';
                    }
                    if (curIds.length) {
                        html3 += '<p class="wcp-ctx-suggest-head">Currently associated — tick to remove:</p><ul class="wcp-ctx-suggest-list">'
                            + curIds.map(function(id, i) {
                                return '<li><label class="wcp-ctx-suggest-row"><input type="checkbox" class="wcp-ctx-remove-cb" data-id="' + id + '"> ' + esc(curLabels[i] || ('Context ' + id)) + '</label></li>';
                            }).join('') + '</ul>';
                    }
                    html3 += (addIds.length || curIds.length
                            ? '<button class="wcp-btn wcp-btn-primary wcp-btn-sm wcp-item-ai-accept-contexts" data-item-id="' + itemId + '" data-log-id="' + (r.log_action_id || '') + '" data-current="' + curIds.join(',') + '">Apply</button> '
                            : '')
                        + '<button class="wcp-edit-link wcp-item-ai-dismiss">Dismiss</button>';
                    $result.html(html3);
                } else if (action === 'suggest_subtopics') {
                    // Reuses the exact action_plan markup/classes (wcp-ap-add-step,
                    // wcp-ap-remove, wcp-ap-accept-items) so those existing handlers
                    // work unchanged — subtopics only ever become real items, never
                    // lightweight subtasks, so there's no "Add as subtasks" button.
                    var html2 = '<ol class="wcp-action-plan-list">';
                    (r.subtopics || []).forEach(function(topic, i) {
                        html2 += '<li class="wcp-action-plan-step" data-index="' + i + '">'
                            + '<div class="wcp-ap-title-row">'
                            + '<input class="wcp-ap-title" type="text" value="' + $('<span>').text(topic.title).html() + '">'
                            + '<button type="button" class="wcp-ap-remove wcp-edit-link">×</button>'
                            + '</div>'
                            + '<textarea class="wcp-ap-desc">' + $('<span>').text(topic.description || '').html() + '</textarea>'
                            + '</li>';
                    });
                    html2 += '</ol>'
                        + '<div class="wcp-ap-actions">'
                        + '<button type="button" class="wcp-ap-add-step wcp-edit-link">+ add subtopic</button>'
                        + '<button type="button" class="wcp-btn wcp-btn-primary wcp-btn-sm wcp-ap-accept-items" data-item-id="' + itemId + '">Add selected as items</button>'
                        + '<button type="button" class="wcp-edit-link wcp-item-ai-dismiss">Dismiss</button>'
                        + '</div>';
                    $result.html(html2);
                } else if (action === 'coach_item') {
                    // Plain, editable text — not a preview. The user edits raw
                    // Markdown here; nothing is created until "Add as items".
                    $result.html(
                        '<textarea class="wcp-coach-feedback" rows="7" style="width:100%;box-sizing:border-box;font-size:13px;">'
                        + $('<span>').text(r.feedback || '').html()
                        + '</textarea>'
                        + '<div style="margin-top:6px;">'
                        + '<button type="button" class="wcp-btn wcp-btn-primary wcp-btn-sm wcp-coach-add-items" data-item-id="' + itemId + '" data-page-id="' + $panel.data('page-id') + '">Add as items</button>'
                        + ' <button type="button" class="wcp-edit-link wcp-item-ai-dismiss">Dismiss</button>'
                        + '</div>'
                    );
                }
            },
            error: function() { $result.html('<em style="color:#c0392b;">Connection error</em>'); }
        });
    });

    // Action plan — add a blank step
    $(document).on('click', '.wcp-ap-add-step', function() {
        var $list = $(this).closest('.wcp-item-ai-result').find('.wcp-action-plan-list');
        var idx   = $list.find('.wcp-action-plan-step').length;
        $list.append(
            '<li class="wcp-action-plan-step" data-index="' + idx + '">'
            + '<div class="wcp-ap-title-row">'
            + '<input class="wcp-ap-title" type="text" placeholder="Step title…">'
            + '<button type="button" class="wcp-ap-remove wcp-edit-link">×</button>'
            + '</div>'
            + '<textarea class="wcp-ap-desc" placeholder="Brief detail or rationale…"></textarea>'
            + '</li>'
        );
        $list.find('.wcp-action-plan-step:last .wcp-ap-title').focus();
    });

    // Action plan — remove a step
    $(document).on('click', '.wcp-ap-remove', function() {
        $(this).closest('.wcp-action-plan-step').remove();
    });

    // Action plan — accept: add each step as a subtask
    $(document).on('click', '.wcp-ap-accept', function() {
        var $btn   = $(this);
        var itemId = $btn.data('item-id');
        var $steps = $btn.closest('.wcp-item-ai-result').find('.wcp-action-plan-step');
        var steps  = [];
        $steps.each(function() {
            var title = $(this).find('.wcp-ap-title').val().trim();
            if (title) steps.push(title);
        });
        if (!steps.length) return;

        $btn.prop('disabled', true).text('Adding…');

        // Add subtasks sequentially to preserve order
        function addNext(i) {
            if (i >= steps.length) {
                $btn.closest('.wcp-item-ai-panel').slideUp(120);
                location.reload();
                return;
            }
            $.ajax({
                url: wcpThemeData.restUrl + '/items/' + itemId + '/subtasks',
                method: 'POST',
                contentType: 'application/json',
                data: JSON.stringify({ title: steps[i] }),
                beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
                success: function() { addNext(i + 1); },
                error: function() { addNext(i + 1); }
            });
        }
        addNext(0);
    });

    // Action plan — accept: create each step as a nested child item (post_parent)
    $(document).on('click', '.wcp-ap-accept-items', function() {
        var $btn   = $(this);
        var itemId = $btn.data('item-id');
        var $steps = $btn.closest('.wcp-item-ai-result').find('.wcp-action-plan-step');
        var steps  = [];
        $steps.each(function() {
            var title = $(this).find('.wcp-ap-title').val().trim();
            var desc  = $(this).find('.wcp-ap-desc').val().trim();
            if (title) steps.push({ title: title, content: desc });
        });
        if (!steps.length) return;

        $btn.prop('disabled', true).text('Adding…');

        function addNext(i) {
            if (i >= steps.length) {
                $btn.closest('.wcp-item-ai-panel').slideUp(120);
                location.reload();
                return;
            }
            var payload = { title: steps[i].title, post_parent: itemId };
            if (steps[i].content) payload.content = steps[i].content;
            $.ajax({
                url: wcpThemeData.restUrl + '/items/create',
                method: 'POST',
                contentType: 'application/json',
                data: JSON.stringify(payload),
                beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
                success: function() { addNext(i + 1); },
                error: function() { addNext(i + 1); }
            });
        }
        addNext(0);
    });

    // Find references for item — accept selected proposals. Same
    // /ai/proposals/decide contract the AI assistant widget already uses
    // for this exact create_items proposal shape, just called from the
    // item panel instead.
    $(document).on('click', '.wcp-fri-accept', function() {
        var $btn = $(this);
        var batchId = $btn.data('batch-id');
        var selectedIds = $btn.closest('.wcp-item-ai-result').find('.wcp-fri-cb:checked').map(function() {
            return $(this).data('proposal-id');
        }).get();
        if (!selectedIds.length) return;

        $btn.prop('disabled', true).text('Adding…');

        $.ajax({
            url: wcpThemeData.restUrl + '/ai/proposals/decide',
            method: 'POST',
            data: { batch_id: batchId, decision: 'accept', selected_proposal_ids: selectedIds },
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(response) {
                if (response.success) {
                    // A batch can succeed overall while single references
                    // fail; say which, rather than reloading as if all went in.
                    if (response.errors && response.errors.length) {
                        alert((response.message || 'Some references were not added.') + '\n\n'
                            + response.errors.map(function(e) { return '• ' + e.error; }).join('\n'));
                    }
                    $btn.closest('.wcp-item-ai-panel').slideUp(120);
                    location.reload();
                } else {
                    $btn.prop('disabled', false).text('Add selected');
                    alert(response.message || 'Could not add references.');
                }
            },
            error: function() {
                $btn.prop('disabled', false).text('Add selected');
                alert('Connection error.');
            }
        });
    });

    // Coach me — step 2: send the (possibly edited) coaching text back to be
    // turned into a proposal batch, rendered via wcpRenderCoachItems above.
    $(document).on('click', '.wcp-coach-add-items', function() {
        var $btn    = $(this);
        var itemId  = $btn.data('item-id');
        var pageId  = $btn.data('page-id');
        var $result = $btn.closest('.wcp-item-ai-result');
        var feedback = $result.find('.wcp-coach-feedback').val().trim();
        if (!feedback) return;

        $btn.prop('disabled', true).text('Thinking…');
        $.ajax({
            url: wcpThemeData.restUrl + '/items/' + itemId + '/ai',
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({ action: 'coach_item_to_items', feedback: feedback, page_id: pageId }),
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(r) {
                if (r.success) {
                    wcpRenderCoachItems($result, r);
                } else {
                    $btn.prop('disabled', false).text('Add as items');
                    alert(r.message || 'Could not extract items from that feedback.');
                }
            },
            error: function(xhr) {
                $btn.prop('disabled', false).text('Add as items');
                var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'Connection error.';
                alert(msg);
            }
        });
    });

    // Coach me — accept selected proposed items. Same /ai/proposals/decide
    // contract as .wcp-fri-accept above.
    $(document).on('click', '.wcp-coach-accept-items', function() {
        var $btn = $(this);
        var batchId = $btn.data('batch-id');
        var selectedIds = $btn.closest('.wcp-item-ai-result').find('.wcp-coach-cb:checked').map(function() {
            return $(this).data('proposal-id');
        }).get();
        if (!selectedIds.length) return;

        $btn.prop('disabled', true).text('Adding…');

        $.ajax({
            url: wcpThemeData.restUrl + '/ai/proposals/decide',
            method: 'POST',
            data: { batch_id: batchId, decision: 'accept', selected_proposal_ids: selectedIds },
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(response) {
                if (response.success) {
                    $btn.closest('.wcp-item-ai-panel').slideUp(120);
                    location.reload();
                } else {
                    $btn.prop('disabled', false).text('Add selected');
                    alert(response.message || 'Could not add items.');
                }
            },
            error: function() {
                $btn.prop('disabled', false).text('Add selected');
                alert('Connection error.');
            }
        });
    });

    // Action plan from context — generate plan using selected RAG pages
    $(document).on('click', '.wcp-apc-generate', function() {
        var $btn    = $(this);
        var itemId  = $btn.data('item-id');
        var $result = $btn.closest('.wcp-item-ai-result');
        var pageIds = [];
        $result.find('.wcp-apc-page-cb:checked').each(function() {
            pageIds.push(parseInt($(this).data('page-id'), 10));
        });
        if (!pageIds.length) return;

        $btn.prop('disabled', true).text('Generating…');

        $.ajax({
            url: wcpThemeData.restUrl + '/items/' + itemId + '/ai',
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({ action: 'action_plan_from_context', context_page_ids: pageIds }),
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(r) {
                if (!r.success) {
                    $result.html('<em style="color:#c0392b;">' + (r.message || 'Error generating plan') + '</em>');
                    return;
                }
                var note = (r.context_titles && r.context_titles.length)
                    ? '<p style="font-size:11px;color:#888;margin:0 0 6px;">Using: '
                        + r.context_titles.map(function(t) { return $('<span>').text(t).html(); }).join(', ')
                        + '</p>'
                    : '';
                var html = note + '<ol class="wcp-action-plan-list">';
                r.steps.forEach(function(step, i) {
                    html += '<li class="wcp-action-plan-step" data-index="' + i + '">'
                        + '<div class="wcp-ap-title-row">'
                        + '<input class="wcp-ap-title" type="text" value="' + $('<span>').text(step.title).html() + '">'
                        + '<button type="button" class="wcp-ap-remove wcp-edit-link">×</button>'
                        + '</div>'
                        + '<textarea class="wcp-ap-desc">' + $('<span>').text(step.description || '').html() + '</textarea>'
                        + '</li>';
                });
                html += '</ol>'
                    + '<div class="wcp-ap-actions">'
                    + '<button type="button" class="wcp-ap-add-step wcp-edit-link">+ add step</button>'
                    + '<button type="button" class="wcp-btn wcp-btn-primary wcp-btn-sm wcp-ap-accept" data-item-id="' + itemId + '">Add as subtasks</button>'
                    + '<button type="button" class="wcp-btn wcp-btn-sm wcp-ap-accept-items" data-item-id="' + itemId + '">Add as nested items</button>'
                    + '<button type="button" class="wcp-edit-link wcp-item-ai-dismiss">Dismiss</button>'
                    + '</div>';
                $result.html(html);
            },
            error: function() { $result.html('<em style="color:#c0392b;">Connection error</em>'); }
        });
    });

    // Accept improved phrasing
    // Run a freeform item instruction and show the result as a rewrite proposal.
    $(document).on('click', '.wcp-freeform-run', function() {
        var $btn    = $(this);
        var itemId  = $btn.data('item-id');
        var $result = $btn.closest('.wcp-item-ai-result');
        var prompt  = $result.find('.wcp-freeform-prompt').val().trim();
        if (!prompt) { $result.find('.wcp-freeform-prompt').focus(); return; }

        $result.html('<em style="color:#aaa;font-size:12px;">Thinking…</em>');
        $.ajax({
            url: wcpThemeData.restUrl + '/items/' + itemId + '/ai',
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({ action: 'freeform', prompt: prompt }),
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(r) {
                if (!r.success || !r.proposal) { $result.html('<em style="color:#c0392b;">Error</em>'); return; }
                wcpRenderDescProposal($result, itemId, r.proposal.content || '');
            },
            error: function(xhr) {
                var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'Error';
                $result.html('<em style="color:#c0392b;">' + $('<span>').text(msg).html() + '</em>');
            }
        });
    });

    $(document).on('click', '.wcp-fri-search', function() {
        var $btn    = $(this);
        var itemId  = $btn.data('item-id');
        var $result = $btn.closest('.wcp-item-ai-result');
        var $panel  = $btn.closest('.wcp-item-ai-panel');
        var query   = $result.find('.wcp-fri-query-input').val().trim();
        if (!query) { $result.find('.wcp-fri-query-input').focus(); return; }
        // Read before the panel is replaced with the "Searching…" placeholder.
        var provider = $result.find('.wcp-fri-provider').val() || 'exa';
        try { localStorage.setItem('wcpRefProvider', provider); } catch (err) {}

        $result.html('<em style="color:#aaa;font-size:12px;">Searching…</em>');
        $.ajax({
            url: wcpThemeData.restUrl + '/items/' + itemId + '/ai',
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({ action: 'find_references_for_item', page_id: $panel.data('page-id'), query: query, phrase: $btn.data('phrase') || '', phrase_start: $btn.data('start') || 0, provider: provider }),
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(r) {
                if (!r.success) { $result.html('<em style="color:#c0392b;">' + (r.message || 'Error') + '</em>'); return; }
                wcpRenderFriResults($result, r);
            },
            error: function(xhr) {
                var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'Connection error';
                $result.html('<em style="color:#c0392b;">' + msg + '</em>');
            }
        });
    });

    $(document).on('click', '.wcp-item-ai-accept', function() {
        var $btn  = $(this);
        var id    = $btn.data('item-id');
        var title = $btn.data('title');
        var content = $btn.data('content');
        updateItem(id, { title: title, content: content });
        var $row = $btn.closest('.wcp-item-row');
        $row.find('.wcp-item-title').text(title);
        $btn.closest('.wcp-item-ai-panel').slideUp(120);
    });

    // Add AI-suggested subtasks
    $(document).on('click', '.wcp-item-ai-add-subtasks', function() {
        var $btn   = $(this);
        var itemId = $btn.data('item-id');
        var $panel = $btn.closest('.wcp-item-ai-panel');
        $btn.find('.wcp-ai-sub-cb:checked').each(function() {
            var title = $(this).data('title');
            $.ajax({
                url: wcpThemeData.restUrl + '/items/' + itemId + '/subtasks',
                method: 'POST', contentType: 'application/json',
                data: JSON.stringify({ title: title }),
                beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); }
            });
        });
        // Also collect from the actual checkboxes in the result
        $panel.find('.wcp-ai-sub-cb:checked').each(function() {
            var title = $(this).data('title');
            $.ajax({
                url: wcpThemeData.restUrl + '/items/' + itemId + '/subtasks',
                method: 'POST', contentType: 'application/json',
                data: JSON.stringify({ title: title }),
                beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); }
            });
        });
        $panel.slideUp(120);
        location.reload();
    });

    // Apply suggested contexts
    $(document).on('click', '.wcp-item-ai-accept-contexts', function() {
        var $btn   = $(this);
        var itemId = $btn.data('item-id');
        var $row   = $btn.closest('.wcp-item-row');

        // Only the ticked suggestions are applied.
        var $cbs = $btn.closest('.wcp-item-ai-result').find('.wcp-ctx-suggest-cb');
        var suggested = $cbs.filter(':checked').map(function() { return parseInt($(this).attr('data-id'), 10); }).get();
        var unticked  = $cbs.not(':checked').map(function() { return parseInt($(this).attr('data-id'), 10); }).get();
        var removed   = $btn.closest('.wcp-item-ai-result').find('.wcp-ctx-remove-cb:checked').map(function() { return parseInt($(this).attr('data-id'), 10); }).get();
        var existing  = ($row.data('context-ids') || '').toString().split(',').map(Number).filter(Boolean);
        // If the row's attribute is missing/stale, fall back to the server's current list so an update never detaches everything.
        if (!existing.length) { existing = ($btn.attr('data-current') || '').split(',').map(Number).filter(Boolean); }

        // /items/{id}/update REPLACES the whole context set, so the suggestion
        // has to be merged with what's already there. Sending only the suggested
        // id silently detached the item from every page it was already on.
        // Result = what the item has, minus anything ticked for removal, plus the ticked suggestions.
        var merged = existing.filter(function(id) { return removed.indexOf(id) === -1; });
        suggested.forEach(function(id) {
            if (merged.indexOf(id) === -1) { merged.push(id); }
        });

        if (!suggested.length && !removed.length) { $btn.closest('.wcp-item-ai-panel').slideUp(120); return; }

        updateItem(itemId, { contexts: merged }).done(function() {
            // Record which suggestions were accepted/dismissed (AI decision log), when the server gave a log id.
            var logId = $btn.attr('data-log-id');
            if (logId && typeof wcpBrainstormLogDecisions === 'function') { wcpBrainstormLogDecisions(logId, suggested, unticked); }
            // Keep the DOM in step with the server: the context picker preselects
            // from this attribute and caches its tree after the first open, so
            // without both of these it keeps showing the pre-Apply state.
            $row.data('context-ids', merged.join(','));
            $row.attr('data-context-ids', merged.join(','));
            $row.find('.wcp-item-context-tree').empty();
        });

        $btn.closest('.wcp-item-ai-panel').slideUp(120);
    });

    // Delegate to Hermes agent: submit instruction + files as multipart
    $(document).on('click', '.wcp-delegate-send', function() {
        var $btn    = $(this);
        var itemId  = $btn.data('item-id');
        var $result = $btn.closest('.wcp-item-ai-result');
        var instruction = $result.find('.wcp-delegate-instruction').val().trim();
        var fileInput   = $result.find('.wcp-delegate-files')[0];

        if (!instruction) {
            $result.find('.wcp-delegate-instruction').focus();
            return;
        }

        var fd = new FormData();
        fd.append('instruction', instruction);
        if (fileInput && fileInput.files) {
            for (var i = 0; i < fileInput.files.length; i++) {
                fd.append('files[]', fileInput.files[i]);
            }
        }

        $btn.prop('disabled', true).text('Delegating…');

        $.ajax({
            url: wcpThemeData.delegationRestUrl + '/items/' + itemId + '/delegate',
            method: 'POST',
            data: fd,
            processData: false,
            contentType: false,
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(r) {
                if (!r.success) {
                    $result.html('<em style="color:#c0392b;">' + $('<span>').text(r.message || 'Error').html() + '</em>');
                    return;
                }
                var html = '<p style="font-size:12px;margin:0;">Delegated <strong>(pending)</strong> — ID ' + $('<span>').text(r.delegation.id).html() + '</p>';
                if (!r.telegram_sent) {
                    html += '<p style="font-size:12px;color:#b7791f;margin:4px 0 0;">Created, but Telegram notification failed: '
                        + $('<span>').text(r.telegram_error || 'unknown error').html() + '</p>';
                }
                $result.html(html);
                setTimeout(function() { location.reload(); }, 1500);
            },
            error: function(xhr) {
                var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'Connection error';
                $result.html('<em style="color:#c0392b;">' + $('<span>').text(msg).html() + '</em>');
            }
        });
    });

    // Answer an agent's clarification question
    $(document).on('click', '.wcp-delegation-answer-send', function() {
        var $btn         = $(this);
        var delegationId = $btn.data('delegation-id');
        var questionId   = $btn.data('question-id');
        var $question    = $btn.closest('.wcp-delegation-question');
        var answer       = $question.find('.wcp-delegation-answer-input').val().trim();

        if (!answer) {
            $question.find('.wcp-delegation-answer-input').focus();
            return;
        }

        $btn.prop('disabled', true).text('Sending…');

        $.ajax({
            url: wcpThemeData.delegationRestUrl + '/delegations/' + delegationId + '/answer',
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({ question_id: questionId, answer: answer }),
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function() { location.reload(); },
            error: function() {
                $btn.prop('disabled', false).text('Send answer');
            }
        });
    });

    // Dismiss any AI result
    $(document).on('click', '.wcp-item-ai-dismiss', function() {
        var $panel = $(this).closest('.wcp-item-ai-panel');
        $panel.find('.wcp-item-ai-result').hide().empty();
        $panel.find('.wcp-item-ai-chip').removeClass('active');
    });

    // ==========================================================================
    // Inline context picker
    // ==========================================================================

    $(document).on('click', '.wcp-item-context-btn', function() {
        var itemId   = $(this).data('item-id');
        var $row     = $(this).closest('.wcp-item-row');
        var $panel   = $row.find('.wcp-item-context-panel');
        var $tree    = $panel.find('.wcp-item-context-tree');

        $panel.slideToggle(120);

        // Lazy-load tree on first open
        if ($panel.is(':hidden') || $tree.find('ul').length > 0) return;

        var preselectedIds = ($row.data('context-ids') || '').toString().split(',').map(Number).filter(Boolean);

        $.ajax({
            url: wcpThemeData.restUrl + '/contexts/tree',
            method: 'GET',
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(response) {
                if (!response.success) return;
                $tree.html('<ul class="wcp-context-tree"></ul>');
                var $ul = $tree.find('ul');
                renderItemContextTree(response.tree, $ul, preselectedIds);
            }
        });
    });

    function renderItemContextTree(nodes, $container, preselectedIds) {
        nodes.forEach(function(node) {
            var $li = $('<li>');
            var $label = $('<label class="wcp-item-ctx-label">');
            var checked = preselectedIds.indexOf(node.term_id) !== -1;
            var $cb = $('<input type="checkbox">').val(node.term_id).prop('checked', checked);
            $label.append($cb).append($('<span>').text(' ' + node.name));
            $li.append($label);
            if (node.children && node.children.length) {
                var $ul = $('<ul>');
                $li.append($ul);
                renderItemContextTree(node.children, $ul, preselectedIds);
            }
            $container.append($li);
        });
    }

    // Auto-save context on checkbox change
    $(document).on('change', '.wcp-item-context-panel input[type="checkbox"]', function() {
        var $panel  = $(this).closest('.wcp-item-context-panel');
        var itemId  = $panel.data('item-id');
        var ids     = $panel.find('input:checked').map(function() { return parseInt($(this).val()); }).get();
        updateItem(itemId, { contexts: ids });
        // Update data attr for future opens
        $panel.closest('.wcp-item-row').data('context-ids', ids.join(','));
    });

    // ==========================================================================
    // Inline tag editor
    // ==========================================================================

    $(document).on('click', '.wcp-item-tag-btn', function() {
        $(this).closest('.wcp-item-row').find('.wcp-item-tag-panel').slideToggle(120);
    });

    function getItemTags($row) {
        return $row.find('.wcp-item-tag-pill').map(function() {
            return $(this).contents().filter(function() { return this.nodeType === 3; }).text().trim();
        }).get().filter(Boolean);
    }

    $(document).on('submit', '.wcp-item-tag-form', function(e) {
        e.preventDefault();
        var $form  = $(this);
        var $input = $form.find('.wcp-item-tag-input');
        var tag    = $input.val().trim();
        var itemId = $form.data('item-id');
        if (!tag) return;

        var $row   = $form.closest('.wcp-item-row');
        var $pills = $row.find('.wcp-item-tag-pills');
        var existing = getItemTags($row);
        if (existing.indexOf(tag) !== -1) { $input.val(''); return; }

        // Append pill
        var $pill = $('<span class="wcp-item-tag-pill">')
            .text(tag + ' ')
            .append($('<button type="button" class="wcp-item-tag-remove wcp-edit-link">').text('×').data('tag', tag).data('item-id', itemId));
        $pills.append($pill);
        $input.val('');

        var allTags = getItemTags($row);
        updateItem(itemId, { tags: allTags });
        $row.data('tags', allTags.join(','));
    });

    $(document).on('click', '.wcp-item-tag-remove', function() {
        var itemId = $(this).data('item-id');
        var $row   = $(this).closest('.wcp-item-row');
        $(this).closest('.wcp-item-tag-pill').remove();
        var allTags = getItemTags($row);
        updateItem(itemId, { tags: allTags });
        $row.data('tags', allTags.join(','));
    });

    // ==========================================================================
    // Subitems (real nested items, any type) — "+ subitem" on every item row
    // ==========================================================================

    // Toggle add-form
    $(document).on('click', '.wcp-subitem-add-btn', function() {
        var $section = $(this).closest('.wcp-item-row').find('.wcp-subtask-section');
        var $form = $section.find('.wcp-subitem-add-form');
        $form.slideToggle(120, function() {
            if ($form.is(':visible')) $form.find('.wcp-subitem-input').focus();
        });
    });

    $(document).on('click', '.wcp-subitem-add-cancel', function() {
        var $form = $(this).closest('.wcp-subitem-add-form');
        $form.slideUp(120);
        $form.find('.wcp-subitem-input').val('');
    });

    // Submit new subitem — a real item (post_parent set), created via the
    // same /items/create endpoint the page/heading quick-add forms use.
    // The backend inherits context/tags from the parent when none are given.
    $(document).on('submit', '.wcp-subitem-add-form', function(e) {
        e.preventDefault();
        var $form   = $(this);
        var itemId  = $form.data('item-id');
        var title   = $form.find('.wcp-subitem-input').val().trim();
        var itemType = $form.find('select[name="item_type"]').val();
        var $submit = $form.find('button[type="submit"]');

        if (!title) return;
        $submit.prop('disabled', true).text('Adding…');

        $.ajax({
            url: wcpThemeData.restUrl + '/items/create',
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({ title: title, item_type: itemType, post_parent: itemId }),
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(response) {
                if (response.success) {
                    location.reload();
                } else {
                    alert(response.message || 'Could not add subitem.');
                    $submit.prop('disabled', false).text('Add');
                }
            },
            error: function() {
                alert('Connection error.');
                $submit.prop('disabled', false).text('Add');
            }
        });
    });

    // ==========================================================================
    // Checklist subtasks (_wcp_subtasks) — toggle/delete only; the manual add
    // form is retired in favor of "+ subitem" above, but the "Add subtasks"
    // AI chip (below) still populates this list, so it stays wired up.
    // ==========================================================================

    // Toggle done
    $(document).on('change', '.wcp-subtask-checkbox', function() {
        var $cb        = $(this);
        var itemId     = $cb.data('item-id');
        var subtaskId  = $cb.data('subtask-id');
        var $row       = $cb.closest('.wcp-subtask-row');

        $.ajax({
            url: wcpThemeData.restUrl + '/items/' + itemId + '/subtasks/' + subtaskId + '/toggle',
            method: 'POST',
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(response) {
                if (response.success) {
                    $row.toggleClass('wcp-subtask-done', response.done);
                    $cb.prop('checked', response.done);
                }
            },
            error: function() { $cb.prop('checked', !$cb.prop('checked')); } // revert on fail
        });
    });

    // Delete subtask
    $(document).on('click', '.wcp-subtask-delete', function() {
        var $btn      = $(this);
        var itemId    = $btn.data('item-id');
        var subtaskId = $btn.data('subtask-id');
        var $row      = $btn.closest('.wcp-subtask-row');

        $.ajax({
            url: wcpThemeData.restUrl + '/items/' + itemId + '/subtasks/' + subtaskId,
            method: 'DELETE',
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(response) {
                if (response.success) $row.fadeOut(150, function() { $(this).remove(); });
            }
        });
    });

    // ==========================================================================
    // Subpage creation
    // ==========================================================================

    $(document).on('click', '#wcp-btn-new-subpage', function() {
        var $form = $('#wcp-create-subpage-form');
        $form.slideToggle(150, function() {
            if ($form.is(':visible')) $form.find('.wcp-quick-title').focus();
        });
    });

    $(document).on('click', '#wcp-btn-cancel-subpage', function() {
        var $form = $('#wcp-create-subpage-form');
        $form.slideUp(150);
        $form[0].reset();
        $form.find('.wcp-quick-status').text('');
    });

    $(document).on('submit', '#wcp-create-subpage-form', function(e) {
        e.preventDefault();
        var $form   = $(this);
        var $btn    = $form.find('button[type="submit"]');
        var $status = $form.find('.wcp-quick-status');
        var pageId  = $form.find('input[name="page_id"]').val();
        var title   = $form.find('input[name="title"]').val().trim();

        if (!title) return;

        $btn.prop('disabled', true).text('Creating...');
        $status.removeClass('error').text('');

        $.ajax({
            url: wcpThemeData.restUrl + '/pages/create',
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({ parent_id: parseInt(pageId, 10), title: title }),
            beforeSend: function(xhr) {
                xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce);
            },
            success: function(response) {
                if (response.success && response.page_url) {
                    window.location.href = response.page_url;
                }
            },
            error: function(xhr) {
                $btn.prop('disabled', false).text('Create subpage');
                $status.addClass('error').text(xhr.responseJSON?.message || 'Error creating subpage.');
            }
        });
    });

    // ==========================================================================
    // Heading Management
    // ==========================================================================

    // Create Heading
    function createHeading(pageId, title, content) {
        $.ajax({
            url: wcpThemeData.restUrl + '/headings/create',
            method: 'POST',
            data: {
                parent_id: pageId,
                parent_type: 'page',
                title: title,
                content: content
            },
            beforeSend: function(xhr) {
                xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce);
            },
            success: function(response) {
                if (response.success) {
                    location.reload(); // Reload to show new heading
                }
            },
            error: function(xhr) {
                alert('Error creating heading: ' + (xhr.responseJSON?.message || 'Unknown error'));
            }
        });
    }

    // ==========================================================================
    // Heading creation form
    // ==========================================================================

    // ==========================================================================
    // Sidebar nav — collapsible subpages
    // ==========================================================================

    $(document).on('click', '.wcp-nav-toggle', function() {
        var $btn      = $(this);
        var $children = $btn.closest('li').find('> .wcp-nav-children');
        var open      = $children.is(':visible');
        $children.slideToggle(150);
        $btn.text(open ? '▸' : '▾').attr('aria-expanded', !open);
    });

    // ==========================================================================
    // Page notes inline editor
    // ==========================================================================

    // ==========================================================================
    // Collapsible sections: page content + notes (state persisted in localStorage)
    // ==========================================================================

    function sectionKey(section, pageId) {
        return 'wcp_section_' + section + '_' + pageId;
    }

    function applySectionState(section, pageId, animate) {
        var stored = localStorage.getItem(sectionKey(section, pageId));
        var hidden  = stored === 'hidden';
        var $body   = $('[data-section="' + section + '"][data-page-id="' + pageId + '"]').find('.wcp-section-body');
        var $btn    = $('.wcp-toggle-section[data-section="' + section + '"][data-page-id="' + pageId + '"]');

        if (hidden) {
            animate ? $body.slideUp(150) : $body.hide();
            $btn.text('show');
        } else {
            animate ? $body.slideDown(150) : $body.show();
            $btn.text('hide');
        }
    }

    // Initialise on load (no animation)
    $('[data-section]').each(function() {
        var section = $(this).data('section');
        var pageId  = $(this).data('page-id');
        if (section && pageId) applySectionState(section, pageId, false);
    });

    $(document).on('click', '.wcp-toggle-section', function() {
        var section = $(this).data('section');
        var pageId  = $(this).data('page-id');
        var stored  = localStorage.getItem(sectionKey(section, pageId));
        localStorage.setItem(sectionKey(section, pageId), stored === 'hidden' ? 'visible' : 'hidden');
        applySectionState(section, pageId, true);
    });

    // ==========================================================================
    // Page notes inline editor
    // ==========================================================================

    $(document).on('click', '.wcp-page-notes-edit, .wcp-page-notes-placeholder', function() {
        var $wrap = $(this).closest('.wcp-page-notes-wrap');
        $wrap.find('.wcp-page-notes-display').hide();
        $wrap.find('.wcp-page-notes-editor').show();
        $wrap.find('.wcp-page-notes-textarea').focus();
    });

    $(document).on('click', '.wcp-page-notes-cancel', function() {
        var $wrap = $(this).closest('.wcp-page-notes-wrap');
        $wrap.find('.wcp-page-notes-editor').hide();
        $wrap.find('.wcp-page-notes-display').show();
        $wrap.find('.wcp-page-notes-status').text('');
    });

    $(document).on('click', '.wcp-page-notes-save', function() {
        var $wrap   = $(this).closest('.wcp-page-notes-wrap');
        var pageId  = $wrap.data('page-id');
        var notes   = $wrap.find('.wcp-page-notes-textarea').val();
        var $btn    = $(this);
        var $status = $wrap.find('.wcp-page-notes-status');

        $btn.prop('disabled', true).text('Saving…');

        $.ajax({
            url: wcpThemeData.restUrl + '/pages/' + pageId + '/notes',
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({ notes: notes }),
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(response) {
                var $display = $wrap.find('.wcp-page-notes-display');
                if (notes) {
                    // Escape via a text node, then convert newlines to <br> so
                    // multiline notes render as they were typed — never inject raw HTML.
                    var escaped = $('<div>').text(notes).html().replace(/\r\n|\r|\n/g, '<br>');
                    $display.html(escaped);
                } else {
                    $display.empty().append(
                        $('<span class="wcp-page-notes-placeholder">').text('Add notes…')
                    );
                }
                $display.toggleClass('wcp-page-notes-empty', !notes);
                $wrap.find('.wcp-page-notes-editor').hide();
                $display.show();
                $btn.prop('disabled', false).text('Save');
            },
            error: function() {
                $status.text('Could not save — please try again.');
                $btn.prop('disabled', false).text('Save');
            }
        });
    });

    // ==========================================================================
    // Page content + AI mission inline editors (same pattern as page notes)
    // ==========================================================================

    $(document).on('click', '.wcp-inline-edit-btn, .wcp-inline-edit-placeholder', function() {
        var $wrap = $(this).closest('.wcp-inline-edit');
        $wrap.find('.wcp-inline-edit-display').hide();
        $wrap.find('.wcp-inline-edit-editor').show();
        $wrap.find('.wcp-inline-edit-textarea').focus();
    });

    $(document).on('click', '.wcp-inline-edit-cancel', function() {
        var $wrap = $(this).closest('.wcp-inline-edit');
        $wrap.find('.wcp-inline-edit-editor').hide();
        $wrap.find('.wcp-inline-edit-display').show();
        $wrap.find('.wcp-inline-edit-status').text('');
    });

    $(document).on('click', '.wcp-inline-edit-save', function() {
        var $wrap   = $(this).closest('.wcp-inline-edit');
        var field   = $wrap.data('field'); // 'content' | 'mission'
        var pageId  = $wrap.data('page-id');
        var text    = $wrap.find('.wcp-inline-edit-textarea').val();
        var $btn    = $(this);
        var $status = $wrap.find('.wcp-inline-edit-status');
        var payload = {};
        payload[field] = text;

        $btn.prop('disabled', true).text('Saving…');

        $.ajax({
            url: wcpThemeData.restUrl + '/pages/' + pageId + '/' + field,
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify(payload),
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(response) {
                var $display = $wrap.find('.wcp-inline-edit-display');
                var saved    = response[field] || '';
                var empty    = $.trim(saved) === '';
                if (empty) {
                    $display.empty().append($('<span class="wcp-inline-edit-placeholder">')
                        .text(field === 'mission' ? 'Set an AI mission for this page…' : 'Add page content…'));
                } else if (field === 'content') {
                    // Server-rendered (the_content, kses-filtered) HTML.
                    $display.html(response.html);
                } else {
                    // Mission is plain text: escape, then keep line breaks.
                    $display.html($('<div>').text(saved).html().replace(/\r\n|\r|\n/g, '<br>'));
                }
                $display.toggleClass('wcp-page-notes-empty', empty);
                $wrap.find('.wcp-inline-edit-textarea').val(saved);
                $wrap.find('.wcp-inline-edit-editor').hide();
                $display.show();
                $status.text('');
                $btn.prop('disabled', false).text('Save');
            },
            error: function() {
                $status.text('Could not save — please try again.');
                $btn.prop('disabled', false).text('Save');
            }
        });
    });

    // ==========================================================================
    // Researcher-mode writing mode: prose paragraphs with highlightable phrases
    // ==========================================================================

    // Render a paragraph from its raw text + known phrase items: each phrase's
    // first occurrence is wrapped in <mark>; phrases no longer found in the text
    // are listed below as "detached" rather than dropped.
    function wcpRenderWritingParagraph($p) {
        var raw     = String($p.data('raw') || '');
        var phrases = $p.data('phrases') || [];
        var $wrap   = $p.closest('.wcp-writing-wrap');
        var spans = [], detached = [];

        phrases.forEach(function(ph) {
            var idx = ph.text ? raw.toLowerCase().indexOf(ph.text.toLowerCase()) : -1;
            // Prefer the stored offset when the text still sits there.
            if (ph.text && raw.substr(ph.start, ph.text.length).toLowerCase() === ph.text.toLowerCase()) { idx = ph.start; }
            var end = idx + (ph.text ? ph.text.length : 0);
            var overlaps = spans.some(function(sp) { return idx < sp.end && end > sp.start; });
            if (idx < 0 || overlaps) { detached.push(ph); return; }
            spans.push({ start: idx, end: end, ph: ph });
        });
        spans.sort(function(a, b) { return a.start - b.start; });

        $p.empty();
        var pos = 0;
        spans.forEach(function(sp) {
            $p.append(document.createTextNode(raw.slice(pos, sp.start)));
            $p.append($('<mark class="wcp-phrase">').attr('data-phrase-id', sp.ph.id)
                .attr('title', sp.ph.refs.length + ' reference' + (sp.ph.refs.length === 1 ? '' : 's'))
                .text(raw.slice(sp.start, sp.end)));
            pos = sp.end;
        });
        $p.append(document.createTextNode(raw.slice(pos)));

        var $d = $wrap.find('.wcp-writing-detached').empty();
        if (detached.length) {
            $d.append($('<span>').text('Detached phrases: '));
            detached.forEach(function(ph, i) {
                if (i) { $d.append(document.createTextNode(', ')); }
                $d.append($('<span class="wcp-phrase-detached">').text(ph.text));
            });
        }
    }

    $('.wcp-writing-paragraph').each(function() { wcpRenderWritingParagraph($(this)); });

    // Click a highlighted phrase to list the references saved against it (built
    // with .text()/attr only — titles and URLs come from saved content).
    $(document).on('click', '.wcp-phrase', function() {
        var $mark = $(this);
        var $wrap = $mark.closest('.wcp-writing-wrap');
        var $box  = $wrap.find('.wcp-phrase-refs');
        if ($box.length && $box.data('phrase-id') === $mark.data('phrase-id')) { $box.remove(); return; }
        $box.remove();
        var phrases = $wrap.find('.wcp-writing-paragraph').data('phrases') || [];
        var ph = phrases.filter(function(p) { return String(p.id) === String($mark.data('phrase-id')); })[0];
        if (!ph) { return; }
        $box = $('<div class="wcp-phrase-refs">').data('phrase-id', $mark.data('phrase-id'));
        $box.append($('<div class="wcp-phrase-refs-title">').text('References for \u201c' + ph.text + '\u201d'));
        if (!ph.refs.length) {
            $box.append($('<div class="wcp-phrase-refs-empty">').text('None saved yet.'));
        } else {
            var $ul = $('<ul>').appendTo($box);
            ph.refs.forEach(function(r) {
                var $li = $('<li>').append($('<span class="wcp-phrase-refs-pred">').text(r.predicate + ' '));
                if (/^https?:\/\//i.test(r.url)) {
                    $li.append($('<a target="_blank" rel="noopener">').attr('href', r.url).text(r.title));
                } else {
                    $li.append(document.createTextNode(r.title));
                }
                $ul.append($li);
            });
        }
        $wrap.find('.wcp-writing-hint').before($box);
    });

    // Toggle writing mode on an item (top-level, researcher mode only).
    $(document).on('click', '.wcp-writing-toggle', function() {
        var $btn = $(this);
        var on   = $btn.data('on') === 1 || $btn.data('on') === '1';
        $btn.prop('disabled', true);
        updateItem($btn.data('item-id'), { writing_mode: on ? 0 : 1 })
            .done(function() { location.reload(); })
            .fail(function(xhr) {
                $btn.prop('disabled', false);
                window.alert((xhr.responseJSON && xhr.responseJSON.message) || 'Could not change writing mode.');
            });
    });

    // [edit text]: edit the paragraph's source (the title when there is no
    // description, otherwise the description) with the normal inline editors, then
    // re-render the paragraph from the saved text.
    $(document).on('click', '.wcp-writing-edit', function() {
        var $wrap = $(this).closest('.wcp-writing-wrap');
        var $p    = $wrap.find('.wcp-writing-paragraph');
        var $row  = $wrap.closest('.wcp-item-row');
        wcpHidePhraseFab();

        if ($p.data('source') === 'title') {
            var $title = $row.find('.wcp-item-title');
            $wrap.hide();
            $row.one('wcp:title-saved', function() {
                $title.addClass('wcp-writing-hidden');
                $p.data('raw', $title.text());
                wcpRenderWritingParagraph($p);
                $wrap.show();
            });
            $title.removeClass('wcp-writing-hidden').trigger('click');
            return;
        }

        var $span = $wrap.siblings('.wcp-item-description').first();
        $wrap.hide();
        $span.removeClass('wcp-writing-hidden').trigger('click');
        // saveDesc updates the span's data-raw on blur; re-render from it afterwards.
        $span.next('.wcp-item-description-edit').one('blur', function() {
            setTimeout(function() {
                $span.addClass('wcp-writing-hidden');
                $p.data('raw', $span.data('raw'));
                wcpRenderWritingParagraph($p);
                $wrap.show();
            }, 0);
        });
    });

    // Highlighting text in a paragraph offers "Find references" for that phrase.
    var $phraseFab = null;
    function wcpHidePhraseFab() { if ($phraseFab) { $phraseFab.remove(); $phraseFab = null; } }

    // Document-level (not delegated to the paragraph): a drag-selection often
    // finishes with the pointer just outside the paragraph element.
    $(document).on('mouseup keyup', function(e) {
        if ($(e.target).closest('.wcp-phrase-fab').length) { return; }
        var sel = window.getSelection();
        wcpHidePhraseFab();
        if (!sel || sel.isCollapsed || !sel.rangeCount) { return; }
        var range  = sel.getRangeAt(0);
        var node   = range.commonAncestorContainer;
        var $p     = $(node.nodeType === 1 ? node : node.parentNode).closest('.wcp-writing-paragraph');
        var phrase = sel.toString().replace(/\s+/g, ' ').trim();
        if (!$p.length || !phrase) { return; }

        var pre = range.cloneRange();
        pre.selectNodeContents($p[0]);
        pre.setEnd(range.startContainer, range.startOffset);
        var start = pre.toString().length;

        var rect = range.getBoundingClientRect();
        $phraseFab = $('<button type="button" class="wcp-phrase-fab wcp-btn wcp-btn-primary wcp-btn-sm">Find references</button>')
            .css({ top: window.scrollY + rect.bottom + 6, left: window.scrollX + rect.left })
            .appendTo(document.body)
            .on('mousedown', function(e) { e.preventDefault(); }) // keep the selection
            .on('click', function() {
                var $row   = $p.closest('.wcp-item-row');
                var $panel = $row.find('.wcp-item-ai-panel').first();
                var $chip  = $panel.find('.wcp-item-ai-chip[data-action="find_references_for_item"]');
                wcpHidePhraseFab();
                if (!$chip.length) { return; }
                $panel.data({ phrase: phrase, 'phrase-start': start, 'phrase-fresh': true }).show();
                $chip.trigger('click');
            });
    });

    $(document).on('mousedown', function(e) {
        if ($phraseFab && !$(e.target).closest('.wcp-phrase-fab').length) { wcpHidePhraseFab(); }
    });

    // ==========================================================================
    // Heading / subpage / dynamic list creation
    // ==========================================================================

    $(document).on('click', '#wcp-btn-new-heading', function() {
        var $form = $('#wcp-create-heading-form');
        $form.slideToggle(150, function() {
            if ($form.is(':visible')) $form.find('.wcp-quick-title').focus();
        });
    });

    $(document).on('click', '#wcp-btn-cancel-heading', function() {
        var $form = $('#wcp-create-heading-form');
        $form.slideUp(150);
        $form[0].reset();
        $form.find('.wcp-quick-status').text('');
    });

    $(document).on('submit', '#wcp-create-heading-form', function(e) {
        e.preventDefault();
        var $form = $(this);
        var $btn = $form.find('button[type="submit"]');
        var $status = $form.find('.wcp-quick-status');
        var pageId = $form.find('input[name="page_id"]').val();
        var title = $form.find('input[name="title"]').val().trim();

        if (!title) return;

        $btn.prop('disabled', true).text('Creating...');
        $status.removeClass('error').text('');

        createHeading(pageId, title, '');
    });

    // ==========================================================================
    // Dynamic listing creation
    // ==========================================================================

    $(document).on('click', '#wcp-btn-new-dynamic-listing', function() {
        var $form = $('#wcp-create-dynamic-listing-form');
        $form.slideToggle(150, function() {
            if ($form.is(':visible')) $form.find('.wcp-quick-title').focus();
        });
    });

    $(document).on('click', '#wcp-btn-cancel-dynamic-listing', function() {
        var $form = $('#wcp-create-dynamic-listing-form');
        $form.slideUp(150);
        $form[0].reset();
        $form.find('.wcp-quick-status').text('');
    });

    $(document).on('submit', '#wcp-create-dynamic-listing-form', function(e) {
        e.preventDefault();
        var $form = $(this);
        var $btn = $form.find('button[type="submit"]');
        var $status = $form.find('.wcp-quick-status');
        var pageId = $form.find('[name="page_id"]').val();

        $btn.prop('disabled', true).text('Adding...');
        $status.text('');

        $.ajax({
            url: wcpThemeData.restUrl + '/pages/' + pageId + '/dynamic-listings',
            method: 'POST',
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            contentType: 'application/json',
            data: JSON.stringify({
                title:          $form.find('[name="title"]').val().trim(),
                item_type:      $form.find('[name="item_type"]').val(),
                task_status:    $form.find('[name="task_status"]').val(),
                parent_page_id: parseInt($form.find('[name="parent_page_id"]').val()) || 0,
            }),
            success: function() {
                window.location.reload();
            },
            error: function() {
                $btn.prop('disabled', false).text('Add list');
                $status.text('Error — please try again.');
            }
        });
    });

    $(document).on('click', '.wcp-dynamic-listing-refresh', function() {
        var $btn      = $(this);
        var pageId    = $btn.data('page-id');
        var listingId = $btn.data('listing-id');
        var $listing  = $btn.closest('.wcp-dynamic-listing');
        var $items    = $listing.find('.wcp-dynamic-listing-items');
        var $empty    = $listing.find('.wcp-dynamic-listing-empty');

        $btn.text('[refreshing…]').prop('disabled', true);

        $.ajax({
            url: wcpThemeData.restUrl + '/pages/' + pageId + '/dynamic-listings/' + listingId + '/items',
            method: 'GET',
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function(response) {
                if (response.success) {
                    if (response.count > 0) {
                        if (!$items.length) {
                            $items = $('<div class="wcp-items-list wcp-dynamic-listing-items">').insertBefore($empty.length ? $empty : $listing.find('.wcp-add-heading-wrap'));
                        }
                        $items.html(response.html).show();
                        $empty.hide();
                    } else {
                        $items.hide();
                        if (!$empty.length) {
                            $('<p class="wcp-dynamic-listing-empty">No items match this query.</p>').insertAfter($listing.find('.wcp-dynamic-listing-title'));
                        } else {
                            $empty.show();
                        }
                    }
                }
                $btn.text('[refresh]').prop('disabled', false);
            },
            error: function() {
                $btn.text('[refresh]').prop('disabled', false);
            }
        });
    });

    $(document).on('click', '.wcp-dynamic-listing-delete', function() {
        var $btn = $(this);
        var pageId = $btn.data('page-id');
        var listingId = $btn.data('listing-id');
        if (!confirm('Remove this dynamic list?')) return;

        $.ajax({
            url: wcpThemeData.restUrl + '/pages/' + pageId + '/dynamic-listings/' + listingId,
            method: 'DELETE',
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); },
            success: function() {
                $btn.closest('.wcp-dynamic-listing').remove();
            },
            error: function() {
                alert('Could not remove listing — please try again.');
            }
        });
    });

    // ==========================================================================
    // Goal creation modal
    // ==========================================================================

    var goalModal = {
        pageId: null,
        actionId: null,

        open: function(pageId) {
            this.pageId = pageId;
            this.actionId = null;
            // Reset to step 1
            $('#wcp-goal-step-2').hide();
            $('#wcp-goal-step-1').show();
            $('#wcp-goal-description').val('');
            $('.wcp-goal-step1-status').hide().text('');
            $('#wcp-goal-modal').show();
            $('#wcp-goal-description').focus();
        },

        close: function() {
            $('#wcp-goal-modal').hide();
        },

        showStep2: function(data) {
            this.actionId = data.action_id;
            // Pre-fill title from the first sentence of understanding (user can edit)
            var understanding = data.understanding || '';
            var description = $('#wcp-goal-description').val().trim();
            // Derive a short title suggestion from the user's original description
            var titleSuggestion = description.length > 60 ? description.substring(0, 57) + '...' : description;
            $('#wcp-goal-title').val(titleSuggestion);
            $('#wcp-goal-understanding').val(understanding);

            // Show truncation warning if any item was cut
            var $truncWarning = $('#wcp-goal-truncation-warning').empty().hide();
            if (data.truncated_items && data.truncated_items.length > 0) {
                var names = data.truncated_items.map(function(t) {
                    return '"' + t.title + '" (' + Math.round(t.actual_len / 1000) + 'k chars, limit ' + Math.round(t.limit / 1000) + 'k)';
                }).join(', ');
                $truncWarning.text('⚠ Content truncated: ' + names + '. The AI worked with a partial version of this item.').show();
            }

            // Render action item checklist
            var $list = $('#wcp-goal-action-items').empty();
            (data.action_items || []).forEach(function(item, idx) {
                var checkId = 'wcp-goal-item-' + idx;
                var $li = $('<li class="wcp-goal-item-row">');
                var $cb = $('<input type="checkbox">').attr('id', checkId).prop('checked', true)
                    .data('title', item.title).data('content', item.content || '');
                var $label = $('<label>').attr('for', checkId);
                var $title = $('<strong>').text(item.title);
                $label.append($title);
                if (item.content) {
                    $label.append($('<span class="wcp-goal-item-desc">').text(' — ' + item.content));
                }
                $li.append($cb).append($label);
                $list.append($li);
            });

            $('#wcp-goal-step-1').hide();
            $('.wcp-goal-step2-status').hide().text('');
            $('#wcp-goal-step-2').show();
        }
    };

    // Open modal when "new goal" is clicked
    $(document).on('click', '#wcp-btn-new-goal', function() {
        goalModal.open($(this).data('page-id'));
    });

    // Close modal
    $(document).on('click', '.wcp-goal-cancel', function() {
        goalModal.close();
    });

    // Close on overlay click
    $(document).on('click', '#wcp-goal-modal .wcp-modal-overlay', function(e) {
        if ($(e.target).hasClass('wcp-modal-overlay')) {
            goalModal.close();
        }
    });

    // Step 1: Plan with AI
    $(document).on('click', '#wcp-goal-plan-btn', function() {
        var description = $('#wcp-goal-description').val().trim();
        if (!description) {
            $('#wcp-goal-description').focus();
            return;
        }

        var $btn = $(this);
        var $status = $('.wcp-goal-step1-status');
        $btn.prop('disabled', true).text('Thinking...');
        $status.show().removeClass('error').text('Asking AI...');

        $.ajax({
            url: wcpThemeData.restUrl + '/ai/goals/plan',
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({
                goal_description: description,
                page_id: goalModal.pageId
            }),
            beforeSend: function(xhr) {
                xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce);
            },
            success: function(response) {
                $btn.prop('disabled', false).text('Plan with AI');
                $status.hide();
                if (response.success) {
                    goalModal.showStep2(response);
                } else {
                    $status.show().addClass('error').text('Unexpected response from AI.');
                }
            },
            error: function(xhr) {
                $btn.prop('disabled', false).text('Plan with AI');
                var msg = xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'AI request failed.';
                $status.show().addClass('error').text(msg);
            }
        });
    });

    // Step 2: Create Goal
    $(document).on('click', '#wcp-goal-create-btn', function() {
        var title = $('#wcp-goal-title').val().trim();
        var understanding = $('#wcp-goal-understanding').val().trim();

        if (!title) {
            $('#wcp-goal-title').focus();
            return;
        }

        // Collect checked action items
        var actionItems = [];
        $('#wcp-goal-action-items input[type="checkbox"]:checked').each(function() {
            actionItems.push({
                title:   $(this).data('title'),
                content: $(this).data('content') || ''
            });
        });

        var $btn = $(this);
        var $status = $('.wcp-goal-step2-status');
        $btn.prop('disabled', true).text('Creating...');
        $status.show().removeClass('error').text('Creating goal...');

        $.ajax({
            url: wcpThemeData.restUrl + '/goals/create',
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({
                title:        title,
                description:  understanding,
                page_id:      goalModal.pageId,
                parent_id:    goalModal.pageId,
                parent_type:  'page',
                action_items: actionItems,
                action_id:    goalModal.actionId || ''
            }),
            beforeSend: function(xhr) {
                xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce);
            },
            success: function(response) {
                if (response.success) {
                    goalModal.close();
                    location.reload();
                } else {
                    $btn.prop('disabled', false).text('Create Goal');
                    $status.show().addClass('error').text('Failed to create goal.');
                }
            },
            error: function(xhr) {
                $btn.prop('disabled', false).text('Create Goal');
                var msg = xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Create failed.';
                $status.show().addClass('error').text(msg);
            }
        });
    });

    // ==========================================================================
    // Drag-to-reorder items
    // ==========================================================================

    function saveItemOrder(lists) {
        $.ajax({
            url: wcpThemeData.restUrl + '/items/reorder',
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({ lists: lists }),
            beforeSend: function(xhr) {
                xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce);
            },
            error: function(xhr) {
                console.error('Reorder failed:', xhr.responseText);
            }
        });
    }

    function getListState(el) {
        return {
            context_id: parseInt(el.dataset.contextId, 10),
            // Only direct-child rows — don't include rows nested inside .wcp-subitems-list
            item_ids: Array.from(el.children).filter(function(c) {
                return c.classList.contains('wcp-item-row');
            }).map(function(row) {
                return parseInt(row.dataset.itemId, 10);
            })
        };
    }

    var _dragStartX     = 0;
    var _dragPrevItemId = 0;
    var _dragParentId   = 0;

    // Capture true drag-start X on mousedown (SortableJS onStart fires late)
    $(document).on('mousedown', '.wcp-drag-handle', function(e) {
        _dragStartX     = e.clientX || 0;
        var $row        = $(this).closest('.wcp-item-row');
        var $prev       = $row.prevAll('.wcp-item-row').first();
        _dragPrevItemId = $prev.length ? (parseInt($prev.data('item-id'), 10) || 0) : 0;
        _dragParentId   = parseInt($row.data('parent-id'), 10) || 0;
    });

    document.querySelectorAll('.wcp-items-list').forEach(function(list) {
        Sortable.create(list, {
            group: 'wcp-items',
            handle: '.wcp-drag-handle',
            draggable: '.wcp-item-row',   // only rows are draggable, not .wcp-subitems-list
            animation: 150,
            ghostClass: 'wcp-drag-ghost',
            dragClass: 'wcp-dragging',
            onEnd: function(evt) {
                var oe   = evt.originalEvent;
                var endX = oe ? (oe.clientX || (oe.changedTouches && oe.changedTouches[0] && oe.changedTouches[0].clientX) || 0) : 0;
                var dx   = endX - _dragStartX;
                var THRESHOLD = 40;

                // Indent/outdent is a purely horizontal gesture: the row must land back
                // where it started. If it moved to a new position or list (e.g. under a
                // different heading), sideways drift is incidental — treat it as a reorder.
                var stayedPut = evt.from === evt.to && evt.oldIndex === evt.newIndex;

                if (stayedPut && dx > THRESHOLD && _dragPrevItemId) {
                    // Dragged right — indent under the item that was above it
                    var itemId   = parseInt(evt.item.dataset.itemId, 10);
                    var $prevRow = $('[data-item-id="' + _dragPrevItemId + '"]').first();
                    var contexts = ($prevRow.data('context-ids') || '').toString().split(',').map(Number).filter(Boolean);
                    var tags     = ($prevRow.data('tags') || '').toString().split(',').map(function(t){ return t.trim(); }).filter(Boolean);
                    updateItem(itemId, { post_parent: _dragPrevItemId, contexts: contexts, tags: tags })
                        .done(function() { location.reload(); });
                    return;
                }

                if (stayedPut && dx < -THRESHOLD && _dragParentId) {
                    // Dragged left — outdent
                    var itemId = parseInt(evt.item.dataset.itemId, 10);
                    updateItem(itemId, { post_parent: 0 })
                        .done(function() { location.reload(); });
                    return;
                }

                // Normal reorder
                if (evt.from === evt.to && evt.oldIndex === evt.newIndex) return;
                var lists = [];
                var seen = new Set();
                [evt.from, evt.to].forEach(function(el) {
                    if (!seen.has(el)) {
                        seen.add(el);
                        lists.push(getListState(el));
                    }
                });
                saveItemOrder(lists);
            }
        });
    });

    // ==========================================================================
    // Brainstorm mode (single item, ?brainstorm=1)
    // ==========================================================================
    // Two independent requests fire on arrival, in parallel:
    //   1. GET  /items/{id}/brainstorm/related  — related items, with duplicate/overlap labels
    //   2. POST /items/{id}/ai (suggest_contexts) — other pages/headings it could live under
    // Both only SUGGEST. Every row starts unticked and nothing is written until
    // the user clicks Link / Add; each decision is then logged via /ai/decisions.
    var WCP_BRAINSTORM_PREDICATE = 'related to'; // must match WCP_REST_API::BRAINSTORM_RELATED_LABEL

    function wcpBrainstormAjax(opts) {
        return $.ajax($.extend({
            beforeSend: function(xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); }
        }, opts));
    }

    function wcpBrainstormLogDecisions(logId, accepted, dismissed) {
        if (!logId) { return; }
        wcpBrainstormAjax({
            url: wcpThemeData.restUrl + '/ai/decisions',
            method: 'POST',
            data: { log_action_id: logId, accepted: accepted, dismissed: dismissed }
        });
    }

    function wcpBrainstormError($body, message, retry) {
        $body.empty().append($('<p class="wcp-brainstorm-error">').text(message || 'Something went wrong.'));
        if (retry) {
            $body.append($('<a href="#" class="wcp-edit-link">').text('retry').on('click', function(e) { e.preventDefault(); retry(); }));
        }
    }

    function wcpBrainstormLoadRelated($panel, itemId) {
        var $body = $panel.find('.wcp-brainstorm-related .wcp-brainstorm-body');
        $body.html('<p class="wcp-brainstorm-loading">Looking for related items…</p>');
        wcpBrainstormAjax({ url: wcpThemeData.restUrl + '/items/' + itemId + '/brainstorm/related', method: 'GET' })
            .done(function(r) {
                if (!r || !r.success) { wcpBrainstormError($body, (r && r.message) || 'Could not load related items.', function() { wcpBrainstormLoadRelated($panel, itemId); }); return; }
                if (!r.related || !r.related.length) {
                    $body.empty().append($('<p class="wcp-brainstorm-empty">').text(r.message || 'No related items found.'));
                    return;
                }
                wcpBrainstormRenderRelated($body, itemId, r);
            })
            .fail(function(xhr) { wcpBrainstormError($body, 'Connection error' + (xhr && xhr.statusText ? ': ' + xhr.statusText : ''), function() { wcpBrainstormLoadRelated($panel, itemId); }); });
    }

    function wcpBrainstormRenderRelated($body, itemId, r) {
        var canLink = !!wcpThemeData.graphEnabled;
        var $list = $('<ul class="wcp-brainstorm-list">');
        r.related.forEach(function(it) {
            var $cb = $('<input type="checkbox" class="wcp-brainstorm-related-cb">').attr('data-id', it.id).prop('disabled', !canLink);
            var $title = $('<a class="wcp-brainstorm-title" target="_blank" rel="noopener">').attr('href', it.permalink || '#').text(it.title || '(untitled)');
            var $head = $('<span class="wcp-brainstorm-rowhead">').append($title);
            if (it.label) {
                $head.append($('<span class="wcp-brainstorm-badge">').addClass('wcp-brainstorm-badge-' + it.label).text(it.label));
            }
            $head.append($('<span class="wcp-brainstorm-sim">').text(Math.round((it.similarity || 0) * 100) + '% similar'));
            var $text = $('<span class="wcp-brainstorm-rowbody">').append($head);
            if (it.note) { $text.append($('<span class="wcp-brainstorm-note">').text(it.note)); }
            if (it.excerpt) { $text.append($('<span class="wcp-brainstorm-excerpt">').text(it.excerpt)); }
            if (it.contexts && it.contexts.length) { $text.append($('<span class="wcp-brainstorm-where">').text('in: ' + it.contexts.join('; '))); }
            $list.append($('<li class="wcp-brainstorm-row">').append($('<label>').append($cb).append($text)));
        });

        var $actions = $('<div class="wcp-brainstorm-actions">');
        var $link = $('<button type="button" class="wcp-btn wcp-btn-primary wcp-btn-sm wcp-brainstorm-link-btn" disabled>').text('Link selected');
        $actions.append($link);
        if (!canLink) {
            $actions.append($('<span class="wcp-brainstorm-note">').text('Linking needs the Work Copilot Graph plugin (wcp-graph) to be active.'));
        }

        $body.empty().append($list).append($actions);

        $body.on('change', '.wcp-brainstorm-related-cb', function() {
            var n = $body.find('.wcp-brainstorm-related-cb:checked').length;
            $link.prop('disabled', !n || !canLink).text(n ? 'Link ' + n + ' selected' : 'Link selected');
        });

        $link.on('click', function() {
            var picked = $body.find('.wcp-brainstorm-related-cb:checked').map(function() { return parseInt($(this).attr('data-id'), 10); }).get();
            if (!picked.length) { return; }
            var offered = r.related.map(function(it) { return it.id; });
            $link.prop('disabled', true).text('Linking…');
            var done = [], failed = 0;
            var requests = picked.map(function(id) {
                return wcpBrainstormAjax({
                    url: wcpThemeData.graphRestUrl + '/edges',
                    method: 'POST',
                    data: { subject_id: itemId, predicate: WCP_BRAINSTORM_PREDICATE, object_id: id }
                }).done(function() { done.push(id); })
                  .fail(function(xhr) { if (xhr && xhr.status === 409) { done.push(id); } else { failed++; } }); // 409 = already linked
            });
            // Wait for every request, whether it succeeded or not.
            $.when.apply($, requests.map(function(req) { var d = $.Deferred(); req.always(function() { d.resolve(); }); return d.promise(); })).then(function() {
                wcpBrainstormLogDecisions(r.log_action_id, done, offered.filter(function(id) { return done.indexOf(id) === -1; }));
                done.forEach(function(id) {
                    $body.find('.wcp-brainstorm-related-cb[data-id="' + id + '"]').closest('.wcp-brainstorm-row').addClass('wcp-brainstorm-row-done')
                        .find('.wcp-brainstorm-related-cb').prop('checked', false).prop('disabled', true);
                    $body.find('.wcp-brainstorm-related-cb[data-id="' + id + '"]').closest('label').append($('<span class="wcp-brainstorm-linked">').text('linked ✓'));
                });
                $link.text(failed ? 'Link selected (' + failed + ' failed)' : 'Link selected').prop('disabled', true);
            });
        });
    }

    function wcpBrainstormLoadContexts($panel, itemId, pageId) {
        var $body = $panel.find('.wcp-brainstorm-contexts .wcp-brainstorm-body');
        $body.html('<p class="wcp-brainstorm-loading">Looking for pages and headings…</p>');
        wcpBrainstormAjax({
            url: wcpThemeData.restUrl + '/items/' + itemId + '/ai',
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({ action: 'suggest_contexts', page_id: pageId })
        }).done(function(r) {
            if (!r || !r.success) { wcpBrainstormError($body, (r && r.message) || 'Could not load suggestions.', function() { wcpBrainstormLoadContexts($panel, itemId, pageId); }); return; }
            var ids = r.context_ids || [];
            if (!ids.length) {
                $body.empty().append($('<p class="wcp-brainstorm-empty">').text(r.message || 'No other pages or headings look like a clear match.'));
                return;
            }
            var paths = r.context_paths || r.context_names || [];
            var $list = $('<ul class="wcp-brainstorm-list">');
            ids.forEach(function(id, i) {
                var $cb = $('<input type="checkbox" class="wcp-brainstorm-ctx-cb">').attr('data-id', id);
                $list.append($('<li class="wcp-brainstorm-row">').append($('<label>').append($cb).append($('<span class="wcp-brainstorm-rowbody">').text(paths[i] || ('Context ' + id)))));
            });
            var $add = $('<button type="button" class="wcp-btn wcp-btn-primary wcp-btn-sm" disabled>').text('Add to selected');
            $body.empty().append($list).append($('<div class="wcp-brainstorm-actions">').append($add));

            $body.on('change', '.wcp-brainstorm-ctx-cb', function() {
                var n = $body.find('.wcp-brainstorm-ctx-cb:checked').length;
                $add.prop('disabled', !n).text(n ? 'Add to ' + n + ' selected' : 'Add to selected');
            });

            $add.on('click', function() {
                var $article = $('#post-' + itemId);
                var picked = $body.find('.wcp-brainstorm-ctx-cb:checked').map(function() { return parseInt($(this).attr('data-id'), 10); }).get();
                if (!picked.length) { return; }
                // /items/{id}/update REPLACES the whole context set, so merge with
                // what the item already has (see .wcp-item-ai-accept-contexts).
                var existing = ($article.attr('data-context-ids') || '').split(',').map(Number).filter(Boolean);
                var merged = existing.slice();
                picked.forEach(function(id) { if (merged.indexOf(id) === -1) { merged.push(id); } });
                $add.prop('disabled', true).text('Adding…');
                updateItem(itemId, { contexts: merged }).done(function() {
                    $article.attr('data-context-ids', merged.join(',')).data('context-ids', merged.join(','));
                    wcpBrainstormLogDecisions(r.log_action_id, picked, ids.filter(function(id) { return picked.indexOf(id) === -1; }));
                    var $belongs = $('.wcp-belongs-list');
                    picked.forEach(function(id) {
                        var label = paths[ids.indexOf(id)] || '';
                        if ($belongs.length && label) { $belongs.append($('<li class="wcp-belongs-path">').text(label)); }
                        $body.find('.wcp-brainstorm-ctx-cb[data-id="' + id + '"]').prop('checked', false).prop('disabled', true)
                            .closest('label').append($('<span class="wcp-brainstorm-linked">').text('added ✓'));
                    });
                    $add.text('Added');
                }).fail(function() {
                    $add.prop('disabled', false).text('Add to selected');
                    alert('Could not update the item’s pages.');
                });
            });
        }).fail(function(xhr) { wcpBrainstormError($body, 'Connection error' + (xhr && xhr.statusText ? ': ' + xhr.statusText : ''), function() { wcpBrainstormLoadContexts($panel, itemId, pageId); }); });
    }

    (function wcpBrainstormInit() {
        var $panel = $('.wcp-item-brainstorm');
        if (!$panel.length) { return; }
        var itemId = parseInt($panel.data('item-id'), 10);
        var pageId = parseInt($('.wcp-item-ai-panel').first().data('page-id'), 10) || 0;
        // Fired together, not chained: each section loads and fails on its own.
        wcpBrainstormLoadRelated($panel, itemId);
        wcpBrainstormLoadContexts($panel, itemId, pageId);
    })();

    // Drag-to-reorder headings
    var $headingsSortable = document.getElementById('wcp-headings-sortable');
    if ($headingsSortable) {
        Sortable.create($headingsSortable, {
            handle: '.wcp-heading-drag-handle',
            animation: 150,
            ghostClass: 'wcp-drag-ghost',
            dragClass: 'wcp-dragging',
            onEnd: function(evt) {
                if (evt.oldIndex === evt.newIndex) return;
                var headingIds = Array.from(
                    $headingsSortable.querySelectorAll('.wcp-heading-group')
                ).map(function(el) { return parseInt(el.dataset.headingId, 10); });

                $.ajax({
                    url: wcpThemeData.restUrl + '/headings/reorder',
                    method: 'POST',
                    contentType: 'application/json',
                    data: JSON.stringify({ heading_ids: headingIds }),
                    beforeSend: function(xhr) {
                        xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce);
                    }
                });
            }
        });
    }


    // ---- Sticky context bar: page title (+ current heading) while scrolling ----
    (function() {
        var $title = $('.wcp-page-title-clean').first();
        var $main = $('.wcp-main-content').first();
        if (!$title.length || !$main.length || !$('.wcp-heading-title-simple').length) { return; }
        var $bar = $('<div class="wcp-sticky-context" aria-hidden="true"><span class="wcp-sc-page"></span><span class="wcp-sc-sep">›</span><span class="wcp-sc-heading"></span></div>').appendTo('body');
        $bar.find('.wcp-sc-page').text($title.text());
        var ticking = false;
        function barTop() { var ab = document.getElementById('wpadminbar'); return ab ? ab.offsetHeight : 0; }
        function update() {
            ticking = false;
            var top = barTop(), line = top + 36;
            var r = $main[0].getBoundingClientRect();
            $bar.css({ top: top + 'px', left: Math.max(r.left, 0) + 'px', width: r.width + 'px' });
            if ($title[0].getBoundingClientRect().bottom > top) { $bar.removeClass('is-on'); return; }
            var current = '';
            $('.wcp-heading-title-simple').each(function() {
                if (this.getBoundingClientRect().top <= line) {
                    current = $(this).find('.wcp-heading-title-text').first().text();
                } else { return false; }
            });
            $bar.find('.wcp-sc-heading').text(current);
            $bar.toggleClass('has-heading', !!current).addClass('is-on');
        }
        function req() { if (!ticking) { ticking = true; requestAnimationFrame(update); } }
        $(window).on('scroll resize', req);
        $(document).on('click', '.wcp-heading-collapse-toggle', function() { setTimeout(req, 50); });
        update();
    })();

});
