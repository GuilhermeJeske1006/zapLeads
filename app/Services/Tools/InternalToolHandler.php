<?php

namespace App\Services\Tools;

use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Support\Phone;

/** Built-in tenant-scoped internal tools (contacts, CRM, handoff). */
class InternalToolHandler
{
    /** @return array{ok: bool, data: array<string, mixed>, error: ?string} */
    public function handle(string $action, Empresa $empresa, array $input, ?Conversation $conversation = null): array
    {
        return match ($action) {
            'search_contacts' => $this->searchContacts($empresa, $input),
            'create_lead' => $this->createLead($empresa, $input),
            'handoff' => $this->handoff($conversation, $input),
            default => ['ok' => false, 'data' => [], 'error' => 'unknown_internal_action'],
        };
    }

    /** @return array{ok: bool, data: array<string, mixed>, error: ?string} */
    private function searchContacts(Empresa $empresa, array $input): array
    {
        $query = trim((string) ($input['query'] ?? ''));
        $limit = max(1, min(10, (int) ($input['limit'] ?? 5)));

        $leads = Lead::where('empresa_id', $empresa->id)
            ->when($query !== '', function ($q) use ($query) {
                $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $query) . '%';
                $q->where(fn ($sub) => $sub->where('nome', 'like', $like)->orWhere('cidade', 'like', $like));
            })
            ->latest('id')
            ->limit($limit)
            ->get(['id', 'nome', 'cidade', 'status'])
            ->map(fn (Lead $lead) => [
                'id' => $lead->id,
                'nome' => $lead->nome,
                'cidade' => $lead->cidade,
                'status' => $lead->status,
            ])
            ->all();

        return ['ok' => true, 'data' => ['contacts' => $leads, 'count' => count($leads)], 'error' => null];
    }

    /** @return array{ok: bool, data: array<string, mixed>, error: ?string} */
    private function createLead(Empresa $empresa, array $input): array
    {
        $nome = trim((string) ($input['nome'] ?? ''));
        $telefone = isset($input['telefone']) ? trim((string) $input['telefone']) : null;
        $e164 = $telefone ? Phone::canonical($telefone, $empresa->country ?: 'BR') : null;

        if ($e164 !== null) {
            $existing = Lead::where('empresa_id', $empresa->id)->where('telefone_e164', $e164)->first();
            if ($existing) {
                return ['ok' => true, 'data' => ['lead_id' => $existing->id, 'created' => false], 'error' => null];
            }
        }

        $lead = Lead::create([
            'empresa_id' => $empresa->id,
            'nome' => $nome,
            'telefone' => $telefone ?? '',
            'cidade' => isset($input['cidade']) ? trim((string) $input['cidade']) : null,
            'source' => 'manual',
            'status' => 'novo',
        ]);

        return ['ok' => true, 'data' => ['lead_id' => $lead->id, 'created' => true], 'error' => null];
    }

    /** @return array{ok: bool, data: array<string, mixed>, error: ?string} */
    private function handoff(?Conversation $conversation, array $input): array
    {
        if (!$conversation) {
            return ['ok' => false, 'data' => [], 'error' => 'conversation_required'];
        }

        $conversation->requestHuman();

        return [
            'ok' => true,
            'data' => [
                'handoff' => true,
                'conversation_id' => $conversation->id,
                'motivo' => isset($input['motivo']) ? mb_substr(trim((string) $input['motivo']), 0, 200) : null,
            ],
            'error' => null,
        ];
    }
}
