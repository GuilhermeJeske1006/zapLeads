<?php

namespace App\Services\Tools;

use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Services\Agenda\AvailabilityService;
use App\Services\Agenda\MeetingService;
use App\Services\Templates\CustomFieldService;
use App\Services\Workflows\WorkflowEngine;
use App\Support\Phone;
use InvalidArgumentException;

/** Built-in tenant-scoped internal tools (contacts, CRM, custom fields, agenda, handoff). */
class InternalToolHandler
{
    /** @return array{ok: bool, data: array<string, mixed>, error: ?string} */
    public function handle(string $action, Empresa $empresa, array $input, ?Conversation $conversation = null): array
    {
        return match ($action) {
            'search_contacts' => $this->searchContacts($empresa, $input),
            'create_lead' => $this->createLead($empresa, $input),
            'handoff' => $this->handoff($conversation, $input),
            'get_lead_context' => $this->getLeadContext($empresa, $conversation),
            'update_custom_field' => $this->updateCustomField($empresa, $conversation, $input),
            'check_availability' => $this->checkAvailability($empresa, $input),
            'book_meeting' => $this->bookMeeting($empresa, $conversation, $input),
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

        app(WorkflowEngine::class)->dispatchForLeadCreated($empresa, $lead);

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

    /** @return array{ok: bool, data: array<string, mixed>, error: ?string} */
    private function getLeadContext(Empresa $empresa, ?Conversation $conversation): array
    {
        if (!$conversation || (int) $conversation->empresa_id !== (int) $empresa->id) {
            return ['ok' => false, 'data' => [], 'error' => 'conversation_required'];
        }

        $customFields = app(CustomFieldService::class);
        $convFields = $customFields->allFor($empresa, 'conversation', (int) $conversation->id);
        $lead = $conversation->lead;
        $leadFields = $lead ? $customFields->allFor($empresa, 'lead', (int) $lead->id) : [];

        return [
            'ok' => true,
            'data' => [
                'lead' => $lead ? [
                    'id' => $lead->id,
                    'nome' => $lead->nome,
                    'cidade' => $lead->cidade,
                    'status' => $lead->status,
                    'memoria' => $lead->memoria,
                ] : null,
                'lead_campos' => $leadFields,
                'conversa_campos' => $convFields,
            ],
            'error' => null,
        ];
    }

    /** @return array{ok: bool, data: array<string, mixed>, error: ?string} */
    private function updateCustomField(Empresa $empresa, ?Conversation $conversation, array $input): array
    {
        if (!$conversation || (int) $conversation->empresa_id !== (int) $empresa->id) {
            return ['ok' => false, 'data' => [], 'error' => 'conversation_required'];
        }

        $entityType = (string) ($input['entity_type'] ?? 'conversation');
        $key = trim((string) ($input['key'] ?? ''));
        $entityId = $entityType === 'lead' ? $conversation->lead_id : $conversation->id;

        if (!$entityId) {
            return ['ok' => false, 'data' => [], 'error' => 'entity_not_found'];
        }

        try {
            $saved = app(CustomFieldService::class)->set($empresa, $entityType, (int) $entityId, $key, $input['value'] ?? null);
        } catch (InvalidArgumentException $e) {
            return ['ok' => false, 'data' => [], 'error' => mb_substr($e->getMessage(), 0, 200)];
        }

        return [
            'ok' => true,
            'data' => [
                'entity_type' => $entityType,
                'entity_id' => (int) $entityId,
                'key' => $key,
                'value' => $saved->value,
            ],
            'error' => null,
        ];
    }

    /** @return array{ok: bool, data: array<string, mixed>, error: ?string} */
    private function checkAvailability(Empresa $empresa, array $input): array
    {
        if (!$empresa->agenda_ativa) {
            return ['ok' => true, 'data' => ['agenda_ativa' => false, 'slots' => []], 'error' => null];
        }

        $limit = max(1, min(10, (int) ($input['limit'] ?? 6)));
        $availability = app(AvailabilityService::class);
        $slots = array_slice($availability->freeSlots($empresa), 0, $limit);

        return [
            'ok' => true,
            'data' => [
                'agenda_ativa' => true,
                'duracao_minutos' => (int) ($empresa->agenda_duracao ?: 30),
                'slots' => array_map(fn ($slot) => [
                    'inicio' => $slot->format('Y-m-d H:i'),
                    'rotulo' => $availability->label($empresa, $slot),
                ], $slots),
            ],
            'error' => null,
        ];
    }

    /** @return array{ok: bool, data: array<string, mixed>, error: ?string} */
    private function bookMeeting(Empresa $empresa, ?Conversation $conversation, array $input): array
    {
        if (!$empresa->agenda_ativa) {
            return ['ok' => false, 'data' => [], 'error' => 'agenda_disabled'];
        }

        if (!$conversation || !$conversation->lead || (int) $conversation->empresa_id !== (int) $empresa->id) {
            return ['ok' => false, 'data' => [], 'error' => 'lead_required'];
        }

        $inicio = trim((string) ($input['inicio'] ?? ''));
        if ($inicio === '') {
            return ['ok' => false, 'data' => [], 'error' => 'inicio_required'];
        }

        $meeting = app(MeetingService::class)->book($conversation->lead, $inicio, $conversation);
        if (!$meeting) {
            return ['ok' => false, 'data' => ['booked' => false], 'error' => 'slot_unavailable'];
        }

        return [
            'ok' => true,
            'data' => [
                'booked' => true,
                'meeting_id' => $meeting->id,
                'quando' => app(AvailabilityService::class)->label($empresa, $meeting->starts_at),
            ],
            'error' => null,
        ];
    }
}
