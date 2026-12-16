# Execução do plano de agência ZapLeads

Baseline em `main` no commit `b6850bc`. O script `scripts/backup-sqlite.php` gerou uma cópia privada do SQLite local e confirmou a integridade. Os testes usaram dados sintéticos e clientes falsos de IA e WhatsApp. Nenhuma flag foi ativada no ambiente operacional.

| Entrega | Evidência |
| --- | --- |
| R1 · Atribuição de agente | O teste força duas decisões a partir de instâncias concorrentes da conversa. Antes da correção, a segunda devolvia o agente 2 enquanto a conversa mantinha o agente 1. Ambas agora usam o ID persistido. A interlevação é reproduzida de forma determinística em SQLite. |
| Resposta única | O teste entrega o webhook WuzAPI assinado duas vezes, repete o job da mesma mensagem e verifica uma chamada ao modelo, um envio simulado e a resposta no painel Livewire. A restrição única para a mensagem de origem vale no atendimento. |
| R2 · Limites e fallback | Quota atingida, reserva diária negada e kill switch levam ao handoff com motivo em `audit_logs`. Falhas temporárias podem usar o legado se os limites permitirem. Custo e motivo são vinculados ao run no ledger. |
| Overture e prospecção | O teste do funil importa uma fixture com release fixada e relógio controlado. A suíte cobre cadência, agendamento, opt-out e handoff. |
| Isolamento | A suíte exercita dois tenants, sessão e domínios, jobs, canais, Livewire, conhecimento, ferramentas e autorização de broadcast. |
| Briefing e rascunho | A prévia precede a confirmação. O teste altera o nome da empresa na prévia e confirma bot e motor desligados, versões em rascunho, domínio pendente e checklist no wizard. |

A quota mensal consulta custos já registrados. Uma chamada pode ultrapassar o saldo mensal antes de o custo ser conhecido. A partir daí, o atendimento bloqueia novas chamadas, inclusive fallback. Para empresas no piloto de custos, a proteção diária existente reserva o máximo estimado antes da chamada paga.

## Validação local

- Suíte completa com PHPUnit e DB de teste.
- Recorte da auditoria com 78 testes e 621 asserções.
- Build com `npm run build`.
- Migração aplicada, revertida e reaplicada em SQLite descartável.

## Implantação e rollback

Aplique a migração aditiva de `messages.reply_to_message_id` antes de executar a versão atualizada dos workers. Aplique, reverta e reaplique em uma cópia isolada antes de promover para o ambiente do piloto. A chave impede reenvio automático quando um worker cai depois de registrar a resposta. Nessa situação, verifique no provedor se a mensagem saiu antes de tentar um envio manual.

Para reverter o código, volte os commits e recarregue os workers. A migração pode permanecer aplicada durante a reversão. Remover a coluna elimina o histórico que vincula respostas às suas mensagens de origem. A flag de agente retorna o atendimento ao legado quando a quota e o kill switch permitem. [Guia de migração](MIGRATION.md)

## Homologação do piloto

O teste local vai do webhook autenticado ao painel. O piloto comercial requer validar no ambiente de destino o canal de teste ativo, entrega e confirmação no provedor, workers, cron, DNS/TLS, logs, opt-out, handoff e retomada. A referência histórica da Veddi descreve as condições daquele ambiente. [Homologação Veddi](HOMOLOGACAO_VEDDI.md)

O wizard entrega revisão e rascunho com acesso aos controles existentes. Ainda faltam persistir e validar as transições de homologação e ativação, medir qualidade da base com perguntas reais e tempo de implantação e concluir as entregas do roteiro de templates, conectores e métricas comerciais. [Plano de agência](../auditoria-plano-zapleads-agencia.md)
