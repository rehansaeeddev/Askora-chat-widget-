# Askora — Build Roadmap

What got built, in order, and why. Grouped by phase rather than strict chronology, since several fixes happened in bursts triggered by live testing.

---

## Phase 1 — Admin Navigation Fix
- Removed a hand-rolled sidebar (a workaround from a previous failed attempt) and wired up real Shopify App Bridge navigation (`<ui-nav-menu>`), so Home/Settings/Analytics/Manual & FAQ show up nested under **Apps → Askora** in Shopify's own left admin nav, like every other embedded app.
- Root cause of the original failure: the app loaded Polaris (`polaris.js`) but never loaded App Bridge (`app-bridge.js`) — nav-hoisting silently did nothing without it.

## Phase 2 — AI Quality & Safety Hardening
- Stress-tested the chatbot adversarially (prompt injection, jailbreaks, SQLi/XSS, profanity, fake discount requests) — most defenses held.
- Found and fixed real hallucinations with **deterministic routing** (never trust the LLM alone for anything with a guaranteed-correct answer):
  - Fake "best-selling product" claims (no real sales data exists) → `isBestSellerIntent()`.
  - A "connect me to a human" request answered with a fabricated fake "Contact Us" procedure → `isHumanHandoffIntent()`.
  - "I want to complain" timing out on the LLM → `isComplaintIntent()`, routed to the same real handoff.
- Along the way, fixed two false-positive regex/fuzzy-match bugs these new detectors introduced (word-order rigidity, and a coincidental edit-distance match between "sending" and "trending").
- Grew the LLM system prompt from 19 to **34 rules** covering: bot transparency, fake urgency/scarcity, competitor comparisons, "small favor" off-topic tasks, fake action promises, sensitive data (card numbers), hiding the tech stack, return/chargeback fraud coaching, other-customers' privacy, unverified ethical/health marketing claims, encoded jailbreak attempts, medical advice, fake promo codes, legal/warranty overreach, and offensive content.
- Added a merchant-facing **Custom Instructions** field (Settings → AI Behavior) so store-specific tone/rules can be added without ever overriding the core safety rules.

## Phase 3 — Widget Settings & Storefront Sync
- Fixed Position/Color settings not working: they were plain HTML inputs sitting inside Shopify's Polaris web components, which don't support that — switched to real `<s-select>`/`<s-color-picker>`.
- Bigger discovery: the storefront widget **never fetched its own config at all** — color, position, the enable/disable toggle, welcome/offline messages were all dead settings. Wired up the fetch and applied everything correctly.
- Fixed a text-contrast bug where light/white widget colors made header and button text invisible (`readableTextColor()` helper).
- Redesigned the floating button: bold "ASK" text label, bigger circle, double-ring badge matching a design sketch, with the ring color following the merchant's chosen color.

## Phase 4 — Human Agent Handoff (the big feature, built via a formal plan)
- New `conversations` table + `chat_questions.sender` column + `widget_settings.support_email`.
- Customer can request a human via a quick-reply button or by typing it naturally — both routed identically and reliably.
- New **Conversations** admin page (nested in the nav like every other page): full per-customer thread (AI + customer + agent messages together), reply box, close button.
- AI goes silent and the 30-msg/hour limit lifts automatically once a human is engaged; resumes automatically once the agent closes the chat, with a feedback prompt (👍/👎).
- Automatic timeout escalation: apology + email auto-capture at N minutes, a complaint email (with the customer's email as Reply-To) to the merchant at M minutes if still unanswered — both thresholds configurable via `.env` for testing.
- Real email delivery wired up through **Resend** (was log-only before) — including catching a subtle bug where long-running queue/scheduler processes needed restarting to pick up new `.env` credentials.

## Phase 5 — Handoff Bug Hunt (found through live testing, not speculation)
- Duplicate "connecting you..." message shown twice on the very first handoff trigger (missing message-id tracking between the direct response and the follow-up poll).
- Customer messages silently vanishing after a reload (never persisted to history during an active handoff).
- An endless identical "we need your email" loop with zero feedback on a malformed attempt — now acknowledges it and asks to double-check.
- A permanent "already dismissed" bug in the cross-page alert dialog, where summoning a human a second time from the same browser tab never re-alerted (fixed by fingerprinting on the request's raw timestamp, not just the customer's token).
- An Ollama cold-start gap after a handoff closes — added a background warm-up ping so the next AI question doesn't pay the full cold-start cost.

## Phase 6 — Multi-Customer Identity
- Real requirement: an agent juggling several waiting customers needs to tell them apart reliably, with zero risk of replies crossing wires (confirmed structurally impossible — every reply is scoped to a private `session_token`).
- Added the customer's email (or a stable `Guest-XXXXX` label for anonymous visitors) to the conversation list, the thread header, and every individual customer message bubble.
- Wired up **automatic, verified email capture** from a logged-in Shopify customer's real account (`{{ customer.email }}` via Liquid) — never asked for, always takes priority over a guessed one.
- Along the way, found and fixed a significant pre-existing bug: most customer messages (anything answered by the AI, not just handoff ones) were stored with the wrong `sender` value and were invisible in the Conversations thread entirely — fixed without a schema change.

## Phase 7 — Admin Panel Polish & Business Positioning
- Added a shared color system across the admin panel (Dashboard, Conversations, Manual) and expanded the Dashboard with real store data: products synced, currency, support-email/custom-instructions setup status, business hours, pending conversations, and a "Leads Captured" stat.
- Completely rewrote the Manual & FAQ page, which had gone stale and never mentioned any of the handoff/custom-instructions/feedback features.
- Mined real 1-star reviews of a competing chat app (across 6+ countries/languages) for concrete positioning — forced sign-in killing lead capture was the dominant, universal complaint. Used this to draft honest, competitor-name-free App Store listing copy and a changelog blurb.
- Renamed the app from "Askora (Laravel)" to "Askora."

---

## Known open items (discussed, not yet built)
- No individual staff login — "the agent" is currently whoever has the admin open, not a per-employee account.
- Local Ollama is a single-inference-slot bottleneck — fine for one developer testing, not sized for real concurrent production traffic. Production should move to a hosted LLM API (or a properly resourced dedicated Ollama host).
- Resend is still sending from the shared sandbox address (`onboarding@resend.dev`) — needs your own verified domain before this is customer-facing.
- No real per-agent authentication/shift system, as scoped early on in the handoff feature's plan.
