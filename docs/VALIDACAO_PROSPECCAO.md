# Validação do fluxo de prospecção

Data: 15/12/2026. Resultado: aprovado no ambiente isolado de testes.

## Ambiente e limites

Foi utilizada a skill Playwright, com Chromium visível, nas resoluções 1440 × 1000 e 390 × 844. A aplicação rodou em `127.0.0.1:8765`, com SQLite exclusivo, sessões separadas e PostgreSQL exclusivo para a Receita (`receita_browser_e2e_8tc7nl`). Os dados eram fictícios.

As consultas ao PostgreSQL e os serviços da aplicação foram executados de fato. IA e WhatsApp usaram respostas controladas. Não houve mensagens reais, consumo de APIs pagas ou validação da disponibilidade dos provedores externos em produção. A aprovação ocorreu pela interface; a entrega ao provedor falso foi acionada pelo serviço, sem aguardar o horário do agendador.

## Fluxos verificados no navegador

- Login, validação de CNAE inválido e busca na Receita por município, CNAE, MEI e período de abertura.
- Dois resultados corretos; empresas fora dos filtros e dados de outra empresa permaneceram ausentes.
- Enriquecimento automático, sem coordenadas, mapa, autorização automática ou envio automático.
- Rascunho permitido sem autorização; envio pela API bloqueado até registrar autorização explícita.
- Registro da evidência de autorização, três ângulos de abordagem, edição da mensagem e aprovação.
- Entrega pelo serviço ao provedor falso, com uma tentativa e uma mensagem registradas.
- Métricas por CNAE e resultados em tela móvel sem rolagem horizontal.
- Canal desconectado produziu enriquecimento parcial; nova tentativa após reconexão concluiu a verificação.
- Busca repetida preservou os dois CNPJs, autorização e estado da abordagem, sem novo envio.
- No simulador: abordagem inicial, follow-up sem resposta, resposta com avanço ao diagnóstico e encerramento do follow-up.
- Pedido para parar registrou opt-out e bloqueou a conversa. A simulação preservou integralmente os dados da aplicação isolada.

Foram aprovadas 20 verificações agrupadas em quatro relatórios do navegador. Os fluxos de descoberta, abordagem e conversa verificaram ausência de erros JavaScript e respostas HTTP 500; o fluxo de recuperação verificou ausência de erros JavaScript.

## Correções encontradas durante a validação

1. A fila síncrona concluía a busca antes do retorno do despacho, deixando a lista visual vazia. O assistente agora sincroniza os resultados após o despacho. Foi adicionado teste de regressão para esse caso.
2. O dossiê mostrava uma chave de tradução na origem Receita. Foram adicionados os textos em português e espanhol.
3. Progresso e histórico de buscas da Receita exibiam raio geográfico ou quantidade de termos. Agora identificam a consulta à Receita.

## Verificações automatizadas

| Verificação | Resultado |
| --- | --- |
| Suíte completa: `php -d memory_limit=512M vendor/bin/phpunit --no-progress` | 814 testes, 3.700 asserções aprovadas |
| Testes focados em Receita, CNPJ, enriquecimento, métricas, assistente, qualidade e simulador | 69 testes, 322 asserções aprovadas |
| `npm run build` | Aprovado |
| Pint no assistente e no teste de regressão | Aprovado |

A execução inicial da suíte completa atingiu o limite padrão de 128 MB. A execução direta com limite de 512 MB passou, com pico reportado de 177 MB. Nenhuma configuração de memória da aplicação foi alterada.

## Evidências locais

Capturas, relatórios JSON, rastros Playwright e logs estão em `storage/app/private/prospecting-validation-20261215/`. Cookies de autenticação e bancos não foram copiados para essa pasta.

- [Resultados no celular](../storage/app/private/prospecting-validation-20261215/05-results-mobile.png)
- [Autorização e rascunho](../storage/app/private/prospecting-validation-20261215/03-permission-and-draft.png)
- [Conversa e opt-out](../storage/app/private/prospecting-validation-20261215/06-conversation-optout.png)
- [Enriquecimento parcial](../storage/app/private/prospecting-validation-20261215/07-partial-enrichment.png)
- [Suíte completa](../storage/app/private/prospecting-validation-20261215/phpunit-full.log)

A skill Verify and stop foi utilizada no encerramento para registrar as provas e limitar alterações ao escopo autorizado.
