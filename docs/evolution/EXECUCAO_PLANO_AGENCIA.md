# Execução do plano de agência ZapLeads

Baseline em `main` no commit `b6850bc`. O script `scripts/backup-sqlite.php` gerou uma cópia privada do SQLite local e confirmou a integridade. Os testes usaram dados sintéticos e clientes falsos de IA e WhatsApp. Nenhuma flag foi ativada no ambiente operacional.

| Entrega | Evidência |
| --- | --- |
| R1 · Atribuição de agente | O teste força duas decisões a partir de instâncias concorrentes da conversa. Antes da correção, a segunda devolvia o agente 2 enquanto a conversa mantinha o agente 1. Ambas agora usam o ID persistido. A interlevação é reproduzida de forma determinística em SQLite. |
| Resposta única e piloto | O teste entrega o webhook WuzAPI assinado duas vezes, repete o job da mesma mensagem e verifica uma chamada ao modelo, um envio simulado e a resposta no painel Livewire. Um recibo simulado passa pelo webhook e permite avançar de piloto para ativo. |
| R2 · Limites e fallback | Quota atingida, reserva diária negada e kill switch levam ao handoff com motivo em `audit_logs`. Falhas temporárias podem usar o legado se os limites permitirem. Custo e motivo são vinculados ao run no ledger. |
| Overture e prospecção | O teste do funil importa uma fixture com release fixada e relógio controlado. A suíte cobre cadência, agendamento, opt-out e handoff. |
| Isolamento | A suíte exercita dois tenants, sessão e domínios, jobs, canais, Livewire, conhecimento, ferramentas e autorização de broadcast. |
| Briefing e rascunho | A prévia precede a confirmação. O teste altera o nome da empresa na prévia e confirma bot e motor desligados, versões em rascunho, domínio pendente e checklist no wizard. |
| Projeto por empresa | O Estúdio acompanha `draft → review → tested → ready → pilot → active`. A prova de simulação usa a versão aprovada e perde validade se a configuração mudar. O wizard manual oferece criação em rascunho como opção. |
| Templates e replicação | Atendimento genérico, imobiliária e distribuidora têm cenários de teste. O manifesto JSON versionado replica agentes, workflows e campos mantendo as personalizações do destino. Credenciais, canais, bases de conhecimento e dados operacionais ficam fora do pacote. Revise o texto exportado antes de compartilhá-lo. |
| Ferramentas e diagnóstico | A área de integrações oferece modelos de ferramentas para CRM, estoque, agenda, orçamento e encaminhamento. Configure o endpoint, associe a integração da empresa e teste no sandbox da API. O detalhe da execução do workflow mostra etapas, estados, motivo da pausa e dados de ferramentas com redação. |
| Resultados e custos | A aba Projeto do Estúdio mostra leads qualificados, reuniões, tempo de resposta, handoff, falhas e custo por resultado. A janela começa na data mais recente entre o início do piloto e 30 dias atrás. A página de operações mantém custos de implantação e consumo recorrente em registros separados. |

A quota mensal consulta custos já registrados. Uma chamada pode ultrapassar o saldo mensal antes de o custo ser conhecido. A partir daí, o atendimento bloqueia novas chamadas, inclusive fallback. Para empresas no piloto de custos, a proteção diária existente reserva o máximo estimado antes da chamada paga.

## Validação local

- Suíte completa com PHPUnit e DB de teste. Passaram 877 testes e 4.172 asserções.
- Build com `npm run build`.
- Migrações de vínculo de mensagem e de projetos aplicadas, revertidas e reaplicadas em SQLite descartável. O ciclo de projetos confirmou a remoção da tabela e `PRAGMA integrity_check = ok` após reaplicar.

## Implantação e rollback

Aplique as migrações aditivas de `messages.reply_to_message_id` e `agency_projects` antes de executar a versão atualizada dos workers. Aplique, reverta e reaplique em uma cópia isolada antes de promover para o ambiente do piloto. A chave da mensagem impede reenvio automático quando um worker cai depois de registrar a resposta. Nessa situação, verifique no provedor se a mensagem saiu antes de tentar um envio manual.

Para pausar um projeto, use **Voltar para revisão**. O atendimento e o motor da empresa ficam desligados, e a prova da simulação precisa ser refeita. Para reverter o código, pause primeiro o atendimento dos projetos afetados, volte os commits e recarregue os workers. Preserve as migrações para manter o histórico das respostas e dos projetos. [Guia de migração](MIGRATION.md)

## Homologação do piloto

1. Revise briefing, marca, textos, base de conhecimento e política de tratamento de dados com o responsável da empresa. Registre o início do onboarding e acompanhe o tempo gasto até a ativação.
2. No Estúdio, rode os cenários do template e perguntas reais aprovadas pela empresa. Compare resposta, fontes e resultado esperado. Publique a versão aprovada e os fluxos necessários.
3. No ambiente de destino, valide o canal de teste, o scheduler, os workers, DNS/TLS quando aplicável, opt-out, handoff e logs. Use `php artisan operations:health` para verificar os heartbeats e o autoteste. Combine o canal de suporte e o responsável pelo escalonamento.
4. Selecione um único canal e um telefone de teste. Durante o piloto, o atendimento automático requer uma mensagem de entrada registrada desde o início do piloto e vinculada ao contato e canal autorizados. Confirme entrega ou leitura da resposta da versão aprovada antes de ativar.
5. Simule uma interrupção e confirme a pausa, o handoff e a retomada controlada. Em caso de falha, volte o projeto para revisão e confira o status da última resposta no provedor antes de reenviar manualmente.

O teste local usa WuzAPI e IA simuladas. Ainda dependem do ambiente do cliente a homologação com o canal e domínio reais, os contratos e o monitoramento das APIs de CRM/ERP, a qualidade da base com perguntas reais, a medição de tempo e custo de onboarding e o segundo piloto. Alertas adicionais de variação de custo e taxa de falhas em ferramentas seguem pendentes. A cobrança externa depende de decisão explícita. [Plano de agência](../auditoria-plano-zapleads-agencia.md) [Homologação Veddi](HOMOLOGACAO_VEDDI.md) [Runbook de operação](OPERATIONS_RUNBOOK.md)
