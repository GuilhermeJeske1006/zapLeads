# Relatório de Homologação — Veddi (`empresa_id = 2`)

Data: 14/12/2026  
Escopo: Configuração e homologação completa da **Veddi** como primeiro tenant real da plataforma multi-tenant white label, **sem fork e sem regras específicas de cliente no núcleo**, preservando 100% da prospecção legada e sem disparar nenhuma mensagem externa.

---

## 1. Backup Pré-Homologação

- Backup SQLite gerado antes das alterações em `/tmp/backup-pre-homolog-veddi-20261214.sqlite`.
- Verificação executada via `php artisan operations:manage backup-verify`: **`PRAGMA integrity_check = ok`, 70 tabelas**.

---

## 2. Configuração Provisionada na Veddi (via Serviços Oficiais da Plataforma)

| Camada | Configuração aplicada na `Empresa #2 (Veddi)` |
|---|---|
| **Feature flags do tenant** | `agent_engine_ativo = true` (atendimento) · `agent_prospecting_ativo = false` (prospecção preservada no legado) |
| **Marca White Label** | `Brand #1` (`slug: veddi`, `nome: Veddi`, tema `dark`, cor `#16a34a`, suporte `https://veddi.com.br/`), vinculada à `Empresa #2` e `BrandUser` admin para o proprietário |
| **Domínio de homologação** | `Domain #1` (`veddi.localhost`, tipo `tenant_subdomain`, status `pending`, TLS `none` — nunca simulado como ativo) |
| **Base de Conhecimento** | `KnowledgeBase #1` (*Veddi — Comercial & Pós-Venda*): **39 chunks** indexados a partir de 3 fontes locais verificadas (`docs/contexto-comercial/veddi.json`, `resources/ai/skills/pos-venda-veddi/SKILL.md`, `docs/ROTEIRO_POS_VENDA_VEDDI.md`) |
| **Ferramentas internas** | `search_contacts` (`read_only`) e `handoff` (`write_safe`) registradas e vinculadas ao agente supervisor |
| **Agente Supervisor** | `Agent #1` (*Atendimento Veddi*, **v2 publicada**, v1 arquivada para rollback): instruções fiéis a `veddi.json`, KB #1, ferramentas `search_contacts`/`handoff`, delegação autorizada para `Agent #2` |
| **Agente Especialista** | `Agent #2` (*Especialista Pós-Venda Veddi*, **v1 publicada**): focado em implantação, dúvidas de módulos contratados, incidentes e cancelamento sem barreiras, com acesso à KB #1 |
| **Workflows determinísticos** | 1. *Triagem Crítica Veddi* (`message.received`, **v1 publicada**): detecta `cancelar`, `fora do ar`, `parado`, `estorno`, marca `conversation.urgencia_suporte` e aciona `handoff` imediato (`waiting_human`).<br>2. *Acompanhamento Pós-Venda Veddi* (`manual`, **v1 publicada**): define `lead.etapa_jornada = implantacao`, pausa em `approval` humana (pedido de teste), avança para `primeiro_pedido` e agenda espera `wait` D7 |
| **Campos Personalizados (5)** | `lead.etapa_jornada` (enum), `lead.modulos_contratados` (string), `lead.filial_veddi` (string), `conversation.urgencia_suporte` (enum), `conversation.horario_preferido` (string) |
| **Auditoria** | Evento `veddi.homologation_configured` gravado em `audit_logs` |

---

## 3. Bateria de Homologação Executada (Ambiente Isolado, Zero Envios Externos)

### 3.1 Validação Funcional (12/12 cenários aprovados em cópia isolada do SQLite real)

| # | Cenário | Resultado | Evidência |
|---|---|---|---|
| 1 | Busca KB — Preço base, PDV e Fiscal | **PASS** | `3` chunks relevantes (`R$99`, `PDV`, `Fiscal`) |
| 2 | Busca KB — Limite de oferta (Keeta) | **PASS** | `3` chunks (`em finalização`, sem prometer data) |
| 3 | Busca KB — Cancelamento pós-venda | **PASS** | `3` chunks do Guia e Roteiro Pós-Venda |
| 4 | Isolamento cross-tenant na KB | **PASS** | Outra empresa recebe `0` hits da KB Veddi |
| 5 | Isolamento cross-tenant no Shadow Mode | **PASS** | `InvalidArgumentException` bloqueando simulação cruzada |
| 6 | Shadow Mode v2 do `Atendimento Veddi` | **PASS** | Prompt contém `<conhecimento_nao_confiavel>`, `search_contacts` e `Especialista Pós-Venda Veddi`; `0` runs/conversas gravadas |
| 7 | Workflow `Triagem Crítica` — Operação parada | **PASS** | `urgencia_suporte = operacao_parada`, `handoff = true`, bot pausado |
| 8 | Workflow `Triagem Crítica` — Cancelamento | **PASS** | `urgencia_suporte = alta`, `handoff = true`, bot pausado |
| 9 | Workflow `Triagem Crítica` — Dúvida comum | **PASS** | `handoff = false`, bot liberado para responder |
| 10 | Workflow `Acompanhamento Pós-Venda` | **PASS** | `implantacao (waiting_approval)` → aprovação humana → `primeiro_pedido (waiting D7)` |
| 11 | Rollback de versão do agente | **PASS** | `v2 → v1 → v2` sem perda de estado |
| 12 | Kill switch do tenant Veddi | **PASS** | `haltTenant` bloqueia `AgentEngine` + `WorkflowEngine`; `resumeTenant` restaura |

### 3.2 Validação Visual e Interativa no Navegador (Playwright, cópia isolada)
- **7/7 telas** renderizadas com HTTP `200`, `0` page errors e `0` overflow horizontal: `/plataforma?tab=agentes`, `?tab=workflows`, `?tab=conhecimento`, `?tab=templates`, `?tab=operacoes`, `/marca/1/painel` e `/admin/dominios`.
- Busca interativa na aba **Conhecimento** (`"PDV Fiscal R$99"`) retornou `Contexto Comercial e Condições Veddi`.

---

## 4. Pendências Operacionais Reais Antes do Go-Live da Veddi

Nenhum destes itens foi ativado automaticamente por segurança:

1. **Operação da Veddi está pausada no banco local**: `empresas.operacao_pausada_at = 2026-12-11 14:37:33` — enquanto pausada, o bot não envia respostas automáticas. Retomar explicitamente no painel quando estiver pronta para atender clientes reais.
2. **Canais WhatsApp desconectados**: canais `Vendas` (`#3` e `#4`, WuzAPI) estão `disconnected`. Reconectar um canal WuzAPI ou cadastrar um canal oficial **WhatsApp Cloud API** em `/empresa#whatsapp`.
3. **Workers e Scheduler locais desligados**: rodar `composer start` (local) ou Supervisor ([deploy/zapleads-supervisor.conf](file:///Users/guilhermejeske/projetos/catelogo_whastapp_ar/deploy/zapleads-supervisor.conf)) em staging/produção.
4. **Flags ainda conservadoras no `.env`**:
   - `AGENT_WORKFLOWS_ENABLED=false` → ligar (`true`) quando quiser que *Triagem Crítica Veddi* intercepte crises/cancelamentos automaticamente no atendimento.
   - `WHITE_LABEL_ENABLED=false` → ligar apenas após apontar DNS real (`TXT` + `CNAME`) e provisionar TLS no domínio real da Veddi.
   - `AGENT_PROSPECTING_ENABLED=false` → manter `false` para preservar 100% da prospecção legada.
5. **Pendências comerciais de conteúdo** (de `docs/PLANO_POS_VENDA_VEDDI.md` e `CONTEXTO_PROSPECCAO_VEDDI.md`): confirmar horário oficial de suporte, responsável de implantação, link oficial de cancelamento e região de cobertura antes de incluir esses dados na KB.

---

## 5. Rollback Instantâneo (Sem Downtime)

```bash
# Voltar Atendimento Veddi para v1 arquivada:
php artisan agents:manage rollback 2 --versao=1

# Voltar Veddi integralmente para o bot legado:
php artisan agents:manage desativar 2

# Parar imediatamente toda automação de agentes/tools/workflows da Veddi:
php artisan operations:manage kill-switch-ativar --empresa=2 --motivo="Rollback piloto Veddi"
```
