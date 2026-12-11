# Ajustes e validação — 11/12/2026

As duas falhas de identidade e a ausência de bloqueio por canal desconectado foram corrigidas. A suíte completa passou com **560 testes e 1.982 assertions**. Os três cenários adicionais preservados na auditoria também passaram após as alterações.

## Comportamento corrigido

- Uma declaração explícita de número errado, troca de titular ou negação do nome do responsável impede confirmação pelo perfil e bloqueia a automação naquele número.
- Uma confirmação anterior é revogada para o contato rejeitado. A confiança passa a zero e permanece assim depois de recalcular os contatos.
- Rascunhos pendentes e sequências do lead cujo número principal foi rejeitado são interrompidos. O lead não recebe opt-out global por esse motivo.
- Um novo número explicitamente indicado na mesma mensagem continua sendo normalizado, verificado e encaminhado para abordagem. O número anterior permanece bloqueado.
- O bloqueio fica limitado à empresa e ao número envolvidos. Não é enviada confirmação de opt-out para quem informou número errado.
- A frase “Não é número errado. Sou a Carla, pode falar.” não aciona o bloqueio. Foi incluída regressão para “Número equivocado” em espanhol.
- A ativação e as rodadas do piloto agora rejeitam uma empresa cujos canais disponíveis estão desconectados, aguardando QR ou inicializando. Outro canal conectado pode satisfazer o requisito.
- A skill de conversa passou a orientar explicitamente o tratamento de número errado e negação de identidade.

A detecção usa expressões explícitas e os nomes cadastrados do decisor e dos sócios. Não equivale a autenticação formal da pessoa nem garante interpretar toda formulação possível. A confirmação pelo nome do perfil continua sendo heurística; a correção impede que ela prevaleça sobre as negações reconhecidas.

## Arquivos principais

- `app/Services/ContactIdentityService.php`: identifica conflito, bloqueia o destinatário e revoga a confirmação.
- `app/Services/InboundMessageService.php`: executa a validação antes da aprendizagem de identidade e da resposta automática.
- `app/Services/Prospecting/ReferralService.php`: impede confirmação do perfil de uma conversa bloqueada, preservando a leitura da indicação.
- `app/Services/Enrichment/Steps/ContactResolverStep.php`: impede que o recálculo restaure a confiança de número bloqueado.
- `app/Services/Autopilot/AutopilotService.php`: exclui canais reconhecidamente desconectados da prontidão da operação.
- `resources/ai/skills/conversa-ate-reuniao/SKILL.md`: regra de conversa correspondente.
- `tests/Feature/ReferralTest.php` e `tests/Feature/AutopilotTest.php`: dez testes permanentes adicionados para os cenários relevantes.

## Verificações

| Verificação | Resultado |
|---|---|
| Regressões antes das correções | Três falhas reproduzidas: identidade, número errado e prontidão do canal |
| Grupo dirigido após correção, antes do último teste de canal alternativo | 74 testes, 250 assertions; passou |
| Suíte completa após ajustes | 560 testes, 1.982 assertions; passou |
| Provas originais da auditoria após ajustes | Três testes; todos passaram |
| Sintaxe do novo serviço | `php -l`; passou |
| Whitespace do diff | `git diff --check`; passou |

Evidências: [suíte completa](evidencias/full-after-fixes.log), [provas originais](evidencias/probes-after-fixes.log), [estado local](evidencias/local-snapshot-after-fixes.json), [saúde operacional](evidencias/health-after-fixes.json).

```sh
php vendor/bin/phpunit
php vendor/bin/phpunit docs/auditorias/2026-12-11/evidencias/ReferralAuditProbeTest.php --filter test_audit
php artisan operations:health
```

Foram usadas as skills `investigate-first`, `verify-and-stop` e `surgical-patch`. Alterações preexistentes do workspace foram preservadas. Os testes usaram dados isolados e provedores simulados; nenhuma mensagem real foi enviada.

## Pendências de operação real

O endpoint de saúde local continua retornando `healthy: false`. Não há heartbeats do agendador e dos workers `default` e `enrichment`. Os canais WuzAPI seguem desconectados, o e-mail permanece em `log` e o token de saúde não está configurado. Nenhuma empresa tem a operação completa ligada.

A empresa com canais desconectados agora retorna o bloqueador `canal`, como esperado. Não foi simulada saúde operacional por meio da criação manual de heartbeats.

Para concluir a implantação, é necessário reconectar o WhatsApp pelo dispositivo autorizado, fornecer configuração de entrega de e-mail, configurar o token de saúde e instalar os processos no servidor de destino. O modelo existente em `deploy/zapleads-supervisor.conf` precisa dos caminhos e usuário desse servidor. Esses requisitos externos não foram substituídos por dados inventados nem ativados sobre leads reais.

Depois da configuração, validar saúde real, fazer o fluxo com números controlados e só então ativar a operação da empresa desejada. A suíte comprova os comportamentos de aplicação; não comprova entrega externa nem disponibilidade contínua do servidor.
