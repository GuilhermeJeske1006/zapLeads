# Integração API Veddi × ZapLeads + Operação Multi-Canal (Maringá/PR)

Guia técnico para conectar o pós-venda da **Veddi (`empresa_id = 2`)** ao sistema real da Veddi via `IntegrationHub` (HTTP seguro, HTTPS obrigatório, credenciais criptografadas, JSON Schema e idempotência), separar os dois números de WhatsApp e preparar a base local para **Maringá (PR)**.

---

## 1. Contrato de Endpoints Esperados na API da Veddi

Cadastrar em `/plataforma?tab=integracoes` (`IntegrationHub::createIntegration`) apontando para `https://app.veddi.com.br/api/zapleads` (ou subdomínio HTTPS dedicado) com autenticação `bearer` (token restrito de serviço) e `health_path: /health`.

### 1.1. `veddi_get_store_status` (`GET /stores/lookup`, `risk: read_only`)
- **Entrada (JSON Schema):**
  ```json
  {
    "type": "object",
    "properties": {
      "telefone_e164": { "type": "string" },
      "cnpj": { "type": "string" }
    },
    "additionalProperties": false
  }
  ```
- **Saída esperada:**
  ```json
  {
    "found": true,
    "company_id": 123,
    "store_name": "Pizzaria Exemplo",
    "branches": [
      {
        "branch_id": 456,
        "name": "Matriz Maringá",
        "plan": "veddi_base",
        "subscription_status": "active",
        "trial_ends_at": null,
        "modules": ["canal_proprio", "pdv", "fiscal", "estoque_geral"],
        "menu_published": true,
        "real_orders_last_7d": 42,
        "ifood_connected": true
      }
    ]
  }
  ```

### 1.2. `veddi_get_onboarding_checklist` (`GET /stores/{branch_id}/onboarding`, `risk: read_only`)
- **Entrada:** `{"branch_id": "string"}` (`required: ["branch_id"]`)
- **Saída esperada:**
  ```json
  {
    "branch_id": 456,
    "completed": ["acesso_painel", "cardapio_cadastrado", "horarios_definidos"],
    "pending": ["taxa_entrega", "pix_online", "pedido_teste", "link_publicado"],
    "next_recommended_step": "Configurar áreas e taxas de entrega por bairro ou raio"
  }
  ```

### 1.3. `veddi_get_billing_summary` (`GET /stores/{company_id}/billing`, `risk: read_only`)
- **Entrada:** `{"company_id": "string"}` (`required: ["company_id"]`)
- **Saída esperada:**
  ```json
  {
    "company_id": 123,
    "subscription_status": "active",
    "current_cycle": "2026-12",
    "invoice_status": "paid",
    "next_due_date": "2027-01-10",
    "activation_fee_paid": true,
    "billing_portal_url": "https://app.veddi.com.br/assinatura"
  }
  ```

### 1.4. `veddi_create_support_ticket` (`POST /support/tickets`, `risk: write_safe`, idempotente via `Idempotency-Key`)
- **Entrada:**
  ```json
  {
    "type": "object",
    "properties": {
      "branch_id": { "type": "string" },
      "severity": { "type": "string", "enum": ["normal", "alta", "operacao_parada"] },
      "summary": { "type": "string" },
      "affected_flow": { "type": "string" },
      "conversation_id": { "type": "integer" }
    },
    "required": ["severity", "summary"],
    "additionalProperties": false
  }
  ```
- **Saída esperada:**
  ```json
  {
    "ticket_id": "VED-2026-00421",
    "status": "open",
    "assigned_queue": "suporte_n1"
  }
  ```

> **Vincular após publicar os endpoints:** anexar as 4 tools ao supervisor `Atendimento Veddi` e aos especialistas correspondentes (`Implantação`, `Suporte N1`, `Financeiro`), lembrando que o `AgentDelegationService` aplica interseção `supervisor ∩ especialista`.

---

## 2. Separação dos 2 Canais WhatsApp da Veddi

Nunca executar prospecção ativa no mesmo número usado para atendimento e pós-venda de clientes pagantes:

1. **Canal 1 — `Atendimento & Pós-Venda Veddi` (WhatsApp Cloud API oficial — `whatsapp_cloud`):**
   - Cadastrar em `/empresa#whatsapp` com número oficial `(44) 99188-6565` (ou número exclusivo de suporte/pós-venda).
   - Configurar webhook `GET/POST /webhook/whatsapp-cloud` na Meta com assinatura HMAC.
   - Aprovar 5 templates na Meta (`Utility`) para mensagens fora da janela de 24h:
     - `veddi_boas_vindas_implantacao`
     - `veddi_confirmacao_teste_d3`
     - `veddi_acompanhamento_d7_d30`
     - `veddi_atualizacao_suporte`
     - `veddi_retomada_trial_d5`
2. **Canal 2 — `Prospecção Veddi` (dedicado para prospecção fria):**
   - Número separado, aquecido gradualmente (`10 → 20 → 30/dia`).
   - Janela anti-pico já ativa no `OutreachScheduler` (pula `11:00–14:00` automaticamente para leads de alimentação).

---

## 3. Base Local de Prospecção para Maringá (PR)

O cadastro da `Empresa #2 (Veddi)` foi atualizado para **Maringá / PR** (`-23.4209995, -51.9330558`).
Antes de iniciar novas buscas locais por Overture e cruzamento de CNPJ da Receita em Maringá e região, atualizar no `.env` e importar `PR`:

```bash
# No .env (incluir PR junto com SC ou somente PR):
PLACES_UFS=PR,SC
RECEITA_UFS=PR,SC

# Importar locais (Overture) e Receita Federal para PR:
php artisan places:import
php artisan receita:import
php artisan leads:enrich-receita
```
