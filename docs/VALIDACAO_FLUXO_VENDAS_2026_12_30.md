# Validação do fluxo de vendas da Veddi

Data: 30/12/2026. Branch `qa/validacao-fluxo-vendas`, sobre `5948fb4`.

## Como foi validado

- Auditoria do código em quatro frentes: busca e enriquecimento, envio e cadência, mensagens recebidas, telas.
- Conversas no simulador com o agente e o Claude reais (cerca de US$ 9,50). Nenhuma mensagem foi enviada a ninguém.
- Revisão independente das próprias correções.
- Pesquisa de mercado, política do WhatsApp e projetos abertos no GitHub.
- Testes: 1270 antes, 1483 depois, todos passando em SQLite.

## Problemas corrigidos

**Busca e enriquecimento**
- A busca na Receita duplicava leads com o mesmo telefone.
- O número de um lead já abordado podia ser apagado ou trocado, e um CNPJ confirmado podia ser rebaixado.
- Erros do provedor de busca passavam em silêncio; textos longos quebravam no Postgres.
- Excluir um lead apagava o histórico e o opt-out. Agora ele vira `descartado`, e apagar tudo pede confirmação digitada.

**Envio e cadência**
- Envio com falha podia ser reenviado; envio de resultado desconhecido nunca é reenviado.
- Follow-up ia para um número trocado; um agendamento distante travava a fila do canal.
- Pausar a operação matava as cadências e impedia respostas humanas no chat.

**Mensagens recebidas e bot**
- Pedidos de parar, de apagar dados e ameaças de reclamação passavam sem bloqueio.
- Mensagens automáticas e menus contavam como resposta; número errado não era reconhecido.
- O bot repassava para uma pessoa perguntas que sabia responder e deixava sem resposta quem esperava.
- Recusar um item ("sem interesse no totem, só o PDV") é diferente de desistir.
- Pessoa indicada agora recebe apresentação, mesmo quando o número dela vira o principal.

**Telas**
- XSS armazenado no mapa do painel.
- Confirmações e avisos que faltavam, textos sem tradução e quebras no celular.

## Melhorias

- Erros 463/475 do WuzAPI pausam o número. O formato veio da pesquisa e não foi visto em produção.
- Aquecimento de número novo: 5, 8, 10, 15, 20, 25 por dia (`PROSPECTING_WARMUP`, ligado por padrão).
- Freio de entrega: menos de 40% entregues em 20 ou mais primeiras mensagens pausa o número.
- Sem primeiro contato em feriado nacional.
- "Digitando..." antes da resposta do bot.
- A/B só declara vencedor com 100 envios por ângulo (antes 30).
- Repasse de demonstração ou venda é cobrado de novo em 15 minutos.
- O bot pergunta à portaria o melhor horário e agenda o retorno.

## Decisões em aberto

1. **Risco de banimento.** A primeira mensagem fria sai por API não oficial (WuzAPI). Os [termos do WhatsApp](https://www.whatsapp.com/legal/terms-of-service) proíbem envio automatizado, e a [política do WhatsApp Business](https://whatsappbusiness.com/pt-br/policy/) exige opt-in. O legítimo interesse da LGPD não muda isso. Aquecimento e freios reduzem o risco, mas não o eliminam.
2. Atualizar o WuzAPI (avisos de bloqueio e nono dígito). A atualização do banco dele não foi testada.
3. Desligar o follow-up D10 e ficar com D2 e D5.
4. Dizer na primeira mensagem de onde veio o número e como sair.
5. Convite: teste grátis ou demonstração.
6. Responder mais rápido quando há intenção de compra (hoje, 2 a 5 minutos).
7. Testar uma janela de envio no começo da tarde para pizzarias. A evidência é fraca.
8. Criar uma política de privacidade e linkar na página de autorização.
9. Confirmar em `/piloto`, em produção, o legítimo interesse. Sem ele, um número indicado vira tarefa para a equipe.

## Limitações conhecidas

- Cotação com item só em uma das lojas (ex.: um totem) às vezes sai sem o total somado.
- Uma abertura de roteamento ainda pode trazer uma frase depois da pergunta.
- Relatório por horário e dia, tarefa de ligação para lead silencioso e lembrete de demonstração não foram feitos.
- 45 testes já falhavam em Postgres antes desta mudança (IDs fixos em `VeddiFlowTest` e um CNPJ formatado em `CnpjMatcherTest`); seguem assim.

## Não verificado

- Áudio e imagem recebidos, número oficial, entrega real, cutucada por silêncio, tarefa D30.
- As telas não foram reabertas no navegador depois das correções.
- As últimas cinco correções das conversas ao vivo foram cobertas por testes automáticos, sem nova rodada com o Claude.

## Publicação

- `push` em `main` publica sozinho.
- Há uma migração nova: `outreach_attempts.telefone_e164`. O deploy migra; no ambiente local rode `php artisan migrate` antes de usar este branch.
- O aquecimento começa ligado em produção e reduz o volume de um número novo.
