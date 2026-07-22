<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="shopify-api-key" content="{{ env('SHOPIFY_API_KEY') }}">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <script src="https://cdn.shopify.com/shopifycloud/app-bridge.js"></script>
    <script src="https://cdn.shopify.com/shopifycloud/polaris.js"></script>
    <title>@yield('title', 'Askora')</title>
    <style>
        html, body { margin: 0; padding: 0; }
        :root {
            /* Shared admin-panel accent palette - independent of the
               per-merchant customer-widget color (that one's configurable
               in Settings and only affects the storefront widget). */
            --askora-accent: #6d28d9;
            --askora-accent-soft: #f3ecfe;
            --askora-success: #1f8a4c;
            --askora-success-soft: #e6f4ea;
            --askora-warning: #b45309;
            --askora-warning-soft: #fef3e0;
        }
        .askora-stat-tile {
            border: 1px solid #e3e3e3;
            border-radius: 10px;
            padding: 16px;
            min-width: 140px;
            border-left: 4px solid var(--askora-accent);
            background: #fff;
        }
        .askora-stat-number {
            font-size: 26px;
            font-weight: 700;
            color: var(--askora-accent);
            line-height: 1.2;
        }
        .askora-stat-label {
            font-size: 13px;
            color: #6b6b6b;
            margin-top: 2px;
        }
        .askora-pill {
            display: inline-block;
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
            padding: 2px 8px;
            border-radius: 999px;
        }
        .askora-pill-accent { background: var(--askora-accent-soft); color: var(--askora-accent); }
        .askora-pill-success { background: var(--askora-success-soft); color: var(--askora-success); }
        .askora-pill-warning { background: var(--askora-warning-soft); color: var(--askora-warning); }
        /* All "askora-handoff-alert-*" names below are unique to this one
           feature and not reused by any page's own script/styles, so they
           can't collide with what dashboard/settings/conversations pages
           already do in their own <script> blocks. */
        .askora-handoff-alert-modal {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.4);
            z-index: 999999;
            align-items: center;
            justify-content: center;
        }
        .askora-handoff-alert-modal.askora-handoff-alert-open {
            display: flex;
        }
        .askora-handoff-alert-box {
            background: #fff;
            border-radius: 12px;
            padding: 24px;
            max-width: 340px;
            width: calc(100% - 40px);
            box-shadow: 0 20px 50px -12px rgba(0, 0, 0, 0.45);
        }
        .askora-handoff-alert-box h3 {
            margin: 0 0 8px;
            font-size: 16px;
        }
        .askora-handoff-alert-box p {
            margin: 0 0 20px;
            font-size: 14px;
            color: #3a3a3a;
        }
        .askora-handoff-alert-actions {
            display: flex;
            justify-content: flex-end;
            gap: 8px;
        }
        .askora-handoff-alert-actions button {
            padding: 8px 16px;
            border-radius: 8px;
            font-size: 14px;
            cursor: pointer;
        }
        #askora-handoff-alert-cancel {
            border: 1px solid #c9cccf;
            background: #fff;
        }
        #askora-handoff-alert-goto {
            border: none;
            background: #1a1a1a;
            color: #fff;
        }
    </style>
</head>

<body>
    @php
        // App Bridge hoists these links into Shopify's own left admin nav
        // (under Apps > Askora), so every link must carry shop/host to stay
        // embedded across internal navigations.
        $navQuery = 'shop=' . urlencode($shop) . ($host ? '&host=' . urlencode($host) : '');
    @endphp
    <ui-nav-menu>
        <a href="/?{{ $navQuery }}" rel="home">Home</a>
        <a href="/settings?{{ $navQuery }}">Settings</a>
        <a href="/conversations?{{ $navQuery }}">Conversations</a>
        <a href="/analytics?{{ $navQuery }}">Analytics</a>
        <a href="/manual?{{ $navQuery }}">Manual &amp; FAQ</a>
    </ui-nav-menu>
    @yield('content')

    <div id="askora-handoff-alert-modal" class="askora-handoff-alert-modal">
        <div class="askora-handoff-alert-box">
            <h3>A customer wants to chat</h3>
            <p id="askora-handoff-alert-text">A customer is waiting for a human agent.</p>
            <div class="askora-handoff-alert-actions">
                <button type="button" id="askora-handoff-alert-cancel">Cancel</button>
                <button type="button" id="askora-handoff-alert-goto">Go to Chats</button>
            </div>
        </div>
    </div>

    <script>
        // Isolated in its own function so none of these names touch the
        // global scope - every page (Settings, Conversations, etc.) already
        // declares its own `var shop`, `var csrfToken`, `loadList()`, etc. at
        // the top level, and this runs on every one of those pages too.
        (function () {
            var pageShop = "{{ $shop }}";
            var pageHost = "{{ $host }}";
            var modalEl = document.getElementById("askora-handoff-alert-modal");
            var textEl = document.getElementById("askora-handoff-alert-text");
            var cancelBtn = document.getElementById("askora-handoff-alert-cancel");
            var gotoBtn = document.getElementById("askora-handoff-alert-goto");
            var SEEN_KEY = "askora_handoff_alert_seen_" + pageShop;

            function getSeenTokens() {
                try {
                    return JSON.parse(sessionStorage.getItem(SEEN_KEY) || "[]");
                } catch (e) {
                    return [];
                }
            }

            function markSeen(fingerprint) {
                try {
                    var seen = getSeenTokens();
                    seen.push(fingerprint);
                    sessionStorage.setItem(SEEN_KEY, JSON.stringify(seen.slice(-100)));
                } catch (e) {}
            }

            // Keyed on the request's own raw timestamp, not just the bare
            // session_token - a customer can summon a human, get dismissed,
            // then summon again later in a genuinely new request using the
            // same widget tab/session_token (beginHandoff() updates the same
            // conversation row in place, so neither the token nor its id
            // ever changes between requests). Keying on the token alone
            // would permanently suppress every future alert for that
            // customer after the first dismissal, even for a brand new
            // request - and the humanized "1 minute ago" display string
            // isn't stable enough either, since it changes every poll.
            function fingerprintOf(conversation) {
                return conversation.session_token + ":" + conversation.requested_at_raw;
            }

            function showAlert(conversation) {
                textEl.textContent = conversation.last_message
                    ? "A customer says: “" + conversation.last_message + "”"
                    : "A customer is waiting for a human agent.";
                modalEl.classList.add("askora-handoff-alert-open");

                cancelBtn.onclick = function () {
                    markSeen(fingerprintOf(conversation));
                    modalEl.classList.remove("askora-handoff-alert-open");
                };

                gotoBtn.onclick = function () {
                    markSeen(fingerprintOf(conversation));
                    var query = "shop=" + encodeURIComponent(pageShop) + (pageHost ? "&host=" + encodeURIComponent(pageHost) : "");
                    window.location.href = "/conversations?" + query;
                };
            }

            function poll() {
                // Already on the Conversations page - that page's own list
                // already shows this, no need to also pop a dialog over it.
                if (window.location.pathname === "/conversations") return;

                fetch("/apps/admin/conversations?shop=" + encodeURIComponent(pageShop))
                    .then(function (res) {
                        return res.json();
                    })
                    .then(function (data) {
                        var seen = getSeenTokens();
                        var pending = (data.conversations || []).find(function (c) {
                            return c.status === "handoff_requested" && seen.indexOf(fingerprintOf(c)) === -1;
                        });

                        if (pending && !modalEl.classList.contains("askora-handoff-alert-open")) {
                            showAlert(pending);
                        }
                    })
                    .catch(function () {});
            }

            poll();
            setInterval(poll, 12000);
        })();
    </script>
</body>
</html>
