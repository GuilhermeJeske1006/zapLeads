<?php

namespace App\Services\Admin;

use App\Models\Agent;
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
            'Crie um fluxo FA labs com nome, gatilho e definição JSON.',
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
    private const EDIT_ONLY = ['sales_profile'];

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
                $instructions .= $this->workflowInstructions($toolNames, $current !== null);
                break;
            case 'integration':
                $rules['auth_type'][] = Rule::in([Integration::AUTH_NONE, Integration::AUTH_BEARER, Integration::AUTH_API_KEY, Integration::AUTH_BASIC]);
                $instructions .= ' auth_type: none, bearer, basic ou api_key. Não inclua credenciais.';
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
            fn () => $this->ai->structured('quality', 'Você gera prévias editáveis no superadmin FA labs. ' . $instructions
                . ($current === null ? '' : ' ' . self::EDIT_INSTRUCTIONS),
                self::prompt($briefing, $current), $schema,
                // An edit repeats the whole record: a long workflow needs the room.
                $kind === 'workflow' && $current !== null ? 8000 : 3500, 'low'),
        );
        $validator = Validator::make(array_intersect_key($result ?? [], $types), $rules);
        if ($validator->fails()) {
            throw new InvalidArgumentException('A IA não retornou uma prévia válida. Confira a configuração da IA ou detalhe o pedido e tente novamente.');
        }

        try {
            $data = $validator->validated();

            return match ($kind) {
                'workflow' => $this->workflow($data, $toolNames, $current),
                'integration' => $this->integration($data),
                'tool' => $this->tool($data),
                default => $data,
            };
        } catch (JsonException|TypeError) {
            throw new InvalidArgumentException('A IA devolveu uma definição inválida. Detalhe o pedido e gere outra prévia.');
        }
    }

    /**
     * What a request about an existing company changes: its own data, and which workflows and
     * agents need a revision (each drafted later by StudioRevision).
     *
     * @param  array<string, mixed>  $current  company fields, no secrets
     * @return array{changes: array<string, ?string>, itens: list<array{tipo: string, id: int, titulo: string, pedido: string}>, fora_do_escopo: string}
     */
    public function plan(Empresa $empresa, string $briefing, array $current): array
    {
        $briefing = trim($briefing);
        if (mb_strlen($briefing) < 8 || mb_strlen($briefing) > 4000) {
            throw new InvalidArgumentException('Descreva o que deseja alterar em 8 a 4.000 caracteres.');
        }

        $records = [
            'workflows' => Workflow::where('empresa_id', $empresa->id)->orderBy('id')->limit(40)->get()
                ->map(fn (Workflow $w) => ['id' => $w->id, 'nome' => $w->nome, 'gatilho' => $w->trigger_type, 'descricao' => (string) $w->descricao]),
            'agents' => $empresa->agents()->orderBy('id')->limit(40)->get()
                ->map(fn (Agent $a) => ['id' => $a->id, 'nome' => $a->nome, 'tipo' => $a->tipo,
                    'objetivo' => mb_substr((string) ($a->versions()->latest('versao')->first()?->config['objetivo'] ?? ''), 0, 200)]),
        ];

        $object = fn (array $properties) => ['type' => 'object', 'properties' => $properties,
            'required' => array_keys($properties), 'additionalProperties' => false];
        $properties = [
            'changes' => ['type' => 'array', 'items' => $object([
                'field' => ['type' => 'string', 'enum' => array_keys($current)],
                'value' => ['type' => ['string', 'null']],
            ])],
        ];
        $prompt = self::prompt(LogRedactor::redact($briefing, maxLength: null), LogRedactor::redact($current, maxLength: null));
        foreach ($records as $key => $list) {
            if ($list->isEmpty()) {
                continue;
            }
            $properties[$key] = ['type' => 'array', 'items' => $object([
                'id' => ['type' => 'integer', 'enum' => $list->pluck('id')->all()],
                'pedido' => ['type' => 'string'],
            ])];
            $prompt .= "\n\n".($key === 'workflows' ? 'FLUXOS' : 'AGENTES').' (JSON):'."\n"
                .json_encode(LogRedactor::redact($list->all(), maxLength: null), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        $properties['fora_do_escopo'] = ['type' => 'string'];

        $result = app(UsageMeter::class)->within(
            ['empresa_id' => $empresa->id, 'origem' => 'setup_ia'],
            fn () => $this->ai->structured(
                'quality',
                'Planeje alterações numa empresa do FA labs. Em changes, proponha os dados da empresa que o pedido manda alterar: somente os campos solicitados explicitamente, sem inventar fatos nem dados de contato. Use null somente para remover um valor a pedido. Escreva números como texto sem unidades, cores como #RRGGBB e slug em minúsculas com hífens. '
                    .'Em workflows e agents, liste os fluxos e agentes existentes que o pedido manda mudar; em pedido, escreva uma instrução completa do que mudar só naquele item. Uma mudança no jeito de atender ou conversar é do agente; uma mudança em etapas, condições, esperas ou avisos é do fluxo. '
                    .'A empresa já suporta múltiplos números de WhatsApp e atendentes na seção Canais WhatsApp da aba Dados da Empresa, onde cada número pode usar o mesmo agente e os mesmos fluxos publicados e ter um WhatsApp próprio de transbordo; o campo whatsapp da empresa é apenas o contato principal. '
                    .'Nada é criado, excluído, ativado ou pausado aqui: em fora_do_escopo, diga em uma frase o que o pedido quer e não cabe nestes campos, fluxos e agentes (orientando para Canais WhatsApp quando pedirem novos números ou atendentes; texto vazio se tudo cabe). Se o pedido for ambíguo, retorne listas vazias.',
                $prompt,
                $object($properties),
                3500,
                'low',
            ),
        );
        $validator = Validator::make($result ?? [], [
            'changes' => ['present', 'array', 'max:'.count($current)],
            'changes.*' => ['required', 'array:field,value'],
            'changes.*.field' => ['required', 'string', 'distinct', Rule::in(array_keys($current))],
            'changes.*.value' => ['present', 'nullable', 'string'],
            'workflows' => ['sometimes', 'array'],
            'workflows.*.id' => ['required', 'integer', 'distinct', Rule::in($records['workflows']->pluck('id')->all())],
            'workflows.*.pedido' => ['required', 'string', 'max:4000'],
            'agents' => ['sometimes', 'array'],
            'agents.*.id' => ['required', 'integer', 'distinct', Rule::in($records['agents']->pluck('id')->all())],
            'agents.*.pedido' => ['required', 'string', 'max:4000'],
            'fora_do_escopo' => ['sometimes', 'nullable', 'string'],
        ]);
        if ($validator->fails()) {
            throw new InvalidArgumentException('A IA não retornou uma prévia válida. Detalhe o pedido e tente novamente.');
        }
        $data = $validator->validated();

        $changes = [];
        foreach ($data['changes'] as $change) {
            $value = trim($change['value'] ?? '');
            $changes[$change['field']] = $value === '' ? null : $value;
        }
        $items = [];
        foreach (['workflows' => ['workflow', 'Fluxo'], 'agents' => ['agent', 'Agente']] as $key => [$type, $label]) {
            foreach ($data[$key] ?? [] as $item) {
                $name = $records[$key]->firstWhere('id', (int) $item['id'])['nome'];
                $items[] = ['tipo' => $type, 'id' => (int) $item['id'], 'titulo' => "{$label}: {$name}", 'pedido' => $item['pedido']];
            }
        }

        return ['changes' => $changes, 'itens' => $items, 'fora_do_escopo' => trim($data['fora_do_escopo'] ?? '')];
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

    private function workflowInstructions(array $toolNames, bool $editing): string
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
            . '. Vincule apenas ferramentas listadas. Não inclua segredos ou destinos inexistentes. Termine em end ou handoff. '
            . ($editing
                ? 'Nos passos que já existem, mantenha id, type, agent_id e static_input como estão. Não crie passos ai_decision nem novos agent_id ou static_input.'
                : 'Não inclua agent_id ou static_input.');
    }

    private function workflow(array $data, array $toolNames, ?array $current): array
    {
        $definition = json_decode($data['definition_json'], true, 20, JSON_THROW_ON_ERROR);
        if (!is_array($definition) || !is_array($definition['steps'] ?? null) || count($definition['steps']) > 30) {
            throw new InvalidArgumentException('A IA precisa propor um fluxo com até 30 passos válidos.');
        }

        // Agent bindings, static inputs and AI decisions are never chosen by the model. Steps that
        // already exist in the record being edited keep theirs.
        $existing = json_decode($current['definition_json'] ?? '', true);
        foreach ($definition['steps'] as $id => &$step) {
            $before = is_array($step) ? ($existing['steps'][$id] ?? null) : null;
            if (!is_array($before) || ($before['type'] ?? null) !== ($step['type'] ?? null)
                || ($before['tool'] ?? null) !== ($step['tool'] ?? null)) {
                $before = [];
            }
            if (!is_array($step)
                || (isset($step['agent_id']) && $step['agent_id'] !== ($before['agent_id'] ?? null))
                || (isset($step['static_input']) && $step['static_input'] != ($before['static_input'] ?? null))
                || (($step['type'] ?? null) === 'ai_decision' && $before === [])
                || (($step['type'] ?? null) === 'tool' && $before === [] && !in_array($step['tool'] ?? null, $toolNames, true))) {
                throw new InvalidArgumentException('A prévia usa uma ferramenta ou configuração indisponível. Ajuste o pedido.');
            }
            $step = array_merge($step, array_intersect_key($before, ['agent_id' => true, 'static_input' => true]));
        }
        unset($step);
        if (isset($existing['layout'])) {
            $definition['layout'] ??= $existing['layout'];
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
