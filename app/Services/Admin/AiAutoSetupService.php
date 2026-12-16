<?php

namespace App\Services\Admin;

use App\Models\Agent;
use App\Models\Brand;
use App\Models\Domain;
use App\Models\Empresa;
use App\Models\KnowledgeBase;
use App\Models\SolutionTemplate;
use App\Models\User;
use App\Services\Agency\ProjectDeployment;
use App\Services\AIService;
use App\Services\Agents\AgentService;
use App\Services\Anthropic\AnthropicKeyResolver;
use App\Services\Costs\UsageMeter;
use App\Services\Knowledge\KnowledgeService;
use App\Services\Operations\AuditLogger;
use App\Services\Templates\CustomFieldService;
use App\Services\Templates\TemplateCatalog;
use App\Services\Templates\TenantProvisioner;
use App\Services\Transcription\AudioTranscriber;
use App\Services\WhiteLabel\DomainService;
use App\Services\WhiteLabel\ModuleRegistry;
use App\Services\Workflows\WorkflowService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Turns a free-form text or audio briefing into a complete, ready-to-operate tenant
 * (Empresa + Owner + tailored published AI Agent + Knowledge Base documents + optional Workflow,
 * Custom Fields, Quotas, and White-Label Domain) or into a tailored Agent for an existing company.
 */
class AiAutoSetupService
{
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
        $briefing = trim($briefing);
        if (mb_strlen($briefing) < 10) {
            throw new InvalidArgumentException('Descreva um pouco mais sobre a empresa e o agente (mínimo 10 caracteres).');
        }
        $briefing = mb_substr($briefing, 0, 6000);

        $this->catalog->syncDefaults();
        $validTemplates = SolutionTemplate::where('ativo', true)->pluck('slug')->push('custom')->values()->all();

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
                'agent' => [
                    'type' => 'object',
                    'properties' => [
                        'nome' => ['type' => 'string'],
                        'tipo' => ['type' => 'string', 'enum' => [Agent::TIPO_ATENDIMENTO, Agent::TIPO_PROSPECCAO, Agent::TIPO_ESPECIALISTA]],
                        'objetivo' => ['type' => 'string'],
                        'tom' => ['type' => 'string'],
                        'instrucoes' => ['type' => 'string', 'description' => 'Instruções completas e prontas para o agente atender clientes reais da empresa.'],
                        'tier' => ['type' => 'string', 'enum' => ['quality', 'fast']],
                        'catalogo' => ['type' => 'boolean'],
                        'handoff' => ['type' => 'boolean'],
                    ],
                    'required' => ['nome', 'tipo', 'objetivo', 'tom', 'instrucoes', 'tier', 'catalogo', 'handoff'],
                    'additionalProperties' => false,
                ],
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
                'custom_fields', 'workflow_handoff_keyword',
            ],
            'additionalProperties' => false,
        ];

        $system = <<<'SYS'
Você é um arquiteto de implantação de uma plataforma SaaS de WhatsApp + Agentes IA.
A partir de um briefing em texto (ou transcrição de áudio) enviado pelo Superadmin, extraia e estruture a configuração completa pronta para criar a empresa, o proprietário, o agente IA personalizado, documentos iniciais da base de conhecimento, campos customizados e domínio opcional.

Regras:
- Nunca invente e-mail ou WhatsApp que não foram mencionados: se não estiver no texto, retorne null.
- Sempre inclua "dashboard", "leads", "chat", "empresa" em modulos; adicione "agenda", "produtos", "prospeccao", "piloto" conforme o negócio descrito.
- Escreva agent.instrucoes claras, práticas e específicas para o negócio descrito (sem inventar preços ou garantias que não estejam no briefing).
- Extraia apenas fatos concretos citados no briefing (horários, convênios, serviços, políticas, endereço) para knowledge_documents. Gere até 5 documentos curtos e use [] quando faltarem fatos.
- Use tier "quality" por padrão, ou "fast" se o briefing pedir economia máxima.
- domain_hostname: apenas o hostname limpo sem https:// (ou null se não foi pedido domínio/link próprio).
- workflow_handoff_keyword: palavra-chave de transferência imediata para humano se o briefing mencionar alguma (ex: "cancelar", "urgente", "falar com médico"), senão null.
SYS;

        $result = app(UsageMeter::class)->within(
            ['origem' => 'setup_ia'],
            fn () => $this->ai->structured('quality', $system, "BRIEFING DO SUPERADMIN:\n{$briefing}", $schema, 8192, 'low'),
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

        return $this->normalizeTenantPlan($result);
    }

    /**
     * Atomically provisions a draft from a reviewed briefing plan.
     *
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    public function executeTenantPlan(array $plan, User $actor): array
    {
        $empresaNome = trim((string) ($plan['empresa_nome'] ?? ''));
        if (mb_strlen($empresaNome) < 2) {
            throw new InvalidArgumentException('Nome da empresa inválido no plano gerado.');
        }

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

        $templateSlug = ($plan['template_slug'] ?? 'atendimento') === 'custom' ? null : (string) $plan['template_slug'];
        $modulos = array_values(array_unique(array_merge(['dashboard'], (array) ($plan['modulos'] ?? ['dashboard', 'leads', 'chat', 'agenda', 'empresa']))));

        $quota = [];
        if (isset($plan['monthly_cost_usd_limit']) && is_numeric($plan['monthly_cost_usd_limit'])) {
            $quota['monthly_cost_usd_limit'] = max(0.0, (float) $plan['monthly_cost_usd_limit']);
        }
        if (isset($plan['implantation_fee_brl']) && is_numeric($plan['implantation_fee_brl']) && (float) $plan['implantation_fee_brl'] > 0) {
            $quota['implantation_fee_cents'] = (int) round(((float) $plan['implantation_fee_brl']) * 100);
            $quota['implantation_status'] = 'pending';
        }

        return DB::transaction(function () use ($plan, $actor, $ownerData, $plainPassword, $templateSlug, $empresaNome, $modulos, $quota) {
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
                'create_knowledge_base' => true,
                'quota' => $quota !== [] ? $quota : null,
            ]);

            /** @var Empresa $empresa */
            $empresa = $prov['empresa'];
            /** @var User $owner */
            $owner = $prov['owner'];
            /** @var ?KnowledgeBase $kb */
            $kb = $prov['knowledge_base'];

            // 1. Ingest extracted knowledge documents into Base Principal.
            $docsCount = 0;
            $docs = array_slice((array) ($plan['knowledge_documents'] ?? []), 0, 5);
            if ($docs !== []) {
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

            // 3. Create or update the tailored agent draft.
            $agentSpec = is_array($plan['agent'] ?? null) ? $plan['agent'] : null;
            /** @var ?Agent $agent */
            $agent = $prov['agent'];
            if ($agentSpec) {
                $agentConfig = [
                    'objetivo' => mb_substr(trim((string) ($agentSpec['objetivo'] ?? '')), 0, 300),
                    'tom' => mb_substr(trim((string) ($agentSpec['tom'] ?? 'cordial e objetivo')), 0, 120),
                    'instrucoes' => mb_substr(trim((string) ($agentSpec['instrucoes'] ?? AgentService::TEMPLATE_ATENDIMENTO)), 0, 4000),
                    'tier' => in_array((string) ($agentSpec['tier'] ?? 'quality'), ['quality', 'fast'], true) ? (string) $agentSpec['tier'] : 'quality',
                    'idioma' => $empresa->locale ?: 'pt_BR',
                    'catalogo' => (bool) ($agentSpec['catalogo'] ?? false),
                    'handoff' => (bool) ($agentSpec['handoff'] ?? true),
                    'base_conhecimento_ids' => $kb ? [$kb->id] : [],
                ];

                $agentName = mb_substr(trim((string) ($agentSpec['nome'] ?? 'Atendente IA')), 0, 80) ?: 'Atendente IA';
                $agentTipo = in_array((string) ($agentSpec['tipo'] ?? Agent::TIPO_ATENDIMENTO), [Agent::TIPO_ATENDIMENTO, Agent::TIPO_PROSPECCAO, Agent::TIPO_ESPECIALISTA], true)
                    ? (string) $agentSpec['tipo']
                    : Agent::TIPO_ATENDIMENTO;

                if ($agent) {
                    $agent = $this->agents->rename($agent, $agentName);
                    $this->agents->saveDraft($agent, $agentConfig);
                } else {
                    $agent = $this->agents->create($empresa, $agentName, $agentConfig, $agentTipo);
                }
            }

            // 4. Optional deterministic handoff workflow if briefing specified urgent keyword.
            $workflow = $prov['workflow'];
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

            app(ProjectDeployment::class)->start($empresa, $actor, $templateSlug, $rawHost !== '');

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
                    'knowledge_docs' => $docsCount,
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
                'knowledge_base_nome' => $kb?->nome,
                'knowledge_docs_count' => $docsCount,
                'custom_fields_count' => $customFieldsAdded,
                'agent_engine_ativo' => (bool) $empresa->agent_engine_ativo,
                'has_quota' => $prov['quota'] !== null,
                'registered_domain' => $registeredDomain,
                'deployment_draft' => true,
                'resumo_executivo' => (string) ($plan['resumo_executivo'] ?? ''),
            ];
        });
    }

    /**
     * Generates a tailored Agent configuration for an existing Empresa from a natural-language or audio briefing.
     *
     * @return array{nome: string, tipo: string, objetivo: string, tom: string, instrucoes: string, tier: string, catalogo: bool, handoff: bool, max_caracteres: int}
     */
    public function generateAgentFromBriefing(Empresa $empresa, string $briefing): array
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

        $system = "Você cria configurações prontas de Agentes IA de WhatsApp para a empresa \"{$empresa->nome}\". "
            . 'Produza instruções claras, objetivas e seguras (nunca inventar preços/prazos/garantias; transferir para humano se não souber). '
            . 'max_caracteres deve ficar entre 180 e 450.';

        $result = app(UsageMeter::class)->within(
            ['empresa_id' => $empresa->id, 'origem' => 'setup_ia'],
            fn () => $this->ai->structured('quality', $system, "PEDIDO DO SUPERADMIN:\n{$briefing}", $schema, 2000, 'low'),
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
        ];
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function normalizeTenantPlan(array $raw): array
    {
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
            'country' => in_array((string) ($raw['country'] ?? 'BR'), ['BR', 'AR'], true) ? (string) $raw['country'] : 'BR',
            'cidade' => isset($raw['cidade']) && trim((string) $raw['cidade']) !== '' ? mb_substr(trim((string) $raw['cidade']), 0, 100) : null,
            'whatsapp' => isset($raw['whatsapp']) && trim((string) $raw['whatsapp']) !== '' ? mb_substr(trim((string) $raw['whatsapp']), 0, 20) : null,
            'descricao_empresa' => isset($raw['descricao_empresa']) && trim((string) $raw['descricao_empresa']) !== '' ? mb_substr(trim((string) $raw['descricao_empresa']), 0, 1000) : null,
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
            'agent' => is_array($raw['agent'] ?? null) ? $raw['agent'] : null,
            'knowledge_documents' => is_array($raw['knowledge_documents'] ?? null) ? $raw['knowledge_documents'] : [],
            'custom_fields' => is_array($raw['custom_fields'] ?? null) ? $raw['custom_fields'] : [],
            'workflow_handoff_keyword' => isset($raw['workflow_handoff_keyword']) && trim((string) $raw['workflow_handoff_keyword']) !== '' ? mb_substr(trim((string) $raw['workflow_handoff_keyword']), 0, 60) : null,
        ];
    }
}
