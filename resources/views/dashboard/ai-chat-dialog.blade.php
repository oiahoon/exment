{{--
    AI Chart Analysis widget — per-chart only.
    A slide-up chat panel opened by the "✨ Ask AI" button on a chart box. It analyses
    that one chart's real data, reviews whether the chart is appropriate, and — when the
    AI suggests a better/different chart — offers an inline "➕ add to dashboard" button.

    NOTE: the dashboard-wide floating assistant was intentionally removed — it belongs to
    the general chatbot, added later. This widget is scoped to a single chart.

    Variables:
        $dashboard_id  int   current dashboard primary key (used to namespace stored chats
                             and as the target when creating a suggested chart)
--}}
<style>
/* ===== AI Chart Analysis panel ===== */
.exment-ai-panel {
    position: fixed; bottom: 30px; right: 30px; z-index: 1049;
    width: 390px; max-height: 0; overflow: hidden;
    background: #fff; border-radius: 12px;
    box-shadow: 0 8px 32px rgba(0,0,0,.2);
    transition: max-height .3s ease, opacity .3s ease; opacity: 0;
    display: flex; flex-direction: column;
}
.exment-ai-panel.open { max-height: 600px; opacity: 1; }
.exment-ai-header {
    background: #3c8dbc; color: #fff; padding: 10px 14px;
    border-radius: 12px 12px 0 0;
    display: flex; align-items: center; justify-content: space-between; flex-shrink: 0;
}
.exment-ai-header-left { display: flex; flex-direction: column; gap: 1px; min-width: 0; }
.exment-ai-header-title { font-size: 13px; font-weight: 700; }
.exment-ai-context-label { font-size: 11px; opacity: .85; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.exment-ai-header button { background:none; border:none; color:#fff; font-size:16px; cursor:pointer; opacity:.8; line-height:1; }
.exment-ai-header button:hover { opacity:1; }
.exment-ai-header-actions { display:flex; align-items:center; gap:10px; }
/* Messages */
.exment-ai-messages { flex:1; overflow-y:auto; padding:12px; background:#f5f7fa; min-height:0; }
.ai-msg { display:flex; margin:6px 0; }
.ai-msg.user { justify-content:flex-end; }
.ai-msg.assistant { justify-content:flex-start; }
.ai-bubble { max-width:82%; padding:8px 12px; border-radius:12px; font-size:13px; line-height:1.55; word-break:break-word; white-space:pre-wrap; }
.ai-msg.user .ai-bubble { background:#3c8dbc; color:#fff; border-bottom-right-radius:3px; }
.ai-msg.assistant .ai-bubble { background:#fff; color:#333; border-bottom-left-radius:3px; box-shadow:0 1px 4px rgba(0,0,0,.1); }
.ai-msg.assistant .ai-bubble.error-bubble { background:#fff5f5; color:#c0392b; }
/* Inline chart suggestion — lives inside the assistant bubble that proposed it, so it
   stays tied to that answer and old suggestions scroll away with their message. */
.ai-chart-suggest { margin-top:8px; padding:8px 10px; border:1px solid #cdebcd; border-radius:8px; background:#f0f9f0; }
.ai-chart-suggest.added { background:#eef5ee; border-color:#d6e6d6; }
.ai-chart-suggest-title { font-size:12px; color:#27ae60; font-weight:600; display:flex; align-items:center; gap:5px; margin-bottom:6px; min-width:0; }
.ai-chart-suggest-title span { color:#333; font-weight:normal; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.ai-add-chart-inline { width:100%; }
.ai-chart-added-note { font-size:12px; color:#27ae60; display:flex; align-items:center; gap:5px; }
/* Suggestions */
.exment-ai-suggestions { padding:6px 10px 4px; display:flex; flex-wrap:wrap; gap:5px; flex-shrink:0; border-top:1px solid #eef; background:#fafbff; }
.ai-suggestion-chip {
    padding:4px 10px; border-radius:14px; border:1px solid #3c8dbc;
    background:#fff; color:#3c8dbc; font-size:11px; cursor:pointer;
    transition:background .15s; white-space:nowrap;
}
.ai-suggestion-chip:hover { background:#3c8dbc; color:#fff; }
/* Input */
.exment-ai-input { padding:9px; border-top:1px solid #e8ecf0; background:#fff; border-radius:0 0 12px 12px; display:flex; align-items:flex-end; gap:6px; flex-shrink:0; }
.exment-ai-input textarea {
    flex:1; border-radius:18px; border:1px solid #ccc; padding:7px 14px;
    font-size:13px; line-height:1.45; outline:none; resize:none;
    font-family:inherit; min-height:34px; max-height:120px; overflow-y:auto;
    box-sizing:border-box;
    scrollbar-width:none;        /* Firefox: hide scrollbar */
    -ms-overflow-style:none;     /* IE/legacy Edge: hide scrollbar */
    transition:border-color .2s;
}
.exment-ai-input textarea::-webkit-scrollbar { width:0; height:0; display:none; } /* Chrome/Safari/Edge */
/* Keep the placeholder on a single line (truncate with … if too long, e.g. after browser auto-translate) */
.exment-ai-input textarea::placeholder { white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.exment-ai-input textarea:focus { border-color:#3c8dbc; }
.exment-ai-input button { border-radius:50%; width:34px; height:34px; padding:0; display:flex; align-items:center; justify-content:center; flex-shrink:0; }
</style>

{{-- Chat panel (opened only by a chart box's ✨ button) --}}
<div id="exment-ai-panel" class="exment-ai-panel" role="dialog" aria-label="{{ exmtrans('dashboard.ai_chat.title') }}">
    <div class="exment-ai-header">
        <div class="exment-ai-header-left">
            <span class="exment-ai-header-title"><i class="fa fa-magic" style="margin-right:5px"></i>{{ exmtrans('dashboard.ai_chat.title') }}</span>
            <span id="exment-ai-context-label" class="exment-ai-context-label"></span>
        </div>
        <div class="exment-ai-header-actions">
            <button id="exment-ai-newchat" aria-label="{{ exmtrans('dashboard.ai_chat.new_chat') }}" title="{{ exmtrans('dashboard.ai_chat.new_chat') }}"><i class="fa fa-trash-o"></i></button>
            <button id="exment-ai-close" aria-label="{{ exmtrans('dashboard.ai_chat.close') }}"><i class="fa fa-times"></i></button>
        </div>
    </div>

    <div id="exment-ai-messages" class="exment-ai-messages"></div>

    {{-- Quick suggestion chips --}}
    <div id="exment-ai-suggestions" class="exment-ai-suggestions"></div>

    <div class="exment-ai-input">
        <textarea id="exment-ai-input" placeholder="{{ exmtrans('dashboard.ai_chat.placeholder') }}" autocomplete="off" maxlength="1000" rows="1"></textarea>
        <button id="exment-ai-send" class="btn btn-primary" aria-label="{{ exmtrans('dashboard.ai_chat.send') }}">
            <i class="fa fa-paper-plane"></i>
        </button>
    </div>
</div>

<script>
(function ($) {
    /* ================================================================
       i18n — all user-facing strings come from exmtrans (VI/EN/JA).
       Built server-side in a PHP block (NOT via Blade's json directive,
       which splits its argument on commas and would mangle an array
       literal), then json_encode'd with hex flags so the chars below
       survive Exment's pjax HTML-decode (a curly-brace echo would be
       corrupted by it).
    ================================================================ */
    @php
        $aiLang = [
            'greeting'            => exmtrans('dashboard.ai_chat.greeting'),
            'processing'          => exmtrans('dashboard.ai_chat.processing'),
            'no_chart'            => exmtrans('dashboard.ai_chat.no_chart'),
            'error_generic'       => exmtrans('dashboard.ai_chat.error_generic'),
            'error_connect'       => exmtrans('dashboard.ai_chat.error_connect'),
            'error_rate'          => exmtrans('dashboard.ai_chat.error_rate'),
            'add_to_dashboard'    => exmtrans('dashboard.ai_chat.add_to_dashboard'),
            'adding'              => exmtrans('dashboard.ai_chat.adding'),
            'added_success'       => exmtrans('dashboard.ai_chat.added_success'),
            'added'               => exmtrans('dashboard.ai_chat.added'),
            'need_edit_perm'      => exmtrans('dashboard.ai_chat.need_edit_perm'),
            'create_failed'       => exmtrans('dashboard.ai_chat.create_failed'),
            'create_error'        => exmtrans('dashboard.ai_chat.create_error'),
            'default_chart_title' => exmtrans('dashboard.ai_chat.default_chart_title'),
            'suggestions'         => [
                ['label' => exmtrans('dashboard.ai_chat.suggest_analyze_label'),  'prompt' => exmtrans('dashboard.ai_chat.suggest_analyze_prompt')],
                ['label' => exmtrans('dashboard.ai_chat.suggest_anomaly_label'),  'prompt' => exmtrans('dashboard.ai_chat.suggest_anomaly_prompt')],
                ['label' => exmtrans('dashboard.ai_chat.suggest_validity_label'), 'prompt' => exmtrans('dashboard.ai_chat.suggest_validity_prompt')],
                ['label' => exmtrans('dashboard.ai_chat.suggest_improve_label'),  'prompt' => exmtrans('dashboard.ai_chat.suggest_improve_prompt')],
            ],
        ];
    @endphp
    var LANG = {!! json_encode($aiLang, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) !!};

    /* ================================================================
       State — one focused chart at a time (set when ✨ is clicked).
    ================================================================ */
    var DASHBOARD_ID = {{ (int) ($dashboard_id ?? 0) }};
    var CAN_EDIT     = {{ !empty($can_edit) ? 'true' : 'false' }};  // may the user add charts?
    var chatHistory  = [];
    var chartSuuid   = null;   // suuid of the focused chart box
    var csrfToken    = $('meta[name="csrf-token"]').attr('content') || '';
    var isSending    = false;
    var isAddingChart = false; // guards the "➕ add chart" request against double-submit
    var MAX_STORED   = 50;     // max messages kept in localStorage per chart

    /* Exment re-injects this whole widget on every pjax reload (e.g. after a chart box
       is created), which re-runs this script. Document-delegated handlers would
       otherwise stack up and fire N times → duplicate messages. Strip any handler bound
       by a previous run before re-binding, and namespace every binding. */
    var NS = '.exmentAiChart';
    $(document).off(NS);

    var SUGGESTIONS = LANG.suggestions || [];

    function renderSuggestions() {
        var html = SUGGESTIONS.map(function (s) {
            return '<button class="ai-suggestion-chip" data-prompt="' + escAttr(s.prompt) + '">' + s.label + '</button>';
        }).join('');
        $('#exment-ai-suggestions').html(html);
    }

    /* ================================================================
       Open from a chart box "✨ Ask AI" button (chart-context mode)
    ================================================================ */
    $(document).on('click' + NS, '.exment-ai-chat-trigger', function () {
        // Identify the exact chart box via its suuid so the backend analyses its real data.
        var boxSuuid = ($(this).closest('[data-suuid]').data('suuid') || '').toString();
        var boxTitle = ($(this).data('box-title') || LANG.default_chart_title).toString().trim();
        var changed  = (boxSuuid !== chartSuuid);
        chartSuuid   = boxSuuid;
        $('#exment-ai-context-label').text('✨ ' + boxTitle);
        if (changed) { loadContextChat(); }
        $('#exment-ai-panel').addClass('open');
        $('#exment-ai-input').focus();
    });

    // Closing just minimises the panel — keep the conversation so reopening shows it.
    $('#exment-ai-close').off('click' + NS).on('click' + NS, function () {
        $('#exment-ai-panel').removeClass('open');
    });

    /* ---- localStorage persistence (per dashboard + chart) -----------------
       Survives close/reopen, F5 and Exment's pjax re-injection. Degrades
       silently when storage is unavailable (private mode / quota full). */
    function storageKey() { return 'exment_ai_chart:' + DASHBOARD_ID + ':' + (chartSuuid || ''); }
    function saveHistory() {
        try { localStorage.setItem(storageKey(), JSON.stringify(chatHistory.slice(-MAX_STORED))); }
        catch (e) { /* storage disabled or full — keep working in-memory */ }
    }
    function loadStoredHistory() {
        try {
            var raw = localStorage.getItem(storageKey());
            var arr = raw ? JSON.parse(raw) : null;
            return Array.isArray(arr) ? arr : [];
        } catch (e) { return []; }
    }

    function loadContextChat() {
        chatHistory = loadStoredHistory();
        renderMessages();
    }

    // Rebuild the message list from chatHistory (greeting + every stored turn). Chart
    // suggestions are re-rendered inline from each turn's stored config so they survive
    // reload — and shown as "added" if they were already created.
    function renderMessages() {
        $('#exment-ai-messages').empty().append(greetingHtml());
        chatHistory.forEach(function (m) { appendMsg(m.role, m.content, m.chart, m.cid, m.chartAdded); });
        scrollBottom();
    }

    // Explicit "new conversation" — clears the focused chart's history only.
    function clearChat() {
        chatHistory = [];
        try { localStorage.removeItem(storageKey()); } catch (e) {}
        renderMessages();
    }
    $('#exment-ai-newchat').off('click' + NS).on('click' + NS, clearChat);

    function greetingHtml() {
        return '<div class="ai-msg assistant"><div class="ai-bubble">' +
            escHtml(LANG.greeting) +
            '</div></div>';
    }

    /* ================================================================
       Suggestion chips
    ================================================================ */
    $(document).on('click' + NS, '.ai-suggestion-chip', function () {
        var prompt = $(this).data('prompt');
        if (prompt) { $('#exment-ai-input').val(prompt); sendMessage(); }
    });

    /* ================================================================
       Send message
    ================================================================ */
    // Enter = send, Shift+Enter = newline. keydown so we can stop the default
    // newline before the textarea grows.
    $('#exment-ai-input').off('keydown' + NS).on('keydown' + NS, function (e) {
        // Don't send while an IME composition is active (e.g. confirming Japanese
        // kanji conversion with Enter); only a real Enter press should send.
        var composing = e.isComposing || (e.originalEvent && e.originalEvent.isComposing) || e.which === 229;
        if (e.which === 13 && !e.shiftKey && !composing) { e.preventDefault(); sendMessage(); }
    });
    function autoGrowInput() {
        var el = document.getElementById('exment-ai-input');
        if (!el) return;
        el.style.height = 'auto';
        el.style.height = Math.min(el.scrollHeight, 120) + 'px';
    }
    function resetInputHeight() {
        var el = document.getElementById('exment-ai-input');
        if (el) el.style.height = '';
    }
    $('#exment-ai-input').off('input' + NS).on('input' + NS, autoGrowInput);
    $('#exment-ai-send').off('click' + NS).on('click' + NS, sendMessage);

    function sendMessage() {
        if (isSending) return;
        var prompt = $('#exment-ai-input').val().trim();
        if (!prompt) return;
        if (!chartSuuid) { appendError(LANG.no_chart); return; }

        isSending = true;
        appendMsg('user', prompt);
        $('#exment-ai-input').val('');
        resetInputHeight();
        showLoading();

        var filteredHistory = chatHistory
            .slice(-6)
            .map(function (h) { return { role: h.role, content: h.content }; });

        $.ajax({
            url:         admin_url('webapi/ai-chat'),
            type:        'POST',
            headers:     { 'X-CSRF-TOKEN': csrfToken },
            contentType: 'application/json',
            data: JSON.stringify({
                prompt:        prompt,
                context_suuid: chartSuuid,
                history:       filteredHistory
            }),
            success: function (res) {
                hideLoading();
                isSending = false;
                if (res.success) {
                    // A chart suggestion (if any) is attached to THIS assistant message and
                    // rendered inside its bubble — not in a shared bar — so a later unrelated
                    // question never leaves a stale "add" button behind. cid lets us mark it
                    // "added" so it stays disabled across reloads.
                    var chart = res.chart_suggestion || null;
                    var cid   = chart ? ('c' + Date.now() + Math.floor(Math.random() * 1000)) : null;
                    appendMsg('assistant', res.reply, chart, cid, false);
                    chatHistory.push({ role: 'user',      content: prompt });
                    chatHistory.push({ role: 'assistant', content: res.reply, chart: chart, cid: cid, chartAdded: false });
                    saveHistory();
                } else {
                    appendError(res.message || res.reply || LANG.error_generic);
                }
            },
            error: function (xhr) {
                hideLoading();
                isSending = false;
                var msg = (xhr.responseJSON && xhr.responseJSON.message)
                    ? xhr.responseJSON.message : LANG.error_connect;
                if (xhr.status === 429) {
                    msg = xhr.responseJSON && xhr.responseJSON.message
                        ? xhr.responseJSON.message : LANG.error_rate;
                }
                appendError(msg);
            }
        });
    }

    /* ================================================================
       Add suggested chart to dashboard — delegated: each suggestion carries
       its own config (data-chart) + id (data-cid), so the right chart is
       created regardless of how many suggestions are in the conversation.
    ================================================================ */
    $(document).off('click' + NS, '.ai-add-chart-inline').on('click' + NS, '.ai-add-chart-inline', function () {
        if (!DASHBOARD_ID) return;
        // Re-entrancy guard: a single click can dispatch this handler more than once (and
        // disabling the button mid-dispatch does not stop an already-queued handler). Without
        // this, one click could POST twice — two error bubbles on failure, or two boxes on success.
        if (isAddingChart) return;
        var $btn  = $(this);
        var $card = $btn.closest('.ai-chart-suggest');
        var cid   = $btn.attr('data-cid');
        var cfg;
        try { cfg = JSON.parse($btn.attr('data-chart')); } catch (e) { return; }
        if (!cfg) return;

        isAddingChart = true;
        $btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> ' + escHtml(LANG.adding));

        $.ajax({
            url:         admin_url('webapi/ai-chart-create'),
            type:        'POST',
            headers:     { 'X-CSRF-TOKEN': csrfToken },
            contentType: 'application/json',
            data: JSON.stringify({ dashboard_id: DASHBOARD_ID, chart_config: cfg }),
            success: function (res) {
                if (res.success) {
                    // Persist "added" so this suggestion stays disabled after the reload.
                    markChartAdded(cid);
                    $card.addClass('added').html(
                        '<div class="ai-chart-added-note"><i class="fa fa-check-circle"></i> ' + escHtml(LANG.added_success) + '</div>'
                    );
                    // The new box has no DOM element yet, so reload to render it.
                    // Keep isAddingChart = true: the page is reloading, no further clicks matter.
                    setTimeout(function () { window.location.reload(); }, 900);
                } else {
                    isAddingChart = false;
                    $btn.prop('disabled', false).html('<i class="fa fa-plus"></i> ' + escHtml(LANG.add_to_dashboard));
                    appendError(res.message || LANG.create_failed);
                }
            },
            error: function (xhr) {
                isAddingChart = false;
                $btn.prop('disabled', false).html('<i class="fa fa-plus"></i> ' + escHtml(LANG.add_to_dashboard));
                appendError((xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : LANG.create_error);
            }
        });
    });

    // Mark a suggestion as added in the persisted history (matched by client id).
    function markChartAdded(cid) {
        if (!cid) return;
        for (var i = 0; i < chatHistory.length; i++) {
            if (chatHistory[i].cid === cid) { chatHistory[i].chartAdded = true; break; }
        }
        saveHistory();
    }

    /* ================================================================
       Helpers
    ================================================================ */
    // role: 'user' | 'assistant'. For assistant turns, an optional `chart` object
    // (config from the backend) renders an inline "add to dashboard" card inside the
    // bubble — disabled with a ✓ note when `added` is true.
    function appendMsg(role, text, chart, cid, added) {
        var chartHtml = '';
        if (role === 'assistant' && chart && chart.title) {
            var inner;
            if (added) {
                inner = '<div class="ai-chart-added-note"><i class="fa fa-check-circle"></i> ' + escHtml(LANG.added) + '</div>';
            } else if (!CAN_EDIT) {
                // View-only users can see the suggestion but cannot create boxes
                // (the backend enforces this too) — show a note instead of the button.
                inner = '<div class="ai-chart-added-note" style="color:#888">' +
                    '<i class="fa fa-info-circle"></i> ' + escHtml(LANG.need_edit_perm) + '</div>';
            } else {
                inner = '<button class="ai-add-chart-inline btn btn-xs btn-success" data-cid="' + escAttr(cid || '') +
                    '" data-chart="' + escAttr(JSON.stringify(chart)) + '">' +
                    '<i class="fa fa-plus"></i> ' + escHtml(LANG.add_to_dashboard) + '</button>';
            }
            chartHtml =
                '<div class="ai-chart-suggest' + (added ? ' added' : '') + '">' +
                '<div class="ai-chart-suggest-title"><i class="fa fa-bar-chart"></i> <span>' + escHtml(chart.title) + '</span></div>' +
                inner +
                '</div>';
        }
        $('#exment-ai-messages').append(
            '<div class="ai-msg ' + escHtml(role) + '">' +
            '<div class="ai-bubble">' + escHtml(text) + chartHtml + '</div>' +
            '</div>'
        );
        scrollBottom();
    }

    function appendError(msg) {
        $('#exment-ai-messages').append(
            '<div class="ai-msg assistant"><div class="ai-bubble error-bubble">' +
            '<i class="fa fa-exclamation-circle"></i> ' + escHtml(msg) + '</div></div>'
        );
        scrollBottom();
    }

    function showLoading() {
        $('#exment-ai-messages').append(
            '<div id="exment-ai-loading" class="ai-msg assistant">' +
            '<div class="ai-bubble"><i class="fa fa-circle-o-notch fa-spin"></i> ' + escHtml(LANG.processing) + '</div></div>'
        );
        scrollBottom();
    }
    function hideLoading()  { $('#exment-ai-loading').remove(); }
    function scrollBottom() { var el = document.getElementById('exment-ai-messages'); if (el) el.scrollTop = el.scrollHeight; }

    // NOTE: entity strings are split (e.g. '&'+'amp;') on purpose. Exment's pjax
    // pipeline HTML-decodes the injected fragment, so a literal '&#39;' would be
    // decoded and break this script. Splitting leaves no decodable entity in the
    // source while producing the same output.
    function escHtml(s) {
        return String(s).replace(/&/g,'&'+'amp;').replace(/</g,'&'+'lt;').replace(/>/g,'&'+'gt;')
                        .replace(/"/g,'&'+'quot;').replace(/\n/g,'<br>');
    }
    function escAttr(s) { return String(s).replace(/"/g, '&'+'quot;').replace(/'/g, '&#'+'39;'); }

    // Initialise: suggestions + an empty greeting (a real conversation loads when ✨ is clicked).
    renderSuggestions();
    renderMessages();

}(jQuery));
</script>
