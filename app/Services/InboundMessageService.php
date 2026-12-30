<?php

namespace App\Services;

use App\Events\MessageStatusUpdated;
use App\Events\NewMessageReceived;
use App\Jobs\AcknowledgeHandoverJob;
use App\Jobs\AutoRespondJob;
use App\Jobs\ProcessInboundMessageJob;
use App\Jobs\UpdateLeadMemoryJob;
use App\Models\ContactPermission;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\HandoffCase;
use App\Models\Lead;
use App\Models\LeadAssignment;
use App\Models\Message;
use App\Models\OutreachAttempt;
use App\Models\OutreachDraft;
use App\Models\SequenceEnrollment;
use App\Models\WhatsAppChannel;
use App\Notifications\ProspectNeedsYou;
use App\Services\Autopilot\OwnerWhatsAppNotifier;
use App\Services\Costs\UsageMeter;
use App\Services\Handoff\HandoffService;
use App\Services\Prospecting\ContactPermissionService;
use App\Services\Prospecting\ContactRoleReader;
use App\Services\Prospecting\ConversationActions;
use App\Services\Prospecting\FollowUpCadence;
use App\Services\Prospecting\LeadAssignmentService;
use App\Services\Prospecting\OutreachService;
use App\Services\Prospecting\ReferralService;
use App\Services\Transcription\AudioTranscriber;
use App\Services\WhatsApp\ContactTypingTracker;
use App\Services\WhatsApp\WhatsAppCloudProvider;
use App\Support\AutomaticReply;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
        private readonly ContactIdentityService $identity,
        private readonly AudioTranscriber $transcriber,
        private readonly ContactPermissionService $permissions,
        private readonly FollowUpCadence $cadence,
    ) {}

    /**
     * Saves what $contact wrote to $channel's number: its conversation (opened if new), the chat
     * update, the reply credit on prospecting, then the background processing.
     *
     * @param string $contact E.164, or "lid:<digits>" / "bsuid:<id>" when WhatsApp hides the number
     * @param array{base64: ?string, mime: string, seconds: int, media_id?: string, channel_id?: int}|null $audio
     *        a voice note: $text is its placeholder until it is transcribed. base64 is null when there
     *        is nothing to transcribe, or (Cloud API) when media_id is still to be downloaded
     * @param ?string $userId the Cloud API's business-scoped id of the contact
     */
    public function store(WhatsAppChannel $channel, string $contact, string $text, ?string $providerMessageId, ?string $profileName, ?array $audio = null, ?string $userId = null, bool $dispatchAutoReply = true): Message
    {
        $empresa = $channel->empresa;
        $hidden = Phone::isLid($contact);
        // Cloud and Twilio send profile names as long as they are; Postgres refuses more than 255.
        $profileName = $profileName === null ? null : mb_substr($profileName, 0, 255);
        $channel->touchWebhook();

        $identity = $hidden ? ['telefone' => $contact] : ['telefone_e164' => $contact];
        $threads = Conversation::where('empresa_id', $empresa->id);
        $matchesContact = fn ($query) => $query->where($identity)
            ->when($userId !== null, fn ($query) => $query->orWhere('provider_user_id', $userId));
        $scoped = (clone $threads)->where('channel_scope_id', $channel->id)->where($matchesContact)->first();
        $scopeId = $channel->isManual() || $channel->agent_id || $scoped ? $channel->id : 0;

        // Retries can arrive after the channel was assigned an agent.
        $saved = $providerMessageId === null ? null : Message::where('provider_message_id', $providerMessageId)
            ->where('sender', 'lead')
            ->whereHas('conversation', fn ($query) => $query->where('empresa_id', $empresa->id)
                ->whereIn('channel_scope_id', $channel->isManual() ? [$channel->id] : [0, $channel->id])->where($matchesContact))
            ->first();

        if ($saved) {
            if (!$saved->conversation->messages()->where('id', '>', $saved->id)->exists()) {
                $this->received($saved, ($audio['base64'] ?? null) || ($audio['media_id'] ?? null) ? $audio : null, $dispatchAutoReply);
            }

            return $saved;
        }

        $conversation = $scoped ?? (clone $threads)->where('channel_scope_id', $scopeId)->where($matchesContact)
            ->orderByRaw($hidden ? 'telefone = ? DESC' : 'telefone_e164 = ? DESC', [$contact])->first();
        $conversation ??= Conversation::firstOrCreate(
            ['empresa_id' => $empresa->id, 'channel_scope_id' => $scopeId, ...$identity],
            [
                'telefone'            => $contact,
                'automation_mode'     => $channel->isManual() ? 'human' : 'bot',
                'nome_contato'        => $profileName,
                'whatsapp_channel_id' => $channel->id,
                'status'              => (clone $threads)->where($matchesContact)->where('status', 'blocked')->exists() ? 'blocked' : 'active',
            ]
        );

        $message = DB::transaction(function () use ($conversation, $channel, $contact, $hidden, $userId, $text, $audio, $providerMessageId, $profileName) {
            $conversation = Conversation::lockForUpdate()->findOrFail($conversation->id);
            $saved = $providerMessageId === null ? null
                : $conversation->messages()->where('sender', 'lead')->where('provider_message_id', $providerMessageId)->first();
            if ($saved) {
                return $saved;
            }

            if (!$hidden && $conversation->telefone_e164 === null) {
                $conversation->telefone = $contact;
            }
            if ($userId !== null) {
                $conversation->provider_user_id = $userId;
            }
            if ($conversation->channel_scope_id || $channel->canSend() || !$conversation->whatsappChannel?->canSend()) {
                $conversation->whatsapp_channel_id = $channel->id;
                $conversation->unsetRelation('whatsappChannel');
            }

            $message = $conversation->messages()->create([
                'sender'              => 'lead',
                'message'             => $text,
                'type'                => $audio ? 'audio' : 'text',
                'status'              => 'delivered',
                'provider_message_id' => $providerMessageId,
                'whatsapp_channel_id' => $channel->id,
            ]);

            $conversation->fill([
                'last_message'    => $text,
                'last_message_at' => now(),
                'last_inbound_at' => now(),
                'unread_count'    => $conversation->unread_count + 1,
                'perfil_nome'     => $profileName ?? $conversation->perfil_nome,
            ])->save();

            return $message->setRelation('conversation', $conversation);
        });

        if (!$message->wasRecentlyCreated) {
            return $message;
        }

        $conversation = $message->conversation;
        app(ContactTypingTracker::class)->clearForConversation($conversation);
        broadcast(new NewMessageReceived($message, $conversation));

        // Their WhatsApp answering by itself is not a reply: the follow-ups go on. A hidden number
        // only answers for the lead its conversation already belongs to.
        if (!$channel->isManual() && !AutomaticReply::is($text)) {
            $this->outreach->markReplied($empresa->id, $conversation->telefone_e164, $conversation->lead_id);
        }
        // A hidden number can't be matched to a lead by phone.
        if (!$channel->isManual() && $conversation->telefone_e164) {
            $this->claimLeads($channel, $conversation->telefone_e164);
            $this->recordInitiated($channel, $conversation);
        }

        $this->received($message, ($audio['base64'] ?? null) || ($audio['media_id'] ?? null) ? $audio : null, $dispatchAutoReply);

        return $message;
    }

    /**
     * A contact who writes to a commercial number first makes that number responsible for their
     * lead; one already owned by another number stays there.
     */
    private function claimLeads(WhatsAppChannel $channel, string $e164): void
    {
        if ($channel->isOfficial()) {
            return;
        }

        Lead::where('empresa_id', $channel->empresa_id)->where('telefone_e164', $e164)
            ->whereNull('canal_responsavel_id')->get()
            ->each(fn (Lead $lead) => app(LeadAssignmentService::class)->claim($lead, $channel, LeadAssignment::CONVERSA));
    }

    /**
     * The contact wrote before the empresa ever did: evidence that allows answering them (support),
     * never a commercial approach. Never fails the webhook.
     */
    private function recordInitiated(WhatsAppChannel $channel, Conversation $conversation): void
    {
        try {
            if (!$conversation->messages()->where('sender', '!=', 'lead')->exists()) {
                $this->permissions->recordInitiatedConversation($channel->empresa, $conversation->telefone_e164, (string) $channel->nome);
            }
        } catch (\Throwable $e) {
            Log::warning('Initiated conversation not recorded', ['conversation_id' => $conversation->id, 'error' => $e->getMessage()]);
        }
    }

    /** The webhook saved $message: the rest runs in the background. */
    public function received(Message $message, ?array $audio = null, bool $dispatchAutoReply = true): void
    {
        if ($message->conversation->whatsappChannel?->isManual()) {
            // Keep explicit opt-outs global, without AI classification, confirmation or queued work.
            if ($message->conversation->status !== 'blocked') {
                $this->checkOptOut($message->conversation->empresa, $message->conversation, (string) $message->message, true);
            }
            return;
        }

        ProcessInboundMessageJob::dispatch($message->id, $audio, $dispatchAutoReply);
    }

    /**
     * Replaces a voice note's placeholder with what was said. Never fails the job: an audio nobody
     * heard stays as it is, and the bot asks the contact to write.
     *
     * @param array{base64: ?string, mime: string, seconds: int, media_id?: string, channel_id?: int} $audio
     */
    public function transcribe(Message $message, array $audio): void
    {
        $conversation = $message->conversation;
        $empresa = $conversation?->empresa;

        // Nothing of a contact who opted out is passed on to the transcription provider.
        if (!$empresa || $conversation->whatsappChannel?->isManual() || $conversation->status === 'blocked' || $message->transcribed_at || !$this->transcriber->isConfigured()) {
            return;
        }

        try {
            [$bytes, $mime, $seconds] = $this->audioContent($empresa, $audio);
            // Unknown length on a downloaded file (not Ogg/Opus): it could not be capped or priced.
            if ($seconds > (int) config('transcription.max_seconds') || ($seconds === 0 && $audio['base64'] === null)) {
                return;
            }

            $text = $this->meter->within(
                ['empresa_id' => $empresa->id, 'lead_id' => $conversation->lead_id, 'origem' => 'conversa'],
                fn () => $this->transcriber->transcribe(
                    $bytes,
                    $mime,
                    $seconds,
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

    /**
     * The note's bytes, type and length. The Cloud API sends only a media id (downloaded here) and
     * no length, which is read from the file.
     *
     * @param array{base64: ?string, mime: string, seconds: int, media_id?: string, channel_id?: int} $audio
     * @return array{string, string, int}
     */
    private function audioContent(Empresa $empresa, array $audio): array
    {
        if ($audio['base64'] !== null) {
            return [(string) base64_decode($audio['base64'], true), $audio['mime'], $audio['seconds']];
        }

        $channel = WhatsAppChannel::where('empresa_id', $empresa->id)->findOrFail($audio['channel_id'] ?? 0);
        $media = app(WhatsAppCloudProvider::class)->downloadMedia($channel, (string) $audio['media_id'], (int) config('transcription.max_bytes'));

        return [$media['bytes'], $media['mime'] ?: $audio['mime'], AudioTranscriber::oggSeconds($media['bytes'])];
    }

    /** ProcessInboundMessageJob. A contact who already opted out gets neither a new confirmation nor the bot. */
    public function process(Message $message, bool $dispatchAutoReply = true): void
    {
        $conversation = $message->conversation;
        $empresa = $conversation?->empresa;
        if (!$empresa || $conversation->whatsappChannel?->isManual()) {
            return;
        }
        if ($conversation->status === 'blocked') {
            // Already stopped, and now asking to have the data erased: a person still has to see it.
            if (OptOutDetector::asksErasure((string) $message->message)) {
                $this->openPrivacyCase($conversation);
            }

            return;
        }

        $optedOut = $this->meter->within(
            ['empresa_id' => $empresa->id, 'lead_id' => $conversation->lead_id, 'origem' => 'conversa'],
            fn () => $this->checkOptOut($empresa, $conversation, (string) $message->message),
        );

        if (!$optedOut) {
            $this->identity->rejectWrongRecipient($message);
            $this->joinOwnerThroughLink($message);
            $this->learnWhoTheOwnerIs($message);
            $this->readWhoAnswers($conversation);
            $this->scheduleMemory($conversation);
            $this->alertPurchaseIntent($message);
        }

        // Passed to a person and writing again: they are told once that the person knows.
        if ($dispatchAutoReply && !$optedOut && $conversation->automation_mode === 'awaiting_human' && $this->isBotActiveNow($empresa)) {
            AcknowledgeHandoverJob::dispatch($message->id)->delay(now()->addSeconds($empresa->randomReplyDelaySeconds()));
        }

        if ($dispatchAutoReply && !$optedOut && $empresa->bot_ativo && $conversation->botMayReply()) {
            $delay = $empresa->randomReplyDelaySeconds();
            if (ConversationActions::isBuyingSignal((string) $message->message)) {
                $delay = min($delay, random_int(...config('prospecting.urgent_reply_seconds')));
            }

            if ($this->isBotActiveNow($empresa)) {
                AutoRespondJob::dispatch($conversation, (string) $message->message, $message->id)->delay(now()->addSeconds($delay));
            } elseif ($empresa->piloto_ativo) {
                $opening = $this->nextBotOpeningAt($empresa)->addSeconds($delay);
                AutoRespondJob::dispatch($conversation, (string) $message->message, $message->id)->delay($opening);
            }
        }
    }

    /** The owner writing through the link the front desk forwarded (OwnerBridge). Never fails the job. */
    private function joinOwnerThroughLink(Message $message): void
    {
        try {
            app(\App\Services\Prospecting\OwnerBridge::class)->claim($message);
        } catch (\Throwable $e) {
            Log::warning('Owner link check of an inbound message failed', ['message_id' => $message->id, 'error' => $e->getMessage()]);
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

    /** "Quero contratar" reaches the owner by e-mail, once a day per conversation. Never fails the job. */
    private function alertPurchaseIntent(Message $message): void
    {
        try {
            $conversation = $message->conversation;
            $text = (string) $message->message;
            if (AutomaticReply::is($text) || !ConversationActions::wantsToBuy($text)
                || !($lead = ContactRoleReader::leadOf($conversation))) {
                return;
            }
            $empresa = $conversation->empresa;
            if ($empresa->user && Cache::add("prospect_purchase:{$conversation->id}", true, now()->addDay())) {
                $empresa->user->notify((new ProspectNeedsYou($lead, ProspectNeedsYou::PURCHASE, conversationId: $conversation->id))
                    ->locale($empresa->locale ?: 'pt_BR'));
            }
        } catch (\Throwable $e) {
            Log::warning('Purchase intent not notified', ['message_id' => $message->id, 'error' => $e->getMessage()]);
        }
    }

    /** A few minutes later (one update per lead), so a burst of messages is summarized once. Never fails the job. */
    private function scheduleMemory(Conversation $conversation): void
    {
        try {
            if (config('prospecting.memoria_ia') && ($lead = ContactRoleReader::leadOf($conversation))) {
                UpdateLeadMemoryJob::dispatch($lead->id)->delay(now()->addMinutes(2));
            }
        } catch (\Throwable $e) {
            Log::warning('Lead memory not scheduled', ['conversation_id' => $conversation->id, 'error' => $e->getMessage()]);
        }
    }

    /** The role of whoever answers, kept on the conversation. Never fails the job. */
    private function readWhoAnswers(Conversation $conversation): void
    {
        try {
            ContactRoleReader::refresh($conversation->refresh());
        } catch (\Throwable $e) {
            Log::warning('Contact role not read', ['conversation_id' => $conversation->id, 'error' => $e->getMessage()]);
        }
    }

    /** Records the opt-out of the number, if that's what $text asks. */
    private function checkOptOut(Empresa $empresa, Conversation $conversation, string $text, bool $manual = false): bool
    {
        $kind = $this->optOut->kind($text, classify: !$manual);
        if ($kind === null) {
            return false;
        }

        $privacy = !$manual && OptOutDetector::asksErasure($text) ? $this->openPrivacyCase($conversation) : null;
        $this->stop($conversation, $kind, confirm: !$manual, privacy: $privacy);

        return true;
    }

    /** A request about personal data becomes a case someone has to take. Never fails the opt-out. */
    private function openPrivacyCase(Conversation $conversation): ?HandoffCase
    {
        $reason = 'Pediu a exclusão dos dados pessoais.';
        try {
            if ($lead = ContactRoleReader::leadOf($conversation)) {
                $case = $this->outreach->askForHuman($conversation, $lead, $reason, 'privacidade');
            } else {
                $conversation->requestHuman();
                $case = app(HandoffService::class)->open($conversation, 'privacidade', $reason);
                app(OwnerWhatsAppNotifier::class)->notifyHumanNeeded($conversation->empresa, $conversation, null, $case ? "{$case->protocolo} {$reason}" : $reason);
            }
            // A case already open for another reason is now about the data.
            $case?->update(['motivo' => 'privacidade']);

            return $case;
        } catch (\Throwable $e) {
            Log::warning('Privacy case not opened', ['conversation_id' => $conversation->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Stops messaging the conversation's number. "Não tenho interesse" (STOP_MARKETING) ends
     * prospecting and campaigns; with a meeting booked, the meeting and its reminders stay and the
     * conversation stays open for it. "Pare de mandar" blocks every message: a booked meeting is
     * not cancelled behind the contact's back, the owner is told to decide. With $privacy (the data
     * erasure case) every purpose is revoked and the confirmation carries its protocol.
     */
    public function stop(Conversation $conversation, string $kind = OptOutDetector::STOP_ALL, bool $confirm = true, ?HandoffCase $privacy = null): void
    {
        $empresa = $conversation->empresa;
        // Every lead of this empresa with the number, whatever format it was saved in. A hidden
        // number matches none by phone (a null E.164 would match every lead without one).
        $leads = Lead::where('empresa_id', $empresa->id)
            ->where(fn ($query) => $conversation->telefone_e164
                ? $query->where('telefone_e164', $conversation->telefone_e164)
                : $query->where('id', $conversation->lead_id))
            ->get();
        $leadIds = $leads->pluck('id');

        // Before recording it: afterwards nothing can be sent to the number.
        if ($confirm) {
            $this->confirmOptOut($empresa, $conversation, $privacy);
        }

        if ($conversation->telefone_e164) {
            $this->permissions->revoke($empresa->id, $conversation->telefone_e164, match (true) {
                $privacy !== null => null,
                $kind === OptOutDetector::STOP_ALL => [...ContactPermission::COMMERCIAL_PURPOSES, ContactPermission::PURPOSE_SUPPORT],
                default => ContactPermission::COMMERCIAL_PURPOSES,
            });
        }

        Lead::whereKey($leadIds)->whereNull('opted_out_at')->update(['opted_out_at' => now()]);
        Conversation::where('empresa_id', $empresa->id)
            ->where(function ($query) use ($conversation) {
                $query->whereKey($conversation->id)
                    ->when($conversation->telefone_e164, fn ($query, $phone) => $query->orWhere('telefone_e164', $phone))
                    ->when($conversation->provider_user_id, fn ($query, $id) => $query->orWhere('provider_user_id', $id));
            })->update(['status' => 'blocked']);

        $leads->each(fn (Lead $lead) => $this->cadence->stop($lead));

        SequenceEnrollment::whereIn('lead_id', $leadIds)
            ->where('status', 'active')
            ->update(['status' => 'opted_out']);

        OutreachDraft::where('empresa_id', $empresa->id)
            ->whereIn('lead_id', $leadIds)
            ->whereIn('status', OutreachDraft::PENDING)
            ->update(['status' => 'skipped']);

        Log::info('Contact opted out', ['kind' => $kind, 'lead_ids' => $leadIds->all(), 'conversation_id' => $conversation->id]);

        // Prospects asking to stop hurt the number's quality: the channels that approached them are checked.
        $channelIds = OutreachAttempt::whereIn('lead_id', $leadIds)->whereNotNull('whatsapp_channel_id')->distinct()->pluck('whatsapp_channel_id');
        WhatsAppChannel::whereKey($channelIds)->get()->each(fn (WhatsAppChannel $channel) => $this->health->checkOptOutRate($channel));
    }

    private function confirmOptOut(Empresa $empresa, Conversation $conversation, ?HandoffCase $privacy): void
    {
        $locale = $empresa->locale ?: 'pt_BR';
        $text = __('messages.opt_out_confirmation', [], $locale);
        if ($privacy) {
            $text = implode("\n", [__('conversation.privacy', [], $locale), $text, app(HandoffService::class)->contactLine($privacy, $conversation)]);
        }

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

    /** Next moment the bot's hours open again, converted to the application timezone. */
    private function nextBotOpeningAt(Empresa $empresa): CarbonImmutable
    {
        $tz = $empresa->timezone ?: config('app.timezone');
        $local = CarbonImmutable::now($tz);
        $opening = $local->setTimeFromTimeString((string) $empresa->bot_horario_inicio);
        if ($opening->lte($local)) {
            $opening = $opening->addDay();
        }

        return $opening->setTimezone(config('app.timezone'));
    }
}
