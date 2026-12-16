<?php

namespace App\Services\Agents;

use App\Models\Agent;
use App\Models\Conversation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Which bot answers a conversation. With several active agents of a kind, the first one to answer a
 * conversation keeps it: same instructions, same tone, same thread, however many bots are live or
 * however many are published later. Only when it can no longer answer (deactivated, no published
 * version, another tenant's) does the conversation move, once, to another bot.
 *
 * A new conversation goes to the bot already talking to the same lead (the owner continues with the
 * bot the front desk met), else to the one with the fewest recent conversations.
 */
class AgentRouter
{
    /** Conversations active in this many days count as a bot's load. */
    private const LOAD_DAYS = 7;

    public function agentFor(Conversation $conversation, string $tipo): ?Agent
    {
        $channel = $conversation->whatsappChannel;
        if ($tipo === Agent::TIPO_ATENDIMENTO && $channel?->agent_id) {
            $agent = $channel->agent;
            if (!$agent || (int) $agent->empresa_id !== (int) $conversation->empresa_id
                || $agent->tipo !== $tipo || !$agent->ativo || !$agent->publishedVersion()) {
                return null;
            }

            return $conversation->agent_id === $agent->id || $this->bind($conversation, $agent) === $agent->id
                ? $agent
                : null;
        }

        $eligible = $this->eligible((int) $conversation->empresa_id, $tipo);

        if ($conversation->agent_id !== null) {
            $current = $eligible->firstWhere('id', (int) $conversation->agent_id);
            if ($current) {
                return $current;
            }
        }

        if ($eligible->isEmpty()) {
            // Keep the binding: when the bot comes back, it continues its conversation.
            return null;
        }

        $chosen = $this->sameLeadAgent($conversation, $eligible) ?? $this->leastLoaded($conversation, $eligible);
        $winnerId = $this->bind($conversation, $chosen);

        return $winnerId === $chosen->id ? $chosen : $this->eligible((int) $conversation->empresa_id, $tipo)->firstWhere('id', $winnerId);
    }

    /** @return Collection<int, Agent> active agents of the kind with a live version, oldest first. */
    private function eligible(int $empresaId, string $tipo): Collection
    {
        return Agent::where('empresa_id', $empresaId)
            ->where('tipo', $tipo)
            ->where('ativo', true)
            ->whereNotNull('published_version_id')
            ->oldest('id')
            ->get()
            ->filter(fn (Agent $agent) => $agent->publishedVersion() !== null)
            ->values();
    }

    private function sameLeadAgent(Conversation $conversation, Collection $eligible): ?Agent
    {
        if (!$conversation->lead_id) {
            return null;
        }

        $id = Conversation::where('empresa_id', $conversation->empresa_id)
            ->where('lead_id', $conversation->lead_id)
            ->whereKeyNot($conversation->id)
            ->whereIn('agent_id', $eligible->pluck('id'))
            ->latest('last_message_at')->latest('id')
            ->value('agent_id');

        return $id ? $eligible->firstWhere('id', (int) $id) : null;
    }

    private function leastLoaded(Conversation $conversation, Collection $eligible): Agent
    {
        $load = Conversation::where('empresa_id', $conversation->empresa_id)
            ->whereIn('agent_id', $eligible->pluck('id'))
            ->where('last_message_at', '>=', now()->subDays(self::LOAD_DAYS))
            ->where('status', '!=', 'blocked')
            ->selectRaw('agent_id, count(*) as total')->groupBy('agent_id')
            ->pluck('total', 'agent_id');

        // Ties go to the oldest agent: the list is already ordered by id.
        return $eligible->sortBy(fn (Agent $agent) => (int) ($load[$agent->id] ?? 0))->first();
    }

    /** Compare-and-set: two jobs deciding at once leave one binding, and both use it. */
    private function bind(Conversation $conversation, Agent $agent): ?int
    {
        $previous = $conversation->agent_id;
        $query = Conversation::whereKey($conversation->id);
        $previous === null ? $query->whereNull('agent_id') : $query->where('agent_id', $previous);

        if ($query->update(['agent_id' => $agent->id]) === 0) {
            // Someone bound it first: use theirs.
            $winnerId = Conversation::whereKey($conversation->id)->value('agent_id');
            $conversation->forceFill(['agent_id' => $winnerId])->syncOriginalAttribute('agent_id');

            return $winnerId === null ? null : (int) $winnerId;
        }

        if ($previous !== null) {
            Log::info('Conversation moved to another bot', [
                'empresa_id' => $conversation->empresa_id, 'conversation_id' => $conversation->id,
                'from_agent_id' => $previous, 'to_agent_id' => $agent->id,
            ]);
        }
        $conversation->forceFill(['agent_id' => $agent->id])->syncOriginalAttribute('agent_id');

        return $agent->id;
    }
}
