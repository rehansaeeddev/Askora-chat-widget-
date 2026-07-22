// ---- Askora AI Chat bubble ("At your service") ----
(function () {
  var cwRoot = document.getElementById("cw-root");
  if (!cwRoot) return;

  // A merchant can pick any color, including near-white ones - the fixed
  // white text these elements used before becomes unreadable against a
  // light background, so the text color has to follow the chosen
  // background's actual brightness instead of always assuming it's dark.
  function readableTextColor(hex) {
    var match = /^#?([a-f\d]{2})([a-f\d]{2})([a-f\d]{2})$/i.exec(hex || "");
    if (!match) return "#fff";

    var r = parseInt(match[1], 16);
    var g = parseInt(match[2], 16);
    var b = parseInt(match[3], 16);
    var luminance = (0.299 * r + 0.587 * g + 0.114 * b) / 255;

    return luminance > 0.6 ? "#1a1a1a" : "#fff";
  }

  function renderAskora(shop, config, shopifyCustomerEmail) {
    config = config || {};

    var askoraRoot = document.createElement("div");
    askoraRoot.className =
      "askora-root" + (config.position === "bottom-left" ? " askora-pos-left" : "");
    cwRoot.parentNode.insertBefore(askoraRoot, cwRoot.nextSibling);

    var askoraFab = document.createElement("button");
    askoraFab.className = "askora-fab";
    askoraFab.type = "button";
    askoraFab.setAttribute("aria-label", "At your service");
    askoraFab.innerHTML = '<span class="askora-fab-label">ASK</span>';

    var askoraPanel = document.createElement("div");
    askoraPanel.className = "askora-panel";
    askoraPanel.innerHTML =
      '<div class="askora-head">' +
      '<p class="askora-eyebrow">At your service</p>' +
      "</div>" +
      '<div class="askora-messages"></div>' +
      '<div class="askora-input-row">' +
      '<input type="text" class="askora-input" placeholder="Ask a question..." />' +
      '<button type="button" class="askora-send">Send</button>' +
      "</div>";

    askoraRoot.appendChild(askoraPanel);
    askoraRoot.appendChild(askoraFab);

    // Merchant-picked color, applied directly since it's an arbitrary hex
    // from the color picker, not one of a fixed set of CSS classes.
    if (config.color) {
      var textColor = readableTextColor(config.color);

      askoraFab.style.background = config.color;
      askoraFab.style.color = textColor;
      // Inner circle + outer ring both in the merchant's color, with a
      // fixed white gap between them so the ring reads as a ring instead
      // of blending into the button when both are the same color.
      askoraFab.style.boxShadow =
        "0 10px 24px -8px rgba(0, 0, 0, 0.4), 0 0 0 2px #fff, 0 0 0 5px " +
        config.color;

      var headEl = askoraPanel.querySelector(".askora-head");
      var sendEl = askoraPanel.querySelector(".askora-send");
      if (headEl) {
        headEl.style.background = config.color;
        headEl.style.color = textColor;
      }
      if (sendEl) {
        sendEl.style.background = config.color;
        sendEl.style.color = textColor;
      }
    }

    var messagesEl = askoraPanel.querySelector(".askora-messages");
    var inputEl = askoraPanel.querySelector(".askora-input");
    var sendBtn = askoraPanel.querySelector(".askora-send");

    // Persist the conversation in sessionStorage so the bot still knows what
    // was discussed after a page navigation or reload, for the rest of this
    // browsing session - a plain in-memory array would reset on every page
    // load, which is why it looked like the bot was "forgetting".
    var STORAGE_KEY = "askora_history_" + (shop || "shop");

    function loadStoredHistory() {
      try {
        var raw = sessionStorage.getItem(STORAGE_KEY);
        var parsed = raw ? JSON.parse(raw) : [];
        return Array.isArray(parsed) ? parsed : [];
      } catch (e) {
        return [];
      }
    }

    function saveStoredHistory() {
      try {
        sessionStorage.setItem(STORAGE_KEY, JSON.stringify(history.slice(-40)));
      } catch (e) {}
    }

    var history = loadStoredHistory();

    // A per-browser-tab session token, sent with every question so the
    // server can tell this visitor apart from someone else on the same IP
    // (shared wifi, carrier NAT) for conversation continuity and the
    // per-session message limit. Falls back to a one-off in-memory token if
    // sessionStorage is unavailable (e.g. a locked-down private tab).
    var TOKEN_KEY = "askora_session_token_" + (shop || "shop");

    function generateToken() {
      if (window.crypto && window.crypto.randomUUID) {
        return window.crypto.randomUUID();
      }
      return "xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx".replace(/[xy]/g, function (c) {
        var r = (Math.random() * 16) | 0;
        var v = c === "x" ? r : (r & 0x3) | 0x8;
        return v.toString(16);
      });
    }

    function getSessionToken() {
      try {
        var existing = sessionStorage.getItem(TOKEN_KEY);
        if (existing) return existing;
        var token = generateToken();
        sessionStorage.setItem(TOKEN_KEY, token);
        return token;
      } catch (e) {
        return generateToken();
      }
    }

    var sessionToken = getSessionToken();
    var quickRepliesShown = false;
    var inHandoff = false;
    var conversationTimer = null;

    // Which agent/AI messages from the handoff conversation have already
    // been shown, persisted alongside the rest of the history so a page
    // reload mid-handoff doesn't re-render ones already on screen.
    var LAST_SEEN_KEY = "askora_last_seen_id_" + (shop || "shop");

    function getLastSeenId() {
      try {
        return parseInt(sessionStorage.getItem(LAST_SEEN_KEY) || "0", 10) || 0;
      } catch (e) {
        return 0;
      }
    }

    function saveLastSeenId(id) {
      try {
        sessionStorage.setItem(LAST_SEEN_KEY, String(id));
      } catch (e) {}
    }

    var lastSeenId = getLastSeenId();

    var agentDisplayName = null;

    function addMessage(text, from) {
      var bubble = document.createElement("div");
      bubble.className = "askora-msg askora-msg-" + from;

      if (from === "agent") {
        var labelEl = document.createElement("span");
        labelEl.className = "askora-msg-agent-label";
        labelEl.textContent = agentDisplayName || "Agent";
        bubble.appendChild(labelEl);
        bubble.appendChild(document.createTextNode(text));
      } else {
        bubble.textContent = text;
      }

      if (from === "user" && config.color) {
        bubble.style.background = config.color;
        bubble.style.color = readableTextColor(config.color);
      }
      messagesEl.appendChild(bubble);
      messagesEl.scrollTop = messagesEl.scrollHeight;
    }

    function addProductList(products) {
      if (!products || !products.length) return;

      var listEl = document.createElement("div");
      listEl.className = "askora-product-list";

      products.forEach(function (product) {
        var link = document.createElement("a");
        link.className = "askora-product-card";
        link.href = product.url;
        link.target = "_blank";
        link.rel = "noopener noreferrer";

        if (product.image_url) {
          var imgEl = document.createElement("img");
          imgEl.className = "askora-product-image";
          imgEl.src = product.image_url;
          imgEl.alt = "";
          link.appendChild(imgEl);
        }

        var infoEl = document.createElement("span");
        infoEl.className = "askora-product-info";

        var titleEl = document.createElement("span");
        titleEl.className = "askora-product-title";
        titleEl.textContent = product.title;

        var priceEl = document.createElement("span");
        priceEl.className = "askora-product-price";
        // price arrives already formatted in the store's currency.
        priceEl.textContent = product.price || "";

        infoEl.appendChild(titleEl);
        infoEl.appendChild(priceEl);
        link.appendChild(infoEl);
        listEl.appendChild(link);
      });

      messagesEl.appendChild(listEl);
      messagesEl.scrollTop = messagesEl.scrollHeight;
    }

    var QUICK_REPLIES = [
      { label: "🎁 Gift Cards", message: "gift cards" },
      { label: "💰 Cheapest Items", message: "cheapest items" },
      { label: "📦 Track my Order", message: "track my order" },
      { label: "🙋 Talk to a human", handoff: true },
    ];

    function addQuickReplies() {
      var row = document.createElement("div");
      row.className = "askora-quick-replies";

      QUICK_REPLIES.forEach(function (reply) {
        var btn = document.createElement("button");
        btn.type = "button";
        btn.className = "askora-quick-reply";
        btn.textContent = reply.label;
        btn.addEventListener("click", function () {
          row.remove();
          if (reply.handoff) {
            requestHandoff();
            return;
          }
          inputEl.value = reply.message;
          sendQuestion();
        });
        row.appendChild(btn);
      });

      messagesEl.appendChild(row);
      messagesEl.scrollTop = messagesEl.scrollHeight;
    }

    // Asks the merchant's team to take over this conversation - the AI goes
    // quiet for this session_token (enforced server-side) until an agent
    // closes the chat, and replies are delivered via pollConversation()
    // below instead of the normal ask()/pollForAnswer() request-response
    // flow, since a human reply can take far longer than that flow's
    // 45-second cutoff is designed to wait for.
    function requestHandoff() {
      fetch("/apps/chat-widget/handoff/request", {
        method: "POST",
        credentials: "same-origin",
        headers: {
          "Content-Type": "application/json",
          "ngrok-skip-browser-warning": "true",
        },
        body: JSON.stringify({ shop: shop, session_token: sessionToken, customer_email: shopifyCustomerEmail }),
      })
        .then(function (res) {
          return res.json();
        })
        .then(function (data) {
          inHandoff = true;
          var message = data.message || "Connecting you with a human agent...";
          addMessage(message, "bot");
          history.push({ role: "bot", text: message });
          saveStoredHistory();

          // This message is already displayed above - without recording its
          // id here, the pollConversation() call right below would fetch
          // this exact same message again (it's stored server-side too) and
          // show it a second time.
          if (data.message_id && data.message_id > lastSeenId) {
            lastSeenId = data.message_id;
            saveLastSeenId(lastSeenId);
          }

          clearTimeout(conversationTimer);
          pollConversation();
        })
        .catch(function () {
          addMessage("Something went wrong connecting you to an agent. Please try again.", "bot");
        });
    }

    // Long-lived poll (no 45s cutoff, unlike pollForAnswer) that picks up
    // agent and AI-timeout messages for as long as the conversation is
    // waiting for or with a human, and shows a feedback prompt the moment
    // an agent closes it.
    var pollConversationInFlight = false;

    function pollConversation() {
      // Several call sites (the visibility-change handler, requestHandoff(),
      // sendQuestion()'s handoff_started branch, and this function's own
      // setTimeout chain) can all trigger a poll in quick succession.
      // clearTimeout() only cancels a pending *timer*, not a fetch already in
      // flight - without this guard, two concurrent requests using the same
      // still-unadvanced lastSeenId can both come back with the same new
      // message(s) and both get rendered, showing the customer a duplicate.
      if (pollConversationInFlight) return;
      pollConversationInFlight = true;

      fetch(
        "/apps/chat-widget/conversation/status?shop=" +
          encodeURIComponent(shop) +
          "&session_token=" +
          encodeURIComponent(sessionToken) +
          "&after_id=" +
          lastSeenId,
        { credentials: "same-origin", headers: { "ngrok-skip-browser-warning": "true" } }
      )
        .then(function (res) {
          return res.json();
        })
        .then(function (data) {
          pollConversationInFlight = false;

          if (data.agent_name) agentDisplayName = data.agent_name;

          (data.messages || []).forEach(function (message) {
            // A human agent's reply looks identical to the AI's own answer
            // otherwise - same grey bubble, no way to tell them apart - so
            // agent messages get their own visual style and a name label.
            addMessage(message.text, message.sender === "agent" ? "agent" : "bot");
            history.push({ role: "bot", text: message.text });
            lastSeenId = message.id;
            saveLastSeenId(lastSeenId);
          });
          if (data.messages && data.messages.length) saveStoredHistory();

          if (data.conversation_status === "closed") {
            if (inHandoff) {
              inHandoff = false;
              addFeedbackPrompt();
            }
            return;
          }

          if (data.conversation_status === "handoff_requested" || data.conversation_status === "with_human") {
            inHandoff = true;
            conversationTimer = setTimeout(pollConversation, 4000);
          }
        })
        .catch(function () {
          pollConversationInFlight = false;
          conversationTimer = setTimeout(pollConversation, 4000);
        });
    }

    // Browsers throttle setTimeout heavily in backgrounded tabs, so a reply
    // sent while the customer had the tab out of focus could sit unseen for
    // a long time even with the loop above still technically running - force
    // an immediate check the moment the tab becomes visible again.
    document.addEventListener("visibilitychange", function () {
      if (document.visibilityState === "visible" && inHandoff) {
        clearTimeout(conversationTimer);
        pollConversation();
      }
    });

    function addFeedbackPrompt() {
      addMessage("Is there anything else I can help with? How was your chat with our team?", "bot");

      var row = document.createElement("div");
      row.className = "askora-quick-replies";

      [
        ["👍", "up"],
        ["👎", "down"],
      ].forEach(function (pair) {
        var btn = document.createElement("button");
        btn.type = "button";
        btn.className = "askora-quick-reply";
        btn.textContent = pair[0];
        btn.addEventListener("click", function () {
          row.remove();
          fetch("/apps/chat-widget/feedback", {
            method: "POST",
            credentials: "same-origin",
            headers: {
              "Content-Type": "application/json",
              "ngrok-skip-browser-warning": "true",
            },
            body: JSON.stringify({ shop: shop, session_token: sessionToken, feedback: pair[1] }),
          }).catch(function () {});
        });
        row.appendChild(btn);
      });

      messagesEl.appendChild(row);
      messagesEl.scrollTop = messagesEl.scrollHeight;
    }

    function sendQuestion() {
      var question = inputEl.value.trim();
      if (!question) return;
      addMessage(question, "user");
      inputEl.value = "";
      sendBtn.disabled = true;

      // Mid-handoff, a human is answering, not the AI - showing a "Typing..."
      // bubble here would be misleading, and the reply arrives through
      // pollConversation() (already running), not this request's response.
      var typingEl = null;
      if (!inHandoff) {
        typingEl = document.createElement("div");
        typingEl.className = "askora-msg askora-msg-bot askora-typing";
        typingEl.textContent = "Typing...";
        messagesEl.appendChild(typingEl);
        messagesEl.scrollTop = messagesEl.scrollHeight;
      }

      fetch("/apps/chat-widget/ask", {
        method: "POST",
        credentials: "same-origin",
        headers: {
          "Content-Type": "application/json",
          "ngrok-skip-browser-warning": "true",
        },
        body: JSON.stringify({
          question: question,
          history: history.slice(-8),
          session_token: sessionToken,
          customer_email: shopifyCustomerEmail,
        }),
      })
        .then(function (res) {
          return res.json().then(function (data) {
            return { status: res.status, data: data };
          });
        })
        .then(function (result) {
          var data = result.data;

          if (result.status === 429) {
            if (typingEl) typingEl.remove();
            addMessage(data.answer || "You've reached the message limit for now - please try again later.", "bot");
            sendBtn.disabled = false;
            return;
          }
          if (!data.id) {
            if (typingEl) typingEl.remove();
            addMessage("Something went wrong. Please try again.", "bot");
            sendBtn.disabled = false;
            return;
          }
          if (data.status === "awaiting_human") {
            // Already logged for the agent server-side, but the message
            // still has to be saved into the persisted history here too -
            // without this, it only ever existed live in the DOM for this
            // page view, and reloading (or reopening later) would silently
            // drop every message sent while mid-handoff.
            history.push({ role: "user", text: question });
            saveStoredHistory();
            sendBtn.disabled = false;
            return;
          }
          if (data.status === "handoff_started") {
            // Customer typed the request instead of tapping the quick reply -
            // same real handoff either way, so show the message and switch
            // into the same long-poll requestHandoff() itself starts.
            if (typingEl) typingEl.remove();
            var handoffMessage = data.answer || "Connecting you with a human agent...";
            addMessage(handoffMessage, "bot");
            history.push({ role: "user", text: question });
            history.push({ role: "bot", text: handoffMessage });
            saveStoredHistory();

            // Same reasoning as requestHandoff() - this message is already
            // shown above, so pollConversation() must not re-fetch it too.
            if (data.message_id && data.message_id > lastSeenId) {
              lastSeenId = data.message_id;
              saveLastSeenId(lastSeenId);
            }

            inHandoff = true;
            sendBtn.disabled = false;
            clearTimeout(conversationTimer);
            pollConversation();
            return;
          }
          if (data.status === "done") {
            if (typingEl) typingEl.remove();
            var answer = data.answer || "Sorry, I couldn't find an answer.";
            addMessage(answer, "bot");
            addProductList(data.products);
            history.push({ role: "user", text: question });
            history.push({ role: "bot", text: answer });
            saveStoredHistory();
            sendBtn.disabled = false;
            return;
          }
          pollForAnswer(data.id, typingEl, question);
        })
        .catch(function () {
          if (typingEl) typingEl.remove();
          addMessage("Something went wrong. Please try again.", "bot");
          sendBtn.disabled = false;
        });
    }

    var THINKING_MESSAGES = [
      "Thinking...",
      "Searching our store...",
      "Checking the details...",
      "Almost there...",
    ];

    function pollForAnswer(id, typingEl, question) {
      var startedAt = Date.now();
      var maxWaitMs = 45000;
      var messageIndex = 0;
      var timer = null;

      var messageTimer = setInterval(function () {
        messageIndex = (messageIndex + 1) % THINKING_MESSAGES.length;
        typingEl.textContent = THINKING_MESSAGES[messageIndex];
      }, 3000);

      function stopPolling() {
        clearTimeout(timer);
        clearInterval(messageTimer);
      }

      function nextDelay() {
        // Poll fast at first - most jobs left running here are already close
        // to done - then back off so a slow LLM answer doesn't get hammered.
        var elapsed = Date.now() - startedAt;
        if (elapsed < 2000) return 500;
        if (elapsed < 6000) return 900;
        return 1500;
      }

      function poll() {
        fetch("/apps/chat-widget/ask/status?id=" + encodeURIComponent(id), {
          credentials: "same-origin",
          headers: { "ngrok-skip-browser-warning": "true" },
        })
          .then(function (res) {
            return res.json();
          })
          .then(function (data) {
            if (data.status === "done") {
              stopPolling();
              typingEl.remove();
              var answer = data.answer || "Sorry, I couldn't find an answer.";
              addMessage(answer, "bot");
              addProductList(data.products);
              history.push({ role: "user", text: question });
              history.push({ role: "bot", text: answer });
              saveStoredHistory();
              sendBtn.disabled = false;
              return;
            }

            if (Date.now() - startedAt >= maxWaitMs) {
              stopPolling();
              typingEl.remove();
              addMessage("This is taking longer than expected. Please try again.", "bot");
              sendBtn.disabled = false;
              return;
            }

            timer = setTimeout(poll, nextDelay());
          })
          .catch(function () {
            stopPolling();
            typingEl.remove();
            addMessage("Something went wrong. Please try again.", "bot");
            sendBtn.disabled = false;
          });
      }

      timer = setTimeout(poll, 500);
    }

    // A brand-new visitor (nothing in sessionStorage yet) gets the
    // merchant's configured greeting up front, same as any chat widget -
    // pushed into history (rendered by the forEach below, not here
    // directly) so a returning visitor sees it exactly once, not again on
    // every reload.
    if (!history.length) {
      var greeting = config.online === false ? config.statusText : config.message;
      if (greeting) {
        history.push({ role: "bot", text: greeting });
        saveStoredHistory();
      }
    }

    // Re-render whatever was restored from sessionStorage so the customer
    // sees their prior messages too, not just the model retaining context
    // invisibly. Only the text is restored (not product cards), since those
    // aren't part of the persisted history.
    history.forEach(function (turn) {
      addMessage(turn.text, turn.role === "user" ? "user" : "bot");
    });

    // A page reload doesn't tell us whether this session_token is mid-handoff
    // - that state only lives server-side - so always check once; it's a
    // single cheap request, and pollConversation() itself decides whether to
    // keep going based on what the server reports.
    pollConversation();

    sendBtn.addEventListener("click", sendQuestion);
    inputEl.addEventListener("keydown", function (e) {
      if (e.key === "Enter") sendQuestion();
    });

    askoraFab.addEventListener("click", function () {
      var open = !askoraPanel.classList.contains("askora-open");
      askoraPanel.classList.toggle("askora-open", open);
      askoraFab.classList.toggle("askora-open", open);

      if (open) {
        // Gated on a per-page-load flag rather than history.length - history
        // now survives page reloads (sessionStorage), so a returning visitor
        // would otherwise never see these again after their first message.
        if (!quickRepliesShown) {
          addQuickReplies();
          quickRepliesShown = true;
        }

        fetch("/apps/chat-widget/track", {
          method: "POST",
          credentials: "same-origin",
          headers: {
            "Content-Type": "application/json",
            "ngrok-skip-browser-warning": "true",
          },
          body: JSON.stringify({ type: "widget_open" }),
        }).catch(function () {});
      }
    });
  }

  var shop = cwRoot.dataset.shop;
  // Only set when the storefront visitor is actually logged into their
  // Shopify customer account - a real, verified email straight from
  // Shopify, not a guess pulled from something they happened to type.
  var shopifyCustomerEmail = cwRoot.dataset.customerEmail || "";

  fetch("/apps/chat-widget/config?shop=" + encodeURIComponent(shop), {
    credentials: "same-origin",
    headers: { "ngrok-skip-browser-warning": "true" },
  })
    .then(function (res) {
      return res.json();
    })
    .then(function (config) {
      if (config.enabled) renderAskora(shop, config, shopifyCustomerEmail);
    })
    .catch(function () {});
})();
