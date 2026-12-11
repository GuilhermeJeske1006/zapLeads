# Plano de evolução da prospecção autônoma

Data: 11/12/2026. Estado: melhorias de código implementadas e verificadas localmente. Aceites externos e calibração comercial continuam pendentes; consulte [o registro de execução](VALIDACAO_EVOLUCAO_PROSPECCAO.md).

## Objetivo

Tornar a operação mais simples de entender, mais segura para executar e mais eficaz em gerar reuniões qualificadas. Toda oportunidade ativa deve ter estado claro, evidências, responsável e próxima ação. A automação deve explicar por que agiu, por que aguardou ou por que pediu ajuda.

## Evidências e limites da análise inicial (antes da implementação)

- Inspecionados três eixos: aquisição e qualificação; abordagem, conversa e retornos; supervisão e medição do funil.
- Código considerado inclui alterações ainda não commitadas. Este plano não altera essas implementações.
- Validação executada: **102 testes, 382 assertions, todos aprovados**. Grupo: `AutonomousFlowTest`, `AutonomousOperationsTest`, `AutopilotTest`, `ContactScoringTest`, `LeadScoringTest`, `FollowUpCadenceTest`, `ScheduledCallbackTest`, `ReferralTest` e `FunnelReportTest`.
- A suíte usa SQLite em memória, fila síncrona e integrações simuladas. Ela não comprova concorrência entre workers, entrega externa, qualidade da IA real ou conversão comercial.
- `php artisan operations:health` retornou `healthy: false`: sem heartbeat de scheduler, `default` e `enrichment`; autoteste recente aprovado. Isso comprova falta desses sinais locais, não indisponibilidade de uma produção não acessada.
- A auditoria anterior e seu complemento registram correções de número errado, negação de identidade e canal desconectado. Preservar essas regressões; não tratar falhas antigas como pendentes.
- Não houve inspeção visual no navegador, auditoria completa de segurança nem acesso à produção. Achados de interface são propostas a validar com navegação.

## Diagnóstico do código

| Evidência | Implicação | Direção |
| --- | --- | --- |
| `Lead::isQualified()` exige fit mínimo e WhatsApp provável | Aptidão inicial não comprova interesse, papel do contato ou permissão de abordagem | Distinguir aptidão, elegibilidade e qualificação comercial |
| `LeadScoringService` combina fit 40%, contato 25%, dor 20% e proximidade 15% | Há base explicável; pesos ainda precisam de validação por resultado | Preservar decomposição e calibrar por segmento |
| `ContactResolverStep` preserva fontes antigas e usa confiança para escolher o contato | Há rastreabilidade parcial; antiguidade deve participar da elegibilidade | Revalidar dados vencidos antes de abordar |
| `AutopilotService` repõe estoque abaixo de um dia e bloqueia aquisição sem vagas internas | Evita excesso básico; demanda e capacidade ainda podem ser mais precisas | Planejar por capacidade, conversas abertas e conversão observada |
| `FollowUpCadence` usa intervalos de 48, 72 e 120 horas entre mensagens | Acompanhamento frio existe; intervalo fixo não representa todo contexto | Separar silêncio, interesse, retorno solicitado e pós-reunião |
| `CallbackService` persiste retornos, destinatário e evidência do número | Retorno solicitado já existe | Integrar ao acompanhamento unificado e testar conflitos |
| `FunnelReport` infere reunião por status do lead e mede respostas por template | Agendamento histórico pode desaparecer após mudança de status; resposta não equivale a interesse | Medir eventos persistentes e resultado comercial |
| `Meeting` já possui `done` e `no_show` | Existe base para acompanhar comparecimento | Integrar desfecho aos relatórios e à próxima ação |
| `phpunit.xml` usa `QUEUE_CONNECTION=sync` | Fluxo aprovado não valida execução distribuída | Acrescentar testes com fila persistente e processos separados |

## Fluxo desejado

1. Verificar prontidão operacional, política de contato, orçamento e capacidade comercial.
2. Buscar empresas dentro do público e território autorizados.
3. Deduplicar, enriquecer e registrar origem, data e confiança das evidências.
4. Classificar: apto para pesquisa, elegível para contato, aguardando validação ou descartado com motivo.
5. Abordar apenas destinatários elegíveis, com mensagem curta baseada em fatos verificados.
6. Interpretar resposta: recusa, contato errado, indicação, dúvida, interesse ou retorno solicitado.
7. Definir próxima ação e prazo; executar somente após revalidar bloqueios e contexto.
8. Agendar quando houver interesse confirmado e vaga reservada.
9. Registrar comparecimento, proposta, ganho ou perda; continuar acompanhamento permitido ou encerrar.
10. Consolidar resultados e exceções, sem exigir abertura constante do painel.

## P0 — Segurança e prontidão antes de ampliar volume

### 1. Prontidão operacional única

Unificar diagnóstico usado pelo painel, ativação e supervisor. Separar infraestrutura disponível, canal conectado e empresa comercialmente configurada. Mostrar o bloqueio e a ação necessária para resolvê-lo.

Validar instalação do Supervisor, filas persistentes, reinício após publicação, e-mail funcional e monitor externo. Não disparar recuperação de falhas históricas sem classificar a causa e verificar possível execução anterior.

**Aceite:** desligar cada processo em ambiente de teste produz alerta externo; reinício recupera progresso sem repetir contato. A tela distingue configuração incompleta de falha operacional. Definir prazo de alerta conforme heartbeat e intervalo do monitor.

### 2. Elegibilidade e permissão de contato

Centralizar uma decisão reutilizável para primeira mensagem, follow-up, indicação e retorno. A decisão deve retornar permissão ou bloqueio com código e evidências. Manter a revalidação imediatamente antes do envio.

Registrar autorização de comunicação com origem, data, destinatário, empresa, finalidade e revogação. Número público e WhatsApp provável não comprovam autorização. Indicação por terceiro não deve herdar permissão do indicador. Conferir regras específicas do provedor e da modalidade de integração.

A política oficial do WhatsApp exige opt-in; na Business Platform, também há regras de templates e janela de atendimento. Essas regras devem compor a elegibilidade, conforme integração utilizada. Fonte: [WhatsApp Business Messaging Policy](https://business.whatsapp.com/policy), consultada em 11/12/2026.

**Aceite:** impedir envio sem autorização exigida, após recusa, em conversa assumida por humano ou para número rejeitado. Testar cada bloqueio nos quatro caminhos de envio e entre empresas distintas.

### 3. Concorrência, integridade e entradas externas

Revisar garantias existentes de unicidade e transação antes de adicionar controles. Cobrir mensagem recebida repetida, dois workers, pausa entre geração e envio, disputa por horário e timeout após aceitação pelo provedor. Preservar revisão humana quando entrega for incerta.

Revisar assinatura e repetição de webhooks, isolamento por empresa, exposição de dados em logs e autorização das ações administrativas. Exercitar proteção HTTP existente contra endereços privados e redirecionamentos. Tratar textos de sites e mensagens como dados sem autoridade para mudar política ou executar ações.

**Aceite:** cenários concorrentes não duplicam envio nem reserva; conteúdo externo não altera preço, orçamento, destinatário ou permissão. Não presumir vulnerabilidade sem reprodução.

## P1 — Melhor qualidade de leads e abordagem

### 4. Separar qualidade da empresa, contato e interesse

Manter notas distintas para aderência ao público, confiabilidade do contato e interesse observado. Mostrar se cada conclusão é fato, hipótese ou informação desconhecida. Não chamar aptidão inicial de oportunidade comercial qualificada.

Regras determinísticas devem excluir território proibido, segmento incompatível e dados explicitamente inválidos. Dados ausentes devem gerar motivo de pendência; não devem ser inventados pela IA. Configurar critérios por segmento e oferta, com versão registrada.

**Aceite:** revisão humana de amostra estratificada por fonte e faixa de nota permite medir precisão, contato correto e motivo de descarte. Metas comerciais serão definidas após a linha de base.

### 5. Evidências recentes e enriquecimento progressivo

Registrar validade por tipo de dado e fonte. Revalidar telefone antes do primeiro contato quando a evidência estiver vencida. Manter conflitos visíveis em vez de substituir silenciosamente o responsável. Distinguir mesmo telefone, mesma empresa e filiais na deduplicação.

Enriquecer em etapas: fontes locais e dados baratos; validações adicionais apenas para candidatos promissores ou ambiguidades relevantes. Reaproveitar dados dentro do prazo autorizado. Medir custo incremental por lead elegível e por reunião realizada.

**Aceite:** telefone vencido exige revalidação; conflito de identidade impede abordagem automática; duplicatas não recebem contatos paralelos. Comparar custo e qualidade antes/depois na mesma origem e segmento.

### 6. Prospecção consultiva, curta e verificável

Definir playbook por segmento: problema provável, evidência disponível, benefício permitido e pergunta de baixa fricção. Usar uma pergunta por mensagem. Confirmar papel do interlocutor antes de assumir que é decisor. Não transformar avaliação pública ou ausência de site em diagnóstico afirmativo.

Qualificar progressivamente necessidade, processo atual, participação na decisão e momento de compra. Evitar interrogatório e agendamento prematuro. Identificar claramente a empresa; as regras de concisão do gerador não podem impedir identificação necessária.

Testar duas variantes por vez, mantendo segmento e condições comparáveis. Usar interesse confirmado e comparecimento como resultados principais; resposta negativa não deve premiar uma variante. Não automatizar aumento de volume por taxa de resposta.

**Aceite:** conjunto revisado de conversas em português e espanhol cobre recepção, decisor, indicação, dúvida, recusa e ambiguidade. Mensagens não inventam fatos, números, preços ou promessas.

## P1 — Acompanhamento automático sem oportunidades esquecidas

### 7. Próxima ação explícita e responsável

Criar visão unificada sobre cadência, callbacks, reuniões e passagem humana. Cada oportunidade ativa deve ter ação, prazo, destinatário, responsável e motivo. Aproveitar registros existentes; não criar uma segunda fila concorrente.

Separar: sem resposta; conversa com interesse; retorno solicitado; reunião marcada; proposta em análise; ausência na reunião. Uma nova resposta deve reconciliar tarefas anteriores. Horário ambíguo exige esclarecimento. Transferência humana exige responsável e prazo de atendimento.

**Aceite:** nenhuma oportunidade ativa fica sem próxima ação ou justificativa de espera. Recusa cancela tarefas incompatíveis. Retorno remarcado invalida o anterior. A retomada após indisponibilidade trata tarefas vencidas pela política, sem disparar todas de uma vez.

### 8. Agenda, comparecimento e fechamento

Preparar resumo com contexto, fatos confirmados, dúvidas, contato, próximo passo e link para conversa. Coletar desfecho da reunião; não presumir presença pelo horário passado. Tratar ausência e proposta parada com cadências próprias, dentro da permissão existente.

Se a equipe usa calendário externo, integrar consulta de conflitos antes de prometer disponibilidade. Até essa integração, informar claramente o alcance da agenda interna.

**Aceite:** reserva concorrente, cancelamento, remarcação, lembrete e retomada após ausência possuem testes. O resumo não promove hipótese a fato e o fechamento registra motivo de perda ou valor ganho.

## P2 — Sistema mais conciso e gestão por resultado

### 9. Painel orientado à decisão

Validar no navegador um painel com três áreas: operação e bloqueios; funil e resultados; pendências que exigem ação. Cada lead deve mostrar estado, motivo, confiança, última interação e próxima ação. Detalhes técnicos ficam acessíveis sob demanda.

Reduzir configurações repetidas entre piloto, bot, envio e agenda. Uma política central deve alimentar telas e serviços. Preservar diferenças necessárias entre orçamento de aquisição e atendimento, bem como controles por canal.

**Aceite:** usuário identifica se a operação funciona, por que um lead está parado e o que precisa fazer. Validar desktop, celular e navegação por teclado antes de consolidar mudanças visuais.

### 10. Métricas e relatórios confiáveis

Registrar marcos persistentes do funil, sem depender apenas do status atual. Aproveitar tentativas, respostas e reuniões já existentes; adicionar eventos apenas onde faltar histórico. Vincular origem, campanha, segmento, versão da política e variante.

Medir contato correto, interesse positivo, reunião marcada, comparecimento, proposta, ganho, perda e custo. Separar números absolutos e taxas com denominador explícito. Comparar coortes maduras para evitar favorecer campanhas recentes.

Relatório diário ou semanal deve informar resultados, custos estimados, exceções e decisões pendentes. Alertas urgentes precisam de prazo e escalonamento; agrupar eventos repetidos para evitar ruído. Calibrar limites de qualidade com volume mínimo e contexto.

**Aceite:** mudar lead para descartado não apaga reunião histórica. Recusa não conta como interesse. Relatório reconcilia com registros de origem e distingue custo estimado de fatura conciliada.

## Validação do fluxo completo

| Camada | Cenários mínimos | Evidência exigida |
| --- | --- | --- |
| Regressão determinística | Busca até reunião, permissão, identidade, pausa, orçamento, isolamento, indicação e retorno | Testes reproduzíveis com dados isolados |
| Execução assíncrona | Fila persistente, dois workers, jobs repetidos, processo morto e retomada | Histórico prova ausência de duplicidade e perda |
| IA real em sandbox | Fatos conflitantes, pressão por desconto, instrução maliciosa, datas ambíguas, português e espanhol | Conjunto versionado, revisão humana e custo limitado |
| Integrações reais controladas | Número autorizado, webhook público, envio, resposta, callback, agenda e alerta | Evidência do provedor, aparelho destinatário e banco |
| Operação prolongada | Reinício, queda do provedor, orçamento esgotado, canal pausado e agenda cheia | Monitor externo e trilha de recuperação |
| Qualidade comercial | Amostra por origem, segmento, nota e variante | Contato correto, interesse, comparecimento e custo |

Falhas críticas bloqueiam ampliação: envio contra bloqueio, vazamento entre empresas, duplicidade, horário confirmado sem reserva ou gasto além da política testada. Testes reais usam somente destinatários autorizados. Esta etapa requer ambiente preparado; não foi executada nesta análise.

## Sequência de entrega

1. **Base segura:** prontidão única, elegibilidade, evidência de autorização e testes concorrentes. Dependência para qualquer expansão.
2. **Leads melhores:** classificação, validade dos dados, deduplicação e enriquecimento progressivo. Definir linha de base por segmento.
3. **Acompanhamento completo:** próxima ação, retornos, passagem humana, comparecimento e proposta.
4. **Medição e clareza:** eventos de funil, experimentos por resultado, relatório e simplificação do painel.
5. **Liberação gradual:** sandbox; integrações controladas; piloto de uma empresa com limites baixos; expansão após critérios atendidos.

Executar testes críticos em cada entrega. Usar sete dias como janela inicial proposta de observação técnica, sem interpretar esse prazo como prova de eficácia comercial. Dimensionar duração e amostra comercial pela frequência real dos eventos.

## Entregáveis e acompanhamento

Cada entrega deve incluir mudança revisável, migração quando necessária, testes de aceite, evidência de execução, métrica afetada e procedimento de reversão. Registrar responsáveis técnicos e comerciais antes da execução.

Prioridade de resultado: **nenhum envio indevido; nenhuma oportunidade ativa sem acompanhamento; maior proporção de contatos corretos e reuniões realizadas por custo**. Metas percentuais dependem da linha de base; este plano não promete conversão sem dados.

Referências internas: [operação atual](OPERACAO_AUTONOMA.md), [plano anterior](PLANO_OPERACAO_AUTONOMA.md), [auditoria](auditorias/2026-12-11/RELATORIO.md) e [correções verificadas](auditorias/2026-12-11/AJUSTES.md).
