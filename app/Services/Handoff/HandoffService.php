<?php

namespace App\Services\Handoff;

use App\Models\Conversation;
use App\Models\HandoffCase;
use App\Models\Lead;
use App\Notifications\HandoffUnattended;
use App\Services\Operations\AuditLogger;
use App\Services\Autopilot\OwnerWhatsAppNotifier;
use App\Services\Prospecting\ProspectingPlaybook;
use App\Services\WhatsApp\ChannelDirectory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Opens, takes, resolves and hands back cases. Opening is idempotent per conversation and
 * occurrence: while a case is open, another handover of the same conversation adds an attempt to
 * it instead of a second ticket. The contact only hears a protocol that was committed.
 */
class HandoffService
{
    /** Without the letters/digits people confuse (0/O, 1/I/L). */
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /** Minutes without a person before the team is told again, by severity. */
    public const ESCALATE_AFTER = ['alta' => 15, 'media' => 60, 'baixa' => 240];

    /**
     * The open case of the conversation, created when there is none. Null when it couldn't be
     * written: then nothing may mention a protocol.
     */
    public function open(Conversation $conversation, string $motivo, ?string $resumo = null, ?Lead $lead = null, ?string $gravidade = null): ?HandoffCase
    {
        $motivo = array_key_exists($motivo, HandoffCase::MOTIVOS) ? $motivo : 'outro';
        $gravidade = in_array($gravidade, HandoffCase::GRAVIDADES, true) ? $gravidade : HandoffCase::MOTIVOS[$motivo];

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $case = DB::transaction(function () use ($conversation, $motivo, $resumo, $lead, $gravidade) {
                    $locked = Conversation::whereKey($conversation->id)->lockForUpdate()->first();
                    if (!$locked) {
                        return null;
                    }
                    $current = HandoffCase::open()->where('conversation_id', $locked->id)->latest('id')->first();
                    if ($current) {
                        $current->increment('tentativas');
                        // A graver reason raises the case; it never lowers.
                        if (array_search($gravidade, HandoffCase::GRAVIDADES, true) > array_search($current->gravidade, HandoffCase::GRAVIDADES, true)) {
                            $current->update(['gravidade' => $gravidade]);
                        }
                        $locked->forceFill(['handoff_case_id' => $current->id])->save();

                        return $current;
                    }

                    $occurrence = HandoffCase::where('conversation_id', $locked->id)->count() + 1;
                    $case = HandoffCase::create([
                        'empresa_id'          => $locked->empresa_id,
                        'conversation_id'     => $locked->id,
                        'lead_id'             => $lead?->id ?? $locked->lead_id,
                        'whatsapp_channel_id' => $locked->whatsapp_channel_id,
                        'motivo'              => $motivo,
                        'gravidade'           => $gravidade,
                        'resumo'              => self::summary($locked, $resumo),
                        'protocolo'           => self::protocol(),
                        'chave_dedupe'        => "conversation:{$locked->id}:{$motivo}:{$occurrence}",
                    ]);
                    $locked->forceFill(['handoff_case_id' => $case->id])->save();
                    app(AuditLogger::class)->record('handoff.opened', empresa: $locked->empresa, targetType: 'handoff_case', targetId: $case->id,
                        context: ['protocolo' => $case->protocolo, 'motivo' => $motivo]);

                    return $case;
                });
                $conversation->setAttribute('handoff_case_id', $case?->id);

                return $case;
            } catch (QueryException $e) {
                // Two workers raced on the same occurrence or protocol: read the winner again.
                Log::info('Handoff case open retried', ['conversation_id' => $conversation->id, 'error' => $e->getMessage()]);
            } catch (\Throwable $e) {
                Log::warning('Handoff case could not be opened', ['conversation_id' => $conversation->id, 'error' => $e->getMessage()]);

                return null;
            }
        }

        return null;
    }

    /** The line the contact reads after a committed case: protocol, and the official number when it is another one. */
    public function contactLine(HandoffCase $case, Conversation $conversation): string
    {
        $locale = $conversation->empresa?->locale ?: 'pt_BR';
        $support = $case->destino === 'suporte' || (!$case->destino && in_array($case->motivo, [
            'diagnostico_tecnico', 'operacao_parada', 'seguranca', 'erro_repetido', 'reclamacao',
        ], true));
        $official = $conversation->empresa
            ? app(ChannelDirectory::class)->official($conversation->empresa, (int) $conversation->whatsapp_channel_id, $support ? 'suporte' : 'vendas')
            : null;

        return $official
            ? __($support ? 'handoff.contact_line_official' : 'handoff.contact_line_sales', ['protocolo' => $case->protocolo, 'link' => $official['link']], $locale)
            : __('handoff.contact_line', ['protocolo' => $case->protocolo], $locale);
    }

    public function take(HandoffCase $case, ?int $userId): void
    {
        if ($case->status !== HandoffCase::ABERTO) {
            return;
        }
        $case->update(['status' => HandoffCase::EM_ATENDIMENTO, 'atendente_id' => $userId, 'assumido_em' => now()]);
        $conversation = $case->conversation;
        if ($conversation && (int) $conversation->handoff_case_id === (int) $case->id) {
            $conversation->update(['automation_mode' => 'human', 'human_taken_at' => now()]);
        }
    }

    /**
     * Closes the case. "resolvido": a person solved it; "devolvido": the bot takes the subject back.
     * Either way the conversation returns to the bot only when this was its open case.
     */
    public function close(HandoffCase $case, string $status): void
    {
        if (!$case->isOpen() || !in_array($status, [HandoffCase::RESOLVIDO, HandoffCase::DEVOLVIDO], true)) {
            return;
        }
        $case->update(['status' => $status, 'encerrado_em' => now()]);
        app(AuditLogger::class)->record("handoff.{$status}", actor: auth()->user(), empresa: $case->empresa, targetType: 'handoff_case',
            targetId: $case->id, context: ['protocolo' => $case->protocolo]);

        $conversation = $case->conversation;
        if ($conversation && (int) $conversation->handoff_case_id === (int) $case->id) {
            $conversation->returnToBot();
        }
    }

    /**
     * Cases nobody took within their severity's time: the team is told again, once per case,
     * inside 08–20h in the empresa's timezone. The contact gets nothing.
     *
     * @return int cases escalated
     */
    public function escalateDue(): int
    {
        $escalated = 0;
        HandoffCase::where('status', HandoffCase::ABERTO)->whereNull('escalado_em')
            ->where('created_at', '<', now()->subMinutes(min(self::ESCALATE_AFTER)))
            ->with(['empresa', 'conversation', 'lead'])->orderBy('id')->limit(200)->get()
            ->each(function (HandoffCase $case) use (&$escalated) {
                $empresa = $case->empresa;
                // A buyer waiting for the seller (demo, price, "quero falar") cools down fast.
                $minutes = $case->destino === ProspectingPlaybook::SALES ? self::ESCALATE_AFTER['alta']
                    : (self::ESCALATE_AFTER[$case->gravidade] ?? 60);
                $hour = now($empresa?->timezone ?: config('app.timezone'))->hour;
                if (!$empresa || !$case->conversation || $case->created_at->gt(now()->subMinutes($minutes)) || $hour < 8 || $hour >= 20) {
                    return;
                }
                if (HandoffCase::whereKey($case->id)->whereNull('escalado_em')->update(['escalado_em' => now()]) === 0) {
                    return;
                }
                $reason = __('handoff.escalation_reason', [
                    'protocolo' => $case->protocolo,
                    'motivo'    => __("handoff.motivo_{$case->motivo}", [], $empresa->locale ?: 'pt_BR'),
                    'minutos'   => (int) $case->created_at->diffInMinutes(now()),
                ], $empresa->locale ?: 'pt_BR');
                // The alert sent when the case was opened holds the same key for 30 min, longer than a grave case waits.
                Cache::forget("owner_wa_notify:{$empresa->id}:handoff:conv:{$case->conversation_id}");
                app(OwnerWhatsAppNotifier::class)->notifyHumanNeeded($empresa, $case->conversation, $case->lead, $reason);
                // By e-mail too: with the WhatsApp alert off, nobody would know.
                try {
                    $empresa->user?->notify((new HandoffUnattended($case, $reason))->locale($empresa->locale ?: 'pt_BR'));
                } catch (\Throwable $e) {
                    Log::warning('Unattended case e-mail failed', ['case_id' => $case->id, 'error_class' => $e::class]);
                }
                $escalated++;
            });

        return $escalated;
    }

    private static function protocol(): string
    {
        $prefix = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) config('prospecting.handoff_protocol_prefix', 'VED')) ?: 'VED');
        $code = '';
        for ($i = 0; $i < 6; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return mb_substr($prefix, 0, 6) . '-' . $code;
    }

    /** Facts only: the reason given and the contact's last words, without links or long numbers. */
    private static function summary(Conversation $conversation, ?string $resumo): string
    {
        $last = $conversation->messages()->where('sender', 'lead')->whereNotNull('message')->latest('id')->value('message');
        $clean = fn (?string $text) => trim(preg_replace(['~https?://\S+~i', '/\d{6,}/'], ['[link]', '[número]'], (string) $text));
        $parts = array_filter([
            $resumo ? Str::limit($clean($resumo), 400) : null,
            $last ? '“' . Str::limit($clean($last), 300) . '”' : null,
        ]);

        return implode("\n", $parts);
    }
}
