<?php

namespace App\Services\WhatsApp;

use App\Models\Agent;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\WhatsAppChannel;
use App\Support\Phone;

class ChannelDirectory
{
    public function message(Conversation $conversation, array $destination): string
    {
        return __('messages.whatsapp_agent_redirect', [
            'canal' => $destination['nome'],
            'link' => $destination['link'],
        ], $conversation->empresa->locale ?: 'pt_BR');
    }

    /**
     * The empresa's official number (front desk, after-sales, people), where exceptions go. A wa.me
     * link opens another chat: the context travels through the CRM (HandoffCase), not WhatsApp.
     *
     * @return array{id: int, nome: string, numero: string, link: string}|null
     */
    public function official(Empresa $empresa, ?int $exceptChannelId = null): ?array
    {
        $channel = WhatsAppChannel::where('empresa_id', $empresa->id)
            ->where('funcao', WhatsAppChannel::FUNCAO_OFICIAL)
            ->when($exceptChannelId, fn ($query) => $query->whereKeyNot($exceptChannelId))
            ->sendable()->orderByDesc('is_default')->orderBy('id')->get()
            ->first(fn (WhatsAppChannel $channel) => $channel->numero && !$channel->isUnlinked());
        $link = $channel ? Phone::waMeLink($channel->numero, $empresa->country ?: 'BR') : null;

        return $link ? ['id' => $channel->id, 'nome' => $channel->nome, 'numero' => $channel->numero, 'link' => $link] : null;
    }

    /** @return array<int, array{nome: string, agente: string, objetivo: string, link: string}> */
    public function destinations(Conversation $conversation): array
    {
        $sourceAgentId = $conversation->whatsappChannel?->agent_id;
        if (!$sourceAgentId) {
            return [];
        }

        $country = $conversation->empresa->country ?: 'BR';
        $sourceLink = Phone::waMeLink($conversation->whatsappChannel->numero, $country);
        $destinations = [];
        $channels = WhatsAppChannel::where('empresa_id', $conversation->empresa_id)
            ->whereKeyNot($conversation->whatsapp_channel_id)
            ->where(fn ($query) => $query
                ->where('funcao', WhatsAppChannel::FUNCAO_OFICIAL)
                ->orWhere(fn ($agentRouted) => $agentRouted->where('agent_id', '!=', $sourceAgentId)
                    ->whereHas('agent', fn ($agent) => $agent->where('empresa_id', $conversation->empresa_id)
                        ->where('ativo', true)->where('tipo', Agent::TIPO_ATENDIMENTO))))
            ->with('agent')
            ->sendable()->orderBy('id')->get();

        foreach ($channels as $channel) {
            $agent = $channel->agent && (int) $channel->agent->empresa_id === (int) $conversation->empresa_id
                && $channel->agent->ativo && $channel->agent->tipo === Agent::TIPO_ATENDIMENTO ? $channel->agent : null;
            $config = $agent?->publishedVersion()?->config;
            $link = Phone::waMeLink($channel->numero, $country);
            if ((!$config && !$channel->isOfficial()) || !$link || $link === $sourceLink || $channel->isUnlinked()) {
                continue;
            }

            $destinations[$channel->id] = [
                'nome' => $channel->nome,
                'agente' => $agent?->nome ?? $channel->nome,
                'objetivo' => (string) ($config['objetivo'] ?? __('autonomy.official_objective', [], $conversation->empresa->locale ?: 'pt_BR')),
                'link' => $link,
            ];
        }

        return $destinations;
    }
}
