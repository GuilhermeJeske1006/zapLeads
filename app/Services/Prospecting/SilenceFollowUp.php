<?php

namespace App\Services\Prospecting;

use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Message;
use App\Models\ScheduledCallback;
use App\Notifications\ContactWentSilent;
use App\Services\Agenda\MeetingService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * The contact stopped answering in the middle of a conversation: after a few minutes the bot asks
 * whether they are still there, later the owner and the sellers are told by e-mail. Only a question
 * of the bot is watched, and anything written afterwards (by either side) ends the watch.
 * Driven by the scheduler (conversations:silence), so it survives restarts.
 */
class SilenceFollowUp
{
    private const PURPOSE = 'silence_nudge';

    /** The nudge only goes out at a decent hour in the empresa's timezone. */
    private const SEND_BETWEEN = [8, 21];

    /** Late by more than this (night, scheduler down), the question would sound odd. */
    private const NUDGE_EXPIRES_MIN = 120;

    private const ALERT_EXPIRES_MIN = 1440;

    private const NUDGE_EVERY_HOURS = 24;

    private const ALERT_EVERY_HOURS = 12;

    public function __construct(private readonly MeetingService $meetings) {}

    /** A reply of the bot went out: watched only when it asks something. */
    public function watch(Conversation $conversation, Message $reply): void
    {
        $asks = preg_match('/\?[^\p{L}\p{N}]*$/u', trim((string) $reply->message)) === 1;

        $conversation->update([
            'silencio_message_id' => $asks ? $reply->id : null,
            'silencio_desde'      => $asks ? now() : null,
        ]);
    }

    /** @return int nudges queued plus alerts sent */
    public function sweep(): int
    {
        $count = 0;

        Conversation::whereNotNull('silencio_message_id')->chunkById(100, function ($conversations) use (&$count) {
            foreach ($conversations as $conversation) {
                $count += DB::transaction(fn () => $this->follow($conversation->id));
            }
        });

        return $count;
    }

    private function follow(int $id): int
    {
        $conversation = Conversation::whereKey($id)->lockForUpdate()->first();
        if (!$conversation?->silencio_message_id) {
            return 0;
        }
        if (!$this->stillWaiting($conversation)) {
            $this->stop($conversation);

            return 0;
        }

        $empresa = $conversation->empresa;
        $minutes = (int) $conversation->silencio_desde->diffInMinutes(now());
        $done = 0;

        // A prospect who goes quiet is not chased nor reported, except while choosing a time.
        $commercial = !config('prospecting.silence_commercial') && $this->isProspect($conversation);
        // A playbook's only take-ups are its cadence; it offers no times either.
        if (($commercial && !$this->choosingTime($conversation))
            || ($this->isProspect($conversation) && ProspectingPlaybook::forConversation($conversation))) {
            $this->stop($conversation);

            return 0;
        }

        $nudgeAfter = $commercial ? 60 * (int) config('prospecting.silence_choosing_time_hours') : $empresa->silencio_cutucar_min;
        $nudgeExpires = $commercial ? 12 * 60 : self::NUDGE_EXPIRES_MIN;
        $nudged = $conversation->silencio_cutucado_em?->gt(now()->subHours(self::NUDGE_EVERY_HOURS)) ?? false;
        $nudgePending = $nudgeAfter > 0 && !$nudged && $minutes < $nudgeAfter + $nudgeExpires;

        if ($nudgePending && $minutes >= $nudgeAfter && $this->mayNudge($conversation)) {
            $this->nudge($conversation);
            $nudgePending = false;
            $done++;
        }

        $alertAfter = $commercial ? 0 : $empresa->silencio_avisar_min;
        $alerted = $conversation->silencio_avisado_em?->gt(now()->subHours(self::ALERT_EVERY_HOURS)) ?? false;
        $alertPending = $alertAfter > 0 && !$alerted && $minutes < $alertAfter + self::ALERT_EXPIRES_MIN;

        if ($alertPending && $minutes >= $alertAfter) {
            $this->alert($conversation, $minutes);
            $alertPending = false;
            $done++;
        }

        if (!$nudgePending && !$alertPending) {
            $this->stop($conversation);
        }

        return $done;
    }

    private function stillWaiting(Conversation $conversation): bool
    {
        $empresa = $conversation->empresa;
        if (!$empresa?->bot_ativo || !$conversation->botMayReply()) {
            return false;
        }

        // The contact answered, a person wrote, or the question never arrived.
        $last = $conversation->messages()->latest('id')->first();
        if ($last?->id !== (int) $conversation->silencio_message_id || $last->status === 'failed') {
            return false;
        }

        $lead = $conversation->lead;
        if ($lead && ($lead->isOptedOut() || $lead->status === 'descartado' || $this->meetings->upcoming($lead))) {
            return false;
        }

        // They asked to be called later: the silence is expected.
        return !ScheduledCallback::where('conversation_id', $conversation->id)
            ->whereIn('status', ScheduledCallback::ACTIVE)->exists();
    }

    /** A conversation with a prospect (searched or added by hand) on a commercial number. */
    private function isProspect(Conversation $conversation): bool
    {
        return in_array($conversation->lead?->source, ['internet', 'manual'], true)
            && !$conversation->whatsappChannel?->isOfficial();
    }

    /** The bot offered times and is waiting for the contact to pick one. */
    private function choosingTime(Conversation $conversation): bool
    {
        return $conversation->etapa_bot === 'convite' && (bool) $conversation->empresa?->agenda_ativa;
    }

    private function mayNudge(Conversation $conversation): bool
    {
        if ($conversation->whatsappChannel?->hasSessionWindow() && !$conversation->isSessionOpen()) {
            return false;
        }

        $empresa = $conversation->empresa;
        $now = CarbonImmutable::now($empresa->timezone ?: config('app.timezone'));
        if ($now->hour < self::SEND_BETWEEN[0] || $now->hour >= self::SEND_BETWEEN[1]) {
            return false;
        }

        // The bot's own hours, when set.
        $time = $now->format('H:i:s');

        return !$empresa->bot_horario_inicio || !$empresa->bot_horario_fim
            || ($time >= $empresa->bot_horario_inicio && $time <= $empresa->bot_horario_fim);
    }

    private function nudge(Conversation $conversation): void
    {
        $text = __('silence.nudge', [], $conversation->empresa->locale ?: 'pt_BR');

        $message = Message::create([
            'conversation_id'    => $conversation->id,
            'sender'             => 'user',
            'message'            => $text,
            'type'               => 'text',
            'status'             => 'sending',
            'ai_generated'       => true,
            'automation_purpose' => self::PURPOSE,
        ]);

        $conversation->update([
            'last_message'         => $text,
            'last_message_at'      => now(),
            'silencio_message_id'  => $message->id,
            'silencio_cutucado_em' => now(),
        ]);

        SendWhatsAppMessageJob::dispatch($message)->afterCommit();
    }

    /** The bot stays on: if the contact comes back, it answers as before. */
    private function alert(Conversation $conversation, int $minutes): void
    {
        $empresa = $conversation->empresa;
        $notification = (new ContactWentSilent($conversation->id, $minutes))
            ->locale($empresa->locale ?: 'pt_BR')
            ->afterCommit();

        $empresa->user?->notify($notification);

        $emails = $empresa->sellers()->active()->whereNotNull('email')->pluck('email')
            ->reject(fn (string $email) => $email === '' || $email === $empresa->user?->email)
            ->unique();
        foreach ($emails as $email) {
            Notification::route('mail', $email)->notify($notification);
        }

        $conversation->update(['silencio_avisado_em' => now()]);
    }

    private function stop(Conversation $conversation): void
    {
        $conversation->update(['silencio_message_id' => null, 'silencio_desde' => null]);
    }
}
