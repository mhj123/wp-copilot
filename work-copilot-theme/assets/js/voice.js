/**
 * Voice capture. Record in the browser (MediaRecorder) → POST audio to
 * /voice/transcribe → show an EDITABLE transcript → the user explicitly saves it
 * as an item (or discards it). Nothing is written without that confirmation.
 *
 * Two surfaces share one recorder:
 *  - a floating mic button that opens a capture sheet (save as item), and
 *  - any <button class="wcp-voice-btn" data-target="#selector"> which appends
 *    the transcript to that textarea (used by the Today brain dump).
 */
jQuery(function ($) {
    'use strict';
    if (!window.wcpThemeData || !wcpThemeData.voiceEnabled) return;

    var MAX_MS = 5 * 60 * 1000;
    var supported = !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia && window.MediaRecorder);

    function pickMime() {
        var c = ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4', 'audio/ogg;codecs=opus'];
        for (var i = 0; i < c.length; i++) {
            if (MediaRecorder.isTypeSupported && MediaRecorder.isTypeSupported(c[i])) return c[i];
        }
        return '';
    }

    function fmt(ms) {
        var s = Math.floor(ms / 1000);
        return Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2);
    }

    // One active recording at a time. onTick(ms), onDone(blob|null, errMsg)
    var active = null;
    function startRecording(onTick, onDone) {
        if (active) return;
        if (!supported) { onDone(null, 'Recording isn’t supported in this browser (it also needs HTTPS).'); return; }
        navigator.mediaDevices.getUserMedia({ audio: true }).then(function (stream) {
            var mime = pickMime(), chunks = [], t0 = Date.now();
            // 32 kbps is plenty for speech and keeps the upload small (phones default to ~128 kbps,
            // which can exceed server body-size limits on longer notes).
            var opts = { audioBitsPerSecond: 32000 };
            if (mime) opts.mimeType = mime;
            var mr = new MediaRecorder(stream, opts);
            var timer = setInterval(function () {
                var ms = Date.now() - t0;
                onTick(ms);
                if (ms >= MAX_MS) stop();
            }, 250);
            function stop() { if (mr.state !== 'inactive') mr.stop(); }
            mr.ondataavailable = function (e) { if (e.data && e.data.size) chunks.push(e.data); };
            mr.onstop = function () {
                clearInterval(timer);
                stream.getTracks().forEach(function (t) { t.stop(); });
                active = null;
                onDone(new Blob(chunks, { type: mr.mimeType || mime || 'audio/webm' }), null);
            };
            active = { stop: stop };
            mr.start();
            onTick(0);
        }).catch(function () {
            onDone(null, 'Microphone access was blocked. Allow it in the browser’s site settings and try again.');
        });
    }

    function transcribe(blob) {
        var fd = new FormData();
        fd.append('audio', blob, 'voice');
        return $.ajax({
            url: wcpThemeData.restUrl + '/voice/transcribe',
            method: 'POST', data: fd, processData: false, contentType: false,
            beforeSend: function (xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); }
        });
    }

    function errText(xhr) {
        if (xhr && xhr.responseJSON && xhr.responseJSON.message) return xhr.responseJSON.message;
        var st = xhr ? xhr.status : 0;
        if (st === 413) return 'Recording was too large for the server (HTTP 413). Try a shorter note.';
        if (st === 0) return 'Upload failed — no response (network dropped or blocked). Try again.';
        var snip = String((xhr && xhr.responseText) || '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 160);
        return 'Transcription failed (HTTP ' + st + (xhr.statusText ? ' ' + xhr.statusText : '') + ')' + (snip ? ': ' + snip : '.');
    }

    // ---- Inline mic buttons: append transcript to a textarea ----
    $(document).on('click', '.wcp-voice-btn', function () {
        var $b = $(this), $t = $($b.data('target'));
        if ($b.data('busy')) return;
        if (active) { active.stop(); return; }
        startRecording(function (ms) {
            $b.addClass('is-recording').text('■ ' + fmt(ms) + ' — stop');
        }, function (blob, err) {
            $b.removeClass('is-recording');
            if (err) { $b.text('🎙 Dictate'); alert(err); return; }
            $b.data('busy', true).text('Transcribing…');
            transcribe(blob).done(function (r) {
                if (r && r.text && $t.length) {
                    var cur = $t.val();
                    $t.val(cur + (cur && !/\s$/.test(cur) ? '\n' : '') + r.text).trigger('input');
                }
            }).fail(function (x) { alert(errText(x)); })
              .always(function () { $b.data('busy', false).text('🎙 Dictate'); });
        });
    });

    // ---- Floating capture sheet ----
    var $fab = $('<button type="button" class="wcp-voice-fab" aria-label="Record a voice note" title="Voice note">🎙</button>');
    var $sheet = $(
        '<div class="wcp-voice-sheet" role="dialog" aria-label="Voice note" hidden>' +
          '<div class="wcp-voice-head"><strong>Voice note</strong><button type="button" class="wcp-voice-close" aria-label="Close">×</button></div>' +
          '<div class="wcp-voice-rec"><button type="button" class="wcp-btn wcp-voice-toggle">● Record</button><span class="wcp-voice-state"></span></div>' +
          '<textarea class="wcp-voice-text" rows="6" placeholder="Your transcript appears here — edit it before saving."></textarea>' +
          '<div class="wcp-voice-foot">' +
            '<select class="wcp-voice-type" aria-label="Item type"><option value="note">Note</option><option value="task">Task</option><option value="learning">Learning</option></select>' +
            '<button type="button" class="wcp-btn wcp-voice-discard">Discard</button>' +
            '<button type="button" class="wcp-btn wcp-btn-primary wcp-voice-save" disabled>Save as item</button>' +
          '</div>' +
          '<div class="wcp-voice-dest"></div>' +
          '<div class="wcp-voice-msg" role="status"></div>' +
        '</div>');
    $('body').append($fab, $sheet);

    var $state = $sheet.find('.wcp-voice-state'), $text = $sheet.find('.wcp-voice-text'),
        $save = $sheet.find('.wcp-voice-save'), $msg = $sheet.find('.wcp-voice-msg'),
        $toggle = $sheet.find('.wcp-voice-toggle');

    var ctx = wcpThemeData.voiceContext || null;
    $sheet.find('.wcp-voice-dest').text(ctx ? 'Saves to: ' + ctx.name : 'Saves unfiled (no page)');

    function reset() {
        $text.val(''); $msg.empty(); $state.text(''); $save.prop('disabled', true);
        $toggle.removeClass('is-recording').text('● Record');
    }
    function close() { if (active) active.stop(); $sheet.prop('hidden', true); }
    $fab.on('click', function () { reset(); $sheet.prop('hidden', false); });
    $sheet.on('click', '.wcp-voice-close, .wcp-voice-discard', function () { close(); reset(); });
    $(document).on('keydown', function (e) { if (e.key === 'Escape' && !$sheet.prop('hidden')) close(); });
    $text.on('input', function () { $save.prop('disabled', !$text.val().trim()); });

    $toggle.on('click', function () {
        if (active) { active.stop(); return; }
        $msg.empty();
        startRecording(function (ms) {
            $toggle.addClass('is-recording').text('■ Stop');
            $state.text(fmt(ms));
        }, function (blob, err) {
            $toggle.removeClass('is-recording').text('● Record again');
            if (err) { $msg.text(err); $state.text(''); return; }
            $state.text('Transcribing…'); $toggle.prop('disabled', true);
            transcribe(blob).done(function (r) {
                var cur = $text.val();
                $text.val(cur + (cur && r.text ? '\n' : '') + (r.text || '')).trigger('input');
                $state.text(r.text ? '' : 'Nothing heard.');
            }).fail(function (x) { $state.text(''); $msg.text(errText(x)); })
              .always(function () { $toggle.prop('disabled', false); });
        });
    });

    // Title = first sentence/line (≤ 80 chars); the full transcript is the body.
    function splitTitle(text) {
        var t = text.trim(), line = t.split(/\n/)[0];
        var m = line.match(/^(.{10,80}?[.!?])(\s|$)/);
        var title = m ? m[1] : line;
        if (title.length > 80) title = title.slice(0, 77).replace(/\s+\S*$/, '') + '…';
        return { title: title, content: t };
    }

    $save.on('click', function () {
        var text = $text.val().trim();
        if (!text) return;
        var p = splitTitle(text);
        $save.prop('disabled', true).text('Saving…');
        $.ajax({
            url: wcpThemeData.restUrl + '/items/create', method: 'POST', contentType: 'application/json',
            data: JSON.stringify({ title: p.title, content: p.content, item_type: $sheet.find('.wcp-voice-type').val(), tags: ['voice'], contexts: ctx ? [ctx.termId] : [] }),
            beforeSend: function (xhr) { xhr.setRequestHeader('X-WP-Nonce', wcpThemeData.nonce); }
        }).done(function (r) {
            if (r && r.success) {
                $text.val(''); $state.text('');
                $msg.empty().append('Saved ✓ ').append($('<a>').attr('href', wcpThemeData.homeUrl + '/?p=' + r.post_id).text('Open item'));
            } else {
                $msg.text((r && r.message) || 'Could not save.'); $save.prop('disabled', false);
            }
        }).fail(function () { $msg.text('Connection error — your transcript is still here.'); $save.prop('disabled', false); })
          .always(function () { $save.text('Save as item'); });
    });
});
