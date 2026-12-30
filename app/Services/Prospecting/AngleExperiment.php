<?php

namespace App\Services\Prospecting;

use App\Models\Lead;
use App\Models\OutreachAttempt;
use App\Services\AIService;
use Carbon\CarbonInterface;
use Illuminate\Support\Lottery;

/**
 * A/B test of the first message's angle, per empresa. A reply counts for the first message when it
 * came before any follow-up (OutreachService::markReplied credits the latest attempt).
 *
 * Until every candidate angle has MIN_SENDS first messages, the one sent least is suggested, so the
 * samples stay even. After that the angle with the best reply rate is suggested, except EXPLORATION %
 * of the time, when another angle goes, so a slow starter can still catch up.
 *
 * With the lead's segment (its ramo, stored on each attempt), the segment's own results decide once
 * they have a winner; until then the empresa-wide experiment does.
 */
class AngleExperiment
{
    public const MIN_SENDS = 100;

    /** Percent of suggestions that try an angle other than the winner. */
    public const EXPLORATION = 20;

    /**
     * Sends and replies of the first message by angle (every angle, even unsent).
     *
     * @return array<string, array{envios: int, respostas: int, taxa: ?float}>
     */
    public function stats(int $empresaId, ?CarbonInterface $since = null, ?string $segment = null): array
    {
        $rows = OutreachAttempt::where('empresa_id', $empresaId)
            ->where('etapa', 0)
            ->when($segment !== null, fn ($q) => $q->where('segmento', $segment))
            ->whereIn('variante', AIService::ANGULOS)
            ->when($since, fn ($q) => $q->where('created_at', '>=', $since))
            ->selectRaw('variante, count(*) as envios, count(responded_at) as respostas')
            ->groupBy('variante')
            ->get()
            ->keyBy('variante');

        $stats = [];
        foreach (AIService::ANGULOS as $angle) {
            $envios = (int) ($rows[$angle]->envios ?? 0);
            $respostas = (int) ($rows[$angle]->respostas ?? 0);
            $stats[$angle] = ['envios' => $envios, 'respostas' => $respostas, 'taxa' => $envios > 0 ? (float) $respostas / $envios : null];
        }

        return $stats;
    }

    /** Commercial outcomes of distinct first-contact cohorts aged at least seven days. */
    public function commercialStats(int $empresaId, ?string $segment = null): array
    {
        $stats = array_fill_keys(AIService::ANGULOS, ['envios' => 0, 'respostas' => 0, 'taxa' => null]);
        OutreachAttempt::where('empresa_id', $empresaId)->where('etapa', 0)
            ->when($segment !== null, fn ($q) => $q->where('segmento', $segment))
            ->whereIn('variante', AIService::ANGULOS)->where('created_at', '<=', now()->subDays(7))
            ->whereRaw('id = (select min(first_attempt.id) from outreach_attempts first_attempt where first_attempt.lead_id = outreach_attempts.lead_id and first_attempt.empresa_id = outreach_attempts.empresa_id and first_attempt.etapa = 0)')
            ->with('lead.milestones')->eachById(function (OutreachAttempt $attempt) use (&$stats) {
                $stats[$attempt->variante]['envios']++;
                $positive = $attempt->lead?->milestones->contains(fn ($milestone) =>
                    in_array($milestone->stage, ['interesse', 'compareceu', 'proposta', 'convertidos'], true)
                    && $milestone->reached_at->gte($attempt->created_at));
                $stats[$attempt->variante]['respostas'] += (int) $positive;
            });
        foreach ($stats as &$row) {
            $row['taxa'] = $row['envios'] ? $row['respostas'] / $row['envios'] : null;
        }

        return $stats;
    }

    /**
     * The angle with the best reply rate, once each of $angles has MIN_SENDS sends. Ties go to the
     * one with more sends, then to the order of AIService::ANGULOS.
     *
     * @param  array<string, array{envios: int, respostas: int, taxa: ?float}>  $stats
     * @param  list<string>  $angles
     */
    public function winner(array $stats, array $angles = AIService::ANGULOS): ?string
    {
        if (count($angles) < 2) {
            return null;
        }

        foreach ($angles as $angle) {
            if (($stats[$angle]['envios'] ?? 0) < self::MIN_SENDS) {
                return null;
            }
        }

        if (max(array_column(array_intersect_key($stats, array_flip($angles)), 'respostas')) === 0) {
            return null;
        }

        usort($angles, fn (string $a, string $b) => [-$stats[$a]['taxa'], -$stats[$a]['envios'], array_search($a, AIService::ANGULOS)]
            <=> [-$stats[$b]['taxa'], -$stats[$b]['envios'], array_search($b, AIService::ANGULOS)]);

        return $angles[0];
    }

    /**
     * The angle to put first in the review card, among those that passed review. Without a hook,
     * "observacao" has nothing concrete to say and only goes when it's the only one.
     *
     * @param  list<string>  $angles
     */
    public function suggest(int $empresaId, array $angles, bool $hasHook, ?string $segment = null): string
    {
        if (!$hasHook && count($angles) > 1) {
            $angles = array_values(array_diff($angles, ['observacao']));
        }

        $stats = $this->stats($empresaId);
        // Reply volume stays descriptive; automatic selection uses mature commercial outcomes.
        $winner = $segment !== null ? $this->winner($this->commercialStats($empresaId, $segment), $angles) : null;
        if ($winner !== null) {
            $stats = $this->stats($empresaId, segment: $segment);
        } else {
            $winner = $this->winner($this->commercialStats($empresaId), $angles);
        }

        if ($winner === null) {
            return $this->leastSent($stats, $angles);
        }

        // Lottery "wins" are the exploration draws (tests fix them with Lottery::alwaysWin/alwaysLose).
        return Lottery::odds(self::EXPLORATION, 100)
            ->winner(fn () => $this->leastSent($stats, array_values(array_diff($angles, [$winner]))))
            ->loser(fn () => $winner)
            ->choose();
    }

    /**
     * Mature commercial conversion summary by angle, for profile-based auto-selection.
     * Null until at least one angle has meaningful outcomes, so early prompts aren't skewed by noise.
     *
     * @return array{vencedor: ?string, angulos: array<string, array{envios: int, conversoes: int, taxa_pct: float}>}|null
     */
    public function performanceHint(int $empresaId): ?array
    {
        $commercial = $this->commercialStats($empresaId);
        $hasSignal = false;
        $angulos = [];

        foreach ($commercial as $angle => $row) {
            if ($row['envios'] >= 5 && $row['respostas'] > 0) {
                $hasSignal = true;
            }
            if ($row['envios'] > 0) {
                $angulos[$angle] = [
                    'envios'     => $row['envios'],
                    'conversoes' => $row['respostas'],
                    'taxa_pct'   => round(((float) $row['taxa']) * 100, 1),
                ];
            }
        }

        if (!$hasSignal) {
            return null;
        }

        return [
            'vencedor' => $this->winner($commercial),
            'angulos'  => $angulos,
        ];
    }

    /** @param list<string> $angles */
    private function leastSent(array $stats, array $angles): string
    {
        usort($angles, fn (string $a, string $b) => [$stats[$a]['envios'] ?? 0, array_search($a, AIService::ANGULOS)]
            <=> [$stats[$b]['envios'] ?? 0, array_search($b, AIService::ANGULOS)]);

        return $angles[0];
    }

    /** The lead's ramo as the experiment's segment, or null when the data doesn't say. */
    public static function segmentOf(?Lead $lead): ?string
    {
        $ramo = $lead ? (ApproachProfile::for($lead)['ramo'] ?? null) : null;

        return is_string($ramo) && $ramo !== '' ? mb_substr($ramo, 0, 60) : null;
    }
}
