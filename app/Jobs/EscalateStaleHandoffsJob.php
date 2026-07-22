<?php

namespace App\Jobs;

use App\Mail\HandoffComplaintMail;
use App\Models\ChatQuestion;
use App\Models\Conversation;
use App\Models\WidgetSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;

class EscalateStaleHandoffsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        // Configurable rather than fixed constants specifically so this can
        // be dropped to 1-2 minutes in .env for testing the full timeout
        // flow without waiting out the real 5/15-minute production values.
        $apologyAfterMinutes = (int) env('HANDOFF_APOLOGY_AFTER_MINUTES', 5);
        $complaintAfterMinutes = (int) env('HANDOFF_COMPLAINT_AFTER_MINUTES', 15);

        $stale = Conversation::where('status', 'handoff_requested')
            ->where('requested_at', '<=', now()->subMinutes($apologyAfterMinutes))
            ->get();

        foreach ($stale as $conversation) {
            $this->maybeCaptureEmail($conversation);

            if (!$conversation->apology_sent_at) {
                $this->sendApology($conversation);
            }

            if (
                !$conversation->complaint_emailed_at
                && $conversation->requested_at->lte(now()->subMinutes($complaintAfterMinutes))
                && $conversation->customer_email
            ) {
                $this->emailComplaint($conversation);
            }
        }
    }

    private function maybeCaptureEmail(Conversation $conversation): void
    {
        if ($conversation->customer_email) {
            return;
        }

        // Check every customer message, not just the latest one - a real
        // email given earlier followed by something unrelated (e.g. "okay")
        // would otherwise be missed entirely if only the most recent message
        // were checked, since that later message has no email in it at all.
        $customerMessages = ChatQuestion::where('shop', $conversation->shop)
            ->where('session_token', $conversation->session_token)
            ->where('sender', 'customer')
            ->orderBy('created_at', 'desc')
            ->pluck('question');

        foreach ($customerMessages as $message) {
            // Same email pattern already trusted for the order-status flow
            // (ChatAnswerResolver::extractEmail()), not duplicated as a
            // class dependency since this job only needs the one regex, not
            // the resolver's full order-lookup/browse logic.
            if (preg_match('/[\w.+-]+@[\w-]+\.[a-zA-Z]{2,}/', $message, $matches)) {
                $conversation->update(['customer_email' => $matches[0]]);
                return;
            }
        }
    }

    private function sendApology(Conversation $conversation): void
    {
        $message = $conversation->customer_email
            ? "Sorry for the wait - a human agent hasn't picked this up yet. We'll keep trying to reach one for you."
            : "Sorry for the wait - a human agent hasn't picked this up yet. Could you share your email in the meantime, in case this takes a while?";

        ChatQuestion::create([
            'shop' => $conversation->shop,
            'question' => '[handoff timeout]',
            'status' => 'done',
            'answer' => $message,
            'session_token' => $conversation->session_token,
            'sender' => 'ai',
        ]);

        $conversation->update(['apology_sent_at' => now()]);
    }

    private function emailComplaint(Conversation $conversation): void
    {
        $settings = WidgetSettings::where('shop', $conversation->shop)->first();

        if ($settings && $settings->support_email) {
            Mail::to($settings->support_email)->send(new HandoffComplaintMail($conversation));
        }

        $conversation->update(['complaint_emailed_at' => now()]);
    }
}
