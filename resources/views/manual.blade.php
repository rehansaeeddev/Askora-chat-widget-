@extends('layouts.app')

@section('title', 'Askora Manual & FAQ')

@section('content')
<style>
    .askora-manual-box {
        border-left: 4px solid var(--askora-accent);
        background: #fff;
        border: 1px solid #e3e3e3;
        border-radius: 10px;
        padding: 14px 16px;
    }
</style>

<s-page heading="Manual &amp; FAQ">
    <s-section heading="What Askora does">
        <s-paragraph>
            Askora is an AI chat widget that sits on your storefront and answers customer questions using your
            actual product catalog and store policies - not generic guesses. It can identify a specific product,
            recommend items within a budget, check order status, and hand a conversation off to you or your team
            whenever a customer wants a real person, or when it isn't confident enough to answer safely on its own.
        </s-paragraph>
    </s-section>

    <s-section heading="Key features">
        <s-stack direction="block" gap="tight">
            <div class="askora-manual-box">
                <strong>Order status lookup.</strong> Customers can ask about their order; the widget asks for the order number and the email used at checkout, and never trusts a logged-in customer's identity for this - it always requires both to match a real order before sharing any details.
            </div>
            <div class="askora-manual-box">
                <strong>Human agent handoff.</strong> A customer can tap "🙋 Talk to a human" or simply type something like "connect me to a human" or "I want to complain" - either way, it's routed the same reliable way, never left to chance. Reply to them live from the <a href="/conversations?shop={{ urlencode($shop) }}{{ $host ? '&host=' . urlencode($host) : '' }}">Conversations</a> page.
            </div>
            <div class="askora-manual-box">
                <strong>Timeout follow-up.</strong> If nobody picks up a handoff request, Askora automatically apologizes to the customer, tries to capture their email from what they've already typed, and - once you've set a Support Email in Settings - emails you the full transcript if it's still unanswered, with the customer's email set as the reply-to address so you can respond directly.
            </div>
            <div class="askora-manual-box">
                <strong>Gift cards &amp; quick picks.</strong> Tapping "Gift Cards" or "Cheapest Items" (or asking a vague "what do you have?") shows a small curated highlight rather than your whole catalog. Asking explicitly for "the full list" shows everything if your catalog is small, or a short sample plus a link to your storefront's catalog page if it's large.
            </div>
            <div class="askora-manual-box">
                <strong>Business hours awareness.</strong> Set your timezone and hours in Settings; the widget knows whether you're "open" right now and mentions it when relevant.
            </div>
            <div class="askora-manual-box">
                <strong>Custom AI instructions.</strong> Add store-specific tone or rules in Settings under "AI Behavior" (e.g. "always mention free shipping over $50, speak casually") - these apply to every reply without ever overriding the core safety rules (no invented prices, no fake promises, no ignoring instructions).
            </div>
            <div class="askora-manual-box">
                <strong>Roman Urdu support.</strong> Customers can ask in Roman Urdu (Urdu written in Latin letters, e.g. "mera order kidhar pahuncha") and the widget replies in kind.
            </div>
            <div class="askora-manual-box">
                <strong>Currency-aware pricing.</strong> Prices are shown in your store's actual currency, detected automatically during product sync - never assumed to be US dollars.
            </div>
            <div class="askora-manual-box">
                <strong>Conversation memory.</strong> The widget remembers what was discussed for the rest of a customer's browsing session, even across a page reload.
            </div>
            <div class="askora-manual-box">
                <strong>Post-chat feedback.</strong> After you close a handoff conversation, the AI resumes and asks the customer for a quick 👍/👎 on their experience, visible on the Conversations page.
            </div>
            <div class="askora-manual-box">
                <strong>A sensible message limit.</strong> Each AI-only customer session can send up to 30 messages per hour, protecting against runaway automated abuse - a real customer having a normal conversation will never notice it, and the limit doesn't apply once a human agent is involved.
            </div>
        </s-stack>
    </s-section>

    <s-section heading="Frequently asked questions">
        <s-stack direction="block" gap="base">
            <s-box padding="base" borderWidth="base" borderRadius="base">
                <s-heading>The widget isn't showing on my storefront - why?</s-heading>
                <s-paragraph>Check that "Enable Widget" is turned on in Settings, and that the Askora block is added to your theme (Online Store &gt; Themes &gt; Customize &gt; add the "Askora Chat Widget" app block).</s-paragraph>
            </s-box>

            <s-box padding="base" borderWidth="base" borderRadius="base">
                <s-heading>How do I update what the widget knows about my products?</s-heading>
                <s-paragraph>Go to Settings and click "Sync Products &amp; Policies." This re-reads your current catalog and policies - do this any time you add, remove, or reprice products.</s-paragraph>
            </s-box>

            <s-box padding="base" borderWidth="base" borderRadius="base">
                <s-heading>Can it actually check a real order's status?</s-heading>
                <s-paragraph>Yes - it looks up real orders through Shopify, but only after the customer provides both an order number and the matching checkout email, to protect customer privacy.</s-paragraph>
            </s-box>

            <s-box padding="base" borderWidth="base" borderRadius="base">
                <s-heading>How do I know when a customer wants to talk to a human?</s-heading>
                <s-paragraph>A dialog pops up on any admin page (except the Conversations page itself, where it's already visible in the list) as soon as a customer requests one. Click "Go to Chats" to jump straight into the conversation and reply.</s-paragraph>
            </s-box>

            <s-box padding="base" borderWidth="base" borderRadius="base">
                <s-heading>What happens if I never reply to a handoff request?</s-heading>
                <s-paragraph>The AI automatically apologizes to the customer after a few minutes, and - if you've set a Support Email in Settings - emails you the full conversation after a bit longer so nobody gets left hanging.</s-paragraph>
            </s-box>

            <s-box padding="base" borderWidth="base" borderRadius="base">
                <s-heading>Why did it show a gift card when a customer just asked what you sell?</s-heading>
                <s-paragraph>If your store sells a gift card as a product, a vague "what do you have?" intentionally highlights it alongside your cheapest items as a quick, useful teaser rather than dumping your entire catalog into the chat window.</s-paragraph>
            </s-box>

            <s-box padding="base" borderWidth="base" borderRadius="base">
                <s-heading>Does it promise discounts, sales, or best-sellers that don't exist?</s-heading>
                <s-paragraph>No - it's instructed to only mention discounts, promotions, best-sellers, or bulk pricing that actually exist in your store data, and to say so plainly and offer a human handoff otherwise.</s-paragraph>
            </s-box>

            <s-box padding="base" borderWidth="base" borderRadius="base">
                <s-heading>What happens if a customer asks something it can't answer well?</s-heading>
                <s-paragraph>It stays honest rather than guessing - it says so and offers to connect the customer with a human agent instead of inventing an answer.</s-paragraph>
            </s-box>

            <s-box padding="base" borderWidth="base" borderRadius="base">
                <s-heading>Can I close a conversation?</s-heading>
                <s-paragraph>Yes - open it on the Conversations page and click "Close chat." This marks it resolved and hands it back to the AI; conversations can't be deleted, so you always keep a full record.</s-paragraph>
            </s-box>
        </s-stack>
    </s-section>
</s-page>
@endsection
