# Plano: Piloto escolhendo leads sozinho (Veddi)

## Estado em 11/12/2026

| Etapa do funil | Leads |
|---|---|
| Leads da busca/manuais | 302 |
| Ainda não abordados | 301 |
| Sem CNPJ ambíguo | 251 |
| Fit >= 70, com telefone | 203 |
| Qualificados (fit + WhatsApp provável) | 171 |
| **Candidatos do piloto** | **165** |

A 10 abordagens por dia, sem domingo, são cerca de 16 dias de estoque.

Bloqueios atuais: WhatsApp desconectado e operação pausada.

## Como o piloto escolhe (já implementado)

`AutopilotService::candidates()` pega lead novo, com telefone, nunca abordado nem descadastrado, sem CNPJ ambíguo, qualificado, com contato verificado nos últimos 30 dias. Um por número, maior `lead_score` primeiro (40% fit, 25% contato, 20% dor, 15% proximidade).

A permissão registrada deixou de ser exigida (`PROSPECTING_REQUIRE_PERMISSION=false`). Permissão revogada continua bloqueando.

Quando o estoque fica abaixo de um dia de mensagens, o piloto busca mais sozinho (até 2 buscas por dia, teto de US$ 2).

## Fase 1: ligar com revisão

1. Confirmar a cidade da Veddi. O cadastro diz Maringá, o contexto comercial cita Guabiruba, e a busca se centra no cadastro.
2. Conectar o WhatsApp (QR code).
3. Em `/piloto`: ativar a operação. O envio automático fica desligado.
4. O piloto enfileira até 10 rascunhos.
5. Revisar e enviar um a um.

## Fase 2: ajustes no código (feita)

| Item | Ajuste |
|---|---|
| A | Ativar a operação mantém a escolha de envio automático |
| B | Rascunho descartado pela pausa não tira mais o lead da escolha |
| C | `/piloto` mostra quantos leads passam por cada regra |
| D | `/leads?cnpj=ambiguo` lista os leads que esperam "Escolher empresa" (um a um, no dossiê) |

## Fase 3: envio automático

Ligar só depois de uma semana revisando, se:

- ao menos 30 mensagens revisadas, a maioria sem edição;
- descadastros abaixo de 5%;
- nenhum alerta de qualidade ou desconexão no número.

Começar com 10 por dia (o canal permite 30). Subir aos poucos, olhando respostas e descadastros no Dashboard. Sem permissão prévia, o risco de bloqueio do número pelo WhatsApp é real.
