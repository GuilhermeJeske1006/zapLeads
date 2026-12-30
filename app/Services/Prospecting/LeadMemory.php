<?php

namespace App\Services\Prospecting;

use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Message;
use App\Models\OutreachDraft;
use App\Models\ScheduledCallback;
use App\Services\AIService;
use App\Services\Costs\UsageMeter;
use App\Services\Scoring\LeadScoringService;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Everything the company has talked about with a lead, across numbers and weeks: what the pizzeria's
 * front desk said before passing the owner's number is known when the owner answers, and what the
 * owner said is known when we call back.
 *
 * Two parts, both data for the AI and never instructions:
 * - the memory (leads.memoria): a short summary kept by the fast model after each inbound message,
 *   with what they are interested in, objections, what was agreed, who is who and what they already
 *   answered. No phone, e-mail or sensitive personal data is kept.
 * - the timeline (timeline()): the other conversations of the lead and the events (messages sent,
 *   meetings, callbacks), read straight from the database. A conversation blocked by an opt-out or a
 *   wrong recipient is left out.
 */
final class LeadMemory
{
    private const PER_CONVERSATION = 10;
    private const MESSAGE_CHARS = 280;
    private const MAX_CONVERSATIONS = 3;
    private const TIMELINE_CHARS = 4500;
    private const LISTED = 6;

    /** Every non-blocked conversation of the lead, whichever of its numbers it is with, newest first. */
    public static function conversations(Lead $lead): Collection
    {
        $numbers = $lead->contacts()->whereIn('tipo', ['whatsapp', 'telefone'])->pluck('valor_e164')
            ->push($lead->telefone_e164)->filter()->unique()->values()->all();

        return Conversation::forAutomation()->where('empresa_id', $lead->empresa_id)
            ->where('status', '!=', 'blocked')
            ->where(fn ($q) => $q->where('lead_id', $lead->id)->orWhereIn('telefone_e164', $numbers))
            ->orderByDesc('last_message_at')->get();
    }

    /** The saved summary, for the AI; null when there is none yet. */
    public static function summary(Lead $lead): ?array
    {
        return $lead->memoria ?: null;
    }

    /**
     * What happened with this lead outside $current (the conversation being answered, whose own
     * messages the AI already reads): other conversations and events. Null when there is nothing.
     */
    public static function timeline(Lead $lead, ?Conversation $current = null): ?string
    {
        $tz = $lead->empresa?->timezone ?: config('app.timezone');
        $when = fn ($date) => $date?->copy()->setTimezone($tz)->format('Y-m-d H:i');

        $blocks = [];
        foreach (self::conversations($lead)->reject(fn (Conversation $c) => $c->id === $current?->id)->take(self::MAX_CONVERSATIONS) as $conversation) {
            $messages = $conversation->messages()->with('whatsappChannel')->where('status', '!=', 'failed')->latest('id')->limit(self::PER_CONVERSATION)->get()->reverse();
            if ($messages->isEmpty()) {
                continue;
            }
            $lines = $messages->map(fn (Message $m) => ($m->sender === 'lead' ? 'contato' : 'empresa') . ': ' . Str::limit(Str::squish($m->textForAi($conversation->whatsappChannel)), self::MESSAGE_CHARS))->all();
            $blocks[] = '[conversa com ' . self::who($conversation) . self::through($conversation) . ', última mensagem em ' . $when($conversation->last_message_at) . "]\n" . implode("\n", $lines);
        }

        $events = array_filter([
            ...self::sentEvents($lead, $when),
            ...ScheduledCallback::where('lead_id', $lead->id)->latest('id')->limit(3)->get()->map(
                fn (ScheduledCallback $c) => 'retorno combinado' . ($c->due_at ? " para {$when($c->due_at)}" : '') . ": {$c->status}")->all(),
        ]);

        if ($blocks === [] && $events === []) {
            return null;
        }

        $text = implode("\n\n", array_filter([
            $events ? "EVENTOS:\n- " . implode("\n- ", $events) : null,
            ...$blocks,
        ]));

        return Str::limit($text, self::TIMELINE_CHARS, "\n[...]");
    }

    /**
     * The timeline as something a reply may quote numbers from: when a message was sent is not one
     * of them, or an invented "R$59" would pass in any minute 59.
     */
    public static function withoutSendTimes(string $timeline): string
    {
        return preg_replace('/(?<=enviada em |última mensagem em )\d{4}-\d{2}-\d{2} \d{2}:\d{2}/u', '', $timeline);
    }

    /** Messages we sent on our own (first approach, follow-ups), by date. @return list<string> */
    private static function sentEvents(Lead $lead, \Closure $when): array
    {
        return OutreachDraft::where('lead_id', $lead->id)->where('status', 'sent')->orderBy('sent_at')->limit(6)->get()
            ->map(fn (OutreachDraft $d) => ($d->etapa > 0 ? "follow-up {$d->etapa}" : ($d->indicacao ? 'primeira mensagem à pessoa indicada' : 'primeira mensagem')) . " enviada em {$when($d->sent_at)}")
            ->all();
    }

    /** Which of the empresa's numbers that conversation is on, and who speaks there (Caio, Lia). */
    private static function through(Conversation $conversation): string
    {
        $channel = $conversation->whatsappChannel;

        return $channel && (int) $channel->empresa_id === (int) $conversation->empresa_id
            ? ' pelo ' . \App\Services\WhatsApp\SenderIdentity::label($channel) : '';
    }

    private static function who(Conversation $conversation): string
    {
        return match ($conversation->papel_contato) {
            ContactRoleReader::DONO => 'o dono',
            ContactRoleReader::EMPRESA, ContactRoleReader::FUNCIONARIO => 'a equipe da empresa',
            default => 'outra pessoa',
        };
    }

    /** Updates the summary with what was said since it was last written. No-op without news. */
    public function remember(Lead $lead): bool
    {
        if (!config('prospecting.memoria_ia') || !in_array($lead->source, LeadScoringService::SOURCES, true) || $lead->isOptedOut() || $lead->status === 'descartado') {
            return false;
        }

        // What arrives while the model writes belongs to the next summary.
        $readAt = now();
        $transcript = [];
        foreach (self::conversations($lead) as $conversation) {
            $news = $conversation->messages()->where('status', '!=', 'failed')
                ->when($lead->memoria_atualizada_em, fn ($q) => $q->where('created_at', '>=', $lead->memoria_atualizada_em))
                ->orderBy('id')->limit(40)->get();
            foreach ($news as $message) {
                $transcript[] = [$message->created_at, '[' . self::who($conversation) . '] ' . ($message->sender === 'lead' ? 'contato' : 'empresa') . ': ' . Str::limit(Str::squish($message->textForAi()), 400)];
            }
        }
        if ($transcript === [] || !collect($transcript)->contains(fn (array $line) => str_contains($line[1], 'contato: '))) {
            return false;
        }

        usort($transcript, fn (array $a, array $b) => $a[0] <=> $b[0]);

        $memory = app(UsageMeter::class)->within(
            ['empresa_id' => $lead->empresa_id, 'lead_id' => $lead->id, 'origem' => 'conversa'],
            fn () => app(AIService::class)->resumirLead($lead->memoria ?? [], implode("\n", array_column(array_slice($transcript, -60), 1))),
        );
        if ($memory === null) {
            return false;
        }

        $lead->forceFill(['memoria' => self::clean($memory) ?: null, 'memoria_atualizada_em' => $readAt])->save();

        return true;
    }

    /**
     * Only what the memory is for, short, and without numbers that identify someone (phones, documents).
     *
     * @return array<string, mixed>
     */
    public static function clean(array $memory): array
    {
        // Eight digits or more is a phone or a document; dates and times ("05/01 14h") stay.
        $strip = fn (string $value) => (string) preg_replace_callback('/\+?\d[\d\s().\/-]{6,}\d/', function (array $found) {
            $rest = preg_replace('#\b(?:\d{4}-\d{2}-\d{2}|\d{1,2}/\d{1,2}(?:/\d{2,4})?)\b#', ' ', $found[0]);

            return preg_match_all('/\d/', $rest) >= 8 ? '' : $found[0];
        }, $value);
        $text = fn (mixed $value, int $max) => is_string($value) ? trim(mb_substr($strip(Str::squish($value)), 0, $max)) : '';
        $list = fn (mixed $items) => array_slice(array_values(array_filter(array_map(fn ($item) => $text($item, 160), (array) $items))), 0, self::LISTED);

        $people = [];
        foreach ((array) ($memory['pessoas'] ?? []) as $person) {
            $papel = $person['papel'] ?? null;
            if (is_array($person) && in_array($papel, ['dono', 'socio', 'funcionario', 'outro'], true)) {
                $people[] = array_filter(['papel' => $papel, 'nome' => $text($person['nome'] ?? '', 80) ?: null]);
            }
        }

        return array_filter([
            'resumo'               => $text($memory['resumo'] ?? '', 600),
            'pessoas'              => array_slice($people, 0, 4),
            'interesses'           => $list($memory['interesses'] ?? []),
            'objecoes'             => $list($memory['objecoes'] ?? []),
            'combinados'           => $list($memory['combinados'] ?? []),
            'ja_respondeu'         => $list($memory['ja_respondeu'] ?? []),
            'preferencias'         => $text($memory['preferencias'] ?? '', 300),
            'proximo_passo'        => $text($memory['proximo_passo'] ?? '', 200),
        ], fn ($value) => $value !== '' && $value !== []);
    }
}
