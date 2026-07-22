@extends('layouts.app')

@section('title', 'Askora Conversations')

@section('content')
<style>
    .conv-row {
        display: flex;
        justify-content: space-between;
        align-items: center;
        padding: 10px 0;
        border-bottom: 1px solid #e3e3e3;
        cursor: pointer;
    }
    .conv-row:last-child { border-bottom: none; }
    .conv-row.is-selected { background: #f4f4f4; }
    .conv-status {
        display: inline-block;
        font-size: 11px;
        font-weight: 600;
        text-transform: uppercase;
        padding: 2px 8px;
        border-radius: 999px;
        margin-right: 8px;
    }
    .conv-who {
        color: var(--askora-accent);
        margin-right: 6px;
    }
    /* Matches the shared askora-pill-* palette used on the Dashboard, so
       status colors read consistently across the whole admin panel. */
    .conv-status-handoff_requested { background: var(--askora-warning-soft); color: var(--askora-warning); }
    .conv-status-with_human { background: var(--askora-success-soft); color: var(--askora-success); }
    .conv-status-closed { background: #ececec; color: #6b6b6b; }
    .conv-status-ai { background: var(--askora-accent-soft); color: var(--askora-accent); }
    .conv-thread {
        max-height: 340px;
        overflow-y: auto;
        display: flex;
        flex-direction: column;
        gap: 8px;
        padding: 12px 0;
    }
    .conv-msg {
        max-width: 75%;
        padding: 8px 11px;
        border-radius: 10px;
        font-size: 13px;
        line-height: 1.4;
        white-space: pre-line;
    }
    .conv-msg-from {
        display: block;
        font-size: 11px;
        font-weight: 700;
        color: var(--askora-accent);
        margin-bottom: 2px;
    }
    .conv-msg-customer { align-self: flex-start; background: #f2f4f2; }
    .conv-msg-agent { align-self: flex-end; background: #1a1a1a; color: #fff; }
    .conv-msg-ai { align-self: flex-start; background: #eef0ff; color: #3a3a8c; }
    .conv-reply-row { display: flex; gap: 8px; margin-top: 8px; }
    .conv-reply-row input[type="text"], .conv-reply-row textarea {
        padding: 6px 8px;
        border: 1px solid #c9cccf;
        border-radius: 6px;
        font-size: 14px;
        font-family: inherit;
    }
    #conv-agent-name { width: 140px; }
    #conv-message { flex: 1; resize: vertical; min-height: 32px; max-height: 160px; }
    .conv-suggestion-box {
        border: 1px solid var(--askora-accent-soft);
        background: #f8f9ff;
        border-radius: 8px;
        padding: 10px 12px;
        margin-top: 8px;
    }
    .conv-suggestion-label {
        font-size: 11px;
        font-weight: 700;
        text-transform: uppercase;
        color: var(--askora-accent);
        margin: 0 0 4px;
    }
    #conv-suggestion-text {
        white-space: pre-line;
        font-size: 13px;
        line-height: 1.4;
        margin-bottom: 8px;
    }
</style>

<s-page heading="Conversations">
    <s-section heading="Waiting for a reply">
        <s-paragraph id="conv-empty" style="display:none">No conversations yet.</s-paragraph>
        <div id="conv-list"></div>
    </s-section>

    <s-section heading="Conversation" id="conv-thread-section" style="display:none">
        <s-paragraph id="conv-meta"></s-paragraph>
        <div id="conv-thread" class="conv-thread"></div>
        <div id="conv-suggestion-box" class="conv-suggestion-box" style="display:none">
            <p class="conv-suggestion-label">AI suggested reply</p>
            <div id="conv-suggestion-text"></div>
            <s-button id="conv-suggestion-use">Use this</s-button>
        </div>
        <div class="conv-reply-row">
            <input type="text" id="conv-agent-name" placeholder="Your name (optional)">
            <textarea id="conv-message" rows="1" placeholder="Type a reply..."></textarea>
            <s-button id="conv-send" variant="primary">Send</s-button>
            <s-button id="conv-close">Close chat</s-button>
        </div>
    </s-section>
</s-page>

<script>
    var shop = "{{ $shop }}";
    var csrfToken = document.querySelector('meta[name="csrf-token"]').content;
    var listEl = document.getElementById('conv-list');
    var emptyEl = document.getElementById('conv-empty');
    var threadSection = document.getElementById('conv-thread-section');
    var threadEl = document.getElementById('conv-thread');
    var metaEl = document.getElementById('conv-meta');
    var agentNameInput = document.getElementById('conv-agent-name');
    var messageInput = document.getElementById('conv-message');
    var sendBtn = document.getElementById('conv-send');
    var closeBtn = document.getElementById('conv-close');
    var suggestionBox = document.getElementById('conv-suggestion-box');
    var suggestionText = document.getElementById('conv-suggestion-text');
    var suggestionUseBtn = document.getElementById('conv-suggestion-use');
    var selectedToken = null;
    var listTimer = null;
    var threadTimer = null;
    var suggestionPollTimer = null;
    var lastSuggestedForId = null;
    var currentSuggestionText = '';

    var AGENT_NAME_KEY = 'askora_agent_name';
    agentNameInput.value = localStorage.getItem(AGENT_NAME_KEY) || '';

    function statusLabel(status) {
        return {
            handoff_requested: 'Waiting',
            with_human: 'With agent',
            closed: 'Closed',
            ai: 'AI',
        }[status] || status;
    }

    function loadList() {
        fetch('/apps/admin/conversations?shop=' + encodeURIComponent(shop))
            .then(function (res) { return res.json(); })
            .then(function (data) {
                var conversations = data.conversations || [];
                emptyEl.style.display = conversations.length ? 'none' : 'block';
                listEl.innerHTML = '';

                conversations.forEach(function (conversation) {
                    var row = document.createElement('div');
                    row.className = 'conv-row' + (conversation.session_token === selectedToken ? ' is-selected' : '');
                    // The customer's email (once captured), or a stable
                    // per-visitor "Guest-XXXXX" label otherwise - either way
                    // it's unique per customer, unlike a bare "New visitor"
                    // that looked identical for every anonymous visitor.
                    var whoLabel = conversation.display_name || 'New visitor';
                    row.innerHTML =
                        '<span><span class="conv-status conv-status-' + conversation.status + '">' +
                        statusLabel(conversation.status) + '</span>' +
                        '<strong class="conv-who">' + whoLabel + '</strong><br>' +
                        (conversation.last_message || '(no messages)') + '</span>' +
                        '<span>' + (conversation.last_message_at || '') + '</span>';
                    row.addEventListener('click', function () {
                        selectConversation(conversation.session_token);
                    });
                    listEl.appendChild(row);
                });
            })
            .catch(function () {});
    }

    function selectConversation(sessionToken) {
        selectedToken = sessionToken;
        threadSection.style.display = 'block';
        lastSuggestedForId = null;
        clearTimeout(suggestionPollTimer);
        suggestionBox.style.display = 'none';
        loadList();
        loadThread();
        clearTimeout(threadTimer);
        pollThread();
    }

    function loadThread() {
        if (!selectedToken) return;

        fetch('/apps/admin/conversations/' + encodeURIComponent(selectedToken) + '/messages?shop=' + encodeURIComponent(shop))
            .then(function (res) { return res.json(); })
            .then(function (data) {
                threadEl.innerHTML = '';
                (data.messages || []).forEach(function (message) {
                    var bubble = document.createElement('div');
                    bubble.className = 'conv-msg conv-msg-' + message.sender;

                    // Each customer bubble carries their own identifier
                    // (email or stable Guest-XXXXX label) - useful the
                    // moment an agent scrolls back through a long thread
                    // and needs a reminder of who they're actually reading,
                    // not just at the top of the panel.
                    if (message.from) {
                        var fromLabel = document.createElement('span');
                        fromLabel.className = 'conv-msg-from';
                        fromLabel.textContent = message.from;
                        bubble.appendChild(fromLabel);
                        bubble.appendChild(document.createTextNode(message.text));
                    } else {
                        bubble.textContent = message.text;
                    }

                    threadEl.appendChild(bubble);
                });
                threadEl.scrollTop = threadEl.scrollHeight;
                // The raw session_token is meaningless to a human at a
                // glance - showing the customer's email (or stable guest
                // label) instead is what actually lets an agent confirm
                // they're replying to the right person before hitting send.
                metaEl.textContent = 'Chatting with: ' + (data.display_name || 'New visitor');

                if (data.status === 'with_human') {
                    maybeTriggerSuggestion(data.messages || []);
                } else {
                    clearTimeout(suggestionPollTimer);
                    suggestionBox.style.display = 'none';
                }
            })
            .catch(function () {});
    }

    function maybeTriggerSuggestion(messages) {
        var lastCustomerMessage = null;
        for (var i = messages.length - 1; i >= 0; i--) {
            if (messages[i].sender === 'customer') {
                lastCustomerMessage = messages[i];
                break;
            }
        }

        if (!lastCustomerMessage) {
            suggestionBox.style.display = 'none';
            return;
        }

        if (lastCustomerMessage.raw_id === lastSuggestedForId) return;

        lastSuggestedForId = lastCustomerMessage.raw_id;
        triggerSuggestion();
    }

    function triggerSuggestion() {
        var token = selectedToken;
        if (!token) return;

        fetch('/apps/admin/conversations/' + encodeURIComponent(token) + '/suggest?shop=' + encodeURIComponent(shop), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify({}),
        })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (token !== selectedToken) return;

                if (data.status === 'pending') {
                    suggestionBox.style.display = 'block';
                    suggestionText.textContent = 'Thinking...';
                    suggestionUseBtn.setAttribute('disabled', 'true');
                    clearTimeout(suggestionPollTimer);
                    pollSuggestion(token);
                } else if (data.status === 'done' || data.status === 'failed') {
                    applySuggestionResult(token, data);
                }
            })
            .catch(function () {});
    }

    function pollSuggestion(token) {
        suggestionPollTimer = setTimeout(function () {
            if (token !== selectedToken) return;

            fetch('/apps/admin/conversations/' + encodeURIComponent(token) + '/suggest?shop=' + encodeURIComponent(shop))
                .then(function (res) { return res.json(); })
                .then(function (data) {
                    if (token !== selectedToken) return;

                    if (data.status === 'pending') {
                        pollSuggestion(token);
                    } else {
                        applySuggestionResult(token, data);
                    }
                })
                .catch(function () {});
        }, 2000);
    }

    function applySuggestionResult(token, data) {
        if (data.status === 'done' && data.reply) {
            currentSuggestionText = data.reply;
            suggestionBox.style.display = 'block';
            suggestionText.textContent = data.reply;
            suggestionUseBtn.removeAttribute('disabled');
        } else {
            suggestionBox.style.display = 'none';
        }
    }

    function pollThread() {
        threadTimer = setTimeout(function () {
            loadThread();
            pollThread();
        }, 5000);
    }

    var sendInFlight = false;

    function sendReply() {
        var message = messageInput.value.trim();
        if (!message || !selectedToken || sendInFlight) return;

        sendInFlight = true;
        sendBtn.setAttribute('disabled', 'true');
        localStorage.setItem(AGENT_NAME_KEY, agentNameInput.value.trim());

        fetch('/apps/admin/conversations/' + encodeURIComponent(selectedToken) + '/reply?shop=' + encodeURIComponent(shop), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify({
                message: message,
                agent_name: agentNameInput.value.trim(),
            }),
        })
            .then(function () {
                messageInput.value = '';
                // The suggestion was for the customer message that's now
                // been answered - clearing it here (rather than leaving it
                // sitting there re-usable) stops an agent from accidentally
                // clicking "Use this" -> Send a second time for a reply
                // that's already been delivered.
                currentSuggestionText = '';
                clearTimeout(suggestionPollTimer);
                suggestionBox.style.display = 'none';
                loadThread();
                loadList();
            })
            .catch(function () {})
            .finally(function () {
                sendInFlight = false;
                sendBtn.removeAttribute('disabled');
            });
    }

    closeBtn.addEventListener('click', function () {
        if (!selectedToken) return;

        fetch('/apps/admin/conversations/' + encodeURIComponent(selectedToken) + '/close?shop=' + encodeURIComponent(shop), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify({}),
        })
            .then(function () {
                clearTimeout(suggestionPollTimer);
                suggestionBox.style.display = 'none';
                loadThread();
                loadList();
            })
            .catch(function () {});
    });

    suggestionUseBtn.addEventListener('click', function () {
        if (!currentSuggestionText) return;
        messageInput.value = currentSuggestionText;
        messageInput.focus();
    });

    sendBtn.addEventListener('click', sendReply);
    messageInput.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            sendReply();
        }
    });

    loadList();
    listTimer = setInterval(loadList, 10000);
</script>
@endsection
