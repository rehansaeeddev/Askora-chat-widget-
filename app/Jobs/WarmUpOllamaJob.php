<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;

/**
 * A human handoff can run for minutes with no LLM calls at all - if the
 * model got unloaded from memory in that gap, the customer's first AI
 * question after the agent closes the chat pays the full cold-start cost
 * instead of the usual few seconds. Firing a trivial generate call the
 * moment the agent closes the conversation gives the model a head start
 * before the customer's next real question actually arrives.
 */
class WarmUpOllamaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        $ollamaUrl = env('OLLAMA_URL', 'http://localhost:11434');

        try {
            Http::timeout(90)->post($ollamaUrl . '/api/generate', [
                'model' => 'llama3.2',
                'prompt' => 'Reply with OK.',
                'stream' => false,
                'keep_alive' => -1,
                'options' => ['num_predict' => 5],
            ]);
        } catch (\Throwable $e) {
            // Best-effort warm-up - if it fails, the next real question just
            // pays the cold-start cost itself, same as before this existed.
        }
    }
}
