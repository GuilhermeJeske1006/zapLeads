# ZapLeads — Auditoria técnica e plano de evolução para uma agência de agentes personalizados

**Repositório:** https://github.com/GuilhermeJeske1006/zapLeads  
**Branch analisada:** `main`  
**Referência da árvore inspecionada:** `b6850bc685ea7dd9d3024641fb7f733973ae4d39`  
**Data da análise:** 16/12/2026  
**Método:** inspeção estática de arquivos via conexão GitHub; sem edição do repositório, sem executar testes localmente, sem autenticar provedores e sem homologação em produção.

## 1. Resumo executivo

O ZapLeads **já implementa grande parte da plataforma anteriormente proposta**: multi-tenancy (`Empresa` + `empresa_users`), agentes versionados, roteamento, white label e domínios, conectores, ferramentas com permissões/aprovações/idempotência, workflows, conhecimento, templates, auditoria, quotas e painéis administrativos. Não é recomendado reescrever nem duplicar essas estruturas.

**Próxima meta:** transformar as capacidades técnicas existentes em uma **fábrica de projetos de agência**: diagnóstico → proposta → criação em rascunho → configuração de marca/domínio → agentes e integrações → simulação → homologação → ativação gradual → monitoramento → relatório de resultados.

Prioridades: (1) resolver riscos de roteamento/fallback, (2) validar homologação real de um piloto, (3) simplificar o onboarding, (4) construir templates comerciais e conectores concretos, (5) introduzir relatórios de valor por cliente.

## 2. Stack identificada

- Laravel 12, PHP ^8.2; Livewire 4, Blade, Alpine.js, Tailwind 4, Vite.
- Claude (`anthropic-ai/sdk`) centralizado em `app/Services/AIService.php`; APIs OpenAI para funções auxiliares, inclusive transcrição.
- SQLite local; PostgreSQL de base Receita; arquitetura preparada para PostgreSQL principal. Queue, Scheduler, Reverb.
- WhatsApp WuzAPI, Twilio, adaptação WhatsApp Cloud API; `WhatsAppProvider` já abstrai provedores.
- PHPUnit com conjunto de testes extensivo; documentação reporta execução de 716 testes no fechamento da UI, sendo 686 aprovados, 28 ignorados e 2 falhas históricas de acesso externo em `AutonomousFlowTest`. **Resultado documental, não reexecutado nesta auditoria**.

## 3. Capacidades já existentes (reutilizar)

| Capacidade | Evidência de código | Ação recomendada |
|---|---|---|
| Multi-tenant e papéis | `Empresa`, `EmpresaUser`, `TenantContext`, `SetTenantContext`, `MembersManager` | Manter `Empresa` como tenant; evitar `tenants` paralela. Testar todos os cruzamentos de permissões e jobs. |
| White label e domínio | `Brand`, `Domain`, `DomainService`, `ResolveDomain`, `EnsureDomainAccess`, `DomainsManager`, `BrandContext` | Melhorar wizard, preview e status visual de DNS/TLS; validar domínio externo real. |
| Agentes | `Agent`, `AgentVersion`, `AgentRun`, `AgentEngine`, `AgentService`, `AgentRouter`, `AgentsManager` | Completar UX de criação e roteamento por objetivo/canal, mantendo sticky assignment. |
| Prospecção legada | `ProspectingService`, `OutreachService`, `ReplyPlaybook`, `AutopilotService` | Preservar integralmente; manter módulo separado e flags desligadas por padrão. |
| Integrações | `Integration`, `Tool`, `ToolExecutor`, `ApprovalService`, `SafeHttp` | Criar biblioteca de conectores utilizáveis; teste contratual contra sandbox. |
| Workflows | `Workflow`, `WorkflowVersion`, `WorkflowEngine`, `WorkflowsManager` | Presets por nicho, depurador de execuções e explicações de erros. |
| Conhecimento | `KnowledgeService`, `KnowledgeBase`, `DocumentChunk` | Melhorar importação, fontes, citações, atualização e testes de qualidade; não instalar pgvector só por moda. |
| Templates | `SolutionTemplate`, `TenantProvisioner`, `TemplatesAndFieldsManager` | Template como entrega completa com teste, não só prompt. |
| Implantação por IA | `CreateTenantWizard`, `AiAutoSetupService` | Formular briefing → preview editável → simulação → aprovação → publicação. |
| Operação | `UsageLedgerService`, `TenantQuota`, `KillSwitchService`, `AuditLogger`, painéis | Adicionar custos/benefícios por cliente, alertas de erro, tempo de resolução e incidentes. |

### Fonte de documentação existente

- [Arquitetura](https://github.com/GuilhermeJeske1006/zapLeads/blob/main/docs/evolution/ARCHITECTURE.md)
- [Auditoria anterior](https://github.com/GuilhermeJeske1006/zapLeads/blob/main/docs/evolution/AUDIT.md)
- [Progresso](https://github.com/GuilhermeJeske1006/zapLeads/blob/main/docs/evolution/PROGRESS.md)
- [Homologação Veddi](https://github.com/GuilhermeJeske1006/zapLeads/blob/main/docs/evolution/HOMOLOGACAO_VEDDI.md)
- [Migração e rollback](https://github.com/GuilhermeJeske1006/zapLeads/blob/main/docs/evolution/MIGRATION.md)

## 4. Achados de revisão que precisam de testes direcionados

### R1 — Disputa na atribuição de agente (P0)

Em `app/Services/Agents/AgentRouter.php`, `agentFor()` calcula `$chosen`, chama `bind()` e retorna `$chosen`. Em `bind()`, uma atualização concorrente pode falhar no compare-and-set; nesse caso, o método atualiza o objeto `Conversation` com o agente vencedor, **mas o método público ainda retorna o agente originalmente escolhido**. Sob concorrência, uma resposta pode ser gerada com um agente diferente do vinculado à conversa.

**Correção proposta:** faça `bind()` devolver o ID/agente efetivamente persistido; `agentFor()` deve reconsultar e devolver o vencedor sob lock/transação ou CAS. Teste dois jobs simultâneos com opções diferentes, identidade estável e nenhuma resposta duplicada. Não assumir incidente em produção sem reproduzir.

Arquivo: https://github.com/GuilhermeJeske1006/zapLeads/blob/main/app/Services/Agents/AgentRouter.php

### R2 — Fallback legado e controle de orçamento (P0)

Em `app/Services/Agents/AgentEngine.php`, `reply()` retorna `legacy()` se a quota de agente for negada ou o motor falhar. Isso preserva a experiência, mas **não garante que o teto financeiro do tenant interrompa o consumo**, pois o bot legado também pode chamar o modelo. Validar interação com `DailyBudget`/`UsageMeter`, kill switch e canal para definir políticas:

- Erro temporário do Agent Engine: fallback controlado e contabilizado.
- Quota rígida/custo máximo atingido: mensagem neutra determinística ou handoff humano, sem chamada adicional não autorizada à IA.
- Agente suspenso por segurança: não usar fallback que contorne a suspensão.
- Implementar testes para zero consumo além da quota rígida e trilha de auditoria do motivo de fallback.

Arquivo: https://github.com/GuilhermeJeske1006/zapLeads/blob/main/app/Services/Agents/AgentEngine.php

### R3 — Configurações prontas, mas ainda opt-in (P0 operação)

`config/agents.php` traz `AGENT_ENGINE_ENABLED=false`, `AGENT_PROSPECTING_ENABLED=false`, `AGENT_WORKFLOWS_ENABLED=false` como padrão; `config/domains.php` traz `WHITE_LABEL_ENABLED=false`. Não confundir **funcionalidade implementada** com **funcionalidade ativa em produção**. Ativar por ambiente/tenant, sem ativação global cega; manter rollback simples.

### R4 — Evidência de piloto não equivale a go-live (P0 operação)

`docs/evolution/HOMOLOGACAO_VEDDI.md` relata 12/12 cenários funcionais e 7/7 telas em cópia isolada, mas também registra operação pausada, dois canais WuzAPI desconectados, scheduler/workers locais desligados, domínio `veddi.localhost` pendente e configurações comerciais a confirmar. Isso significa **homologação de lógica e UI**, não operação comercial comprovada ponta a ponta. Tratar o relatório como fotografia histórica do ambiente da documentação, não como status atual de produção.

### R5 — Base de conhecimento ainda textual/lexical (P1)

`KnowledgeService::search()` realiza recuperação pré-filtrada por empresa/base e ranqueamento textual com normalização/sinônimos. É apropriado para começar e possui isolamento explícito, mas pode falhar em paráfrases complexas, PDFs escaneados, catálogos grandes e documentação em atualização. Medir precisão com perguntas reais por segmento. Só então considerar embeddings, pgvector, re-ranking e OCR.

### R6 — Documentação da raiz desatualizada (P1)

`README.md` ainda é o README padrão do Laravel. Criar README comercial/técnico claro: escopo, instalação, arquitetura, configuração mínima, flags, comandos de teste, padrão de integração, exemplos de tenants, como rodar em sandbox e limitações de canal. Nunca incluir segredos ou dados reais.

### R7 — Foco da interface de agência (P1)

`CreateTenantWizard` já possui modo rápido, guiado e briefing por IA. A plataforma também possui diversos painéis de nível técnico. O próximo ganho não é adicionar outro formulário, mas uma jornada única com estado de implantação, checklist de homologação e prévia de marca/domínio/agentes antes da ativação.

## 5. Fluxo-alvo do produto de agência

```mermaid
flowchart TD
 A[Diagnóstico de cliente] --> B[Briefing estruturado / IA]
 B --> C[Plano de implantação revisável]
 C --> D[Criar Empresa + Brand + Domain em pending]
 D --> E[Clonar template por segmento]
 E --> F[Configurar agentes, roteamento e conhecimento]
 F --> G[Conectar canais e ERP/CRM]
 G --> H[Executar Shadow Mode e testes de ferramentas]
 H --> I{Aprovado?}
 I -- Não --> F
 I -- Sim --> J[Provisionar DNS / TLS e verificar canal]
 J --> K[Ativar feature flags por tenant]
 K --> L[Homologar com tráfego controlado]
 L --> M[Monitorar resultados e custos]
 M --> N[Versionar melhorias e promover templates]
```

**Fluxo runtime:** mensagem/evento → autenticar canal/hostname → resolver Empresa autorizada → identificar conversa/agente → aplicar workflows obrigatórios → recuperar contexto → `AgentEngine` ou adaptador legado → ferramentas com validação e aprovação → uma resposta única → registrar runs, custo e resultados. Preservar um único caminho de envio e identidade do agente por conversa.

## 6. Projeto white label por cliente

- Uma instalação e código-base. `Empresa` continua entidade de isolamento.
- `Brand` controla logotipo, cores, textos, favicon e comunicação; `Domain` controla hostname e verificação de propriedade/TLS.
- `SolutionTemplate` entrega configuração inicial e módulos; `AgentVersion` e `WorkflowVersion` tornam alterações auditáveis/reversíveis.
- O domínio escolhe a experiência visual, **não concede autorização**. Em domínios personalizados, validar membership e recursos no servidor em cada interação e evento Livewire.
- Adicionar painel de prévia autenticado em domínio temporário com `draft` sem efetuar envios, além de relatório visual DNS/TXT/CNAME/TLS e validação de troca de domínio.
- Definir produto/nicho como categoria ou template antes de criar entidade `Product` paralela: introduzir tabela somente se houver contratos, preços, módulos e lifecycle específicos que o esquema atual não suporta.

## 7. Melhorias de produto priorizadas

### P0 — Estabilizar e homologar (1–2 semanas estimadas)

1. Congelar baseline: exportar inventário de recursos críticos, ambientes, `main` e backup verificado; manter feature flags conservadoras.
2. Reproduzir e corrigir disputa de roteamento `AgentRouter`.
3. Testar política de fallback/quota e não contornar limites rígidos de gasto, suspensão e handoff.
4. Corrigir falhas não determinísticas do teste com Overture / tempo sem mascará-las; suíte CI sem rede externa.
5. Criar teste E2E que cobre mensagem real de sandbox até o painel, via provider fake, sem risco de envio externo.
6. Validar piloto de uma empresa com: canal ativo, workers, cron, DNS+TLS, logs, opt-out, handoff, rollback e conformidade de mensagens.
7. Testar isolamento entre 2 tenants e 2 domínios com sessão, canais, jobs, KB, ferramentas e broadcast.

### P1 — Fábrica de projetos (2–4 semanas estimadas)

1. Transformar `CreateTenantWizard` + `AiAutoSetupService` em assistente com fases claras: diagnóstico, revisão, criação em rascunho, simulação, homologação e publicação.
2. Consolidar uma tela de **Projeto do Cliente** com indicador de conclusão e pendências reais: domínio, DNS/TLS, agente, canal, KB, integrações, teste, aprovação e operação.
3. Criar templates comerciais completos para imobiliária, distribuidora e atendimento genérico: prompts, agentes, campos, workflows, ferramentas, perguntas de teste, métricas.
4. Criar experiência **testar como cliente**: conversa simulada, resposta, fontes, tools propostas, resultado esperado, custo e versão.
5. Exportar/importar pacote de projeto (manifest versionado e sem segredos) para replicar soluções entre empresas.
6. Documentar criação de novo tenant em menos de uma hora **após template pronto**, medindo tempo real.

### P2 — Integrações reutilizáveis e orquestração (3–6 semanas estimadas)

1. Biblioteca `ToolDefinition` por tipo: HTTP GET, HTTP POST com aprovação, busca interna, agendamento, CRM, estoque, orçamento, transferência.
2. Templates de conectores com credenciais segregadas e criptografadas, mapeamento de parâmetros, testes de saúde, sandbox e retry idempotente.
3. Melhorar roteamento por objetivo, canal e tipo de atendimento, mantendo agente fixado por conversa; especialização apenas quando agregar valor.
4. Workflow debugger: timeline de passos, estados, causas de bloqueio, input/output redigido, reexecução controlada e aprovação humana.
5. Testes de contrato e monitoramento de disponibilidade das APIs dos clientes.
6. Documentar limites dos canais e evitar dependência de provedor não oficial no core.

### P3 — Operação e produto comercial (4–8 semanas estimadas)

1. Dashboard de impacto por cliente: leads qualificados, reuniões marcadas, tempo de resposta, automações concluídas, taxa de handoff, falhas e custo por resultado.
2. Controle de implantações versus mensalidades, franquias e excedentes; cobrança externa opcional mediante decisão explícita.
3. Alertas por tenant: canal desconectado, worker parado, domínio com problema, aumento súbito de custo, taxa de erros em tools.
4. Documentação do cliente: instruções, política de dados, suporte e playbook de escalonamento.
5. Processos de onboarding e suporte repetíveis para você operar sozinho.

## 8. Critérios de aceite mensuráveis

- 0 regressões no fluxo de prospecção, incluindo agendamento, cadência, opt-out, autorização e handoff.
- Dois jobs concorrentes escolhem **o mesmo agente efetivamente persistido** por conversa e enviam no máximo uma resposta.
- Uma quota de gasto **hard** nunca dispara um fallback que gere novo consumo de IA não autorizado.
- Cliente A não consegue acessar dados, ferramentas, documentos, arquivos, canais e domínios do cliente B, inclusive em Livewire/jobs.
- Ao cadastrar um domínio, a interface informa claramente pendências DNS, TLS, status e resultado de verificação; acesso só após ativação real.
- Template publicado pode ser implantado em novo tenant **sem sobrescrever customizações anteriores**.
- Agentes podem ser simulados com testes reproduzíveis, sem enviar WhatsApp nem executar escrita real.
- Todo novo projeto passa pelo checklist `draft → review → tested → ready → pilot → active`.
- Capturar tempo real de implantação e custos de manutenção; metas iniciais (a validar): <4 h em clientes sem integrações novas, <2 dias em integrações previamente padronizadas.
- Canal/provedor desligado recebe alerta, com retomada controlada e sem duplicatas.

## 9. Ordem de execução sugerida para uma pessoa

**Sprint 1:** robustez de roteamento/fallback, testes e piloto controlado.  
**Sprint 2:** jornada de criação/implantação de projetos em torno do wizard já existente.  
**Sprint 3:** template imobiliária + um conector de CRM/agenda de alto valor.  
**Sprint 4:** template distribuidora + conector para consulta de estoque/orçamentos + métricas comerciais.  
**Sprint 5:** simplificar suporte e operação, validar domínios externos, preparar segundo cliente.

Não misturar etapas de arquitetura, reformulação total da UI e novas features num único PR. Criar branches curtas, alterações aditivas, teste de regressão e rollback por flags.

## 10. Prompt de execução para Codex / Claude Code

> Leia `docs/evolution/{AUDIT,ARCHITECTURE,DECISIONS,PROGRESS,MIGRATION}.md` e este relatório. Inspecione novamente `main` antes de agir. Não reescreva o projeto, não migre de Livewire para Vue, não crie outra entidade de tenant nem outra implementação do AgentEngine. Comece pelos riscos R1 e R2 com testes de reprodução. Não interprete resultados históricos de testes como execução atual. Preserve a prospecção e os provedores existentes. Faça commits pequenos, cada um com testes, sem envio externo real. Depois evolua `CreateTenantWizard` e `AiAutoSetupService` para uma jornada de projeto com rascunho, preview, homologação e ativação por empresa. Documente efeitos colaterais, rollback, evidências e lacunas de produção. Não faça alterações destrutivas nem altere cobranças reais ou disparos automáticos sem autorização explícita.

## 11. Limites da auditoria

A inspeção foi estática e amostral: árvore de arquivos, configuração, implementação de serviços centrais e documentação, sem executar testes, subir banco, habilitar canais, verificar infraestrutura ou fazer testes de carga. Os relatórios do próprio repositório descrevem evidências anteriores; precisam ser reproduzidos no ambiente atual. Todos os riscos apontados exigem testes específicos antes de atribuir gravidade de incidente ou declarar falha de produção.
