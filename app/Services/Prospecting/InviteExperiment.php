<?php

namespace App\Services\Prospecting;

use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\HandoffCase;
use App\Models\Lead;
use App\Models\Meeting;

/**
 * A/B test of one thing: the invitation after a confirmed difficulty. Each conversation gets one
 * variant, the least exposed first, and it is written by the code so both arms say exactly the same.
 * Who asked for a demo on their own is never exposed. Numbers only: no winner is declared here.
 */
class InviteExperiment
{
    public const VARIANTS = [
        'exemplo'      => 'Quer ver um exemplo por aqui?',
        'demonstracao' => 'Quer uma demonstração com o vendedor?',
    ];

    /** The reply's text, with the conversation's invitation when this is the moment for it. */
    public function apply(Conversation $conversation, array $reply, string $message): string
    {
        $talk = app(PlaybookConversation::class);
        $state = $talk->state($conversation);
        if ($message === '' || ($reply['etapa'] ?? null) !== 'convite' || empty($state['dor_confirmada'])
            || isset($state['demo']) || isset($state['pediu_demo']) || isset($state['convite'])
            || str_starts_with((string) $conversation->empresa?->locale, 'es')) {
            return $message;
        }

        $variant = $this->next($conversation);
        $talk->remember($conversation, ['convite' => ['variante' => $variant, 'em' => now()->toDateTimeString()]]);

        $phrase = self::VARIANTS[$variant];
        $kept = array_values(array_filter(
            preg_split('/(?<=[.!?])\s+/u', trim($message), -1, PREG_SPLIT_NO_EMPTY),
            fn (string $sentence) => !str_ends_with($sentence, '?'),
        ));
        while ($kept && mb_strlen(implode(' ', $kept) . " {$phrase}") > OutreachMessageValidator::MAX_LENGTH) {
            array_pop($kept);
        }

        return trim(implode(' ', $kept) . " {$phrase}");
    }

    /**
     * Per variant: contacts exposed, useful replies, refusals, opt-outs, demos asked and meetings
     * held, all counted after the exposure.
     *
     * @return array<string, array{expostos: int, respostas_uteis: int, recusas: int, saidas: int, demonstracoes: int, reunioes_realizadas: int}>
     */
    public function report(Empresa $empresa): array
    {
        $report = array_fill_keys(array_keys(self::VARIANTS), [
            'expostos' => 0, 'respostas_uteis' => 0, 'recusas' => 0, 'saidas' => 0, 'demonstracoes' => 0, 'reunioes_realizadas' => 0,
        ]);

        Conversation::where('empresa_id', $empresa->id)->whereNotNull('qualificacao')->chunkById(200, function ($conversations) use (&$report, $empresa) {
            foreach ($conversations as $conversation) {
                $invite = $conversation->qualificacao['convite'] ?? null;
                if (!isset($report[$invite['variante'] ?? ''])) {
                    continue;
                }
                $row = &$report[$invite['variante']];
                $since = $invite['em'];
                $lead = $conversation->lead_id ? Lead::where('empresa_id', $empresa->id)->find($conversation->lead_id) : null;
                $replied = $conversation->messages()->where('sender', 'lead')->where('created_at', '>', $since)->exists();
                $out = $conversation->status === 'blocked' || ($lead?->isOptedOut() ?? false);
                $refused = !$out && $replied && $conversation->etapa_bot === 'encerrada';
                $cases = HandoffCase::where('conversation_id', $conversation->id)->where('created_at', '>=', $since)->get();

                $row['expostos']++;
                $row['saidas'] += (int) $out;
                $row['recusas'] += (int) $refused;
                $row['respostas_uteis'] += (int) ($replied && !$out && !$refused && $conversation->etapa_bot !== 'automatica');
                $row['demonstracoes'] += (int) $cases->contains(fn (HandoffCase $c) => $c->motivo === 'demonstracao' || !empty($c->detalhes['demo_pedida']));
                // Recorded on the agenda, or by the team on the case (prospeccao:playbook --realizada).
                $row['reunioes_realizadas'] += (int) ($cases->contains(fn (HandoffCase $c) => !empty($c->detalhes['reuniao_realizada_em']))
                    || ($lead && Meeting::where('lead_id', $lead->id)->where('resultado', Meeting::RESULT_HELD)->where('starts_at', '>=', $since)->exists()));
                unset($row);
            }
        });

        return $report;
    }

    /** The variant with fewer contacts; on a tie, alternated by conversation. */
    private function next(Conversation $conversation): string
    {
        $counts = [];
        foreach (array_keys(self::VARIANTS) as $variant) {
            $counts[$variant] = Conversation::where('empresa_id', $conversation->empresa_id)
                ->where('qualificacao->convite->variante', $variant)->count();
        }
        if (count(array_unique($counts)) === 1) {
            return array_keys(self::VARIANTS)[$conversation->id % count(self::VARIANTS)];
        }

        return array_search(min($counts), $counts, true);
    }
}
