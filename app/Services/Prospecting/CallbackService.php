<?php

namespace App\Services\Prospecting;

use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Message;
use App\Models\ScheduledCallback;
use App\Models\WhatsAppChannel;
use App\Services\Costs\UsageMeter;
use App\Services\LeadMessenger;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Requested callbacks are independent of the cold cadence and keep their original recipient. */
class CallbackService
{
    /** Hold referrals containing future instructions until the reply has interpreted the request. */
    public static function mayRequestCallback(string $text): bool
    {
        return preg_match('/\b(amanha|hoje|depois|semana|segunda|terca|quarta|quinta|sexta|sabado|domingo|dia|horas?|retorn\w*|cham\w*|lig\w*|manana|hoy|despues|lunes|martes|miercoles|jueves|viernes|sabado|domingo|volver|llam\w*)\b|\d{1,2}[:h]\d{0,2}|\d{1,2}\/\d{1,2}/', Str::lower(Str::ascii($text))) === 1;
    }

    public function apply(Conversation $conversation, Lead $lead, Message $source, array $request): string
    {
        return DB::transaction(function () use ($conversation, $lead, $source, $request) {
            $conversation = Conversation::whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            $locale = $conversation->empresa->locale ?: 'pt_BR';
            if ($existing = ScheduledCallback::where('source_message_id', $source->id)->first()) {
                return $existing->confirmation;
            }
            if ($source->conversation_id !== $conversation->id || $source->sender !== 'lead'
                || $lead->empresa_id !== $conversation->empresa_id || ! $conversation->botMayReply()) {
                return '';
            }

            ScheduledCallback::where('conversation_id', $conversation->id)->whereIn('status', ScheduledCallback::ACTIVE)
                ->update(['status' => 'cancelled']);

            $tz = $conversation->empresa->timezone ?: config('app.timezone');
            $phone = null;
            $due = null;
            $status = 'awaiting_details';
            $confirmation = __('callbacks.need_time', [], $locale);
            if (($request['acao'] ?? null) === 'cancelar') {
                $status = 'cancelled';
                $confirmation = __('callbacks.cancelled', [], $locale);
            } else {
                $region = $conversation->empresa->country ?: 'BR';
                $other = ($request['outro_contato'] ?? false) === true;
                $phone = $other ? Phone::normalize($request['telefone'] ?? null, $region) : $conversation->telefone_e164;
                // An AI-produced number is accepted only when a contact actually supplied it.
                // Written only: digits transcribed from a voice note may be wrong.
                $evidence = $conversation->messages()->where('sender', 'lead')->where('id', '<=', $source->id)
                    ->where('type', '!=', 'audio')
                    ->latest('id')->limit(20)->pluck('message')->implode("\n");
                if ($other && ! in_array($phone, Phone::findIn($evidence, $region, near: $conversation->telefone_e164), true)) {
                    $phone = null;
                }
                if (WhatsAppChannel::where('empresa_id', $conversation->empresa_id)->get(['numero'])
                    ->contains(fn ($channel) => Phone::canonical($channel->numero, $region) === $phone)) {
                    $phone = null;
                }
                $when = $request['quando'] ?? null;
                if (is_string($when) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/D', $when)) {
                    try {
                        $parsed = CarbonImmutable::createFromFormat('!Y-m-d H:i', $when, $tz);
                        if ($parsed->format('Y-m-d H:i') === $when && $parsed->isFuture()) {
                            $due = $parsed->setTimezone(config('app.timezone'));
                        }
                    } catch (\Throwable) {
                        // Invalid dates and DST gaps must never turn into a different appointment.
                    }
                }
                if (! $phone) {
                    $confirmation = __('callbacks.need_phone', [], $locale);
                } elseif ($other && app(ContactPermissionService::class)->blocks($conversation->empresa_id, $phone)) {
                    $confirmation = __('prospecting.permission_required', [], $locale);
                } elseif ($due) {
                    $status = 'scheduled';
                    $confirmation = __('callbacks.confirmed', [
                        'quando' => $due->setTimezone($tz)->format('d/m/Y H:i'),
                        'telefone' => Phone::display($phone, $region),
                    ], $locale);
                }
            }

            $recipient = null;
            if ($status === 'scheduled') {
                $recipient = Conversation::firstOrCreate(
                    ['empresa_id' => $conversation->empresa_id, 'channel_scope_id' => $conversation->channel_scope_id, 'telefone_e164' => $phone],
                    ['telefone' => $phone, 'lead_id' => $lead->id, 'nome_contato' => $request['nome'] ?? null,
                        'whatsapp_channel_id' => $conversation->whatsapp_channel_id, 'status' => 'active'],
                );
            }
            ScheduledCallback::create([
                'empresa_id' => $conversation->empresa_id, 'lead_id' => $lead->id,
                'conversation_id' => $conversation->id, 'recipient_conversation_id' => $recipient?->id,
                'source_message_id' => $source->id, 'recipient_phone' => $phone,
                'recipient_name' => Str::limit((string) ($request['nome'] ?? ''), 100, ''),
                'timezone' => $tz, 'due_at' => $due, 'status' => $status,
                'confirmation' => $confirmation, 'request' => $request,
            ]);

            return $confirmation;
        });
    }

    /** The scheduler recovers due rows after restarts; row locks prevent duplicate messages. */
    public function sendDue(): int
    {
        $count = 0;
        ScheduledCallback::where('status', 'scheduled')->where('due_at', '<=', now())
            ->chunkById(100, function ($callbacks) use (&$count) {
                foreach ($callbacks as $callback) {
                    $count += $this->queue($callback->id) ? 1 : 0;
                }
            });

        return $count;
    }

    private function resumeText(Lead $lead, Conversation $recipient, bool $referred): ?string
    {
        if (!config('prospecting.memoria_ia')) {
            return null;
        }

        try {
            return app(UsageMeter::class)->within(
                ['empresa_id' => $lead->empresa_id, 'lead_id' => $lead->id, 'origem' => 'conversa'],
                fn () => app(OutreachWriter::class)->callbackMessage($lead, $referred, $recipient->whatsappChannel),
            );
        } catch (\Throwable $e) {
            Log::warning('Callback message not written', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    private function queue(int $id): bool
    {
        return DB::transaction(function () use ($id) {
            $callback = ScheduledCallback::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($callback->status !== 'scheduled' || $callback->due_at->isFuture()) {
                return false;
            }
            if ($callback->due_at->lt(now()->subHours(config('prospecting.max_callback_lateness_hours')))) {
                $callback->update(['status' => 'cancelled', 'last_error' => 'callback_expired']);

                return false;
            }
            $lead = $callback->lead;
            $source = $callback->conversation;
            $recipient = $callback->recipientConversation;
            if (! $recipient || ! $lead || $lead->isOptedOut() || $lead->status === 'descartado'
                || $source->status === 'blocked' || $recipient->status === 'blocked'
                || $recipient->telefone_e164 !== $callback->recipient_phone
                || $recipient->empresa_id !== $callback->empresa_id) {
                $callback->update(['status' => 'cancelled', 'last_error' => 'recipient_unavailable']);

                return false;
            }
            if (! $source->empresa->bot_ativo || ! $source->botMayReply() || ! $recipient->botMayReply()) {
                $callback->update(['last_error' => 'automation_paused']);

                return false;
            }
            $locale = $source->empresa->locale ?: 'pt_BR';
            $referred = $recipient->id !== $source->id;
            $fixed = $referred
                ? __('callbacks.referral_follow_up', ['empresa' => $lead->nome], $locale)
                : __('callbacks.follow_up', [], $locale);
            // Taken up from what was said before; the fixed text when the AI is off or nothing passed review.
            $text = $this->resumeText($lead, $recipient, $referred) ?? $fixed;

            // Send only after message_id is committed, so cancellation can stop a queued send.
            $outcome = app(LeadMessenger::class)->send($lead, $text, conversation: $recipient,
                beforeDispatch: function (Message $message) use ($callback) {
                    $callback->update(['status' => 'queued', 'message_id' => $message->id, 'last_error' => null]);
                }, purpose: 'callback');
            if (! in_array($outcome, [LeadMessenger::SENT, LeadMessenger::TEMPLATE], true)) {
                $callback->update(['last_error' => $outcome]);

                return false;
            }

            return true;
        });
    }
}
