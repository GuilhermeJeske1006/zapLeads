<?php

namespace App\Services\Admin;

use App\Models\CustomFieldDefinition;
use App\Models\Empresa;
use App\Models\Integration;
use App\Models\Tool;
use App\Models\Workflow;
use App\Services\AIService;
use App\Services\Costs\UsageMeter;
use App\Services\Tools\IntegrationHub;
use App\Services\Tools\LogRedactor;
use App\Services\Workflows\WorkflowConfig;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use JsonException;
use TypeError;

class StudioDraftGenerator
{
    private const FORMS = [
        'workflow' => [
            'Crie um fluxo ZapLeads com nome, gatilho e definição JSON.',
            ['name' => 'string', 'trigger' => 'string', 'definition_json' => 'string'],
            ['name' => 'required|string|max:100', 'trigger' => ['required', 'string'], 'definition_json' => 'required|string|max:18000'],
        ],
        'integration' => [
            'Configure uma integração HTTP. Use apenas URL HTTPS, tipo de autenticação, nome do cabeçalho e caminho de saúde fornecidos ou descritos no pedido. Use string vazia quando o dado técnico estiver ausente. Jamais inclua credenciais, tokens, query strings ou fragmentos.',
            ['name' => 'string', 'base_url' => 'string', 'auth_type' => 'string', 'auth_header' => 'string', 'health_path' => 'string'],
            ['name' => 'required|string|max:80', 'base_url' => 'present|string|max:500', 'auth_type' => ['required', 'string'], 'auth_header' => 'present|string|max:80', 'health_path' => 'present|string|max:250'],
        ],
        'tool' => [
            'Configure uma ferramenta HTTP ou interna. Use nome em snake_case, descrição e schema_json como JSON Schema de objeto. Para HTTP, use apenas o caminho relativo informado, sem credenciais ou query string. Use string vazia em path ou action quando inaplicável. Não escolha uma integração ou agente.',
            ['name' => 'string', 'description' => 'string', 'handler' => 'string', 'method' => 'string', 'path' => 'string', 'action' => 'string', 'schema_json' => 'string'],
            ['name' => ['required', 'regex:/^[a-z][a-z0-9_]{1,63}$/'], 'description' => 'required|string|max:300', 'handler' => ['required', 'string'], 'method' => 'present|string|max:10', 'path' => 'present|string|max:250', 'action' => 'present|string|max:80', 'schema_json' => 'required|string|max:12000'],
        ],
        'knowledge' => [
            'Proponha o nome e a descrição de uma base de conhecimento. Use o pedido para definir o escopo da base.',
            ['name' => 'string', 'description' => 'string'],
            ['name' => 'required|string|max:100', 'description' => 'present|string|max:300'],
        ],
        'field' => [
            'Modele um campo personalizado. Use key em snake_case. Preencha options_csv com opções separadas por vírgula para enum e com texto vazio para outros tipos.',
            ['entity' => 'string', 'key' => 'string', 'label' => 'string', 'type' => 'string', 'options_csv' => 'string', 'required' => 'boolean'],
            ['entity' => ['required', 'string'], 'key' => ['required', 'regex:/^[a-z][a-z0-9_]{1,63}$/'], 'label' => 'required|string|max:100', 'type' => ['required', 'string'], 'options_csv' => 'present|string|max:1000', 'required' => 'required|boolean'],
        ],
        'sales_profile' => [
            'Escreva o perfil comercial que a IA usa para prospectar e conversar pela empresa. Use só fatos do pedido ou do registro atual; '
                . 'nunca invente números, clientes, prêmios ou garantias. provas_sociais tem uma prova por linha. Use string vazia quando faltar o dado.',
            ['nome_vendedor' => 'string', 'descricao_empresa' => 'string', 'tipo_cliente_alvo' => 'string', 'oferta_principal' => 'string',
                'problema_que_resolve' => 'string', 'diferencial' => 'string', 'provas_sociais' => 'string', 'oferta_de_entrada' => 'string',
                'segmentos_excluidos' => 'string'],
            ['nome_vendedor' => 'present|string|max:80', 'descricao_empresa' => 'present|string|max:1000', 'tipo_cliente_alvo' => 'present|string|max:500',
                'oferta_principal' => 'present|string|max:255', 'problema_que_resolve' => 'present|string|max:1000', 'diferencial' => 'present|string|max:1000',
                'provas_sociais' => 'present|string|max:3000', 'oferta_de_entrada' => 'present|string|max:255', 'segmentos_excluidos' => 'present|string|max:500'],
        ],
    ];

    /** Kinds that can only be edited (there is a single record per empresa). */
    private const EDIT_ONLY = ['sales_profile', 'company_settings'];

    public function __construct(private readonly AIService $ai, private readonly AiAutoSetupService $setup) {}

    /**
     * @param array<string, mixed>|null $current the record being edited (null = create something new).
     *                                           It must hold no secrets: it is sent to the model.
     */
    public function generate(Empresa $empresa, string $kind, string $briefing, ?array $current = null): array
    {
        $briefing = trim($briefing);
        if (mb_strlen($briefing) < 8 || mb_strlen($briefing) > 4000) {
            throw new InvalidArgumentException($current === null
                ? 'Descreva o que deseja criar em 8 a 4.000 caracteres.'
                : 'Descreva o que deseja alterar em 8 a 4.000 caracteres.');
        }
        if ($kind === 'company_settings' && $current !== null) {
            return $this->companyChanges($empresa, $briefing, $current);
        }
        if ($kind !== 'agent' && !isset(self::FORMS[$kind])) {
            throw new InvalidArgumentException('Tipo de prévia desconhecido.');
        }
        if ($current === null && in_array($kind, self::EDIT_ONLY, true)) {
            throw new InvalidArgumentException('Esta prévia só edita um registro existente.');
        }
        $briefing = LogRedactor::redact($briefing, maxLength: null);
        if ($kind === 'agent') {
            return $this->setup->generateAgentFromBriefing($empresa, $briefing, $current);
        }

        [$instructions, $types, $rules] = self::FORMS[$kind];
        $toolNames = [];
        switch ($kind) {
            case 'workflow':
                $toolNames = Tool::where('empresa_id', $empresa->id)->where('ativo', true)->orderBy('name')->limit(80)->pluck('name')->all();
                $rules['trigger'][] = Rule::in(Workflow::TRIGGERS);
                $instructions .= $this->workflowInstructions($toolNames);
                break;
            case 'integration':
                $rules['auth_type'][] = Rule::in([Integration::AUTH_NONE, Integration::AUTH_BEARER, Integration::AUTH_API_KEY]);
                $instructions .= ' auth_type: none, bearer ou api_key.';
                break;
            case 'tool':
                $rules['handler'][] = Rule::in([Tool::HANDLER_HTTP, Tool::HANDLER_INTERNAL]);
                $instructions .= ' Métodos: ' . implode(', ', IntegrationHub::ALLOWED_METHODS)
                    . '. Ações internas: ' . implode(', ', IntegrationHub::INTERNAL_ACTIONS) . '.';
                break;
            case 'field':
                $rules['entity'][] = Rule::in(CustomFieldDefinition::ENTITIES);
                $rules['type'][] = Rule::in(CustomFieldDefinition::TYPES);
                $instructions .= ' Entidades: ' . implode(', ', CustomFieldDefinition::ENTITIES)
                    . '. Tipos: ' . implode(', ', CustomFieldDefinition::TYPES) . '.';
                break;
        }

        $schema = ['type' => 'object', 'properties' => array_map(fn ($type) => ['type' => $type], $types),
            'required' => array_keys($types), 'additionalProperties' => false];
        $result = app(UsageMeter::class)->within(
            ['empresa_id' => $empresa->id, 'origem' => 'setup_ia'],
            fn () => $this->ai->structured('quality', 'Você gera prévias editáveis no superadmin ZapLeads. ' . $instructions
                . ($current === null ? '' : ' ' . self::EDIT_INSTRUCTIONS),
                self::prompt($briefing, $current), $schema, 3500, 'low'),
        );
        $validator = Validator::make(array_intersect_key($result ?? [], $types), $rules);
        if ($validator->fails()) {
            throw new InvalidArgumentException('A IA não retornou uma prévia válida. Confira a configuração da IA ou detalhe o pedido e tente novamente.');
        }

        try {
            $data = $validator->validated();

            return match ($kind) {
                'workflow' => $this->workflow($data, $toolNames),
                'integration' => $this->integration($data),
                'tool' => $this->tool($data),
                default => $data,
            };
        } catch (JsonException|TypeError) {
            throw new InvalidArgumentException('A IA devolveu uma definição inválida. Detalhe o pedido e gere outra prévia.');
        }
    }

    private function companyChanges(Empresa $empresa, string $briefing, array $current): array
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'changes' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'field' => ['type' => 'string', 'enum' => array_keys($current)],
                            'value' => ['type' => ['string', 'null']],
                        ],
                        'required' => ['field', 'value'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['changes'],
            'additionalProperties' => false,
        ];
        $result = app(UsageMeter::class)->within(
            ['empresa_id' => $empresa->id, 'origem' => 'setup_ia'],
            fn () => $this->ai->structured(
                'quality',
                'Proponha alterações nos dados de uma empresa do ZapLeads. Inclua somente os campos solicitados explicitamente. Não invente fatos nem dados de contato. Use null somente para remover um valor a pedido. Escreva números como texto sem unidades, cores como #RRGGBB e slug em minúsculas com hífens. Se o pedido for ambíguo ou estiver fora dos campos disponíveis, retorne uma lista vazia.',
                self::prompt(LogRedactor::redact($briefing, maxLength: null), LogRedactor::redact($current, maxLength: null)),
                $schema,
                3500,
                'low',
            ),
        );
        $validator = Validator::make($result ?? [], [
            'changes' => ['present', 'array', 'max:'.count($current)],
            'changes.*' => ['required', 'array:field,value'],
            'changes.*.field' => ['required', 'string', 'distinct', Rule::in(array_keys($current))],
            'changes.*.value' => ['present', 'nullable', 'string'],
        ]);
        if ($validator->fails()) {
            throw new InvalidArgumentException('A IA não retornou uma prévia válida. Detalhe o pedido e tente novamente.');
        }

        $changes = [];
        foreach ($validator->validated()['changes'] as $change) {
            $value = trim($change['value'] ?? '');
            $changes[$change['field']] = $value === '' ? null : $value;
        }

        return $changes;
    }

    public const EDIT_INSTRUCTIONS = 'Você está alterando um registro existente: devolva o registro completo, aplique somente as mudanças do pedido e repita sem mudança todos os outros valores do REGISTRO ATUAL.';

    /** @param array<string, mixed>|null $current */
    public static function prompt(string $briefing, ?array $current): string
    {
        if ($current === null) {
            return $briefing;
        }
        $json = json_encode($current, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false || mb_strlen($json) > 24000) {
            throw new InvalidArgumentException('O registro atual é grande demais para a IA revisar. Edite-o manualmente.');
        }

        return "REGISTRO ATUAL (JSON):\n{$json}\n\nPEDIDO DE ALTERAÇÃO:\n{$briefing}";
    }

    private function workflowInstructions(array $toolNames): string
    {
        return ' O gatilho deve ser um de ' . implode(', ', Workflow::TRIGGERS)
            . '. definition_json contém entry_step (id inicial) e steps (objeto indexado por IDs em snake_case, no máximo 30 passos). '
            . 'Use passos com type. condition: field (use message para texto recebido), op, value, then, else. Operadores: '
            . implode(', ', WorkflowConfig::OPERATORS)
            . '. action: action, params, next. Ações: ' . implode(', ', WorkflowConfig::ACTIONS)
            . '. Parâmetros: set_state recebe objeto chave/valor; set_lead_status recebe status; log_note recebe note; '
            . 'notify_team recebe message; set_custom_field recebe entity_type, key e value ou from_state'
            . '. wait: minutes, next. approval: prompt, next. handoff: motivo, mensagem. end: sem opções. '
            . 'tool: tool, input_map (parâmetro para caminho no estado), save_to, next, on_error. Ferramentas disponíveis: '
            . (implode(', ', $toolNames) ?: 'nenhuma')
            . '. Vincule apenas ferramentas listadas. Não inclua agent_id, static_input, segredos ou destinos inexistentes. Termine em end ou handoff.';
    }

    private function workflow(array $data, array $toolNames): array
    {
        $definition = json_decode($data['definition_json'], true, 20, JSON_THROW_ON_ERROR);
        if (!is_array($definition) || !is_array($definition['steps'] ?? null) || count($definition['steps']) > 30) {
            throw new InvalidArgumentException('A IA precisa propor um fluxo com até 30 passos válidos.');
        }

        foreach ($definition['steps'] as $step) {
            if (!is_array($step) || isset($step['agent_id']) || isset($step['static_input'])
                || ($step['type'] ?? null) === 'ai_decision'
                || (($step['type'] ?? null) === 'tool' && !in_array($step['tool'] ?? null, $toolNames, true))) {
                throw new InvalidArgumentException('A prévia usa uma ferramenta ou configuração indisponível. Ajuste o pedido.');
            }
        }
        $data['definition_json'] = json_encode(WorkflowConfig::normalize($definition), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return $data;
    }

    private function integration(array $data): array
    {
        $url = parse_url($data['base_url']);
        if (!is_array($url) || ($url['scheme'] ?? '') !== 'https' || empty($url['host'])
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($url))) {
            $data['base_url'] = '';
        }
        $data['health_path'] = $this->relativePath($data['health_path']);
        $data['auth_header'] = $data['auth_type'] === Integration::AUTH_API_KEY
            && preg_match('/^[A-Za-z0-9-]+$/', $data['auth_header']) ? $data['auth_header'] : '';

        return $data;
    }

    private function tool(array $data): array
    {
        $schema = json_decode($data['schema_json'], true, 16, JSON_THROW_ON_ERROR);
        if (($schema['type'] ?? null) !== 'object') {
            throw new InvalidArgumentException('A ferramenta precisa de um esquema JSON do tipo objeto.');
        }
        $data['path'] = $this->relativePath($data['path']);
        $data['method'] = strtoupper($data['method']);
        if ($data['handler'] === Tool::HANDLER_HTTP && !in_array($data['method'], IntegrationHub::ALLOWED_METHODS, true)) {
            throw new InvalidArgumentException('A prévia precisa de um método HTTP válido.');
        }
        if ($data['handler'] === Tool::HANDLER_INTERNAL && !in_array($data['action'], IntegrationHub::INTERNAL_ACTIONS, true)) {
            throw new InvalidArgumentException('A prévia precisa de uma ação interna conhecida.');
        }
        $data['schema_json'] = json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return $data;
    }

    private function relativePath(string $path): string
    {
        return str_starts_with($path, '/') && !str_starts_with($path, '//') && !strpbrk($path, '?#') ? $path : '';
    }
}
