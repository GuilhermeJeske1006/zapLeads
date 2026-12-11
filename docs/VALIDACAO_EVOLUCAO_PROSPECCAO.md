# Execução e validação da evolução da prospecção

Data: 11/12/2026. Ambiente: workspace local. Alterações anteriores preservadas; sem publicação em produção.

## Entregas

- Elegibilidade centralizada e revalidada na entrega: autorização por empresa, número e finalidade; revogação, validade, identidade ambígua, contato antigo, pausa e atendimento humano.
- Autorizações com origem e evidência explícitas. Número público e indicação de terceiro não concedem autorização automaticamente. Mensagens automáticas antigas sem finalidade exigem revisão.
- Retornos solicitados separados da prospecção. Destinatário diferente exige autorização própria. Retornos atrasados mais de 24 horas não são enviados automaticamente.
- Lembretes vinculados à reunião; cancelamento após enfileiramento bloqueia a entrega.
- Prontidão operacional com heartbeats, autoteste, fila persistente, configuração de e-mail e token de monitoramento. Autopiloto bloqueado quando infraestrutura obrigatória não está pronta.
- Histórico persistente de interesse, reunião, comparecimento, proposta e ganho. Mudanças posteriores de status preservam os resultados registrados.
- Próximas ações com responsável, prazo e conclusão documentada. Concluir uma pendência exige definir a próxima data. Reconciliação periódica evita tarefas duplicadas e encerra tarefas de oportunidades terminadas.
- Painel com resultados dos últimos 30 dias, custo estimado, prontidão e pendências paginadas. Dossiê distingue aderência, confiança do contato, interesse confirmado e bloqueio.
- Experimentos usam resultados comerciais de coortes com pelo menos sete dias e amostra mínima por variante. Resposta isolada não comprova interesse.
- SQLite configurado com WAL, espera de escrita e transações IMMEDIATE após reproduzir disputa entre workers.

## Verificação

- Suíte completa: **598 testes, 2.146 assertions**, aprovada após as alterações finais de código.
- Build: `npm run build`, aprovado.
- `git diff --check`, aprovado.
- Concorrência com dois processos reais, fila e cache persistentes em SQLite temporário: mensagem duplicada, autorização revogada e heartbeats; cinco execuções consecutivas aprovadas após a correção de escrita concorrente. Provedor simulado.
- Autoteste operacional: entrega, duplicata, transferência humana, retomada humana, reunião e pausa; seis verificações aprovadas. Sandbox isolado e provedor simulado.
- Navegação autenticada no painel e dossiê. Painel HTTP 200 em 390, 768 e 1.440 pixels, sem rolagem horizontal. Capturas locais em `/tmp/zapleads-prospecting-*.png`.
- Testes incluem isolamento entre empresas, expiração, evidência inválida, revogação após enfileiramento, takeover, cancelamento de reunião, atraso de retorno, reconciliação idempotente e preservação do histórico.

## Banco local

Backup SQLite consistente e verificado em `/tmp/zapleads-before-quality-migration-20261211.sqlite`, antes da migração `2026_12_11_000004_add_prospecting_quality_controls.php`.

Migração aplicada. Executados `opportunities:backfill` e `opportunities:reconcile`. A reconciliação inicial criou 595 pendências no banco local, inclusive validações de autorização do estoque existente; esse volume representa trabalho pendente, não leads comercialmente qualificados. Nenhuma autorização real foi concedida durante a implantação. Nenhuma mensagem real foi enviada pelos testes.

## Aceites que dependem do ambiente operacional

`operations:health` continua com `healthy: false`: scheduler e workers `default` e `enrichment` sem heartbeat; autoteste recente saudável. Não foram iniciados processos contínuos sobre campanhas reais para produzir sinais artificiais de saúde.

Antes de operação contínua, validar os processos de produção, reinício, recebimento externo de alertas e credenciais dos provedores. Configuração de e-mail não comprova entrega. O teste com fila persistente comprova concorrência local, sem comprovar entrega no WhatsApp real nem resolver a incerteza de timeout após aceitação pelo provedor.

Agenda continua interna. Integração com calendário externo e capacidade real da equipe dependem de implantação e validação próprias. Qualidade da IA, precisão por segmento, pesos do score e melhora de conversão exigem amostra comercial acompanhada. Não foi feita auditoria completa de segurança nem aceite em produção. Esses itens do plano permanecem abertos.
