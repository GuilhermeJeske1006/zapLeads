<?php

namespace App\Services\Admin;

use App\Models\Agent;
use App\Models\Brand;
use App\Models\Domain;
use App\Models\Empresa;
use App\Models\KnowledgeBase;
use App\Models\SalesMaterial;
use App\Models\SolutionTemplate;
use App\Models\User;
use App\Models\Workflow;
use App\Services\Agency\ProjectDeployment;
use App\Services\AIService;
use App\Services\Agents\AgentService;
use App\Services\Anthropic\AnthropicKeyResolver;
use App\Services\Costs\UsageMeter;
use App\Services\Knowledge\KnowledgeService;
use App\Services\Operations\AuditLogger;
use App\Services\Prospecting\CommercialContext;
use App\Services\Templates\CustomFieldService;
use App\Services\Templates\TemplateCatalog;
use App\Services\Templates\TenantProvisioner;
use App\Services\Tools\IntegrationHub;
use App\Services\Tools\ToolPresets;
use App\Services\Transcription\AudioTranscriber;
use App\Services\WhiteLabel\DomainService;
use App\Services\WhiteLabel\ModuleRegistry;
use App\Services\Workflows\WorkflowService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * Turns a text or audio briefing into a tenant project draft or a tailored agent for an existing company.
 */
class AiAutoSetupService
{
    public const TENANT_BRIEFING_LIMIT = 50000;

    public const TENANT_REVISION_LIMIT = 8000;

    public const BRIEFING_TOOLS = ['consultar_agenda', 'agendar_reuniao', 'transferir_atendimento'];

    private const ALLOWED_AUDIO_MIMES = [
        'audio/ogg', 'application/ogg', 'audio/opus',
        'audio/mpeg', 'audio/mp3',
        'audio/mp4', 'audio/x-m4a', 'audio/aac',
        'audio/wav', 'audio/x-wav',
        'audio/webm', 'video/webm',
    ];

    private const NULLABLE_STRING = ['anyOf' => [['type' => 'string'], ['type' => 'null']]];
    private const NULLABLE_NUMBER = ['anyOf' => [['type' => 'number'], ['type' => 'null']]];

    public function __construct(
        private readonly AIService $ai,
        private readonly AudioTranscriber $transcriber,
        private readonly TenantProvisioner $provisioner,
        private readonly TemplateCatalog $catalog,
        private readonly AgentService $agents,
        private readonly KnowledgeService $knowledge,
        private readonly WorkflowService $workflows,
        private readonly CustomFieldService $customFields,
        private readonly DomainService $domains,
        private readonly AuditLogger $audit,
        private readonly IntegrationHub $toolRegistry,
    ) {}

    public function isTranscriptionConfigured(): bool
    {
        return $this->transcriber->isConfigured();
    }

    /**
     * Transcribes an uploaded audio file (or browser MediaRecorder blob) into Portuguese/Spanish text.
     */
    public function transcribeAudio(UploadedFile $file, string $language = 'pt'): string
    {
        if (!$this->transcriber->isConfigured()) {
            throw new InvalidArgumentException(
                'Transcrição de arquivo de áudio não está configurada (defina OPENAI_API_KEY ou GROQ_API_KEY no .env). Você pode usar o botão "Ditar pelo Microfone" ao vivo no navegador ou digitar o briefing.'
            );
        }

        if ($file->getSize() > 15 * 1024 * 1024) {
            throw new InvalidArgumentException('O áudio excede o limite máximo de 15 MB.');
        }

        $mime = strtolower(trim((string) ($file->getMimeType() ?: $file->getClientMimeType() ?: 'audio/webm')));
        if (!in_array($mime, self::ALLOWED_AUDIO_MIMES, true)) {
            $ext = strtolower((string) $file->getClientOriginalExtension());
            $mimeByExt = [
                'ogg' => 'audio/ogg', 'opus' => 'audio/ogg', 'mp3' => 'audio/mpeg',
                'm4a' => 'audio/mp4', 'aac' => 'audio/aac', 'wav' => 'audio/wav', 'webm' => 'audio/webm',
            ];
            if (!isset($mimeByExt[$ext])) {
                throw new InvalidArgumentException('Formato de áudio não suportado. Envie OGG, MP3, M4A, WAV ou WEBM.');
            }
            $mime = $mimeByExt[$ext];
        }

        $bytes = @file_get_contents($file->getRealPath());
        if (!is_string($bytes) || $bytes === '') {
            throw new InvalidArgumentException('Não foi possível ler o arquivo de áudio enviado.');
        }

        $estimatedSeconds = max(5, (int) round(strlen($bytes) / 16000));

        try {
            $transcript = app(UsageMeter::class)->within(
                ['origem' => 'setup_ia'],
                fn () => $this->transcriber->transcribe($bytes, $mime, $estimatedSeconds, $language),
            );
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException('Falha ao transcrever o áudio: ' . $e->getMessage());
        }

        if ($transcript === '') {
            throw new InvalidArgumentException('Não foi possível entender fala no áudio enviado. Tente falar mais perto do microfone ou digitar.');
        }

        return $transcript;
    }

    /**
     * Parses a natural-language briefing into a structured, validated tenant + agent + knowledge + workflow plan.
     *
     * @return array<string, mixed>
     */
    public function planTenantFromBriefing(string $briefing): array
    {
        $briefing = self::validateTenantBriefing($briefing);

        $this->catalog->syncDefaults();
        $validTemplates = SolutionTemplate::where('ativo', true)->pluck('slug')->push('custom')->values()->all();

        $agentProperties = [
            'nome' => ['type' => 'string'],
            'tipo' => ['type' => 'string', 'enum' => [Agent::TIPO_ATENDIMENTO]],
            'objetivo' => ['type' => 'string'],
            'tom' => ['type' => 'string'],
            'instrucoes' => ['type' => 'string'],
            'tier' => ['type' => 'string', 'enum' => ['quality', 'fast']],
            'catalogo' => ['type' => 'boolean'],
            'handoff' => ['type' => 'boolean'],
            'ferramentas' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => self::BRIEFING_TOOLS]],
        ];
        $object = static fn (array $properties): array => [
            'type' => 'object',
            'properties' => $properties,
            'required' => array_keys($properties),
            'additionalProperties' => false,
        ];

        $schema = [
            'type' => 'object',
            'properties' => [
                'resumo_executivo' => ['type' => 'string', 'description' => 'Resumo curto em 1-2 frases do que será criado.'],
                'empresa_nome' => ['type' => 'string', 'description' => 'Nome comercial da empresa.'],
                'country' => ['type' => 'string', 'enum' => ['BR', 'AR']],
                'cidade' => self::NULLABLE_STRING,
                'whatsapp' => self::NULLABLE_STRING,
                'descricao_empresa' => self::NULLABLE_STRING,
                'template_slug' => ['type' => 'string', 'enum' => $validTemplates],
                'modulos' => [
                    'type' => 'array',
                    'items' => ['type' => 'string', 'enum' => ModuleRegistry::ALL],
                ],
                'owner_name' => self::NULLABLE_STRING,
                'owner_email' => self::NULLABLE_STRING,
                'domain_hostname' => self::NULLABLE_STRING,
                'domain_tipo' => ['type' => 'string', 'enum' => [Domain::TYPE_TENANT_SUBDOMAIN, Domain::TYPE_TENANT_CUSTOM]],
                'monthly_cost_usd_limit' => self::NULLABLE_NUMBER,
                'implantation_fee_brl' => self::NULLABLE_NUMBER,
                'agent' => $object($agentProperties),
                // Keep the provider grammar compact. Validate the project graph server-side.
                'project_json' => ['type' => 'string', 'description' => 'Objeto JSON serializado com company_profile, additional_agents, workflows, suggestions e test_scenarios.'],
                'knowledge_documents' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'titulo' => ['type' => 'string'],
                            'conteudo' => ['type' => 'string'],
                        ],
                        'required' => ['titulo', 'conteudo'],
                        'additionalProperties' => false,
                    ],
                ],
                'custom_fields' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'key' => ['type' => 'string', 'description' => 'Identificador em snake_case'],
                            'label' => ['type' => 'string'],
                            'field_type' => ['type' => 'string', 'enum' => ['string', 'number', 'boolean']],
                        ],
                        'required' => ['key', 'label', 'field_type'],
                        'additionalProperties' => false,
                    ],
                ],
                'workflow_handoff_keyword' => self::NULLABLE_STRING,
            ],
            'required' => [
                'resumo_executivo', 'empresa_nome', 'country', 'cidade', 'whatsapp', 'descricao_empresa',
                'template_slug', 'modulos', 'owner_name', 'owner_email', 'domain_hostname', 'domain_tipo',
                'monthly_cost_usd_limit', 'implantation_fee_brl', 'agent', 'knowledge_documents',
                'custom_fields', 'workflow_handoff_keyword', 'project_json',
            ],
            'additionalProperties' => false,
        ];

        $system = <<<'SYS'
Você é um arquiteto de implantação de uma plataforma SaaS de WhatsApp + Agentes IA.
A partir do briefing do Superadmin, desenhe um projeto de implantação completo para revisão. Use os processos reais descritos no briefing da empresa e do agente. Adapte os nomes, decisões e instruções ao negócio.

Regras:
- Nunca invente e-mail ou WhatsApp que não foram mencionados: se não estiver no texto, retorne null.
- Sempre inclua "dashboard", "leads", "chat", "empresa" em modulos; adicione "agenda", "produtos", "prospeccao", "piloto" e "simulador" conforme o negócio descrito.
- Crie em agent o atendente principal (chave reservada "principal"). Descreva abertura, triagem, perguntas essenciais, quando delegar e quando transferir para humanos.
- Preencha project_json com UM objeto JSON serializado sem Markdown, contendo company_profile e as listas additional_agents, workflows, suggestions e test_scenarios.
- Em company_profile escreva endereco (endereço comercial informado), nome_vendedor (identidade comercial definida), tipo_cliente_alvo, oferta_principal, problema_que_resolve, diferencial, oferta_de_entrada, segmentos_excluidos e ai_persona (instruções curtas para o atendimento). Use texto vazio quando faltar o dado.
- Em company_profile.provas_sociais use uma lista de até 10 referências que constam no briefing. Identifique cada uma como portfólio, depoimento ou resultado, conforme a fonte. Preserve a referência fornecida. Não invente clientes, métricas, links ou depoimentos.
- Em company_profile.contexto_comercial inclua os textos modulos (capacidades da oferta), decisor_alvo, regiao_atendimento, condicoes_comerciais, perguntas_frequentes, limites_oferta e abordagem_preferida. Em abordagens_segmento inclua até 8 objetos com segmentos (nomes separados por vírgula), foco (como qualificar sem presumir dores) e exemplos (aplicações confirmadas da oferta).
- Em company_profile.agenda inclua só as regras informadas no briefing: agenda_dias (lista ISO, segunda=1, domingo=7), agenda_inicio e agenda_fim (HH:mm), agenda_duracao (minutos), agenda_antecedencia_horas e agenda_horizonte_dias.
- Use o perfil comercial para manter os agentes, os módulos e os fluxos coerentes com o briefing. Se forem mencionadas imagens ou logotipo, use apenas os arquivos fornecidos no assistente para cadastrá-los. Preços, números, horários, integrações e coberturas incertos entram como dados a confirmar nas sugestões.
- Em additional_agents crie até 4 agentes distintos de acordo com as responsabilidades do briefing. Campos: key, nome, tipo, objetivo, tom, instrucoes, tier, catalogo (booleano), handoff (booleano) e ferramentas (lista). Use key em snake_case, única, e tipo especialista. Use prospeccao para até um deles, apenas se o canal ativo de prospecção fizer parte do pedido.
- Em agent.ferramentas e additional_agents[].ferramentas inclua somente as ferramentas internas exigidas pelo papel no briefing: consultar_agenda, agendar_reuniao e transferir_atendimento. Use [] quando não se aplicarem.
- Dê a cada agente objetivo e instruções próprias (até 2500 caracteres por agente), com passos, dados mínimos a coletar, exemplos, limites e saídas esperadas. Não invente preços, horários, garantias ou acesso a sistemas.
- Extraia apenas fatos concretos citados no briefing (horários, convênios, serviços, políticas, endereço) para knowledge_documents. Gere até 5 documentos curtos e use [] quando faltarem fatos.
- Use tier "quality" por padrão, ou "fast" se o briefing pedir economia máxima.
- domain_hostname: apenas o hostname limpo sem https:// (ou null se não foi pedido domínio/link próprio).
- Em workflows crie de 1 a 4 fluxos complementares. Cubra as jornadas do briefing, como triagem, qualificação, escalonamento ou revisão humana. Use message.received, lead.created ou manual. Cada fluxo message.received avalia toda mensagem: filtre cedo, termine com end quando inaplicável e evite sobrepor fluxos. Inclua no fluxo os pedidos explícitos de transferência humana. Retorne workflow_handoff_keyword como null.
- Cada workflow tem nome, objetivo, trigger_type e definition (objeto JSON, não string). Use entry_step e steps (objeto de passos identificados por snake_case), com até 10 passos por fluxo. Todos os destinos devem existir, e cada caminho deve terminar em end ou handoff. Passos aceitos:
  - condition: field (message para texto de entrada), op (contains, contains_word, eq, neq, in, gt, gte, lt, lte ou exists), value, then, else.
  - ai_decision: agent_key (principal ou a key de um agente adicional), prompt de classificação, routes (objeto escolha: passo), fallback_step. A decisão classifica e escolhe o caminho. Ela não responde ao cliente.
  - action: action (log_note, notify_team ou set_state), params e next. Use params.note para log_note e params.message para notify_team.
  - approval: prompt e next. wait: minutes e next. handoff: motivo e mensagem opcional, sem destino. end: apenas type.
- Em suggestions liste até 6 usos concretos (titulo, uso e requisitos), incluindo integrações pertinentes, com benefício e pré-requisitos (conexão, permissão ou dado a confirmar). Não invente endpoints nem inclua senhas ou chaves. Se uma ação depende de uma integração, deixe-a como sugestão.
- Em test_scenarios liste até 6 objetos com mensagem fictícia (mensagem) e resultado de negócio esperado (resultado). Inclua caminhos normais, transferência e dados ausentes quando aplicáveis.
SYS;

        $result = app(UsageMeter::class)->within(
            ['origem' => 'setup_ia'],
            fn () => $this->ai->structured('quality', $system, "BRIEFING DO SUPERADMIN:\n{$briefing}", $schema, 12288, 'low'),
        );

        if ($result === null) {
            $message = app(AnthropicKeyResolver::class)->fallbackKey() === null
                ? 'Configure a chave Anthropic da plataforma (ANTHROPIC_API_KEY) para gerar a prévia da nova empresa.'
                : 'A Anthropic não retornou uma prévia completa. Seu briefing foi mantido. Tente gerar a prévia novamente.';
            throw new InvalidArgumentException($message);
        }

        if (trim((string) ($result['empresa_nome'] ?? '')) === '') {
            throw new InvalidArgumentException('Informe o nome comercial da empresa no briefing e gere a prévia novamente.');
        }

        return $this->prepareTenantPreview($result + $this->decodeProject($result['project_json'] ?? null));
    }

    public function reviseTenantPlan(array $plan, string $instructions): array
    {
        $schema = [
            'type' => 'object',
            'properties' => ['changes_json' => ['type' => 'string']],
            'required' => ['changes_json'],
            'additionalProperties' => false,
        ];
        $system = <<<'SYS'
Você revisa um projeto de implantação de WhatsApp e agentes de IA já montado pelo Superadmin.
Preencha changes_json com um objeto JSON serializado, sem Markdown, contendo só os campos afetados pelo pedido. Use os mesmos nomes e tipos da prévia. Preserve as edições manuais, os valores e as seções fora do pedido. Se o pedido não alterar a prévia, retorne {}.
Para agent, retorne somente as propriedades que mudaram. Preserve o tipo do atendente principal.
Para company_profile, retorne somente os campos alterados. Em contexto_comercial e agenda, retorne somente os campos internos alterados. Preserve referências das provas sociais e mantenha como pendente o que não foi confirmado.
Para uma lista alterada, retorne a lista inteira, mantendo intactos os itens e propriedades fora do pedido. Preserve as chaves dos agentes adicionais e ajuste as referências dos fluxos se remover um agente. Use até quatro agentes adicionais e quatro fluxos.
Em workflows, mantenha definition_json como texto JSON para fluxos existentes. Para editar a definição ou criar um fluxo, você pode usar definition como objeto JSON com entry_step e steps. Cada passo deve apontar para destinos existentes e todo caminho deve chegar a end ou handoff. Use até dez passos, com os tipos condition, ai_decision, action, approval, wait, handoff e end. Em ai_decision, use agent_key (principal ou a chave de um agente adicional), prompt, routes e fallback_step. Em action, use log_note, notify_team ou set_state com params e next. Gatilhos permitidos: message.received, lead.created e manual.
Para ferramentas dos agentes, use apenas consultar_agenda, agendar_reuniao e transferir_atendimento. Ideias de integração entram em suggestions como titulo, uso e requisitos. Não inclua segredos ou endpoints fictícios. Use mensagem e resultado nos cenários de teste. Nunca invente contatos, preços, horários ou políticas comerciais.
SYS;
        $context = json_encode(
            ['preview' => $plan, 'instructions' => $instructions],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
        $result = app(UsageMeter::class)->within(
            ['origem' => 'setup_ia'],
            fn () => $this->ai->structured('quality', $system, $context, $schema, 12288, 'low'),
        );
        if ($result === null) {
            throw new InvalidArgumentException('A IA não retornou uma revisão completa. A prévia anterior foi mantida.');
        }

        $invalid = 'A IA retornou ajustes inválidos. A prévia anterior foi mantida.';
        try {
            $changes = json_decode($result['changes_json'] ?? '', true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException($invalid, previous: $e);
        }

        if (!is_array($changes) || array_diff_key($changes, $plan) !== []) {
            throw new InvalidArgumentException($invalid);
        }
        $this->validateRevisionChanges($changes, $invalid);
        if (isset($changes['agent'])) {
            $changes['agent'] = array_replace($plan['agent'] ?? [], $changes['agent']);
        }
        if (isset($changes['company_profile'])) {
            $profile = $changes['company_profile'];
            foreach (['contexto_comercial', 'agenda'] as $nested) {
                if (isset($profile[$nested])) {
                    $profile[$nested] = array_replace($plan['company_profile'][$nested] ?? [], $profile[$nested]);
                }
            }
            $changes['company_profile'] = array_replace($plan['company_profile'] ?? [], $profile);
        }
        foreach ($changes['workflows'] ?? [] as $index => $flow) {
            if (isset($flow['definition'])) {
                $changes['workflows'][$index]['definition_json'] = json_encode($flow['definition'], JSON_THROW_ON_ERROR);
            }
        }

        $revised = $this->prepareTenantPreview(array_replace($plan, $changes));
        $revised = array_replace($plan, array_intersect_key($revised, $changes));
        if ($revised === $plan) {
            throw new InvalidArgumentException('A IA não encontrou ajustes para aplicar. Descreva a mudança desejada com mais detalhes.');
        }

        return $revised;
    }

    private function validateRevisionChanges(array $changes, string $message): void
    {
        $rules = [
            'empresa_nome' => 'string|min:2',
            'country' => 'in:BR,AR',
            'modulos' => 'array|list',
            'modulos.*' => [Rule::in(ModuleRegistry::ALL)],
            'owner_email' => 'nullable|email',
            'domain_tipo' => [Rule::in([Domain::TYPE_TENANT_SUBDOMAIN, Domain::TYPE_TENANT_CUSTOM])],
            'monthly_cost_usd_limit' => 'nullable|numeric|min:0',
            'implantation_fee_brl' => 'nullable|numeric|min:0',
            'company_profile' => 'array',
            'company_profile.contexto_comercial' => 'array',
            'company_profile.agenda' => 'array',
            'agent' => 'array:nome,tipo,objetivo,tom,instrucoes,tier,catalogo,handoff,ferramentas',
            'agent.tipo' => [Rule::in([Agent::TIPO_ATENDIMENTO])],
            'agent.tier' => 'in:quality,fast',
            'agent.catalogo' => 'boolean',
            'agent.handoff' => 'boolean',
            'agent.ferramentas' => 'array|list',
            'agent.ferramentas.*' => [Rule::in(self::BRIEFING_TOOLS)],
            'workflows.*.definition' => 'array',
            'knowledge_documents.*.titulo' => 'required|string',
            'knowledge_documents.*.conteudo' => 'required|string',
            'custom_fields.*.key' => 'required|string',
            'custom_fields.*.label' => 'required|string',
            'custom_fields.*.field_type' => 'required|in:string,number,boolean',
        ];
        foreach (['resumo_executivo', 'cidade', 'whatsapp', 'descricao_empresa', 'owner_name', 'domain_hostname', 'workflow_handoff_keyword'] as $field) {
            $rules[$field] = 'nullable|string';
        }
        foreach (['additional_agents', 'workflows', 'suggestions', 'test_scenarios', 'knowledge_documents', 'custom_fields'] as $field) {
            $rules[$field] = 'array|list';
            $rules[$field . '.*'] = 'array';
        }
        if (array_key_exists('template_slug', $changes)) {
            $rules['template_slug'] = [Rule::in(SolutionTemplate::where('ativo', true)->pluck('slug')->push('custom')->all())];
        }
        if (Validator::make($changes, $rules)->fails()
            || (isset($changes['empresa_nome']) && mb_strlen(trim($changes['empresa_nome'])) < 2)) {
            throw new InvalidArgumentException($message);
        }
    }

    private function prepareTenantPreview(array $raw): array
    {
        $plan = $this->normalizeTenantPlan($raw);
        $project = BriefingProjectPlan::from($plan + $raw);

        return $plan + [
            'additional_agents' => array_map(
                fn (array $agent) => array_replace($agent, ['ferramentas' => self::briefingToolNames($agent)]),
                $project->agents,
            ),
            'workflows' => collect($project->workflows)->map(fn (array $flow) => [
                'nome' => $flow['nome'],
                'objetivo' => $flow['objetivo'],
                'trigger_type' => $flow['trigger_type'],
                'definition_json' => json_encode($flow['definition'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ])->all(),
        ] + $project->notes;
    }

    /**
     * Atomically provisions a draft from a reviewed briefing plan.
     *
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    public function executeTenantPlan(array $plan, User $actor, ?UploadedFile $logo = null, array $materials = []): array
    {
        $empresaNome = trim((string) ($plan['empresa_nome'] ?? ''));
        if (mb_strlen($empresaNome) < 2) {
            throw new InvalidArgumentException('Nome da empresa inválido no plano gerado.');
        }
        $design = BriefingProjectPlan::from($plan);
        $profile = BriefingCompanyProfile::attributes((array) ($plan['company_profile'] ?? []));

        $ownerEmail = strtolower(trim((string) ($plan['owner_email'] ?? '')));
        if ($ownerEmail === '' || !filter_var($ownerEmail, FILTER_VALIDATE_EMAIL)) {
            $slugBase = Str::slug($empresaNome) ?: 'empresa';
            $ownerEmail = "contato.{$slugBase}." . Str::lower(Str::random(4)) . '@acesso.local';
        }

        $ownerName = trim((string) ($plan['owner_name'] ?? ''));
        if (mb_strlen($ownerName) < 2) {
            $ownerName = "Responsável {$empresaNome}";
        }

        $existingUser = User::where('email', $ownerEmail)->first();
        $plainPassword = null;
        if ($existingUser) {
            if ($existingUser->empresa()->exists()) {
                throw new InvalidArgumentException("O e-mail {$ownerEmail} já é proprietário de outra empresa. Informe outro e-mail no briefing.");
            }
            $ownerData = ['mode' => 'existing', 'user_id' => $existingUser->id];
        } else {
            $plainPassword = Str::password(12, true, true, false, false);
            $ownerData = [
                'mode' => 'new',
                'name' => $ownerName,
                'email' => $ownerEmail,
                'password' => $plainPassword,
            ];
        }

        $templateSlug = (string) ($plan['template_slug'] ?? 'atendimento');
        $templateSlug = $templateSlug === 'custom' ? null : $templateSlug;
        $modulos = array_values(array_unique(array_merge(['dashboard'], (array) ($plan['modulos'] ?? ['dashboard', 'leads', 'chat', 'agenda', 'empresa']))));

        $quota = [];
        if (isset($plan['monthly_cost_usd_limit']) && is_numeric($plan['monthly_cost_usd_limit'])) {
            $quota['monthly_cost_usd_limit'] = max(0.0, (float) $plan['monthly_cost_usd_limit']);
        }
        if (isset($plan['implantation_fee_brl']) && is_numeric($plan['implantation_fee_brl']) && (float) $plan['implantation_fee_brl'] > 0) {
            $quota['implantation_fee_cents'] = (int) round(((float) $plan['implantation_fee_brl']) * 100);
            $quota['implantation_status'] = 'pending';
        }

        $paths = [];
        $provision = function () use ($plan, $design, $actor, $ownerData, $plainPassword, $templateSlug, $empresaNome, $modulos, $quota, $profile, $logo, $materials, &$paths) {
            $prov = $this->provisioner->provisionWithOwner($ownerData, $templateSlug, [
                'empresa_nome' => $empresaNome,
                'whatsapp' => $plan['whatsapp'] ?? null,
                'country' => $plan['country'] ?? 'BR',
                'cidade' => $plan['cidade'] ?? null,
                'descricao_empresa' => $plan['descricao_empresa'] ?? null,
                'modulos' => $modulos,
                'bot_ativo' => false,
                'agent_engine_ativo' => false,
                'publish_template' => false,
                'create_template_workflow' => $design->workflows === [],
                'create_knowledge_base' => true,
                'quota' => $quota !== [] ? $quota : null,
            ]);

            /** @var Empresa $empresa */
            $empresa = $prov['empresa'];
            /** @var User $owner */
            $owner = $prov['owner'];
            /** @var ?KnowledgeBase $kb */
            $kb = $prov['knowledge_base'];
            if ($logo) {
                $profile['logo'] = $this->storeImage($logo, "empresas/{$empresa->id}", $paths);
            }
            if ($profile !== []) {
                $empresa->update($profile);
            }
            foreach ($materials as $material) {
                $empresa->salesMaterials()->create([
                    'titulo' => trim($material['title']),
                    'descricao' => trim($material['description']),
                    'path' => $this->storeImage($material['file'], "sales-materials/{$empresa->id}", $paths),
                ]);
            }

            // 1. Ingest extracted knowledge documents into Base Principal.
            $docsCount = 0;
            $docs = array_slice((array) ($plan['knowledge_documents'] ?? []), 0, 5);
            $profileDocument = $this->commercialProfileDocument($profile);
            if ($docs !== [] || $profileDocument !== '') {
                if (!$kb) {
                    $kb = $this->knowledge->createBase($empresa, 'Base Principal', 'Base gerada automaticamente pelo briefing.');
                }
                foreach ($docs as $doc) {
                    $titulo = trim((string) ($doc['titulo'] ?? ''));
                    $conteudo = trim((string) ($doc['conteudo'] ?? ''));
                    if ($titulo !== '' && $conteudo !== '') {
                        $this->knowledge->ingest($kb, mb_substr($titulo, 0, 120), mb_substr($conteudo, 0, 8000), 'auto_setup_ai');
                        $docsCount++;
                    }
                }
                if ($profileDocument !== '') {
                    $this->knowledge->ingest($kb, 'Perfil comercial do briefing', $profileDocument, 'auto_setup_ai');
                    $docsCount++;
                }
            }

            // 2. Define extracted custom fields safely.
            $customFieldsAdded = (int) ($prov['custom_fields_count'] ?? 0);
            foreach (array_slice((array) ($plan['custom_fields'] ?? []), 0, 6) as $cf) {
                $key = Str::slug((string) ($cf['key'] ?? ''), '_');
                $label = trim((string) ($cf['label'] ?? ''));
                $type = in_array((string) ($cf['field_type'] ?? 'string'), ['string', 'number', 'boolean'], true)
                    ? (string) $cf['field_type']
                    : 'string';
                if ($key !== '' && $label !== '') {
                    try {
                        $this->customFields->define($empresa, 'lead', mb_substr($key, 0, 48), mb_substr($label, 0, 80), $type);
                        $customFieldsAdded++;
                    } catch (InvalidArgumentException) {
                        // Skip duplicate keys already cloned from the template.
                    }
                }
            }

            // 3. Create the specialists before wiring the primary agent's delegates.
            $projectAgents = [];
            $delegateIds = [];
            $agentSpec = is_array($plan['agent'] ?? null) ? $plan['agent'] : null;
            $presets = ToolPresets::definitions();
            $registeredTools = [];
            foreach (array_filter([$agentSpec, ...$design->agents]) as $spec) {
                foreach (self::briefingToolNames($spec) as $name) {
                    $preset = $presets[$name];
                    $registeredTools[$name] ??= $this->toolRegistry->registerTool($empresa, [
                        'name' => $name,
                        'description' => $preset['description'],
                        'handler_type' => $preset['type'],
                        'operation' => ['action' => $preset['operation']],
                        'input_schema' => $preset['schema'],
                        'risk' => $preset['risk'],
                    ]);
                }
            }
            foreach ($design->agents as $spec) {
                $additional = $this->agents->create($empresa, $this->agentName($spec), $this->agentConfig($spec, $empresa, $kb), $spec['tipo']);
                $projectAgents[$spec['key']] = $additional;
                foreach (self::briefingToolNames($spec) as $name) {
                    $this->toolRegistry->attachToAgent($additional, $registeredTools[$name]);
                }
                if ($additional->tipo === Agent::TIPO_ESPECIALISTA) {
                    $delegateIds[] = $additional->id;
                }
            }

            /** @var ?Agent $agent */
            $agent = $prov['agent'];
            if ($agentSpec) {
                $agentConfig = $this->agentConfig($agentSpec, $empresa, $kb);
                $agentName = $this->agentName($agentSpec);
                if ($delegateIds !== []) {
                    $agentConfig['delegados_permitidos'] = $delegateIds;
                    $agentConfig['limites'] = array_replace($agentConfig['limites'], ['max_steps' => 4, 'max_delegations' => 2]);
                }
                if ($agent) {
                    $agent = $this->agents->rename($agent, $agentName);
                    $this->agents->saveDraft($agent, $agentConfig);
                } else {
                    $type = $agentSpec['tipo'] ?? Agent::TIPO_ATENDIMENTO;
                    if ($design->agents !== [] || $design->workflows !== []
                        || !in_array($type, [Agent::TIPO_ATENDIMENTO, Agent::TIPO_PROSPECCAO, Agent::TIPO_ESPECIALISTA], true)) {
                        $type = Agent::TIPO_ATENDIMENTO;
                    }
                    $agent = $this->agents->create($empresa, $agentName, $agentConfig, $type);
                }
                foreach (self::briefingToolNames($agentSpec) as $name) {
                    $this->toolRegistry->attachToAgent($agent, $registeredTools[$name]);
                }
            }
            if ($agent) {
                $projectAgents = ['principal' => $agent] + $projectAgents;
            }

            // 4. Resolve project-local agent keys before creating each workflow draft.
            $workflow = $prov['workflow'];
            $projectWorkflows = [];
            foreach ($design->workflows as $spec) {
                $definition = $spec['definition'];
                foreach ($definition['steps'] as &$step) {
                    if (isset($step['agent_key'])) {
                        $step['agent_id'] = $projectAgents[$step['agent_key']]->id;
                        unset($step['agent_key']);
                    }
                }
                unset($step);
                $draft = $this->workflows->create($empresa, $spec['nome'], $definition, $spec['trigger_type']);
                $draft->update(['descricao' => $spec['objetivo']]);
                $projectWorkflows[] = $draft;
            }
            $workflow ??= $projectWorkflows[0] ?? null;
            $kw = trim((string) ($plan['workflow_handoff_keyword'] ?? ''));
            if ($kw !== '' && !$workflow) {
                $wfDef = [
                    'entry_step' => 'checar_palavra',
                    'steps' => [
                        'checar_palavra' => [
                            'type' => 'condition',
                            'field' => 'message',
                            'op' => 'contains',
                            'value' => mb_substr($kw, 0, 60),
                            'then' => 'transferir_equipe',
                            'else' => 'fim',
                        ],
                        'transferir_equipe' => [
                            'type' => 'handoff',
                            'motivo' => "Cliente mencionou '{$kw}' — transferir para equipe.",
                        ],
                        'fim' => ['type' => 'end'],
                    ],
                ];
                $workflow = $this->workflows->create($empresa, 'Triagem Automática', $wfDef, 'message.received');
            }
            if ($projectWorkflows === [] && $workflow) {
                $projectWorkflows[] = $workflow;
            }

            // 5. Optional custom domain registration right away.
            $registeredDomain = null;
            $rawHost = trim((string) ($plan['domain_hostname'] ?? ''));
            if ($rawHost !== '') {
                try {
                    $brand = $empresa->brand;
                    if (!$brand) {
                        $brandSlug = Str::slug($empresa->nome) . '-' . Str::lower(Str::random(4));
                        $brand = $this->domains->createBrand([
                            'slug' => $brandSlug,
                            'nome' => $empresa->nome,
                            'modulos' => $modulos,
                        ]);
                        $empresa->update(['brand_id' => $brand->id]);
                    }
                    $domTipo = in_array((string) ($plan['domain_tipo'] ?? ''), [Domain::TYPE_TENANT_SUBDOMAIN, Domain::TYPE_TENANT_CUSTOM], true)
                        ? (string) $plan['domain_tipo']
                        : Domain::TYPE_TENANT_SUBDOMAIN;
                    $domain = $this->domains->register($brand, $rawHost, $domTipo, $empresa, $modulos);
                    $dns = $domain->dnsInstructions();
                    $registeredDomain = [
                        'hostname' => $domain->hostname,
                        'tipo' => $domain->tipo,
                        'txt_host' => $dns['txt']['host'],
                        'txt_value' => $dns['txt']['value'],
                        'cname_host' => $dns['cname']['host'] ?? null,
                        'cname_target' => $dns['cname']['target'] ?? null,
                    ];
                } catch (InvalidArgumentException) {
                    // Invalid or duplicate hostname doesn't block company creation; admin can register manually.
                }
            }

            $project = app(ProjectDeployment::class)->start($empresa, $actor, $templateSlug, $rawHost !== '');
            if ($design->notes['suggestions'] !== [] || $design->notes['test_scenarios'] !== []) {
                $project->update(['briefing_notes' => $design->notes]);
            }

            $this->audit->record(
                action: 'superadmin.tenant_auto_created_by_ai',
                actor: $actor,
                empresa: $empresa,
                targetType: 'empresa',
                targetId: $empresa->id,
                context: [
                    'template' => $templateSlug ?? 'custom',
                    'agent_id' => $agent?->id,
                    'workflow_id' => $workflow?->id,
                    'agent_ids' => array_values(array_map(fn (Agent $item) => $item->id, $projectAgents)),
                    'workflow_ids' => array_map(fn (Workflow $item) => $item->id, $projectWorkflows),
                    'knowledge_docs' => $docsCount,
                    'sales_materials' => count($materials),
                    'custom_fields' => $customFieldsAdded,
                    'domain' => $registeredDomain['hostname'] ?? null,
                ],
            );

            return [
                'empresa_id' => $empresa->id,
                'empresa_nome' => $empresa->nome,
                'empresa_slug' => $empresa->slug,
                'country' => $empresa->country,
                'currency' => $empresa->currency,
                'brand_nome' => $empresa->fresh()->brand?->nome ?? 'Marca padrão da plataforma',
                'template_slug' => $templateSlug ?? 'custom',
                'modulos' => $modulos,
                'owner_name' => $owner->name,
                'owner_email' => $owner->email,
                'owner_created' => (bool) $prov['owner_created'],
                'owner_password' => $plainPassword,
                'agent_nome' => $agent?->nome,
                'workflow_nome' => $workflow?->nome,
                'agent_names' => array_values(array_map(fn (Agent $item) => $item->nome, $projectAgents)),
                'workflow_names' => array_map(fn (Workflow $item) => $item->nome, $projectWorkflows),
                'knowledge_base_nome' => $kb?->nome,
                'knowledge_docs_count' => $docsCount,
                'sales_materials_count' => count($materials),
                'custom_fields_count' => $customFieldsAdded,
                'agent_engine_ativo' => (bool) $empresa->agent_engine_ativo,
                'has_quota' => $prov['quota'] !== null,
                'registered_domain' => $registeredDomain,
                'deployment_draft' => true,
                'resumo_executivo' => (string) ($plan['resumo_executivo'] ?? ''),
            ];
        };
        try {
            return DB::transaction($provision);
        } catch (Throwable $e) {
            if ($paths !== []) {
                Storage::disk(SalesMaterial::DISK)->delete($paths);
            }
            throw $e;
        }
    }

    private function storeImage(UploadedFile $file, string $directory, array &$paths): string
    {
        $path = $directory.'/'.$file->hashName();
        $paths[] = $path;
        if ($file->storeAs($directory, basename($path), SalesMaterial::DISK) === false) {
            throw new InvalidArgumentException('Falha ao salvar uma imagem do projeto. Tente novamente.');
        }

        return $path;
    }

    private function commercialProfileDocument(array $profile): string
    {
        $values = array_intersect_key($profile, array_flip([
            'tipo_cliente_alvo', 'oferta_principal', 'problema_que_resolve', 'diferencial',
            'provas_sociais', 'oferta_de_entrada', 'segmentos_excluidos', 'endereco', 'nome_vendedor', 'ai_persona',
        ])) + ($profile['contexto_comercial'] ?? []);
        if (!empty($profile['abordagens_segmento'])) {
            $values['abordagens_segmento'] = array_map(fn (array $row) => implode(' — ', $row), $profile['abordagens_segmento']);
        }

        return collect($values)->map(fn ($value, $field) => ucfirst(str_replace('_', ' ', $field)).":\n"
            .(is_array($value) ? implode("\n", $value) : $value))->implode("\n\n");
    }

    /**
     * Generates a tailored Agent configuration for an existing Empresa from a natural-language or audio briefing.
     *
     * @return array{nome: string, tipo: string, objetivo: string, tom: string, instrucoes: string, tier: string, catalogo: bool, handoff: bool, max_caracteres: int}
     */
    /** @param array<string, mixed>|null $current the agent being edited; null creates a new one */
    public function generateAgentFromBriefing(Empresa $empresa, string $briefing, ?array $current = null): array
    {
        $briefing = trim($briefing);
        if (mb_strlen($briefing) < 8) {
            throw new InvalidArgumentException('Descreva o que o agente deve fazer (mínimo 8 caracteres).');
        }
        $briefing = mb_substr($briefing, 0, 4000);

        $schema = [
            'type' => 'object',
            'properties' => [
                'nome' => ['type' => 'string'],
                'tipo' => ['type' => 'string', 'enum' => [Agent::TIPO_ATENDIMENTO, Agent::TIPO_PROSPECCAO, Agent::TIPO_ESPECIALISTA]],
                'objetivo' => ['type' => 'string'],
                'tom' => ['type' => 'string'],
                'instrucoes' => ['type' => 'string'],
                'tier' => ['type' => 'string', 'enum' => ['quality', 'fast']],
                'catalogo' => ['type' => 'boolean'],
                'handoff' => ['type' => 'boolean'],
                'max_caracteres' => ['type' => 'integer'],
            ],
            'required' => ['nome', 'tipo', 'objetivo', 'tom', 'instrucoes', 'tier', 'catalogo', 'handoff', 'max_caracteres'],
            'additionalProperties' => false,
        ];

        $availableTools = $current === null
            ? $empresa->tools()->where('ativo', true)->whereIn('name', self::BRIEFING_TOOLS)->pluck('name')->all()
            : [];
        if ($availableTools !== []) {
            $schema['properties']['ferramentas'] = ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $availableTools]];
            $schema['required'][] = 'ferramentas';
        }

        $system = "Você cria configurações prontas de Agentes IA de WhatsApp para a empresa \"{$empresa->nome}\". "
            . 'Produza instruções claras, objetivas e seguras (nunca inventar preços/prazos/garantias; transferir para humano se não souber). '
            . 'max_caracteres deve ficar entre 180 e 450.'
            . ($current === null ? '' : ' ' . StudioDraftGenerator::EDIT_INSTRUCTIONS);
        if ($availableTools !== []) {
            $system .= ' Em ferramentas, selecione apenas as ferramentas disponíveis que o agente precisa para cumprir o briefing.';
        }
        $prompt = $current === null
            ? "PEDIDO DO SUPERADMIN:\n{$briefing}"
            : StudioDraftGenerator::prompt($briefing, $current);
        $company = array_filter([
            'descricao_empresa' => $empresa->descricao_empresa,
            'contexto_comercial' => CommercialContext::data($empresa),
            ...$empresa->only(['nome_vendedor', 'tipo_cliente_alvo', 'oferta_principal', 'problema_que_resolve',
                'diferencial', 'provas_sociais', 'oferta_de_entrada', 'segmentos_excluidos', 'modulos_habilitados',
                'abordagens_segmento', 'endereco', 'ai_persona']),
        ]);
        if ($company !== []) {
            $system .= ' Use o perfil comercial como contexto de negócio. Preserve as instruções, ferramentas e limites que o pedido não alterar.';
            $prompt .= "\n\nPERFIL DA EMPRESA:\n".json_encode($company, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        }

        $result = app(UsageMeter::class)->within(
            ['empresa_id' => $empresa->id, 'origem' => 'setup_ia'],
            fn () => $this->ai->structured('quality', $system, $prompt, $schema, $current === null ? 2000 : 4000, 'low'),
        );

        if (!is_array($result) || empty(trim((string) ($result['instrucoes'] ?? '')))) {
            throw new InvalidArgumentException('Não foi possível gerar o agente com a IA. Verifique a chave da API Anthropic da empresa (ou o fallback ANTHROPIC_API_KEY) ou detalhe melhor o pedido.');
        }

        return [
            'nome' => mb_substr(trim((string) ($result['nome'] ?? 'Agente IA')), 0, 80) ?: 'Agente IA',
            'tipo' => in_array((string) ($result['tipo'] ?? ''), [Agent::TIPO_ATENDIMENTO, Agent::TIPO_PROSPECCAO, Agent::TIPO_ESPECIALISTA], true)
                ? (string) $result['tipo']
                : Agent::TIPO_ATENDIMENTO,
            'objetivo' => mb_substr(trim((string) ($result['objetivo'] ?? '')), 0, 300),
            'tom' => mb_substr(trim((string) ($result['tom'] ?? 'cordial e objetivo')), 0, 120),
            'instrucoes' => mb_substr(trim((string) ($result['instrucoes'] ?? '')), 0, 4000),
            'tier' => in_array((string) ($result['tier'] ?? ''), ['quality', 'fast'], true) ? (string) $result['tier'] : 'quality',
            'catalogo' => (bool) ($result['catalogo'] ?? false),
            'handoff' => (bool) ($result['handoff'] ?? true),
            'max_caracteres' => max(80, min(1000, (int) ($result['max_caracteres'] ?? 300))),
            'ferramentas' => array_values(array_intersect($availableTools, self::briefingToolNames($result))),
        ];
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function normalizeTenantPlan(array $raw): array
    {
        $country = (string) ($raw['country'] ?? 'BR');
        $modulos = array_values(array_intersect(
            ModuleRegistry::ALL,
            (array) ($raw['modulos'] ?? ['dashboard', 'leads', 'chat', 'agenda', 'empresa']),
        ));
        if (!in_array('dashboard', $modulos, true)) {
            array_unshift($modulos, 'dashboard');
        }

        return [
            'resumo_executivo' => mb_substr(trim((string) ($raw['resumo_executivo'] ?? '')), 0, 400),
            'empresa_nome' => mb_substr(trim((string) ($raw['empresa_nome'] ?? '')), 0, 120),
            'country' => in_array($country, ['BR', 'AR'], true) ? $country : 'BR',
            'cidade' => isset($raw['cidade']) && trim((string) $raw['cidade']) !== '' ? mb_substr(trim((string) $raw['cidade']), 0, 100) : null,
            'whatsapp' => isset($raw['whatsapp']) && trim((string) $raw['whatsapp']) !== '' ? mb_substr(trim((string) $raw['whatsapp']), 0, 20) : null,
            'descricao_empresa' => isset($raw['descricao_empresa']) && trim((string) $raw['descricao_empresa']) !== '' ? mb_substr(trim((string) $raw['descricao_empresa']), 0, 1000) : null,
            'company_profile' => BriefingCompanyProfile::normalize((array) ($raw['company_profile'] ?? [])),
            'template_slug' => (string) ($raw['template_slug'] ?? 'atendimento'),
            'modulos' => $modulos,
            'owner_name' => isset($raw['owner_name']) && trim((string) $raw['owner_name']) !== '' ? mb_substr(trim((string) $raw['owner_name']), 0, 120) : null,
            'owner_email' => isset($raw['owner_email']) && trim((string) $raw['owner_email']) !== '' ? strtolower(trim((string) $raw['owner_email'])) : null,
            'domain_hostname' => isset($raw['domain_hostname']) && trim((string) $raw['domain_hostname']) !== '' ? strtolower(trim((string) $raw['domain_hostname'])) : null,
            'domain_tipo' => in_array((string) ($raw['domain_tipo'] ?? ''), [Domain::TYPE_TENANT_SUBDOMAIN, Domain::TYPE_TENANT_CUSTOM], true)
                ? (string) $raw['domain_tipo']
                : Domain::TYPE_TENANT_SUBDOMAIN,
            'monthly_cost_usd_limit' => isset($raw['monthly_cost_usd_limit']) && is_numeric($raw['monthly_cost_usd_limit']) ? (float) $raw['monthly_cost_usd_limit'] : null,
            'implantation_fee_brl' => isset($raw['implantation_fee_brl']) && is_numeric($raw['implantation_fee_brl']) ? (float) $raw['implantation_fee_brl'] : null,
            'agent' => is_array($raw['agent'] ?? null)
                ? array_replace($raw['agent'], ['ferramentas' => self::briefingToolNames($raw['agent'])])
                : null,
            'knowledge_documents' => is_array($raw['knowledge_documents'] ?? null) ? $raw['knowledge_documents'] : [],
            'custom_fields' => is_array($raw['custom_fields'] ?? null) ? $raw['custom_fields'] : [],
            'workflow_handoff_keyword' => isset($raw['workflow_handoff_keyword']) && trim((string) $raw['workflow_handoff_keyword']) !== '' ? mb_substr(trim((string) $raw['workflow_handoff_keyword']), 0, 60) : null,
        ];
    }

    public static function validateTenantBriefing(string $briefing): string
    {
        $briefing = trim($briefing);
        if (mb_strlen($briefing) < 10) {
            throw new InvalidArgumentException('Descreva um pouco mais sobre a empresa e o agente (mínimo 10 caracteres).');
        }
        if (mb_strlen($briefing) > self::TENANT_BRIEFING_LIMIT) {
            throw new InvalidArgumentException('O briefing ultrapassa 50.000 caracteres. Resuma-o para gerar a prévia completa.');
        }

        return $briefing;
    }

    private function agentName(array $spec): string
    {
        return mb_substr(trim((string) ($spec['nome'] ?? '')), 0, 80) ?: 'Atendente IA';
    }

    private function decodeProject(?string $json): array
    {
        if ($json === null) {
            return [];
        }
        $message = 'A IA retornou um projeto incompleto. Seu briefing foi mantido. Gere a prévia novamente.';
        try {
            $project = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
            foreach (['additional_agents', 'workflows', 'suggestions', 'test_scenarios'] as $key) {
                if (!is_array($project[$key] ?? null) || !array_is_list($project[$key])) {
                    throw new InvalidArgumentException($message);
                }
            }
            if ($project['workflows'] === []) {
                throw new InvalidArgumentException($message);
            }
            foreach ($project['workflows'] as &$flow) {
                if (!is_array($flow['definition'] ?? null)) {
                    throw new InvalidArgumentException($message);
                }
                $flow['definition_json'] = json_encode($flow['definition'], JSON_THROW_ON_ERROR);
                unset($flow['definition']);
            }
            unset($flow);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException($message, previous: $exception);
        }

        return $project;
    }

    private function agentConfig(array $spec, Empresa $empresa, ?KnowledgeBase $kb): array
    {
        $tools = self::briefingToolNames($spec);

        return [
            'objetivo' => mb_substr(trim((string) ($spec['objetivo'] ?? '')), 0, 300),
            'tom' => mb_substr(trim((string) ($spec['tom'] ?? 'cordial e objetivo')), 0, 120),
            'instrucoes' => mb_substr(trim((string) ($spec['instrucoes'] ?? AgentService::TEMPLATE_ATENDIMENTO)), 0, 4000),
            'tier' => ($spec['tier'] ?? 'quality') === 'fast' ? 'fast' : 'quality',
            'idioma' => $empresa->locale ?: 'pt_BR',
            'catalogo' => (bool) ($spec['catalogo'] ?? false),
            'handoff' => (bool) ($spec['handoff'] ?? true),
            'ferramentas' => $tools,
            'limites' => $tools === [] ? [] : ['max_steps' => 2, 'max_tool_calls' => 2],
            'base_conhecimento_ids' => $kb ? [$kb->id] : [],
        ];
    }

    private static function briefingToolNames(array $spec): array
    {
        return array_values(array_intersect(
            self::BRIEFING_TOOLS,
            array_filter((array) ($spec['ferramentas'] ?? []), 'is_string'),
        ));
    }
}
