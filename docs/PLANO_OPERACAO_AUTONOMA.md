# Plano de operação autônoma do ZapLeads

Data: 11/12/2026.

## Resultado esperado

O sistema pesquisa oportunidades, valida contatos, prioriza leads, conduz conversas, acompanha interessados e agenda reuniões sem depender de alguém abrir o painel. Também verifica sua própria operação, detecta falhas, tenta recuperações seguras e entrega relatórios. Pessoas revisam amostras, resolvem exceções e fazem o fechamento comercial.

Este documento é um plano de evolução baseado no código inspecionado. Não comprova que serviços, credenciais, filas e agendadores estejam ativos em produção. Nenhuma automação foi ativada durante sua elaboração.

## Base existente e lacunas

| Área | Evidência no repositório | Evolução necessária |
| --- | --- | --- |
| Coordenação | `routes/console.php` agenda `autopilot:run` a cada dez minutos; `AutopilotService` busca e aborda | Supervisionar execução real e reconciliar trabalhos interrompidos |
| Pesquisa | Reposição de leads por tipo de cliente e ampliação de raio; importações mensais agendadas | Planejar estoque pela capacidade comercial e avaliar qualidade por origem |
| Validação | `LeadEnrichmentService` combina fontes, resolve contatos e chama pontuação | Tratar dados ambíguos sem bloquear a operação; controlar revalidação e custo |
| Abordagem | `OutreachService` centraliza pedidos; envio automático depende de configuração | Consolidar política de autonomia e revalidar condições no momento do envio |
| Conversas | `AutoRespondJob` conduz prospecção, limita respostas e solicita intervenção | Persistir posse da conversa e impedir disputa entre humano e robô |
| Agenda | `AvailabilityService` e `MeetingService` oferecem, reservam, movem e cancelam horários | Considerar compromissos externos quando usados e preparar passagem para fechamento |
| Saúde do canal | `ChannelHealthService` pausa prospecção e notifica por e-mail | Distinguir falha técnica recuperável de pausa que exige revisão humana |
| Testes | `AutonomousFlowTest` cobre busca até reunião; existe simulador isolado | Executar verificações recorrentes sem tela, com alertas e histórico |
| Experimentos | `AngleExperiment` distribui variantes por respostas | Medir também interesse, reuniões realizadas e resultado comercial |

O painel identifica ausência de rodada há trinta minutos. Esse diagnóstico precisa virar alerta automático fora da tela. O Docker Compose inspecionado fornece o banco da Receita; não comprova supervisão da aplicação em produção.

## Contrato de autonomia

A configuração inicial define público, regiões, oferta, fatos comerciais permitidos, agenda, orçamento e limites de contato. Dentro desse contrato, a rotina não pede aprovação por lead.

| Decisão | Comportamento proposto |
| --- | --- |
| Buscar, enriquecer, pontuar e eliminar duplicatas | Automático, com origem e evidência registradas |
| Enviar abordagem e acompanhamentos | Automático apenas para contatos elegíveis e dentro da política configurada |
| Escolher variantes previamente aprovadas | Automático, dentro de limites de experimento |
| Responder dúvidas sobre oferta e qualificar interesse | Automático, usando informações verificadas da empresa |
| Agendar, remarcar e cancelar reunião | Automático, com confirmação do interessado e disponibilidade real |
| Recuperar falha temporária | Automático, com tentativas limitadas e prevenção de duplicidade |
| Alterar preço, conceder desconto excepcional, assumir compromisso contratual ou fechar venda | Humano |
| Aumentar orçamento, trocar política comercial ou publicar código produzido por IA | Exige revisão humana |
| Retomar canal pausado por qualidade, bloqueio ou excesso de recusas | Exige revisão humana |

Autonomia comercial e manutenção de software são escopos diferentes. O sistema pode testar sua operação e sugerir correções; mudanças de código passam por testes e revisão antes de publicação.

## Fluxo contínuo

1. Ler limites, saúde dos canais, orçamento disponível, estoque de leads e vagas da agenda.
2. Buscar oportunidades quando faltar estoque qualificado para a capacidade prevista.
3. Normalizar e deduplicar contatos, enriquecer dados e registrar fontes e confiança.
4. Separar contatos aptos, descartados e ambíguos. Dúvidas secundárias não bloqueiam todos os demais leads.
5. Gerar e validar mensagem. Agendar envio e conferir novamente elegibilidade, limites e pausas antes de enviá-la.
6. Receber respostas, interromper cadência anterior, qualificar interesse e conduzir a conversa.
7. Reservar horário confirmado, enviar lembrete e preparar resumo para quem fará o fechamento.
8. Registrar resultado comercial informado pela equipe e usar esse resultado nas métricas.
9. Verificar funcionamento, recuperar falhas permitidas e consolidar relatório e exceções.

A busca deve acompanhar a capacidade de atendimento. Agenda cheia reduz novas abordagens e oferece horários futuros dentro do horizonte autorizado. Falta de leads não autoriza expandir território ou orçamento além do contrato inicial.

## Fase 1 — Operação independente do navegador

Objetivo: manter tarefas funcionando e avisar quando deixarem de funcionar.

- Inventariar ambiente de produção: agendador, filas efetivamente usadas, banco, cache, e-mail, armazenamento e credenciais.
- Supervisionar processos de fila e reiniciar processos que encerrem inesperadamente.
- Registrar início, término, resultado e erro de cada execução por empresa. A última tentativa não deve parecer uma execução bem-sucedida.
- Monitorar atraso das filas, trabalhos com falha, disponibilidade dos provedores, atualização das bases e vencimento das credenciais quando verificável.
- Criar alerta proativo para piloto ativo sem rodada concluída por trinta minutos, com supressão de alertas repetidos.
- Usar verificação externa à aplicação para detectar aplicação ou agendador totalmente parados. O alerta não pode depender apenas da fila que falhou.
- Documentar e testar backup e restauração do banco e dos arquivos necessários.

Aceite: fechar o navegador não interrompe a rotina. Interromper um processo de fila resulta em reinício supervisionado. Parar o agendador gera alerta independente, em exercício controlado.

## Fase 2 — Supervisão e recuperação automática

Objetivo: nenhuma falha transitória deixar trabalho esquecido ou provocar ação duplicada.

- Evoluir `AutopilotService` com um supervisor de estado; preservar serviços existentes e suas validações.
- Persistir execução por empresa com tarefa, motivo, estado, tentativas, próxima tentativa e identificador de correlação.
- Reconciliar buscas, enriquecimentos, rascunhos e notificações sem progresso. A regra atual de ignorar buscas antigas não substitui recuperar seu estado.
- Repetir falhas temporárias com espera crescente e limite. Falhas permanentes seguem para exceções.
- Antes de repetir envio com resultado desconhecido, consultar comprovante do provedor quando disponível. Não reenviar cegamente.
- Garantir idempotência por ação e empresa; proteger também webhooks repetidos e reservas concorrentes.
- Implementar pausa geral que bloqueie novas ações e ações já aprovadas ainda não executadas. Hoje desligar o piloto não cancela envios aprovados.
- Reservar orçamento antes de chamadas pagas concorrentes e reconciliar custo após a execução.
- Separar orçamento de aquisição e reserva limitada de atendimento. Hoje o teto do piloto não limita respostas a interessados.

Aceite: simular timeout, provedor indisponível, trabalho interrompido e webhook repetido. Recuperar sem duplicar contato, reunião ou cobrança interna de uso.

## Fase 3 — Prospecção e qualificação por política

Objetivo: obter oportunidades adequadas sem revisão individual de toda abordagem.

- Consolidar configuração de piloto, envio automático, robô e agenda em uma ativação guiada, com verificação de pré-requisitos.
- Definir estoque desejado de leads qualificados e consumo diário conforme vagas e limites. Manter os limites atuais até medir desempenho.
- Preservar validação de telefone, evidências, opt-out, deduplicação e isolamento por empresa.
- Criar classificação explícita: apto, descartado, ambíguo e aguardando revalidação. Número válido não comprova identidade do decisor.
- Manter dados conflitantes fora da abordagem automática quando o conflito afetar destinatário ou personalização.
- Registrar motivo de cada decisão e adiar reprocessamento caro de dados recentes.
- Validar toda mensagem antes do envio, impedindo fatos inventados, promessas sem respaldo e contatos fora da política configurada.
- Priorizar exceções por impacto. Divergência de dado secundário não deve consumir atenção antes de um interessado aguardando resposta.

Aceite: o sistema repõe estoque, aborda somente contatos elegíveis e apresenta evidências para decisões amostradas, sem revisão obrigatória de cada mensagem.

## Fase 4 — Conversa, agenda e passagem para fechamento

Objetivo: entregar reunião com contexto e responsável definido.

- Persistir modo da conversa: robô, aguardando humano, humano ou encerrada. Conferir o modo novamente antes de cada resposta automática.
- Ao solicitar intervenção, interromper respostas comerciais automáticas até devolução explícita ao robô. A pessoa pode responder sem disputa.
- Definir perguntas de qualificação conforme oferta: necessidade, contexto atual, responsável pela decisão e momento de compra.
- Agendar somente com concordância do interessado. Validar disponibilidade novamente no momento da reserva.
- Se a equipe usa calendário externo, integrar leitura de indisponibilidade e sincronização de alterações. Arquivo ou assinatura ICS não comprova sincronização bidirecional.
- Cobrir confirmação, remarcação, cancelamento e lembrete com testes de concorrência e fuso horário.
- Entregar dossiê: empresa, contato, origem, necessidade, objeções, histórico, horário e próximo passo.
- Pedir resultado após reunião: realizada, ausência, proposta, ganho ou perdido. Automatizar registro quando houver fonte confiável desse resultado.
- Propor recuperação de ausência dentro de cadência limitada e permitida.

Aceite: conversa de teste chega a reunião sem intervenção; responsável recebe contexto. Conflito de horário não gera confirmação falsa. Entrada humana suspende o robô.

## Fase 5 — Validação e testes recorrentes

Objetivo: testar rotina comercial, comportamento da IA e funcionamento técnico sem depender de abrir o simulador.

- Executar testes determinísticos a cada mudança, incluindo `AutonomousFlowTest`, agenda, isolamento, pausas, limites e opt-out.
- Criar execução do simulador por comando, reaproveitando seu isolamento de banco e provedores. Não pressupor que essa interface já exista.
- Rodar diariamente cenário sintético de busca até reunião, com contatos fictícios e nenhum envio real.
- Manter casos de IA para recusa, ambiguidade de data, pedido de humano, instrução maliciosa recebida e tentativa de obter preço inexistente.
- Separar testes com IA simulada dos testes com IA real; estes têm orçamento próprio, pois o simulador atual usa chamadas pagas.
- Verificar produção com sondas de baixo impacto. Testes sintéticos isolados não comprovam entrega real do provedor nem saúde da fila.
- Fazer teste real de entrega somente com destinatário de teste autorizado e frequência limitada.
- Alertar regressões e impedir expansão de volume quando testes críticos falharem.
- Testar variantes comerciais com hipótese, amostra mínima e critérios definidos antes da execução. Não declarar vencedor com dados insuficientes.
- Evoluir a métrica atual de resposta para resposta interessada, reunião realizada e custo por oportunidade qualificada.

Aceite: falha inserida em cenário crítico gera reprovação e alerta. Testes isolados não enviam mensagens a leads reais. Experimentos ficam dentro do orçamento.

## Fase 6 — Revisão periódica por exceção

Objetivo: entregar informação suficiente para supervisão sem inspeção diária do painel.

- Enviar resumo diário por e-mail, usando o canal de notificação já existente. Permitir resumo semanal após estabilização.
- Informar leads encontrados e qualificados, abordagens, respostas interessadas, reuniões, gastos, falhas e exceções pendentes.
- Separar resumo de rotina de alertas urgentes. Falha total, interessado sem atendimento e conflito comercial não esperam revisão semanal.
- Incluir uma lista única de exceções com prioridade, motivo, evidência, prazo e ação possível.
- Amostrar conversas e decisões para revisão semanal, incluindo casos descartados e mensagens recusadas pelo validador.
- Medir qualidade por origem, segmento e variante, preservando histórico da política usada.
- Entregar resumo antes de cada reunião e registrar o retorno comercial da equipe.

Aceite: em semana sem exceções críticas, a equipe acompanha a operação pelo resumo e pela agenda, sem precisar abrir o painel diariamente.

## Ordem de execução e liberação

1. **Confiabilidade:** fases 1 e 2. Concluir supervisão, recuperação, orçamento e pausa antes de ampliar autonomia.
2. **Operação comercial:** fases 3 e 4. Consolidar configuração, qualificação e passagem humana.
3. **Verificação contínua:** fase 5. Adicionar testes críticos junto de cada fase; finalizar execução recorrente antes da liberação ampla.
4. **Supervisão periódica:** fase 6. Relatório mínimo e alertas começam na fase 1; consolidar experiência ao final.

Liberar por etapas: simulação isolada, piloto de uma empresa com limites baixos e expansão gradual. Proposta de observação inicial: sete dias consecutivos, com critérios críticos atendidos. Esse período não comprova sozinho eficácia comercial ou relevância estatística.

Critérios críticos: nenhum envio indevido nos cenários de pausa e opt-out; nenhuma duplicação nos cenários de repetição; nenhuma confirmação de horário não reservado; limites financeiros respeitados nos testes de concorrência; alerta independente quando a operação para.

Metas comerciais e percentual de conversas resolvidas automaticamente devem ser definidos após obter uma linha de base. A revisão inicial pode ser diária e passar a semanal conforme estabilidade comprovada.

## Trabalho humano restante

- Configuração inicial de oferta, público, agenda e limites.
- Revisão periódica de relatório, amostras e desempenho comercial.
- Atendimento de exceções urgentes quando notificadas.
- Reunião final, negociação excepcional, proposta e fechamento.

Primeira entrega recomendada: supervisão independente, alerta de execução parada, recuperação de tarefas e resumo automático. Isso remove a necessidade de abrir o sistema para descobrir se ele continua funcionando.

## Limites desta análise

Foram inspecionados arquitetura, piloto, enriquecimento, respostas, agenda, notificações, simulador e testes existentes. Não houve auditoria completa, inspeção de produção nem execução dos testes. O plano não altera configurações, código funcional ou a mudança preexistente em `.env.example`.


## Implementação e validação — 11/12/2026

O núcleo foi implementado e possui testes determinísticos para histórico de execução, sonda privada, orçamento reservado, recuperação limitada, pausa geral, controle humano da conversa, relatório periódico e autoteste diário isolado. A instalação e seus limites estão em [OPERACAO_AUTONOMA.md](OPERACAO_AUTONOMA.md).

A suíte também exercita o funil existente de pesquisa até reunião. Os novos testes verificam isolamento por empresa, entrega incerta sem reenvio, rascunho duplicado, agenda, recuperação, limites separados, falha de chamada paga, configuração pelo painel e ida e volta da migração. O autoteste foi executado no ambiente local e passou nas seis verificações. A sonda identificou ausência de heartbeat do agendador e dos workers; a instalação de processos contínuos e do monitor externo ainda é necessária.

Permanecem como integrações específicas: calendário externo, entrega real com contato autorizado, conciliação de fatura e otimização de variantes pelo resultado comercial. O teste diário não usa IA real, não comprova entrega externa e não substitui esses exercícios. Pesquisa web com ferramentas de IA não roda no modo com orçamento reservado; o manual de operação explica essa restrição.
