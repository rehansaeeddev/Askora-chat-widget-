<?php

namespace App\Jobs;

use App\Models\ChatQuestion;
use App\Models\Conversation;
use App\Models\WidgetSettings;
use App\Services\ChatAnswerResolver;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;

class GenerateReplySuggestionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public string $shop,
        public string $sessionToken,
        public int $triggerMessageId,
    ) {
    }

    public function handle(ChatAnswerResolver $resolver): void
    {
        $conversation = Conversation::where('shop', $this->shop)
            ->where('session_token', $this->sessionToken)
            ->first();

        if (!$conversation || $conversation->status !== 'with_human') {
            return;
        }

        $trigger = ChatQuestion::find($this->triggerMessageId);

        if (!$trigger || $trigger->sender !== 'customer') {
            return;
        }

        $question = trim((string) $trigger->question);
        $widgetSettings = WidgetSettings::where('shop', $this->shop)->first();
        $currency = $widgetSettings->currency ?? 'USD';

        // Bare-number reply selecting from a list we already showed - answer
        // directly from what was actually shown, no LLM call, guaranteed to
        // match what the customer is looking at instead of a fresh (possibly
        // differently-ordered) search.
        if (preg_match('/^\d{1,2}$/', $question) && !empty($conversation->suggested_reply_product_list)) {
            $list = $conversation->suggested_reply_product_list;
            $index = ((int) $question) - 1;

            if (isset($list[$index])) {
                $item = $list[$index];

                $conversation->update([
                    'suggested_reply' => "{$item['title']} — {$item['price']}",
                    'suggested_reply_status' => 'done',
                    'suggested_reply_source_message_id' => $trigger->id,
                    'suggested_reply_generated_at' => now(),
                ]);

                return;
            }
        }

        $titleMatches = collect($resolver->findTitleMatches($this->shop, $question))
            ->unique('title')
            ->values();

        if ($titleMatches->count() === 1) {
            $this->generateSingleProductReply($conversation, $trigger, $titleMatches->first(), $question, $currency, $widgetSettings);

            return;
        }

        $categoryMatches = $titleMatches->count() > 1
            ? $titleMatches->all()
            : $resolver->searchProductsByKeyword($this->shop, $question, 5);

        if (!empty($categoryMatches)) {
            $this->generateProductListReply($conversation, $trigger, $categoryMatches, $currency);

            return;
        }

        // Nothing groundable - never fabricate a suggestion.
        $conversation->update([
            'suggested_reply' => null,
            'suggested_reply_status' => 'done',
            'suggested_reply_source_message_id' => $trigger->id,
            'suggested_reply_generated_at' => now(),
        ]);
    }

    private function generateSingleProductReply(Conversation $conversation, ChatQuestion $trigger, $product, string $question, string $currency, ?WidgetSettings $widgetSettings): void
    {
        $price = ChatAnswerResolver::formatMoney($product->price, $currency);
        $ollamaUrl = env('OLLAMA_URL', 'http://localhost:11434');

        // $product->content already carries type/tags/availability/sale info
        // synced from Shopify (see SyncProductsJob) - grounding on the full
        // string instead of just "title costs price" lets the suggestion
        // mention availability/sale status too, not just the bare price.
        $productFact = "{$product->title} - {$product->content}";

        $policyNote = ($widgetSettings && $widgetSettings->custom_instructions)
            ? "\n\nStore policies you may mention if relevant to the customer's message (e.g. bulk-order discounts), but never invent a policy not listed here:\n{$widgetSettings->custom_instructions}"
            : '';

        $prompt = "You are drafting a suggested reply for a human support agent to review and optionally send to a customer. "
            . "Use ONLY the facts below, do not add any other claim: {$productFact}{$policyNote}\n\n"
            . "Write a short, natural reply an agent could send as-is - mention the price, and briefly mention availability/sale info or an applicable store policy from above only if it's relevant to what the customer asked. "
            . "Do not invent stock levels, shipping times, discounts, or any detail not given above.\n\n"
            . "Customer's message: \"{$question}\"\n\nSuggested reply:";

        try {
            $genResponse = Http::timeout(60)->post($ollamaUrl . '/api/generate', [
                'model' => 'llama3.2',
                'prompt' => $prompt,
                'stream' => false,
                'keep_alive' => -1,
                'options' => [
                    'num_predict' => 120,
                    'temperature' => 0.2,
                ],
            ]);

            $answer = trim((string) $genResponse->json('response'));

            $conversation->update([
                'suggested_reply' => $answer !== '' ? $answer : null,
                'suggested_reply_status' => 'done',
                'suggested_reply_source_message_id' => $trigger->id,
                'suggested_reply_generated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $conversation->update([
                'suggested_reply' => null,
                'suggested_reply_status' => 'failed',
                'suggested_reply_source_message_id' => $trigger->id,
                'suggested_reply_generated_at' => now(),
            ]);
        }
    }

    private function generateProductListReply(Conversation $conversation, ChatQuestion $trigger, array $matches, string $currency): void
    {
        $list = [];
        $lines = [];

        foreach (array_slice($matches, 0, 5) as $i => $product) {
            $price = ChatAnswerResolver::formatMoney($product->price, $currency);
            $list[] = ['position' => $i + 1, 'title' => $product->title, 'price' => $price];
            $lines[] = ($i + 1) . '. ' . $product->title . ' — ' . $price;
        }

        $answer = "Here are a few options:\n\n" . implode("\n", $lines) . "\n\nLet me know which number you'd like.";

        $conversation->update([
            'suggested_reply' => $answer,
            'suggested_reply_status' => 'done',
            'suggested_reply_source_message_id' => $trigger->id,
            'suggested_reply_product_list' => $list,
            'suggested_reply_generated_at' => now(),
        ]);
    }
}
