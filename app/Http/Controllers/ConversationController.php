<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateReplySuggestionJob;
use App\Jobs\WarmUpOllamaJob;
use App\Models\ChatQuestion;
use App\Models\Conversation;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Shopify\Utils;

class ConversationController extends Controller
{
    /**
     * Same shop + offline-session guard every merchant-facing page in this
     * app uses (see WidgetSettingsController::requireShop()) - duplicated
     * here rather than shared, matching how this app already does it.
     */
    private function requireShop(Request $request): string|Response
    {
        $shop = Utils::sanitizeShopDomain($request->query('shop', ''));

        if (!$shop) {
            return response('Missing shop parameter.', 400);
        }

        $session = Utils::loadOfflineSession($shop);

        if (!$session || !$session->getAccessToken()) {
            return redirect('/auth?shop=' . urlencode($shop));
        }

        return $shop;
    }

    public function index(Request $request)
    {
        $shop = $this->requireShop($request);

        if ($shop instanceof Response) {
            return $shop;
        }

        return view('conversations', [
            'shop' => $shop,
            'host' => $request->query('host', ''),
        ]);
    }

    public function list(Request $request)
    {
        $shop = $this->requireShop($request);

        if ($shop instanceof Response) {
            return $shop;
        }

        // Every distinct customer session, not just ones that requested a
        // handoff - the merchant wants full visibility into every AI
        // conversation, with the ability to jump into any of them, not just
        // an inbox of escalations. Sessions with no `conversations` row yet
        // (the common case - most chats never need a human) are still
        // listed, just with an implicit 'ai' status.
        $sessionTokens = ChatQuestion::where('shop', $shop)
            ->whereNotNull('session_token')
            ->where('session_token', '!=', '')
            ->selectRaw('session_token, max(created_at) as last_at')
            ->groupBy('session_token')
            ->orderByDesc('last_at')
            ->limit(50)
            ->pluck('session_token');

        $conversationsByToken = Conversation::where('shop', $shop)
            ->whereIn('session_token', $sessionTokens)
            ->get()
            ->keyBy('session_token');

        $data = $sessionTokens->map(function (string $sessionToken) use ($shop, $conversationsByToken) {
            $conversation = $conversationsByToken->get($sessionToken);

            $lastMessage = ChatQuestion::where('shop', $shop)
                ->where('session_token', $sessionToken)
                ->orderBy('created_at', 'desc')
                ->first(['question', 'answer', 'sender', 'created_at']);

            return [
                'session_token' => $sessionToken,
                'status' => $conversation->status ?? 'ai',
                'agent_name' => $conversation->agent_name ?? null,
                // So an agent juggling several waiting customers can tell
                // them apart at a glance instead of just seeing identical
                // "connecting you..." preview text for everyone.
                'customer_email' => $conversation->customer_email ?? null,
                // Stable per-visitor label ("Guest-4F2A1") when there's no
                // email yet, instead of a bare "New visitor" that's
                // identical for every anonymous customer and useless for
                // telling several of them apart at once.
                'display_name' => Conversation::displayIdentifierFor($conversation->customer_email ?? null, $sessionToken),
                'requested_at' => optional($conversation?->requested_at)->diffForHumans(),
                // Raw, stable timestamp for the admin alert dialog to
                // fingerprint "already dismissed" requests by - the
                // humanized version above changes every poll ("1 minute
                // ago" -> "2 minutes ago"), which is useless as a stable key.
                'requested_at_raw' => optional($conversation?->requested_at)->toIso8601String(),
                'last_message' => $lastMessage && $lastMessage->sender === 'customer'
                    ? $lastMessage->question
                    : ($lastMessage->answer ?? $lastMessage->question ?? null),
                'last_message_at' => optional($lastMessage?->created_at)->diffForHumans(),
            ];
        });

        // Anything actually waiting on a human floats to the top; everything
        // else stays in most-recent-first order.
        $priority = ['handoff_requested' => 0, 'with_human' => 1];
        $data = $data->sortBy(fn (array $c) => $priority[$c['status']] ?? 2)->values();

        return response()->json(['conversations' => $data]);
    }

    public function messages(Request $request, string $sessionToken)
    {
        $shop = $this->requireShop($request);

        if ($shop instanceof Response) {
            return $shop;
        }

        $messages = ChatQuestion::where('shop', $shop)
            ->where('session_token', $sessionToken)
            ->orderBy('created_at')
            ->get(['id', 'question', 'answer', 'sender', 'created_at']);

        $conversation = Conversation::where('shop', $shop)->where('session_token', $sessionToken)->first();
        $displayName = Conversation::displayIdentifierFor($conversation->customer_email ?? null, $sessionToken);

        // The AI-answered path (greetings, cached repeats, the deterministic
        // resolver, and the actual LLM queue) stores one row per Q&A turn
        // with BOTH the customer's question and the AI's answer on it, and
        // never sets `sender` (defaults to 'ai') - only handoff-related rows
        // (agent replies, the explicit human-handoff messages) are truly
        // single-sender. A `[bracketed]` question is always one of those
        // system placeholders, never real customer text, so it's the
        // reliable way to tell the two shapes apart without a schema change.
        $expanded = [];

        foreach ($messages as $m) {
            $isSystemPlaceholder = $m->sender !== 'customer' && str_starts_with((string) $m->question, '[');

            if ($m->sender === 'customer') {
                $expanded[] = ['id' => $m->id . '-q', 'raw_id' => $m->id, 'sender' => 'customer', 'text' => $m->question, 'from' => $displayName, 'created_at' => $m->created_at];
            } elseif ($isSystemPlaceholder) {
                $expanded[] = ['id' => $m->id, 'raw_id' => $m->id, 'sender' => $m->sender, 'text' => $m->answer, 'from' => null, 'created_at' => $m->created_at];
            } else {
                // A combined AI Q&A row - surface the customer's question
                // first, then the answer, as two separate bubbles.
                $expanded[] = ['id' => $m->id . '-q', 'raw_id' => $m->id, 'sender' => 'customer', 'text' => $m->question, 'from' => $displayName, 'created_at' => $m->created_at];
                if ($m->answer !== null) {
                    $expanded[] = ['id' => $m->id . '-a', 'raw_id' => $m->id, 'sender' => 'ai', 'text' => $m->answer, 'from' => null, 'created_at' => $m->created_at];
                }
            }
        }

        return response()->json([
            'customer_email' => $conversation->customer_email ?? null,
            'display_name' => $displayName,
            'status' => $conversation->status ?? 'ai',
            'messages' => collect($expanded)->map(fn (array $m) => [
                'id' => $m['id'],
                'raw_id' => $m['raw_id'],
                'sender' => $m['sender'],
                'text' => $m['text'],
                'from' => $m['from'],
                'created_at' => $m['created_at']->diffForHumans(),
            ])->values(),
        ]);
    }

    public function reply(Request $request, string $sessionToken)
    {
        $shop = $this->requireShop($request);

        if ($shop instanceof Response) {
            return $shop;
        }

        $data = $request->validate([
            'message' => 'required|string|max:2000',
            'agent_name' => 'nullable|string|max:100',
        ]);

        // An agent can jump into any AI conversation, not just one the
        // customer explicitly escalated - this creates the conversations
        // row on first reply if the customer never requested a handoff.
        $conversation = Conversation::firstOrCreate(
            ['shop' => $shop, 'session_token' => $sessionToken],
        );

        $conversation->update([
            'status' => 'with_human',
            'human_replied_at' => $conversation->human_replied_at ?? now(),
            'agent_name' => $data['agent_name'] ?: $conversation->agent_name,
        ]);

        // Safety net against an accidental double-send (e.g. clicking "Use
        // this" -> Send twice, or a slow/retried request) - the exact same
        // agent message for this conversation within the last 10 seconds is
        // treated as the same send rather than delivered to the customer
        // again.
        $recentDuplicate = ChatQuestion::where('shop', $shop)
            ->where('session_token', $sessionToken)
            ->where('sender', 'agent')
            ->where('answer', $data['message'])
            ->where('created_at', '>=', now()->subSeconds(10))
            ->exists();

        if ($recentDuplicate) {
            return response()->json(['ok' => true, 'deduped' => true]);
        }

        ChatQuestion::create([
            'shop' => $shop,
            'question' => '[agent reply]',
            'status' => 'done',
            'answer' => $data['message'],
            'session_token' => $sessionToken,
            'sender' => 'agent',
        ]);

        return response()->json(['ok' => true]);
    }

    public function close(Request $request, string $sessionToken)
    {
        $shop = $this->requireShop($request);

        if ($shop instanceof Response) {
            return $shop;
        }

        $conversation = Conversation::where('shop', $shop)->where('session_token', $sessionToken)->first();

        if (!$conversation) {
            return response()->json(['error' => 'Conversation not found'], 404);
        }

        $conversation->update(['status' => 'closed', 'closed_at' => now()]);
        $conversation->clearSuggestion();

        // The AI hasn't been called at all for however long this handoff
        // ran, so give it a head start now instead of making the customer's
        // next question pay the full cold-start cost.
        WarmUpOllamaJob::dispatch();

        return response()->json(['ok' => true]);
    }

    public function generateSuggestion(Request $request, string $sessionToken)
    {
        $shop = $this->requireShop($request);

        if ($shop instanceof Response) {
            return $shop;
        }

        $conversation = Conversation::where('shop', $shop)->where('session_token', $sessionToken)->first();

        if (!$conversation || $conversation->status !== 'with_human') {
            return response()->json(['error' => 'Conversation is not with a human agent.'], 422);
        }

        $latest = ChatQuestion::where('shop', $shop)
            ->where('session_token', $sessionToken)
            ->where('sender', 'customer')
            ->orderByDesc('id')
            ->first();

        if (!$latest) {
            return response()->json(['ok' => true, 'skipped' => true]);
        }

        // Already generating or already have a suggestion for this exact
        // customer message - don't dispatch a duplicate job (also guards
        // against a race between multiple open tabs polling at once).
        if ($conversation->suggested_reply_source_message_id === $latest->id
            && in_array($conversation->suggested_reply_status, ['pending', 'done'], true)) {
            return response()->json([
                'status' => $conversation->suggested_reply_status,
                'reply' => $conversation->suggested_reply,
                'source_message_id' => $conversation->suggested_reply_source_message_id,
            ]);
        }

        $conversation->update([
            'suggested_reply_status' => 'pending',
            'suggested_reply_source_message_id' => $latest->id,
        ]);

        GenerateReplySuggestionJob::dispatch($shop, $sessionToken, $latest->id);

        return response()->json(['status' => 'pending']);
    }

    public function suggestion(Request $request, string $sessionToken)
    {
        $shop = $this->requireShop($request);

        if ($shop instanceof Response) {
            return $shop;
        }

        $conversation = Conversation::where('shop', $shop)->where('session_token', $sessionToken)->first();

        return response()->json([
            'status' => $conversation->suggested_reply_status ?? null,
            'reply' => $conversation->suggested_reply ?? null,
            'source_message_id' => $conversation->suggested_reply_source_message_id ?? null,
        ]);
    }
}
