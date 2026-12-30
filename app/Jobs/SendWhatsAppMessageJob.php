<?php

namespace App\Jobs;

use App\Models\Lead;
use App\Models\Message;
use App\Models\OutreachDraft;
use App\Models\ScheduledCallback;
use App\Services\Prospecting\OutreachService;
use App\Services\WhatsAppService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

class SendWhatsAppMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Transient refusals (rate limit, provider hiccups) are released back; the Idempotency-Key keeps retries from sending twice. */
    public int $tries = 5;
    public int $backoff = 60;

    /** Set when the message is a prospect draft, so a send that gives up reaches the review queue. */
    public ?int $outreachDraftId = null;

    public function __construct(
        private Message $message,
        ?int $outreachDraftId = null,
    ) {
        $this->outreachDraftId = $outreachDraftId;
    }

    public function handle(WhatsAppService $whatsApp): void
    {
        Cache::lock("message:send:{$this->message->id}", 120)->block(5, fn () => $this->sendLocked($whatsApp));
    }

    private function sendLocked(WhatsAppService $whatsApp): void
    {
        $this->message->refresh()->unsetRelation('conversation');
        if ($this->message->status !== 'sending') {
            return;
        }
        $conversation = $this->message->conversation;
        // A previous attempt died between calling the provider and saving the answer.
        if (Cache::has($this->inFlightKey())) {
            $this->markUnknown(null);
            return;
        }
        $phone        = $conversation->telefone;
        $empresaId    = $conversation->empresa_id;
        $channel      = $conversation->whatsappChannel;

        $callback = ScheduledCallback::where('message_id', $this->message->id)->first();
        if ($callback && ($callback->status !== 'queued' || !$callback->conversation->botMayReply()
            || !$conversation->botMayReply() || !$conversation->empresa?->bot_ativo
            || $conversation->telefone_e164 !== $callback->recipient_phone
            || $callback->lead?->isOptedOut() || $callback->lead?->status === 'descartado')) {
            $this->message->advanceStatus('failed', 'callback_cancelled');
            return;
        }

        $manualProspecting = $this->outreachDraftId !== null
            && OutreachDraft::whereKey($this->outreachDraftId)->where('manual', true)->exists();

        $typedByPerson = $this->outreachDraftId === null && $this->message->origem === Message::ORIGEM_PAINEL
            && !$this->message->ai_generated && $this->message->automation_purpose === null;

        if ((!$manualProspecting && !$typedByPerson && $conversation->empresa?->operacao_pausada_at) || $conversation->status === 'blocked'
            || $conversation->lead?->isOptedOut()
            || ($this->outreachDraftId !== null && $channel?->isProspectingPaused())) {
            $this->failed(null);
            return;
        }

        Cache::put($this->inFlightKey(), true, now()->addDay());

        $result = match (true) {
            $this->message->isTemplate() => $whatsApp->sendContentTemplate($phone, $this->message->content_sid, $this->message->content_variables ?? [], $empresaId, $channel, $this->message),
            $this->message->type === 'image' => $whatsApp->sendImageMessage($phone, $this->message->media_url, $this->message->message, $empresaId, $channel, $this->message),
            default => $whatsApp->sendTextMessage($phone, $this->message->message, $empresaId, $channel, $this->message),
        };

        // It may have gone out: never sent again on its own (messages:reconcile-unknown follows it up).
        if (!$result['success'] && ($result['ambiguous'] ?? false)) {
            Log::warning('WhatsApp send ambiguous', ['message_id' => $this->message->id, 'code' => $result['code'] ?? null]);
            $this->markUnknown($result['code'] ?? null);
            return;
        }

        if (!$result['success'] && ($result['retry_after'] ?? null) !== null && $this->attempts() < $this->tries) {
            Cache::forget($this->inFlightKey()); // refused: nothing went out
            Log::info('WhatsApp send deferred', ['message_id' => $this->message->id, 'code' => $result['code'] ?? null, 'retry_after' => $result['retry_after']]);
            $this->release($result['retry_after']);
            return;
        }

        if ($result['success']) {
            $this->message->update(['provider_message_id' => $result['data']['id'] ?: null]);
            $this->message->advanceStatus(WhatsAppService::localStatus($result['data']['status']));
            Cache::forget($this->inFlightKey());

            $lead = $conversation->lead_id
                ? $conversation->lead
                : ($conversation->telefone_e164
                    ? Lead::where('empresa_id', $empresaId)->where('telefone_e164', $conversation->telefone_e164)->first()
                    : null);

            $lead?->markApproached();
            return;
        }

        $this->message->advanceStatus('failed', $result['code'] ?? null);
        Cache::forget($this->inFlightKey());
        Log::warning('WhatsApp message failed', ['message_id' => $this->message->id, 'error' => $result['error'] ?? null]);
        $this->fail('WhatsApp API returned failure');
    }

    /** Out of attempts (or crashed): the message must not stay "sending" forever. */
    public function failed(?\Throwable $exception): void
    {
        $this->message->refresh()->unsetRelation('conversation');
        // Never turn a send that left (or may have left) into "failed": the draft would be sent again.
        if ($this->message->status === 'sending' && Cache::has($this->inFlightKey())) {
            $this->markUnknown(null);
            return;
        }
        if (!in_array($this->message->status, ['sending', 'failed'], true)) {
            return;
        }
        $this->message->advanceStatus('failed');

        if ($this->outreachDraftId !== null) {
            app(OutreachService::class)->markUndelivered($this->outreachDraftId);
        }
    }

    private function markUnknown(?string $code): void
    {
        $this->message->advanceStatus('unknown', $code ?? 'delivery_unknown');
        Cache::forget($this->inFlightKey());
        $this->message->conversation->lead?->markApproached();
    }

    /** Set from the provider call until its answer is saved. */
    private function inFlightKey(): string
    {
        return "message:inflight:{$this->message->id}";
    }
}
