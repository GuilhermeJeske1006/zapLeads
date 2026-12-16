<?php

namespace App\Services\WhatsApp;

use App\Models\Agent;
use App\Models\Conversation;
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
            ->where('agent_id', '!=', $sourceAgentId)
            ->whereHas('agent', fn ($query) => $query->where('empresa_id', $conversation->empresa_id)
                ->where('ativo', true)->where('tipo', Agent::TIPO_ATENDIMENTO))
            ->with('agent')
            ->sendable()->orderBy('id')->get();

        foreach ($channels as $channel) {
            $config = $channel->agent->publishedVersion()?->config;
            $link = Phone::waMeLink($channel->numero, $country);
            if (!$config || !$link || $link === $sourceLink || $channel->isUnlinked()) {
                continue;
            }

            $destinations[$channel->id] = [
                'nome' => $channel->nome,
                'agente' => $channel->agent->nome,
                'objetivo' => (string) ($config['objetivo'] ?? ''),
                'link' => $link,
            ];
        }

        return $destinations;
    }
}
