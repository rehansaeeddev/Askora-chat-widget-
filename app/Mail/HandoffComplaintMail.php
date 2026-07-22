<?php

namespace App\Mail;

use App\Models\ChatQuestion;
use App\Models\Conversation;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class HandoffComplaintMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Conversation $conversation)
    {
    }

    public function build()
    {
        $transcript = ChatQuestion::where('shop', $this->conversation->shop)
            ->where('session_token', $this->conversation->session_token)
            ->orderBy('created_at')
            ->get()
            ->map(function (ChatQuestion $message) {
                $speaker = $message->sender === 'customer' ? 'Customer' : ucfirst($message->sender ?? 'ai');
                $text = $message->sender === 'customer' ? $message->question : $message->answer;

                return "{$speaker}: {$text}";
            })
            ->implode("\n");

        $mail = $this->subject('No one answered a customer chat on ' . $this->conversation->shop)
            ->text('emails.handoff-complaint-plain');

        // Lets the merchant just hit "Reply" in their own inbox to respond
        // directly to the customer, continuing the conversation over email
        // instead of needing to go back into the Conversations page.
        if ($this->conversation->customer_email) {
            $mail->replyTo($this->conversation->customer_email);
        }

        return $mail->with([
                'shop' => $this->conversation->shop,
                'customerEmail' => $this->conversation->customer_email,
                'transcript' => $transcript,
                // Actual elapsed time, not a hardcoded figure - the
                // complaint threshold is configurable via
                // HANDOFF_COMPLAINT_AFTER_MINUTES (e.g. lowered for testing),
                // so a fixed "15 minutes" in the email would be wrong.
                'waitedMinutes' => (int) round($this->conversation->requested_at->diffInMinutes(now())),
            ]);
    }
}
