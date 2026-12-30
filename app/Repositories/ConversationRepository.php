<?php

namespace App\Repositories;

use App\Models\Conversation;
use App\Models\Empresa;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Collection;

class ConversationRepository
{
    public function getForEmpresa(Empresa $empresa, string $search = '', ?int $channelId = null, string $modeFilter = 'all'): Collection
    {
        return Conversation::query()
            ->where('empresa_id', $empresa->id)
            ->where('status', 'active')
            ->when($channelId !== null, fn ($q) => $q->where('whatsapp_channel_id', $channelId))
            ->when($modeFilter === 'unread', fn ($q) => $q->where('unread_count', '>', 0))
            ->when($modeFilter === 'awaiting_human', fn ($q) => $q->where('automation_mode', 'awaiting_human'))
            ->when($search, fn ($q) => $q->where(function ($q) use ($search) {
                // whereLike ignores case on Postgres too, where LIKE doesn't.
                $q->whereLike('nome_contato', "%{$search}%")
                  ->orWhereLike('telefone', "%{$search}%")
                  ->orWhereLike('telefone_e164', "%{$search}%")
                  ->orWhereLike('last_message', "%{$search}%");
            }))
            ->orderByDesc('last_message_at')
            ->with(['lead', 'whatsappChannel'])
            ->get();
    }

    public function findOrCreateByPhone(Empresa $empresa, string $phone, ?string $nome = null): Conversation
    {
        $e164 = Phone::canonical($phone, $empresa->country);

        return Conversation::firstOrCreate(
            ['empresa_id' => $empresa->id, 'channel_scope_id' => 0, ...($e164 ? ['telefone_e164' => $e164] : ['telefone' => $phone])],
            ['telefone' => $phone, 'nome_contato' => $nome, 'status' => 'active']
        );
    }

    public function markAsRead(Conversation $conversation): void
    {
        $conversation->update(['unread_count' => 0]);
    }
}
