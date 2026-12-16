# Operação autônoma: instalação e revisão

## Comportamento entregue

O fluxo existente continua pesquisando, enriquecendo e abordando leads, conduzindo conversas e reservando reuniões. A evolução acrescenta histórico de rodadas por empresa, recuperação limitada de tarefas paradas, alertas por e-mail sem depender da fila, relatório diário ou semanal, pausa geral e transferência persistente para uma pessoa.

No painel `/piloto`, **Ativar operação** verifica os pré-requisitos e liga pesquisa, atendimento e agenda (mantendo envio automático como o usuário deixou). **Ativar modo 100% autônomo** (ou `php artisan operations:bootstrap --empresa=ID --full-auto`) configura em um passo tudo para operar sem acesso diário ao painel: liga pesquisa, atendimento, agenda, envio automático de abordagens e indicações, retorno automático ao robô (padrão 24h), auto-encerramento de reuniões passadas (padrão 4h) e notificações no WhatsApp do proprietário (alertas, reuniões e resumo). Opcionalmente `--calendar-url=https://...` cadastra o calendário iCal do proprietário como vendedor ativo para evitar conflitos de agenda. A ativação precisa de oferta, público, canal disponível, fonte de locais, chave de IA e horários disponíveis. A pausa geral impede novas ações automáticas, cancela rascunhos pendentes e interrompe sequências. Uma requisição que já chegou ao provedor pode terminar; a pausa não recolhe mensagens já enviadas. Ao retomar, os rascunhos cancelados não são reenviados; o lead ainda não abordado volta a ser candidato a uma nova primeira mensagem.

Uma mensagem humana no chat assume a conversa. O botão **Devolver ao robô** libera o atendimento automático novamente; com **Retorno automático ao robô** configurado (> 0h), conversas paradas em `human` ou `awaiting_human` retornam sozinhas ao robô após o prazo. Mensagens recebidas fora de `bot_horario_inicio`/`bot_horario_fim` com piloto ativo são enfileiradas para o início do próximo expediente (não são descartadas). Quedas transitórias do WuzAPI tentam reconexão automática no ciclo horário (`whatsapp:check-channels`); desconexões definitivas (`logged_out`, `temporary_ban`, `client_outdated`, `qr_timeout`) abrem incidente crítico e notificam imediatamente. Rascunhos em `draft` bloqueados temporariamente por queda de canal são reaprovados automaticamente pelo supervisor quando o canal volta, e falhas limpas de geração/envio (sem mensagem em voo) têm retentativa limitada.

## Implantação

1. Faça backup consistente do banco e preserve arquivos enviados, configuração e chave de criptografia em armazenamento protegido. Para SQLite: `php scripts/backup-sqlite.php database/database.sqlite /caminho/protegido/backup.sqlite` (modelo em `deploy/zapleads-cron.example`). Valide restauração em uma cópia antes de depender desse backup. Para outro banco, use a ferramenta nativa correspondente.
2. Instale dependências e execute `deploy/install-production.sh` (ou manualmente `php artisan migrate --force`, `npm run build` e `php artisan operations:bootstrap`).
3. Configure `OPERATIONS_HEALTH_TOKEN` com um segredo aleatório (≥32 caracteres), fila persistente (`QUEUE_CONNECTION=database` ou `redis`) e e-mail com entrega funcional. Recrie o cache de configuração quando usado.
4. Adapte `deploy/zapleads-supervisor.conf` ao caminho, usuário e PHP do servidor. O agendador roda continuamente; seis workers consomem só `default` e dois consomem `default,enrichment` (dimensionado para 2 vCPU / 8 GB). O Reverb escuta apenas em `127.0.0.1`, atrás do servidor web (dispensável com Pusher). A importação Receita usa processo separado. Para o Nginx (HTTPS, PHP-FPM e proxy do Reverb), use o modelo `deploy/zapleads-nginx.conf`.
5. Mantenha `retry_after` da fila comercial acima de 210 segundos; o padrão atual é 240. Em SQS, ajuste a visibilidade equivalente. Instale e habilite o Supervisor no servidor; o arquivo fornecido é um modelo.
6. Execute `php artisan operations:bootstrap` (roda `operations:self-test`, `operations:heartbeat` e lista qualquer pendência de prontidão). Após os workers processarem as sondas, `php artisan operations:health` deve retornar `healthy: true`.
7. Em outro host, configure `deploy/zapleads-cron.example` para rodar `scripts/operations-watchdog.php` a cada cinco minutos, com `OPERATIONS_HEALTH_URL=https://seu-dominio/operations/health` e o token em variáveis protegidas. Encaminhe saída diferente de zero ao canal de alerta do seu monitor. O script não envia alertas por conta própria. Configure também alerta para ausência de execução do próprio monitor.
8. Ative a empresa no painel (`/piloto` -> **Ativar modo 100% autônomo**) ou via `php artisan operations:bootstrap --empresa=ID --full-auto` e confira o primeiro ciclo. A instalação não ativa empresas automaticamente.

Evite dois agendadores para a mesma instalação. Reinicie os workers após publicar código. Configure rotação dos logs do Supervisor. O teste sintético exige PHP com SQLite, como o simulador existente.

## Rotinas sem painel

| Rotina | Frequência | Função |
| --- | --- | --- |
| `operations:heartbeat` | Um minuto | Marca o agendador e envia sondas às duas filas |
| `autopilot:run` | Dez minutos | Pesquisa e aborda dentro dos limites |
| `autopilot:supervise` | Cinco minutos | Recupera trabalho parado e alerta exceções |
| `operations:digest` | Uma hora | Envia relatório devido após 08h no fuso da empresa |
| `operations:self-test` | Diária, 05:15 no fuso da aplicação | Testa envio fictício, duplicidade, agenda, passagem humana e pausa |
| `operations:prune` | Diária | Remove reservas vencidas, rodadas antigas e exceções resolvidas |

O relatório semanal cobre desde o último envio e roda no primeiro ciclo disponível da semana após 08h. Alertas repetem no máximo a cada doze horas por exceção. Sem confirmação de entrega, o supervisor pede revisão e não reenvia automaticamente. Recuperação de busca, enriquecimento e geração ocorre após três horas sem progresso, com duas tentativas e espera crescente. Após esgotar tentativas, o item permanece como exceção.

## Orçamento

Reservas persistidas antecedem chamadas pagas de IA, Google Places e Twilio Lookup de empresas com piloto ativo. Aquisição e atendimento usam limites separados. O custo registrado substitui a reserva; falha sem confirmação mantém a reserva por 24 horas. O valor usa a tabela local de preços, que precisa acompanhar os provedores; não representa conciliação de fatura nem inclui infraestrutura ou transporte WhatsApp.

No modo gerenciado, fallback automático de modelo e retries internos do SDK ficam desativados para não ampliar custo sem nova reserva. Pesquisa web com ferramentas de IA fica suspensa nesse modo: o custo da entrada produzida pelas ferramentas não tem teto confiável neste contrato. Busca de empresas, fontes locais, site, CNPJ e outros enriquecimentos continuam disponíveis. Pesquisa web manual com piloto desligado preserva o comportamento anterior.

## Verificação e limites

`php -d memory_limit=512M vendor/bin/phpunit --no-progress` executa a suíte determinística, incluindo busca até reunião, recusas, agenda, transferência humana, pausa, orçamento e isolamento. Não usa leads reais. O comando diário reutiliza o banco isolado e o WhatsApp fictício do simulador, em diretório exclusivo removido ao terminar. Ele não consulta IA nem comprova entrega do WhatsApp real, qualidade comercial ou acesso aos serviços externos.

Um teste registrado como falho ou vencido bloqueia novas rodadas de aquisição até passar novamente; atendimento em andamento mantém suas proteções e reserva de orçamento. A sonda privada retorna 503 se o agendador ou qualquer fila não responde há dez minutos, se o teste diário falha ou se seu resultado tem mais de 26 horas. Um monitor externo é necessário para detectar o processo ou servidor inteiro parado. Se nenhum monitor externo for instalado, a aplicação não consegue garantir alerta de sua própria indisponibilidade total.

Ainda dependem de integração específica: conflitos com calendário externo, conciliação de faturamento, teste real de entrega com contato autorizado e aprendizagem por resultado comercial. A agenda atual considera reservas internas; o arquivo ICS não substitui leitura de calendários externos. Variantes continuam usando o experimento existente por respostas, sem aumentar volume automaticamente.

Para restaurar SQLite, pare agendador, workers e aplicação, preserve o banco atual e arquivos WAL/SHM, restaure o backup validado com permissões corretas e só então reinicie. Antes de liberar filas restauradas, revise tarefas já executadas após a data do backup para evitar contatos repetidos. Guarde cópias fora do host da aplicação e exercite recuperação periodicamente.
