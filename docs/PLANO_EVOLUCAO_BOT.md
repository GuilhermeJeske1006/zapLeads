# Plano de evolução incremental do bot de prospecção

## 1. Instruções para Codex / Claude Code

Atue como arquiteto de software sênior e engenheiro responsável pela evolução deste repositório. Transforme o bot de prospecção existente em uma plataforma modular de agentes de IA personalizados, multi-tenant e white label, mantendo integralmente os comportamentos existentes.

Não crie outro projeto. Não escolha um nome comercial. Não presuma a linguagem, framework, banco ou infraestrutura: descubra a stack real e preserve-a. Laravel, Vue, Redis e PostgreSQL são possibilidades, não requisitos de migração.

### Regras inegociáveis

- Preserve APIs, webhooks, campanhas, contatos, mensagens, prompts, agendamentos, conexões, configurações e interfaces existentes, quando presentes.
- Não apague dados, tabelas, migrations, arquivos ou funcionalidades em uso. Não execute reset de banco, force push ou deploy em produção.
- Não sobrescreva alterações locais do usuário. Não exponha segredos nem copie dados reais para fixtures.
- Prefira mudanças aditivas, adaptadores e refatorações pequenas. Evite dependências novas sem justificativa.
- Não introduza regras específicas de clientes no núcleo nem crie forks por cliente.
- Não altere comportamento de prospecção por padrão. Preserve contratos existentes, respeitando consentimento, opt-out e políticas dos canais.
- Não declare testes aprovados sem executá-los. Registre falhas preexistentes separadamente.
- Interrompa e solicite aprovação antes de mudanças destrutivas, migrações irreversíveis, alterações de autenticação incompatíveis ou ações externas reais.

## 2. Modo de execução

Comece pela Fase 0. Depois implemente fases pequenas em ordem de dependência, com testes e relatório ao final de cada uma. Prossiga automaticamente apenas quando os critérios da fase anterior forem atendidos e as alterações forem reversíveis. Se houver bloqueio, documente-o e não invente resultados. Não tente implementar todo o roadmap em uma única alteração.

Mantenha `docs/evolution/` com `AUDIT.md`, `ARCHITECTURE.md`, `BACKLOG.md`, `DECISIONS.md`, `MIGRATION.md` e `PROGRESS.md`. Atualize os documentos conforme descobrir fatos. Respeite AGENTS.md e instruções locais do repositório.

## 3. Fase 0 — Auditoria e baseline

1. Inspecione git status, estrutura, manifests, configuração de ambientes, rotas, modelos, migrations, serviços, workers, webhooks, UI, testes e CI. Não leia valores secretos desnecessariamente.
2. Mapeie o fluxo completo da prospecção: pesquisa/importação, contatos, campanhas, seleção de bot, IA, envio, recebimento, follow-up, pausas, erros e relatórios, conforme realmente existirem.
3. Identifique acoplamentos, contratos públicos, dependências externas, regras de negócio e riscos de concorrência.
4. Execute os testes e verificações existentes em ambiente isolado; bloqueie envios externos. Crie testes de caracterização para os fluxos críticos sem cobertura.
5. Produza uma matriz: funcionalidade atual | arquivo/símbolo | comportamento | cobertura | destino proposto | risco | estratégia de compatibilidade.
6. Identifique se já existem tenancy, agentes configuráveis, abstrações de provedores, permissões e ferramentas. Reutilize-os em vez de duplicá-los.
7. Registre baseline de testes, comandos reproduzíveis, lacunas e estimativa de esforço por fase. Apresente a arquitetura adaptada à stack real.

**Gate:** baseline documentado, fluxos críticos identificados e plano de compatibilidade definido. Se não for possível executar testes, não avance em refatorações de alto risco.

## 4. Arquitetura-alvo

Monólito modular inicialmente, com um código-base e deploy compartilhado. Separe responsabilidades por contratos, não necessariamente por novas pastas se a organização existente já for adequada.

```mermaid
flowchart TD
  D[Domínio personalizado] --> R[Domain Resolver]
  R --> A[Autenticação e Tenant Context]
  C[WhatsApp / Webchat / API / Scheduler] --> G[Channel Gateway]
  G --> T[Resolver tenant pelo canal autenticado]
  A --> E[Agent Engine]
  T --> E
  E --> W[Workflow Engine]
  E --> M[AI Gateway e memória]
  E --> K[Knowledge / RAG]
  E --> P[Policy e Tool Executor]
  P --> I[Integration Hub]
  I --> X[ERP / CRM / Agenda / APIs]
  E --> O[Outbox e resposta]
  E --> L[Auditoria e consumo]
  O --> G
```

Módulos lógicos: Platform, Tenancy, Identity, Branding, Domains, Products/Modules, Agents, AI, Channels, Conversations, Contacts, Prospecting, Campaigns, Scheduling, Integrations, Tools, Workflows, Knowledge, Audit, Usage e Billing. Preserve módulos equivalentes existentes. Prospecting permanece um módulo de negócio de primeira classe, não uma funcionalidade descartável.

## 5. Fase 1 — Compatibilidade e isolamento multi-tenant

### Modelo de domínio

- Brand: identidade visual e eventual parceiro white label.
- Product: conjunto de funcionalidades habilitáveis.
- Tenant: empresa e fronteira de segurança dos dados.
- Agent: configuração e identidade de um funcionário digital.
- Domain: hostname verificado vinculado a marca/produto e, opcionalmente, tenant específico.
- Channel: conexão autenticada pertencente a um tenant.
- User/Membership: usuário e vínculos autorizados com empresas.

Reaproveite entidades existentes e adapte nomes ao projeto. Permita uma marca possuir vários produtos e empresas; um tenant pode ter múltiplos agentes, canais e integrações. Não imponha uma relação produto-tenant exclusiva se o sistema precisar de vários produtos por empresa.

### Migração segura

Use estratégia expand–backfill–validate–contract. Crie estruturas aditivas e índices; faça backfill idempotente em lotes com checkpoint. Mapeie os proprietários atuais para tenants corretos. Nunca reúna dados de clientes diferentes em um tenant padrão por conveniência. Registros ambíguos devem ficar bloqueados para revisão. Valide contagens, integridade e vínculos antes de exigir NOT NULL ou ativar restrições. Preserve campos legados enquanto houver consumidores. Não execute contract destrutivo sem aprovação.

Implemente TenantContext explícito em HTTP, jobs, cron, webhooks, WebSockets e CLI. Autorize por membership e RBAC; não confie em tenant_id enviado pelo cliente. Use escopos, policies, constraints compostas quando aplicáveis, cache keys e storage segregados. Avalie RLS somente se compatível com o banco atual. Jobs devem carregar tenant_id e revalidar vínculos; limpe contexto entre execuções. Superadmin com acesso excepcional explícito e auditado.

**Aceite:** dois tenants de teste não conseguem acessar dados um do outro por API, IDs manipulados, buscas, exportações, filas, cache ou eventos realtime. O fluxo legado continua funcionando e dados existentes permanecem íntegros.

## 6. Fase 2 — White label e domínios personalizados

Implemente uma configuração central de marca: nome, logo, favicon, cores, tema, textos de login, suporte, termos e módulos. Não permita HTML/JS arbitrário. Valide uploads e escape textos. O frontend carrega configuração pública mínima por hostname e usa tokens de tema; permissões e módulos também são verificados no backend.

Tipos de domínio: administrativo reservado, subdomínio de produto, subdomínio de cliente, domínio externo do cliente e domínio de parceiro. Exemplos fictícios: `admin.plataforma.example`, `imob.plataforma.example`, `app.cliente.example`.

### Fluxo de domínio

1. Admin autorizado cadastra hostname normalizado (único, sem esquema, porta ou caminho).
2. Gere token aleatório de propriedade e instruções DNS (TXT e CNAME conforme infraestrutura).
3. Verifique propriedade e apontamento; estados pending, verified, provisioning, active, failed, disabled.
4. Provisione TLS via adaptador de infraestrutura (Cloudflare for SaaS, proxy com ACME ou solução compatível). Não simule certificado ativo.
5. Ative somente após validação de DNS e TLS. Monitore renovação, mudanças de DNS e desvinculação; impeça takeover de domínio abandonado.
6. Resolva hostname em middleware com allowlist de hosts e proxies confiáveis. Hosts desconhecidos devem falhar de forma segura, sem fallback para outro tenant.
7. Carregue contexto de marca/produto/tenant. Após login, valide membership e módulos. O hostname não concede acesso.

Prefira frontend e API same-origin em cada domínio. Cookies host-only, Secure, HttpOnly, SameSite adequado; CSRF, CORS e redirects com allowlist. Não compartilhe cookies entre domínios independentes. SSO entre marcas, se necessário, é fase futura com protocolo adequado. Webhooks usam endpoint central e identificam tenant por conexão autenticada, não pelo domínio informado no payload.

**Aceite:** dois domínios exibem marcas e menus diferentes no mesmo deploy; host desconhecido é rejeitado; domínio não verificado não ativa; usuário de A não acessa B. Em desenvolvimento use hosts locais e testes de adaptador, sem exigir compra de domínio.

## 7. Fase 3 — Motor genérico de agentes

Extraia gradualmente o comportamento de IA existente para AgentEngine. Crie um adaptador legado que preserve prompts, parâmetros, estados, agendamentos e comportamento do bot atual. Migre primeiro um fluxo controlado por feature flag, com fallback para o legado. Não execute os dois fluxos com efeitos externos simultaneamente.

Cada agente deve ter nome, objetivos, instruções, tom, idioma, provedor/modelo, ferramentas autorizadas, bases de conhecimento, gatilhos, regras de roteamento, limites, configuração de memória e handoff. Use versões imutáveis publicadas, rascunhos e rollback; execuções registram versão efetiva. Segredos ficam fora da configuração.

Exemplo conceitual (adaptar ao esquema real):

```json
{
  "name": "Consultor comercial",
  "trigger_types": ["message.received", "schedule.due"],
  "instructions": "Qualificar e orientar clientes conforme as regras da empresa.",
  "tools": ["search_products", "create_lead", "handoff"],
  "knowledge_base_ids": [],
  "limits": {"max_steps": 8, "max_tool_calls": 5, "timeout_seconds": 60},
  "handoff_enabled": true
}
```

Tipos de gatilho: mensagem, evento interno, webhook autenticado, agendamento e execução manual autorizada. Não crie subclasses específicas para cada cliente; use configuração e plugins registrados quando necessário.

### Fluxo de execução

1. Receber e normalizar evento; validar assinatura, deduplicar e persistir.
2. Resolver tenant, canal, contato e conversa. Selecionar agente por regras explícitas (canal, intenção, workflow ou atribuição).
3. Fixar versão publicada e criar run com correlation_id.
4. Carregar contexto limitado, memória, conhecimento e ferramentas permitidas.
5. Invocar provedor de IA através de interface existente ou adaptador.
6. Validar saída estruturada e pedidos de ferramenta. Executar somente ações autorizadas; devolver resultado ao modelo dentro dos limites.
7. Persistir resposta, atualizar estado e publicar via outbox ou mecanismo confiável equivalente.
8. Registrar custos, latência, erros, versão e resultado; agendar continuidade se necessário.

Controle concorrência por conversa, deduplicação por ID de evento, idempotência de ações, retries com backoff e jitter, timeout, dead-letter e recuperação manual. Estados sugeridos: queued, running, waiting_approval, waiting_human, succeeded, failed, cancelled. Handoff pausa automação e follow-ups conflitantes até retomada autorizada.

**Aceite:** bot de prospecção continua com os mesmos fluxos; um segundo agente de atendimento funciona por configuração sem alterar o núcleo; falhas não duplicam mensagens ou ações; troca de versão é reversível.

## 8. Fase 4 — Canais e integrações

Preserve o provedor atual de WhatsApp atrás de um contrato de mensagens (envio, mídia, status, normalização de webhook). Adicione suporte à API oficial como adaptador independente quando necessário. Não migre números automaticamente. Webchat e outros canais podem ser adicionados depois sem modificar AgentEngine.

Integration Hub: conexões por tenant, credenciais criptografadas, teste de conexão, operações tipadas e logs redigidos. Reutilize integrações existentes. Implemente inicialmente um conector HTTP configurável e ferramentas internas para contatos, CRM e handoff.

```json
{
  "name": "consultar_estoque",
  "integration_id": "configured-integration",
  "operation": {"method": "GET", "path": "/products/stock"},
  "input_schema": {"type": "object", "properties": {"sku": {"type": "string"}}, "required": ["sku"], "additionalProperties": false},
  "risk": "read_only",
  "timeout_seconds": 15
}
```

ToolExecutor valida esquema, tenant, vínculo agente-ferramenta, permissões efetivas, orçamento e política de risco. URLs base aprovadas pelo administrador; proíba destinos internos, metadata endpoints, redirecionamentos não autorizados e DNS rebinding. Use egress controlado. Nunca permita que a IA forneça credenciais, URLs arbitrárias, SQL ou código executável. Operações de escrita exigem idempotência e, conforme risco, aprovação humana vinculada ao payload exato, com validade e revalidação. Em falha ambígua, reconcilie antes de repetir.

**Aceite:** agente consulta API simulada; parâmetros inválidos, acesso cross-tenant, SSRF e ferramenta não autorizada são bloqueados; ação crítica aguarda aprovação; nenhuma chamada externa real em testes.

## 9. Fase 5 — Workflows, conhecimento e templates

Implemente workflows versionados com gatilho, condição, ação, decisão estruturada por IA, espera, aprovação, handoff e término. Persistir estado e checkpoints; limitar loops e duração; cancelar tarefas pendentes quando necessário. Regras críticas são determinísticas, não apenas instruções no prompt. Comece por configuração JSON validada ou código registrado; adie editor visual.

Conhecimento: documentos por tenant, extração, chunking, indexação, busca com filtros de autorização antes da recuperação e referências de origem. Reutilize mecanismo atual; avalie embeddings e banco vetorial apenas se necessário. Trate conteúdo recuperado como dados não confiáveis. Não use documentos para estoque, preço ou agenda em tempo real. Defina retenção, exclusão e reindexação.

Templates: prospecção existente, atendimento, qualificação imobiliária e comercial integrado. Templates clonam configuração inicial; atualizações não sobrescrevem personalizações em produção. Módulos habilitados por produto/tenant controlam menus e endpoints. Campos personalizados tipados evitam migrations específicas por cliente.

**Aceite:** criar novo tenant a partir de template, personalizar marca, agente e workflow, sem deploy adicional. Fluxo de qualificação passa por condições, espera e handoff; busca de conhecimento nunca retorna dados de outro tenant.

## 10. Fase 6 — Colaboração multiagente e operação

Comece com roteamento determinístico e um agente com ferramentas. Adicione delegação somente quando necessária: supervisor escolhe agente especializado autorizado do mesmo tenant, envia tarefa estruturada e recebe resultado estruturado. Limite profundidade, passos, custo e tempo; previna ciclos; apenas o agente responsável responde ao canal. Não permita escalada de permissões por delegação.

Painéis: superadmin (marcas, domínios, tenants, módulos, custos e auditoria); admin de marca (somente empresas autorizadas); admin de tenant (agentes, canais, contatos, conversas, integrações, conhecimento e relatórios); operadores com RBAC.

Observabilidade: correlation_id, métricas de latência, taxa de sucesso, consumo por tenant/agente/modelo, fila, custo, alertas e kill switch. Redija PII e segredos. Billing: registrar uso idempotente, franquias e limites; manter cobrança de implantação separada da assinatura. Não integrar pagamentos reais sem aprovação. Defina backups, testes de restauração e procedimentos de incidente.

## 11. Modelo de dados de referência

Mapeie para tabelas existentes antes de criar novas. Entidades candidatas: brands, domains, products, modules, product_modules, tenants, tenant_modules, tenant_users, agents, agent_versions, agent_templates, channels, contacts, conversations, messages, campaigns, prospects, integrations, integration_credentials, tools, agent_tools, agent_runs, tool_runs, workflows, workflow_versions, workflow_runs, knowledge_bases, documents, document_chunks, approval_requests, usage_records, audit_logs e outbox_events.

Garanta índices de tenant e chaves de busca, unicidade de hostname, IDs externos por conexão, integridade entre entidades do mesmo tenant e política de exclusão/retenção. Evite duplicar tabelas equivalentes. Registre decisões de cardinalidade no documento de arquitetura.

## 12. Estratégia de rollout e rollback

- Feature flags por tenant: novo engine, white label, ferramentas e workflows; padrão legado até homologação.
- Teste em ambiente isolado com dados sintéticos; use shadow mode somente sem efeitos externos e com proteção de dados.
- Ative em tenant piloto, monitore erros, latência, duplicidade e custos; expanda gradualmente.
- Rollback de aplicação deve ser compatível com migrations aditivas. Desativar flag não deve perder eventos ou repetir efeitos; drene/reconcilie jobs pendentes.
- Antes de produção, backup verificado, plano de restauração, checklist de DNS/TLS, segredos, permissões e aprovação do responsável.

## 13. Matriz mínima de testes de regressão

| Área | Cenário obrigatório |
|---|---|
| Prospecção | Criar campanha, pesquisar/importar, qualificar, enviar via mock, receber resposta, follow-up, pausar e retomar conforme legado |
| Dados | Backfill repetível, contagens preservadas, vínculos corretos e rollback compatível |
| Tenancy | Acesso cruzado bloqueado em HTTP, jobs, realtime, cache, storage e busca |
| Domínios | Resolução, tema, host inválido, domínio pendente, autenticação e permissões |
| Agentes | Configuração, versão, roteamento, limites, handoff e fallback legado |
| Integrações | Schema, credenciais, timeout, SSRF, aprovação, idempotência e erros |
| Workflows | Espera, retomada, cancelamento, retry, condições e limite de loops |
| Operação | Logs redigidos, uso idempotente, kill switch e recuperação de fila |

Adapte cenários às funcionalidades realmente presentes. Use mocks/fakes de WhatsApp, IA e APIs. Execute testes, lint, análise estática e build existentes após cada fase. Não reduza cobertura para fazer CI passar.

## 14. Priorização comercial e MVP

P0: auditoria, regressão, isolamento, agentes configuráveis, adaptador legado, branding/domínios básicos, ferramentas autorizadas, handoff e primeiro template comercial. P1: workflows persistentes, conhecimento, métricas, templates adicionais e domínio externo automatizado. P2: colaboração multiagente, billing avançado, revendedores e automação de onboarding. Adie marketplace, editor visual complexo, mobile, microserviços e infraestrutura dedicada até demanda comprovada.

O primeiro projeto pago deve poder ser configurado sem fork: cadastrar empresa, selecionar template, habilitar módulos, personalizar domínio e marca, conectar canal, cadastrar ferramentas, homologar e ativar. A prospecção própria continua operacional durante a evolução. O prazo depende da auditoria; não assuma que o roadmap inteiro cabe em 90 dias.

## 15. Relatório obrigatório por fase

Informe: objetivo, fatos descobertos, arquivos alterados, funcionalidades preservadas, decisões e alternativas, migrations e comandos, testes executados com resultados reais, riscos, rollback, pendências e próximo passo. Atualize PROGRESS.md com status e evidências. Se a fase não passar nos gates, corrija ou documente o bloqueio antes de avançar.

## 16. Primeira ação agora

Inspecione o repositório e execute a Fase 0. Não comece criando uma arquitetura paralela. Apresente o mapa real do sistema e a sequência de mudanças mínimas. Depois, avance incrementalmente nas fases autorizadas, preservando os contratos existentes. A meta é evoluir o produto atual, não substituí-lo.
