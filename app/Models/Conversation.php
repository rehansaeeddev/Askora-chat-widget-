<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Conversation extends Model
{
    protected $fillable = [
        'shop', 'session_token', 'status', 'agent_name', 'customer_email',
        'requested_at', 'human_replied_at', 'apology_sent_at', 'complaint_emailed_at',
        'closed_at', 'feedback',
        'suggested_reply', 'suggested_reply_status', 'suggested_reply_source_message_id',
        'suggested_reply_product_list', 'suggested_reply_generated_at',
    ];

    protected $casts = [
        'requested_at' => 'datetime',
        'human_replied_at' => 'datetime',
        'apology_sent_at' => 'datetime',
        'complaint_emailed_at' => 'datetime',
        'closed_at' => 'datetime',
        'suggested_reply_product_list' => 'array',
        'suggested_reply_generated_at' => 'datetime',
    ];

    public function isHandoffActive(): bool
    {
        return in_array($this->status, ['handoff_requested', 'with_human'], true);
    }

    /**
     * A stable, human-readable way to tell customers apart in the admin -
     * their real email whenever one is known, or a short deterministic guest
     * label otherwise. Deterministic (derived from session_token, not
     * random-per-call) so the same anonymous visitor shows the same label
     * everywhere - the list, the thread header, and every individual message
     * - instead of a bare, identical "New visitor" for everyone.
     */
    public function displayIdentifier(): string
    {
        if ($this->customer_email) {
            return $this->customer_email;
        }

        return 'Guest-' . strtoupper(substr(md5($this->session_token), 0, 5));
    }

    public static function displayIdentifierFor(?string $customerEmail, string $sessionToken): string
    {
        return $customerEmail ?: 'Guest-' . strtoupper(substr(md5($sessionToken), 0, 5));
    }

    public function clearSuggestion(): void
    {
        $this->update([
            'suggested_reply' => null,
            'suggested_reply_status' => null,
            'suggested_reply_source_message_id' => null,
            'suggested_reply_product_list' => null,
            'suggested_reply_generated_at' => null,
        ]);
    }
}
