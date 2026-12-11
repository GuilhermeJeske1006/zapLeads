<?php

namespace App\Services;

use App\Events\MessageStatusUpdated;
use App\Events\NewMessageReceived;
use App\Jobs\AutoRespondJob;
use App\Jobs\ProcessInboundMessageJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\OutreachAttempt;
use App\Models\OutreachDraft;
use App\Models\SequenceEnrollment;
use App\Models\WhatsAppChannel;
use App\Services\Agenda\MeetingService;
use App\Services\Costs\UsageMeter;
use App\Services\Prospecting\OutreachService;
use App\Services\Prospecting\ReferralService;
use App\Services\Transcription\AudioTranscriber;
use App\Support\Phone;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * An inbound WhatsApp message: the webhook stores it, and what follows runs off the webhook so it
 * answers at once: the transcription of a voice note, the opt-out check (the fast model reads ambiguous messages), its confirmation,
 * what the reply says about the owner (ReferralService) and the bot.
 */
class InboundMessageService
{
    public function __construct(
        private readonly OptOutDetector $optOut,
        private readonly WhatsAppService $whatsApp,
        private readonly ChannelHealthService $health,
        private readonly UsageMeter $meter,
        private readonly OutreachService $outreach,
        private readonly ReferralService $referrals,
        private readonly MeetingService $meetings,
        private readonly ContactIdentityService $identity,
        private readonly AudioTranscriber $transcriber,
    ) {}

    /**
     * Saves what $contact wrote to $channel's number: its conversation (opened if new), the chat
     * update, the reply credit on prospecting, then the background processing.
     *
     * @param string $contact E.164, or "lid:<digits>" when WhatsApp hides the number
     * @param array{base64: ?string, mime: string, seconds: int}|null $audio a voice note: $text is its
     *        placeholder until it is transcribed; base64 is null when there is nothing to transcribe
     */
    public function store(WhatsAppChannel $channel, string $contact, string $text, ?string $providerMessageId, ?string $profileName, ?array $audio = null): Message
    {
        $empresa = $channel->empresa;
        $hidden = Phone::isLid($contact);

        $conversation = Conversation::firstOrCreate(
            ['empresa_id' => $empresa->id, ...($hidden ? ['telefone' => $contact] : ['telefone_e164' => $contact])],
            [
                'telefone'            => $contact,
                'nome_contato'        => $profileName,
                'whatsapp_channel_id' => $channel->id,
                'status'              => 'active',
            ]
        );

        // Replies leave through the number the contact wrote to when theirs can't send anymore.
        if (!$conversation->whatsappChannel?->canSend() && $conversation->whatsapp_channel_id !== $channel->id) {
            $conversation->update(['whatsapp_channel_id' => $channel->id]);
        }

        $message = Message::create([
            'conversation_id'     => $conversation->id,
            'sender'              => 'lead',
            'message'             => $text,
            'type'                => $audio ? 'audio' : 'text',
            'status'              => 'delivered',
            'provider_message_id' => $providerMessageId,
        ]);

        $conversation->update([
            'last_message'    => $text,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
            'unread_count'    => $conversation->unread_count + 1,
            // Compared with the decision maker's name to confirm the owner (ReferralService).
            'perfil_nome'     => $profileName ?? $conversation->perfil_nome,
        ]);

        broadcast(new NewMessageReceived($message, $conversation));

        // A hidden number can't be matched to a lead.
        if (!$hidden) {
            $this->outreach->markReplied($empresa->id, $contact);
        }

        $this->received($message, ($audio['base64'] ?? null) ? $audio : null);

        return $message;
    }

    /** The webhook saved $message: the rest runs in the background. */
    public function received(Message $message, ?array $audio = null): void
    {
        ProcessInboundMessageJob::dispatch($message->id, $audio);
    }

    /**
     * Replaces a voice note's placeholder with what was said. Never fails the job: an audio nobody
     * heard stays as it is, and the bot asks the contact to write.
     *
     * @param array{base64: string, mime: string, seconds: int} $audio
     */
    public function transcribe(Message $message, array $audio): void
    {
        $conversation = $message->conversation;
        $empresa = $conversation?->empresa;

        // Nothing of a contact who opted out is passed on to the transcription provider.
        if (!$empresa || $conversation->status === 'blocked' || $message->transcribed_at || !$this->transcriber->isConfigured()) {
            return;
        }

        try {
            $text = $this->meter->within(
                ['empresa_id' => $empresa->id, 'lead_id' => $conversation->lead_id, 'origem' => 'conversa'],
                fn () => $this->transcriber->transcribe(
                    (string) base64_decode($audio['base64'], true),
                    $audio['mime'],
                    $audio['seconds'],
                    str_starts_with((string) $empresa->locale, 'es') ? 'es' : 'pt',
                ),
            );
        } catch (\Throwable $e) {
            Log::warning('Voice note not transcribed', ['message_id' => $message->id, 'error' => $e->getMessage()]);

            return;
        }

        if ($text === '') {
            return;
        }

        $text = Str::limit($text, 4000, '');
        $message->update(['message' => $text, 'transcribed_at' => now()]);

        if ((int) $conversation->messages()->max('id') === $message->id) {
            $conversation->update(['last_message' => $text]);
        }

        broadcast(new MessageStatusUpdated($message));
    }

    /** ProcessInboundMessageJob. A contact who already opted out gets neither a new confirmation nor the bot. */
    public function process(Message $message): void
    {
        $conversation = $message->conversation;
        $empresa = $conversation?->empresa;
        if (!$empresa || $conversation->status === 'blocked') {
            return;
        }

        $optedOut = $this->meter->within(
            ['empresa_id' => $empresa->id, 'lead_id' => $conversation->lead_id, 'origem' => 'conversa'],
            fn () => $this->checkOptOut($empresa, $conversation, (string) $message->message),
        );

        if (!$optedOut) {
            $this->identity->rejectWrongRecipient($message);
            $this->learnWhoTheOwnerIs($message);
        }

        if (!$optedOut && $empresa->bot_ativo && $conversation->botMayReply() && $this->isBotActiveNow($empresa)) {
            $min = config('services.bot.reply_delay_min');
            $delay = random_int($min, max($min, config('services.bot.reply_delay_max')));

            AutoRespondJob::dispatch($conversation, (string) $message->message, $message->id)->delay(now()->addSeconds($delay));
        }
    }

    /**
     * The owner confirmed by their profile name, or another number passed on (ReferralService).
     * Never fails the job: a retry would confirm an opt-out twice.
     */
    private function learnWhoTheOwnerIs(Message $message): void
    {
        try {
            $this->referrals->learnFrom($message);
        } catch (\Throwable $e) {
            Log::warning('Referral check of an inbound message failed', ['message_id' => $message->id, 'error' => $e->getMessage()]);
        }
    }

    /** Records the opt-out of the number, if that's what $text asks. */
    private function checkOptOut(Empresa $empresa, Conversation $conversation, string $text): bool
    {
        if (!$this->optOut->isOptOut($text)) {
            return false;
        }

        // Before recording it: afterwards nothing can be sent to the number.
        $this->confirmOptOut($empresa, $conversation);

        // Every lead of this empresa with the number, whatever format it was saved in.
        $leadIds = Lead::where('empresa_id', $empresa->id)
            ->where('telefone_e164', $conversation->telefone_e164)
            ->whereNull('opted_out_at')
            ->pluck('id');

        Lead::whereKey($leadIds)->update(['opted_out_at' => now()]);
        $conversation->update(['status' => 'blocked']);

        Lead::whereKey($leadIds)->get()->each(fn (Lead $lead) => $this->meetings->cancelAll($lead));

        SequenceEnrollment::whereIn('lead_id', $leadIds)
            ->where('status', 'active')
            ->update(['status' => 'opted_out']);

        OutreachDraft::where('empresa_id', $empresa->id)
            ->whereIn('lead_id', $leadIds)
            ->whereIn('status', OutreachDraft::PENDING)
            ->update(['status' => 'skipped']);

        Log::info('Contact opted out', ['lead_ids' => $leadIds->all(), 'conversation_id' => $conversation->id]);

        // Prospects asking to stop hurt the number's quality: the channels that approached them are checked.
        $channelIds = OutreachAttempt::whereIn('lead_id', $leadIds)->whereNotNull('whatsapp_channel_id')->distinct()->pluck('whatsapp_channel_id');
        WhatsAppChannel::whereKey($channelIds)->get()->each(fn (WhatsAppChannel $channel) => $this->health->checkOptOutRate($channel));

        return true;
    }

    private function confirmOptOut(Empresa $empresa, Conversation $conversation): void
    {
        $text = __('messages.opt_out_confirmation', [], $empresa->locale ?: 'pt_BR');

        // Created first: its id makes the send idempotent and lets the status webhooks find it.
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'sender'          => 'user',
            'message'         => $text,
            'type'            => 'text',
            'status'          => 'sending',
        ]);

        $result = $this->whatsApp->sendTextMessage($conversation->telefone_e164 ?? $conversation->telefone, $text, $empresa->id, $conversation->whatsappChannel, $message);

        if ($result['success']) {
            $message->update(['provider_message_id' => $result['data']['id'] ?: null]);
            $message->advanceStatus(WhatsAppService::localStatus($result['data']['status']));
        } else {
            $message->advanceStatus('failed', $result['code'] ?? null);
        }
    }

    /** The bot's hours are in the empresa's timezone. */
    private function isBotActiveNow(Empresa $empresa): bool
    {
        if (!$empresa->bot_horario_inicio || !$empresa->bot_horario_fim) {
            return true;
        }
        $now = now($empresa->timezone ?: config('app.timezone'))->format('H:i:s');

        return $now >= $empresa->bot_horario_inicio && $now <= $empresa->bot_horario_fim;
    }
}
