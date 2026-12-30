<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Message extends Model
{
    use HasFactory;

    protected $fillable = [
        'conversation_id', 'reply_to_message_id', 'sender', 'message', 'type',
        'media_url', 'status', 'provider_message_id', 'ai_generated',
        'error_code', 'content_sid', 'content_variables',
        'outreach_draft_id', 'automation_purpose', 'transcribed_at', 'sales_material_id',
        'automation_reply_state', 'origem', 'whatsapp_channel_id',
    ];

    /** Written by a person in the chat panel. */
    public const ORIGEM_PAINEL = 'painel';

    /** Written by a person on the linked phone (WhatsApp app or Web), seen through the webhook. */
    public const ORIGEM_CELULAR = 'celular';

    protected $casts = [
        'ai_generated'      => 'boolean',
        'content_variables' => 'array',
        'transcribed_at'    => 'datetime',
    ];

    /** Error codes worth explaining to the user (WuzAPI, and Twilio's on old messages); the rest show as a generic failure. */
    public const ERROR_MESSAGES = [
        'account_not_ready'  => 'messages.error_account_not_ready',
        'request_failed'     => 'messages.error_send_failed',
        'server_unavailable' => 'messages.error_server_unavailable',
        'connection_failed'  => 'messages.error_server_unavailable',
        'connection_refused' => 'messages.error_server_unavailable',
        '63016'              => 'messages.error_63016',
        '131047'             => 'messages.error_63016',
        '63024'              => 'messages.error_63024',
        '63049'              => 'messages.error_63049',
        'operation_paused'   => 'messages.error_operation_paused',
        'reachout_timelock'  => 'messages.error_reachout_timelock',
        'message_capped'     => 'messages.error_message_capped',
        'server_rejected'    => 'messages.error_server_rejected',
    ];

    /** Delivery only moves forward; "failed" is ranked below everything, so a late "sent" still wins. */
    /**
     * "unknown": the send may have reached WhatsApp but no answer says so (a timeout after the
     * request left). It is never sent again on its own; a status webhook settles it, otherwise
     * messages:reconcile-unknown hands it to a person.
     */
    private const STATUS_RANK = ['failed' => -1, 'sending' => 0, 'unknown' => 1, 'sent' => 2, 'delivered' => 3, 'read' => 4];

    /** Older messages may have no recorded channel. Never match those to a new manual inbox. */
    public function scopeOnChannel(\Illuminate\Database\Eloquent\Builder $query, WhatsAppChannel $channel): void
    {
        $query->whereHas('conversation', fn ($threads) => $threads->where('empresa_id', $channel->empresa_id))
            ->where(fn ($messages) => $messages->where('whatsapp_channel_id', $channel->id)
                ->when(!$channel->isManual(), fn ($legacy) => $legacy->orWhereNull('whatsapp_channel_id')));
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /** The number it went through (Caio's, Lia's): one conversation can span the empresa's numbers. */
    public function whatsappChannel(): BelongsTo
    {
        return $this->belongsTo(WhatsAppChannel::class);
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

    /** A contact's voice note whose words we don't have. */
    public function isUnheardAudio(): bool
    {
        return $this->type === 'audio' && $this->sender === 'lead' && $this->transcribed_at === null;
    }

    /** The message as the AI reads it in the history: it must know what it heard and what it didn't. */
    /**
     * The text the AI reads. Given the number the bot answers on now, a message that went through
     * another of the empresa's numbers is marked with it, so the bot knows another assistant said it.
     */
    public function textForAi(?WhatsAppChannel $answeringOn = null): string
    {
        $channel = $answeringOn && $this->whatsapp_channel_id && (int) $this->whatsapp_channel_id !== (int) $answeringOn->id
            ? $this->whatsappChannel : null;
        $mark = $channel && (int) $channel->empresa_id === (int) $answeringOn->empresa_id
            ? '[pelo ' . \App\Services\WhatsApp\SenderIdentity::label($channel) . '] ' : '';

        return $mark . $this->bareTextForAi();
    }

    private function bareTextForAi(): string
    {
        if ($this->isUnheardAudio()) {
            return '(áudio que não foi possível ouvir)';
        }

        if ($this->sales_material_id) {
            return '[imagem enviada: ' . ($this->salesMaterial?->titulo ?? 'tela do sistema') . "] {$this->message}";
        }

        return $this->type === 'audio' ? "(áudio transcrito) {$this->message}" : (string) $this->message;
    }

    public function salesMaterial()
    {
        return $this->belongsTo(SalesMaterial::class);
    }

    public function isTemplate(): bool
    {
        return $this->content_sid !== null;
    }

    public function isFromUser(): bool
    {
        return $this->sender === 'user';
    }

    /** Who wrote a message to the contact, for the chat: the phone, the bot/automations or the team. */
    public function authorLabel(): ?string
    {
        return match (true) {
            !$this->isFromUser()                               => null,
            $this->origem === self::ORIGEM_CELULAR             => __('Pelo celular'),
            $this->origem === self::ORIGEM_PAINEL              => __('Equipe'),
            $this->ai_generated || $this->automation_purpose !== null => __('Automático'),
            default                                            => __('Equipe'),
        };
    }

    protected static function booted(): void
    {
        // The chat list follows what every number says, the bot's and the phone's messages included.
        // Inbound and sends set the number themselves; anything else went through the conversation's.
        static::creating(function (Message $message) {
            if ($message->whatsapp_channel_id === null && $message->conversation_id) {
                $message->whatsapp_channel_id = Conversation::whereKey($message->conversation_id)->value('whatsapp_channel_id');
            }
        });

        static::created(function (Message $message) {
            if ($message->isFromUser()) {
                \App\Events\ConversationActivity::announce($message->conversation_id);
            }
        });
    }
}
