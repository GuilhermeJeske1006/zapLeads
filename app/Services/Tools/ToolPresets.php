<?php

namespace App\Services\Tools;

use App\Models\Tool;

final class ToolPresets
{
    public static function definitions(): array
    {
        return [
            'buscar_contatos' => self::preset('Buscar contatos', 'Busca contatos desta empresa por nome ou cidade.',
                ['query' => ['type' => 'string', 'maxLength' => 100]], ['query'], action: 'search_contacts'),
            'consultar_agenda' => self::preset('Consultar agenda', 'Lista os horários disponíveis na agenda da empresa.',
                ['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10]], [], action: 'check_availability'),
            'agendar_reuniao' => self::preset('Agendar reunião', 'Agenda um horário confirmado pelo contato.',
                ['inicio' => ['type' => 'string', 'maxLength' => 32]], ['inicio'],
                action: 'book_meeting', risk: Tool::RISK_WRITE_CRITICAL),
            'transferir_atendimento' => self::preset('Transferir para humano', 'Encaminha a conversa atual à equipe de atendimento.',
                ['motivo' => ['type' => 'string', 'maxLength' => 200]], [], action: 'handoff', risk: Tool::RISK_WRITE_SAFE),
            'consultar_estoque' => self::preset('Consultar estoque no ERP', 'Consulta estoque pelo SKU no ERP conectado.',
                ['sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64]], ['sku']),
            'consultar_cliente' => self::preset('Consultar cliente no CRM', 'Busca o cliente no CRM pelo identificador informado.',
                ['customer_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100]], ['customer_id']),
            'solicitar_orcamento' => self::preset('Solicitar orçamento no ERP', 'Envia um pedido de orçamento para um produto, após aprovação humana.',
                ['sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64], 'quantity' => ['type' => 'integer', 'minimum' => 1]],
                ['sku', 'quantity'], method: 'POST', risk: Tool::RISK_WRITE_CRITICAL),
        ];
    }

    private static function preset(
        string $label,
        string $description,
        array $properties,
        array $required,
        ?string $action = null,
        string $method = 'GET',
        string $risk = Tool::RISK_READ_ONLY,
    ): array {
        return [
            'label' => $label,
            'description' => $description,
            'type' => $action === null ? Tool::HANDLER_HTTP : Tool::HANDLER_INTERNAL,
            'operation' => $action ?? '',
            'method' => $method,
            'risk' => $risk,
            'schema' => ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false],
        ];
    }
}
