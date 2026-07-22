<?php

namespace App\Http\Controllers;

use App\Jobs\AskQuestionJob;
use App\Models\ChatQuestion;
use App\Models\Conversation;
use App\Models\WidgetEvent;
use App\Models\WidgetSettings;
use App\Services\ChatAnswerResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class ChatWidgetController extends Controller
{
    public function config(Request $request)
    {
        $shop = $request->query('shop');
        $settings = WidgetSettings::where('shop', $shop)->first();

        if (!$settings || !$settings->enabled) {
            return response()->json(['enabled' => false]);
        }

        return response()->json([
            'enabled' => true,
            'channels' => [
                ['platform' => 'whatsapp', 'value' => '15551234567'],
            ],
            'showOnDesktop' => true,
            'showOnMobile' => true,
            'targetPages' => null,
            'online' => $settings->isOpenNow(),
            'message' => $settings->welcome_message,
            'statusText' => $settings->offline_message,
            'position' => $settings->position,
            'color' => $settings->color,
            'currency' => $settings->currency,
        ]);
    }

    public function track(Request $request)
    {
        return response()->json(['ok' => true]);
    }

    private const GREETING_PATTERN = '/^(hi+|hey+|hello+|yo+|greetings|good\s?(morning|afternoon|evening))[\s!.,]*$/i';

    private const FIRST_GREETING_REPLY = 'Hello! Welcome to our store. How can I help you today?';

    private const REPEAT_GREETING_REPLY = 'Yes, what can I do for you?';

    private const MAX_MESSAGES_PER_WINDOW = 30;

    private const RATE_LIMIT_WINDOW_SECONDS = 3600;

    private const RATE_LIMITED_REPLY = "You've reached the message limit for now - please try again later, or contact us directly.";

    private const HANDOFF_REQUESTED_REPLY = "I'm connecting you with a human agent - they'll be with you as soon as possible.";

    /**
     * Capture the customer's email the moment we have one - either a real,
     * verified email Shopify gives us for a logged-in customer (never asked
     * for, never guessed - always wins over anything else), or one detected
     * in the message text itself (order-status lookups, a handoff, or just
     * a plain reply). Without the second path, a customer who gives a real
     * email during a normal "where's my order" lookup never had it recorded
     * anywhere, since it was previously only ever used transiently to look
     * the order up and then discarded - leaving the Conversations page
     * showing "New visitor" even for customers who plainly identified
     * themselves.
     */
    private function captureCustomerEmail(string $shop, string $sessionToken, string $shopifyCustomerEmail, string $question): void
    {
        if ($sessionToken === '') {
            return;
        }

        $verifiedEmail = $shopifyCustomerEmail !== '' && preg_match('/^[\w.+-]+@[\w-]+\.[a-zA-Z]{2,}$/', $shopifyCustomerEmail)
            ? $shopifyCustomerEmail
            : null;

        preg_match('/[\w.+-]+@[\w-]+\.[a-zA-Z]{2,}/', $question, $typedMatches);
        $typedEmail = $typedMatches[0] ?? null;

        if (!$verifiedEmail && !$typedEmail) {
            return;
        }

        $conversation = Conversation::firstOrCreate(['shop' => $shop, 'session_token' => $sessionToken]);

        if ($verifiedEmail && $conversation->customer_email !== $verifiedEmail) {
            $conversation->update(['customer_email' => $verifiedEmail]);
        } elseif (!$verifiedEmail && $typedEmail && !$conversation->customer_email) {
            $conversation->update(['customer_email' => $typedEmail]);
        }
    }

    public function requestHandoff(Request $request)
    {
        $shop = $request->input('shop');
        $sessionToken = trim((string) $request->input('session_token', ''));

        if (!$shop || $sessionToken === '') {
            return response()->json(['error' => 'Missing shop or session_token'], 400);
        }

        $this->captureCustomerEmail($shop, $sessionToken, trim((string) $request->input('customer_email', '')), '');

        return response()->json($this->beginHandoff($shop, $sessionToken));
    }

    /**
     * Shared by the explicit "Talk to a human" button (requestHandoff(),
     * above) and by ask() detecting the same intent typed as a normal
     * message - either way it must be this real handoff, never something
     * the LLM improvises, since there's no rule that could ground it in an
     * actual procedure (there isn't one beyond this).
     */
    private function beginHandoff(string $shop, string $sessionToken): array
    {
        $conversation = Conversation::updateOrCreate(
            ['shop' => $shop, 'session_token' => $sessionToken],
            ['status' => 'handoff_requested', 'requested_at' => now()],
        );

        WidgetEvent::create(['shop' => $shop, 'type' => 'handoff_requested']);

        $message = ChatQuestion::create([
            'shop' => $shop,
            'question' => '[handoff requested]',
            'status' => 'done',
            'answer' => self::HANDOFF_REQUESTED_REPLY,
            'session_token' => $sessionToken,
            'sender' => 'ai',
        ]);

        return [
            'conversation_status' => $conversation->status,
            'message' => self::HANDOFF_REQUESTED_REPLY,
            // Without this, the widget's very next pollConversation() call
            // (which starts from after_id=lastSeenId) has no way of knowing
            // this exact message was already shown locally, and re-fetches
            // + re-displays it a second time immediately.
            'message_id' => $message->id,
        ];
    }

    public function conversationStatus(Request $request)
    {
        $shop = $request->query('shop');
        $sessionToken = trim((string) $request->query('session_token', ''));
        $afterId = (int) $request->query('after_id', 0);

        $conversation = Conversation::where('shop', $shop)->where('session_token', $sessionToken)->first();

        $messages = ChatQuestion::where('shop', $shop)
            ->where('session_token', $sessionToken)
            ->where('id', '>', $afterId)
            ->whereIn('sender', ['agent', 'ai'])
            ->orderBy('id')
            ->get(['id', 'answer', 'sender']);

        return response()->json([
            'conversation_status' => $conversation->status ?? 'ai',
            'agent_name' => $conversation->agent_name ?? null,
            'messages' => $messages->map(fn ($m) => ['id' => $m->id, 'text' => $m->answer, 'sender' => $m->sender])->values(),
        ]);
    }

    public function ask(Request $request, ChatAnswerResolver $resolver)
    {
        $shop = $request->query('shop');
        $question = trim((string) $request->input('question', ''));
        $history = $request->input('history', []);
        $sessionToken = trim((string) $request->input('session_token', ''));
        $ip = $request->ip();

        if (!$question) {
            return response()->json(['error' => 'No question provided'], 400);
        }

        $this->captureCustomerEmail($shop, $sessionToken, trim((string) $request->input('customer_email', '')), $question);

        // Once a customer has requested (or is already in) a human handoff,
        // every message just gets logged for the agent to see - no LLM call,
        // no rate limit (a live human conversation naturally runs longer than
        // the normal 30-msg/hour AI budget), no automated answer at all.
        $conversation = $sessionToken !== ''
            ? Conversation::where('shop', $shop)->where('session_token', $sessionToken)->first()
            : null;

        if ($conversation && $conversation->isHandoffActive()) {
            $chatQuestion = ChatQuestion::create([
                'shop' => $shop,
                'question' => $question,
                'history' => $history,
                'status' => 'done',
                'session_token' => $sessionToken,
                'ip_address' => $ip,
                'sender' => 'customer',
            ]);

            return response()->json([
                'id' => $chatQuestion->id,
                'status' => 'awaiting_human',
                'answer' => null,
                'products' => [],
            ]);
        }

        // A customer typing "connect me to a human" - or "I want to
        // complain" - gets exactly the same real handoff as clicking the
        // dedicated button. Never the LLM: for the handoff phrasing it has
        // no actual procedure to describe and would otherwise invent one (a
        // fake "Contact Us" flow, a fake phone number); for a complaint,
        // relying on rule 9 alone means an unhappy customer's chance of
        // actually reaching a human depends on the model reliably following
        // that rule every time, rather than a guarantee.
        if ($sessionToken !== '' && ($resolver->isHumanHandoffIntent($question) || $resolver->isComplaintIntent($question))) {
            $handoff = $this->beginHandoff($shop, $sessionToken);

            $chatQuestion = ChatQuestion::create([
                'shop' => $shop,
                'question' => $question,
                'history' => $history,
                'status' => 'done',
                'session_token' => $sessionToken,
                'ip_address' => $ip,
                'sender' => 'customer',
            ]);

            return response()->json([
                'id' => $chatQuestion->id,
                'status' => 'handoff_started',
                'answer' => $handoff['message'],
                'message_id' => $handoff['message_id'],
                'products' => [],
            ]);
        }

        // Prefer the per-browser session token so customers sharing an IP
        // (office wifi, carrier-grade NAT) aren't merged into the same limit -
        // fall back to IP only if the widget couldn't set one (e.g. storage
        // blocked in a private tab).
        $rateLimitKey = 'chat-ask:' . $shop . ':' . ($sessionToken !== '' ? $sessionToken : $ip);

        if (RateLimiter::tooManyAttempts($rateLimitKey, self::MAX_MESSAGES_PER_WINDOW)) {
            return response()->json([
                'error' => 'rate_limited',
                'answer' => self::RATE_LIMITED_REPLY,
                'retry_after' => RateLimiter::availableIn($rateLimitKey),
            ], 429);
        }

        RateLimiter::hit($rateLimitKey, self::RATE_LIMIT_WINDOW_SECONDS);

        // Exact repeat of something already answered this session (accidental
        // double-send, re-tapping a quick reply, "wait what was that again")
        // - reuse the answer instantly instead of re-running the LLM/queue.
        // Only within a real session token, never the IP-only fallback, so
        // two different customers sharing an IP can't see each other's cache.
        if ($sessionToken !== '') {
            $cached = $this->findCachedAnswer($shop, $sessionToken, $question);

            if ($cached !== null) {
                $chatQuestion = ChatQuestion::create([
                    'shop' => $shop,
                    'question' => $question,
                    'history' => $history,
                    'status' => 'done',
                    'answer' => $cached['answer'],
                    'products' => $cached['products'],
                    'session_token' => $sessionToken,
                    'ip_address' => $ip,
                ]);

                return response()->json([
                    'id' => $chatQuestion->id,
                    'status' => 'done',
                    'answer' => $cached['answer'],
                    'products' => $cached['products'],
                ]);
            }
        }

        $isGreeting = preg_match(self::GREETING_PATTERN, $question) || $this->isFuzzyGreeting($question);
        $isFirstMessage = empty($history);

        if ($isGreeting) {
            $greetingReply = $isFirstMessage ? self::FIRST_GREETING_REPLY : self::REPEAT_GREETING_REPLY;

            $chatQuestion = ChatQuestion::create([
                'shop' => $shop,
                'question' => $question,
                'history' => $history,
                'status' => 'done',
                'answer' => $greetingReply,
                'session_token' => $sessionToken ?: null,
                'ip_address' => $ip,
            ]);

            return response()->json([
                'id' => $chatQuestion->id,
                'status' => 'done',
                'answer' => $greetingReply,
                'products' => [],
            ]);
        }

        // Deterministic cases (order status, random pick, browse/gift-card) are
        // answered here directly - no queue, no polling, no Ollama round trip.
        $resolved = $resolver->resolve($shop, $question, $history);

        if ($resolved !== null) {
            $chatQuestion = ChatQuestion::create([
                'shop' => $shop,
                'question' => $question,
                'history' => $history,
                'status' => 'done',
                'answer' => $resolved['answer'],
                'products' => $resolved['products'] ?? [],
                'session_token' => $sessionToken ?: null,
                'ip_address' => $ip,
            ]);

            return response()->json([
                'id' => $chatQuestion->id,
                'status' => 'done',
                'answer' => $resolved['answer'],
                'products' => $resolved['products'] ?? [],
            ]);
        }

        $chatQuestion = ChatQuestion::create([
            'shop' => $shop,
            'question' => $question,
            'history' => $history,
            'status' => 'pending',
            'session_token' => $sessionToken ?: null,
            'ip_address' => $ip,
        ]);

        AskQuestionJob::dispatch($chatQuestion->id);

        return response()->json([
            'id' => $chatQuestion->id,
            'status' => $chatQuestion->status,
            'answer' => $chatQuestion->answer,
            'products' => [],
        ]);
    }

    private function findCachedAnswer(string $shop, string $sessionToken, string $question): ?array
    {
        $normalized = $this->normalizeQuestion($question);

        $match = ChatQuestion::where('shop', $shop)
            ->where('session_token', $sessionToken)
            ->where('status', 'done')
            ->orderBy('created_at', 'desc')
            ->limit(20)
            ->get(['question', 'answer', 'products'])
            ->first(fn ($q) => $this->normalizeQuestion($q->question) === $normalized);

        if (!$match) {
            return null;
        }

        return ['answer' => $match->answer, 'products' => $match->products ?? []];
    }

    private function normalizeQuestion(string $text): string
    {
        return trim(preg_replace('/\s+/', ' ', strtolower($text)));
    }

    private function isFuzzyGreeting(string $question): bool
    {
        $word = strtolower(trim($question));

        if ($word === '' || str_word_count($word) > 1 || strlen($word) > 8) {
            return false;
        }

        foreach (['hi', 'hey', 'hello', 'yo'] as $greeting) {
            if (levenshtein($word, $greeting) <= 2) {
                return true;
            }
        }

        return false;
    }

    public function askStatus(Request $request)
    {
        $id = $request->query('id');
        $chatQuestion = ChatQuestion::find($id);

        if (!$chatQuestion) {
            return response()->json(['error' => 'Not found'], 404);
        }

        return response()->json([
            'status' => $chatQuestion->status,
            'answer' => $chatQuestion->answer,
            'products' => $chatQuestion->products ?? [],
        ]);
    }

    public function feedback(Request $request)
    {
        $shop = $request->input('shop');
        $sessionToken = trim((string) $request->input('session_token', ''));
        $feedback = $request->input('feedback');

        if (!$shop || $sessionToken === '' || !in_array($feedback, ['up', 'down'], true)) {
            return response()->json(['error' => 'Invalid feedback request'], 400);
        }

        Conversation::where('shop', $shop)->where('session_token', $sessionToken)->update([
            'feedback' => $feedback,
        ]);

        return response()->json(['ok' => true]);
    }
}
