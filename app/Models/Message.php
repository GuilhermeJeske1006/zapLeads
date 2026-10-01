<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Message extends Model
{
    use HasFactory;

    protected $fillable = [
        'conversation_id', 'sender', 'message', 'type',
        'media_url', 'status', 'provider_message_id', 'ai_generated',
        'error_code', 'content_sid', 'content_variables',
    ];

    protected $casts = [
        'ai_generated'      => 'boolean',
        'content_variables' => 'array',
    ];

    /** Error codes worth explaining to the user (wuapi, and Twilio's on old messages); the rest show as a generic failure. */
    public const ERROR_MESSAGES = [
        'not_on_whatsapp'         => 'messages.error_not_on_whatsapp',
        'account_offline'         => 'messages.error_account_offline',
        'account_not_ready'       => 'messages.error_account_not_ready',
        'rate_limited'            => 'messages.error_rate_limited',
        'send_failed'             => 'messages.error_send_failed',
        'cancelled'               => 'messages.error_cancelled',
        'payment_required'        => 'messages.error_payment_required',
        'proxy_spend_cap_reached' => 'messages.error_proxy_spend_cap_reached',
        'free_limit_reached'      => 'messages.error_free_limit_reached',
        '63016'                   => 'messages.error_63016',
        '63024'                   => 'messages.error_63024',
        '63049'                   => 'messages.error_63049',
    ];

    /** Delivery only moves forward; "failed" is ranked below everything, so a late "sent" still wins. */
    private const STATUS_RANK = ['failed' => -1, 'sending' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /**
     * Status updates arrive late and out of order (the send's answer, then webhooks that may repeat):
     * never go back from read to delivered, and fail only what hasn't been delivered.
     *
     * @return bool whether the status changed
     */
    public function advanceStatus(string $status, ?string $errorCode = null): bool
    {
        $current = self::STATUS_RANK[$this->status] ?? 0;

        $moves = $status === 'failed'
            ? $current <= self::STATUS_RANK['sent'] && $this->status !== 'failed'
            : isset(self::STATUS_RANK[$status]) && self::STATUS_RANK[$status] > $current;

        if (!$moves) {
            return false;
        }

        $this->update(array_filter(['status' => $status, 'error_code' => $errorCode], fn ($value) => $value !== null));

        return true;
    }

    /** Why a failed message didn't arrive, for the chat. */
    public function failureReason(): string
    {
        if (isset(self::ERROR_MESSAGES[$this->error_code])) {
            return __(self::ERROR_MESSAGES[$this->error_code]);
        }

        return $this->error_code
            ? __('messages.message_not_delivered_code', ['code' => $this->error_code])
            : __('messages.message_not_delivered');
    }

    public function isTemplate(): bool
    {
        return $this->content_sid !== null;
    }

    public function isFromUser(): bool
    {
        return $this->sender === 'user';
    }
}
