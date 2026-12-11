# Auditoria do fluxo autônomo — 11/12/2026

> Atualização: as falhas de código abaixo foram corrigidas e testadas. Veja [ajustes e validação](AJUSTES.md). O texto original foi preservado como registro da auditoria inicial; os logs `*-after-fixes` registram o resultado após as correções. A operação real continua dependendo dos pré-requisitos externos descritos no complemento.

**Conclusão: o código executa o funil principal em testes, mas o ambiente local não está operando de forma totalmente automática. Dois cenários adicionais de identidade falharam. Não recomendo liberar operação sem supervisão antes das correções e da validação operacional.**

## Escopo e método

Aplicadas as skills `investigate-first` e `verify-and-stop`: investigação antes de alteração, critérios verificáveis e distinção entre teste aprovado e operação real. Revisados agendador, filas, prospecção, enriquecimento, envio, indicação de contato, respostas, agenda e controles operacionais.

Auditado o estado atual do workspace, incluindo alterações preexistentes ainda não commitadas. Nenhum código de produto foi alterado. Não foram ativadas campanhas, iniciados workers nem enviadas mensagens reais. O banco operacional foi consultado sem alterações; testes usaram SQLite isolado e provedores simulados. O teste sintético diário foi exercitado pela suíte, não executado novamente sobre o ambiente operacional.

## Resultados executados

| Verificação | Resultado | Evidência |
|---|---|---|
| Suíte dirigida ao fluxo solicitado | 151 testes, 606 assertions; todos passaram | [focused.log](evidencias/focused.log) |
| Suíte completa existente | 549 testes, 1.941 assertions; todos passaram | [full.log](evidencias/full.log) |
| Três cenários adicionais da auditoria | 1 passou; 2 falharam; 7 assertions | [probes.log](evidencias/probes.log) |
| Saúde operacional local | `healthy: false` | [health.json](evidencias/health.json) |
| Configuração e estado agregado local | Operação completa desativada nas quatro empresas | [local-snapshot.json](evidencias/local-snapshot.json) |

Os 151 testes dirigidos integram os 549 da suíte completa. São 552 cenários distintos considerando as três provas adicionais, dos quais 550 passaram e dois falharam.

Comandos executados:

```sh
php vendor/bin/phpunit --filter 'AutonomousFlowTest|AutonomousOperationsTest|AutopilotTest|ReferralTest|MeetingTest|OptOutTest|TwilioWebhookTest|WuzapiWebhookTest|ProspectingServiceTest|OutreachServiceTest'
php vendor/bin/phpunit
php artisan operations:health
php artisan schedule:list
```

Os cenários adicionais foram executados inicialmente em `/tmp`. A reprodução está preservada neste relatório:

```sh
php vendor/bin/phpunit docs/auditorias/2026-12-11/evidencias/ReferralAuditProbeTest.php --filter test_audit
```

Esse comando deve continuar mostrando duas falhas enquanto os comportamentos descritos abaixo não forem corrigidos. O arquivo fica fora de `tests/` e não altera a descoberta da suíte padrão.

## Comportamentos comprovados em testes

| Etapa | Resultado e limite |
|---|---|
| Buscar leads automaticamente | Passou, inclusive partindo de base vazia e evitando locais já conhecidos. Fonte local de locais e IA simulada nos testes de fluxo. |
| Enriquecer e escolher contato | Passou na suíte existente: extração, normalização, pontuação e verificação de WhatsApp. |
| Gerar e enviar primeira mensagem | Passou, respeitando envio automático, limites, horários e bloqueios. |
| Receber e responder | Passou com webhook assinado, isolamento entre empresas, rajadas de mensagens e transferência humana. |
| Receber indicação de outro número | Passou para texto, cartão de contato e número sem DDD. O contato é normalizado, verificado e pontuado. |
| Enviar automaticamente ao número indicado | Prova adicional passou: indicação, geração, aprovação automática, execução do job de envio e requisição ao número correto. IA e WuzAPI simulados. |
| Número indicado sem WhatsApp | Passou: não gera abordagem para esse contato. |
| Confirmar responsável | Correspondência de nome passou nos casos existentes, mas não oferece validação robusta de identidade; ver falha abaixo. |
| Marcar reunião | Passou no fluxo da base vazia até webhook e reunião persistida. Também passaram indisponibilidade, remarcação, cancelamento, lembrete e calendário ICS. |
| Follow-ups e interrupções | Suíte passou para cadência, opt-out, pausa geral e atendimento humano persistente. |
| Supervisão operacional | Suíte passou para detecção de workers parados, recuperação limitada, alertas e teste sintético. A operação local está sem os sinais esperados. |

## Falhas reproduzidas

### Alta: negação explícita não impede confirmação do dono

Entrada: perfil `Carla Souza`, mensagem `Não sou a Carla, este número agora é de outra pessoa.`. O lead tem decisora cadastrada como `CARLA SOUZA DA SILVA`.

Esperado: não confirmar a identidade; registrar conflito e interromper ou encaminhar a validação.

Observado: `dono_confirmado_em` foi preenchido. A correspondência do nome do perfil prevaleceu sobre a negação expressa.

Causa: `ReferralService::learnFrom()` chama `confirmOwner()` com o nome do perfil, sem considerar o conteúdo da mensagem nessa decisão. A confirmação atual é uma heurística de nome, não prova de identidade. Um contato já confirmado também faz o método ignorar novas indicações pelo mesmo caminho.

Recomendação: processar negação de identidade e mudança de titular antes de confirmar pelo perfil. Invalidar confirmação anterior quando houver conflito e solicitar confirmação contextual ou intervenção humana. Nome coincidente deve ser evidência auxiliar.

### Alta: “número errado” não interrompe contato automaticamente

Entrada: `Número errado. Não conheço essa empresa nem a Carla.`, perfil `João`.

Esperado: suspender automação para esse destinatário ou descartar a associação incorreta antes de continuar a conversa.

Observado: o lead permaneceu sem opt-out, não foi descartado e a conversa continuou elegível para resposta automática.

Causa: `OptOutDetector` não reconhece essas expressões como gatilho. Sem telefone na mensagem, `ReferralService` não altera o contato. A skill de conversa não tem uma regra explícita para número errado ou troca de titular.

Recomendação: tratar número errado como evento próprio de contato inválido, interromper automações desse número e permitir busca de outro responsável sem bloquear indiscriminadamente toda a empresa prospectada. Incluir regra correspondente na skill de conversa e testes de regressão.

Limite desta prova: foi comprovada ausência de bloqueio persistente. O teste não afirma qual frase a IA real responderia.

## Bloqueios operacionais locais

- Nenhuma das quatro empresas tem piloto automático, envio automático e agenda ligados simultaneamente. Piloto, envio e agenda estão desligados nas quatro; somente uma tem bot ligado.
- `operations:health` encontrou ausência de heartbeats do agendador e dos workers `default` e `enrichment`. O autoteste diário registrado estava recente e aprovado.
- A inspeção de processos encontrou `php artisan queue:work`, sem `--queue=default,enrichment`. Não encontrou processo `schedule:work`. Um agendador externo pode existir; os heartbeats ausentes não comprovam operação contínua.
- Os dois canais WuzAPI cadastrados constam como `disconnected`. A conexão real não foi consultada. Há ainda um canal legado Twilio e empresas sem canal.
- A empresa com canais WuzAPI desconectados retornou lista vazia de bloqueadores. `scopeSendable()` considera credenciais e ativação, sem exigir conexão. O envio tem uma checagem adicional, mas a prontidão exibida pode gerar falsa expectativa.
- Existem cinco rascunhos em `draft`, zero rodadas registradas em `autopilot_runs`, zero jobs pendentes e 15 registros históricos em `failed_jobs`. A causa desses 15 erros não foi auditada; não atribuir esses erros ao fluxo atual sem investigar.
- E-mail usa `log`: avisos e relatórios não têm entrega real configurada.
- `OPERATIONS_HEALTH_TOKEN` está ausente: configurar antes de depender do monitoramento externo autenticado.
- A base local Overture existe e a chave de IA está configurada. Isso não comprova atualização da base nem validade da chave.

Esses resultados descrevem o workspace local. Não houve acesso ou validação de uma implantação de produção.

## Ordem recomendada de ajustes

1. Corrigir as duas falhas de identidade e criar regressões permanentes na suíte padrão.
2. Fazer a prontidão distinguir canal configurado de canal conectado; validar a ativação com canal desconectado.
3. Reconectar um canal de teste e configurar e-mail e token de monitoramento.
4. Implantar agendador e workers de `default,enrichment` com reinício automático, usando o modelo em `deploy/zapleads-supervisor.conf` adaptado ao servidor.
5. Exigir `operations:health` saudável com heartbeats recentes e investigar os jobs históricos antes de reprocessá-los.
6. Ativar a operação da empresa desejada em ambiente controlado. Validar oferta, público, limites, horários e agenda antes de liberar prospecção.
7. Fazer teste real com números controlados: indicação de outro contato, negação de identidade, número errado, resposta, reunião, cancelamento e entrega do aviso ao responsável. Esse teste comprovará credenciais, webhook público, latência das filas e entrega externa.

## Limites da conclusão

Provedores de IA e WhatsApp foram simulados. Não foram comprovados texto produzido pela IA real, entrega a um aparelho, conectividade pública do webhook, entrega de e-mail nem sincronização com agendas externas. Os testes demonstram agenda interna e feed ICS. Não houve avaliação visual do navegador, de carga ou execução prolongada.

A suíte verde existente comprova o caminho principal, mas não cobre integralmente as exceções de identidade pedidas nesta auditoria. As duas provas adicionais demonstram essa lacuna de forma reproduzível.
