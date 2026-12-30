<?php

namespace App\Jobs;

use App\Models\Message;
use App\Models\WhatsAppChannel;
use App\Services\Agents\ReplyExecutionPolicy;
use App\Services\Autopilot\IncidentService;
use App\Services\Prospecting\SilenceFollowUp;
use App\Services\Tenancy\TenantContext;
use App\Services\WhatsAppService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Sleep;
use Throwable;

class DeliverAutomatedReplyJob implements ShouldQueue
{
    use Queueable;

    public const QUEUED = 'delivery_queued';
    public const SENDING = 'delivery_started';
    public const FINISHED = 'delivery_finished';
    public const AMBIGUOUS = 'delivery_ambiguous';

    public function __construct(public readonly int $messageId) {}

    public function handle(WhatsAppService $whatsApp, TenantContext $tenants): void
    {
        $message = Message::find($this->messageId);
        $empresa = $message?->conversation?->empresa;
        if (!$empresa || $message->automation_reply_state !== self::QUEUED) {
            return;
        }

        $tenants->runAs($empresa, fn () => $this->deliver($message, $whatsApp));
    }

    private function deliver(Message $message, WhatsAppService $whatsApp): void
    {
        $claimed = Message::whereKey($message->id)->where('automation_reply_state', self::QUEUED)
            ->where('status', 'sending')->update(['automation_reply_state' => self::SENDING]);
        if (!$claimed) {
            return;
        }

        try {
            $message->refresh();
            $conversation = $message->conversation;
            $empresa = $conversation->empresa;
            $channel = $conversation->whatsappChannel;
            $handingOver = $message->automation_purpose === 'handover';
            $sourceId = $message->reply_to_message_id;

            if (!$empresa?->bot_ativo || !$conversation->botMayReply($handingOver) || $conversation->lead?->isOptedOut()
                || app(ReplyExecutionPolicy::class)->haltReason($empresa)
                || ($conversation->channel_scope_id && ((int) $channel?->id !== $conversation->channel_scope_id
                    || !$channel->canSend() || $channel->isUnlinked()))
                || ($sourceId && $conversation->messages()->where('sender', 'lead')->where('id', '>', $sourceId)->exists())) {
                $message->advanceStatus('failed', 'automated_reply_no_longer_eligible');
                $message->update(['automation_reply_state' => self::FINISHED]);

                return;
            }

            $this->showTyping($whatsApp, $message, $empresa->id, $channel);

            $image = $message->salesMaterial?->dataUrl();
            $result = $image ? $whatsApp->sendImageMessage($conversation->telefone, $image, $message->message, $empresa->id, $channel, $message) : null;
            if (!$result || (!$result['success'] && !($result['ambiguous'] ?? false))) {
                if ($message->type === 'image') {
                    $message->update(['type' => 'text', 'media_url' => null, 'sales_material_id' => null]);
                }
                $result = $whatsApp->sendTextMessage($conversation->telefone, $message->message, $empresa->id, $channel, $message);
            }

            if ($result['success']) {
                $message->update(['provider_message_id' => $result['data']['id'] ?: $message->provider_message_id]);
                $message->refresh()->advanceStatus(WhatsAppService::localStatus($result['data']['status']));
                $message->update(['automation_reply_state' => self::FINISHED]);
                $conversation->lead?->markApproached();
                if (!$handingOver) {
                    app(SilenceFollowUp::class)->watch($conversation, $message);
                }
            } elseif ($result['ambiguous'] ?? false) {
                self::flagUncertain($message);
            } else {
                $message->refresh()->advanceStatus('failed', $result['code'] ?? null);
                $message->update(['automation_reply_state' => self::FINISHED]);
            }
        } catch (Throwable $error) {
            self::flagUncertain($message);
            throw $error;
        }
    }

    /**
     * "digitando…" for a moment that follows the size of the text (BOT_TYPING_MAX_SECONDS, at most
     * 20; 0 = off). The policy still checks at send time whether the contact wrote meanwhile.
     */
    private function showTyping(WhatsAppService $whatsApp, Message $message, int $empresaId, ?WhatsAppChannel $channel): void
    {
        $seconds = min(20, (int) config('services.bot.typing_max_seconds'), (int) ceil(mb_strlen((string) $message->message) / 25));
        if ($seconds > 0 && $whatsApp->typing($message->conversation->telefone, $empresaId, $channel)) {
            Sleep::for($seconds)->seconds();
        }
    }

    public static function flagUncertain(Message $message): void
    {
        $claimed = Message::whereKey($message->id)->where('automation_reply_state', self::SENDING)
            ->where('status', 'sending')->update([
                'automation_reply_state' => self::AMBIGUOUS, 'status' => 'failed', 'error_code' => 'automated_reply_delivery_unknown',
            ]);
        if ($claimed) {
            app(IncidentService::class)->open($message->conversation->empresa, "reply_delivery:{$message->id}", [
                'message_id' => $message->id, 'conversation_id' => $message->conversation_id,
            ]);
        }
    }
}
