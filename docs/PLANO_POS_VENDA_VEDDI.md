# Plano de pós-venda do Veddi

Data: 11/12/2026. Público: empresas que contratam o Veddi. Escopo: plano operacional, mensagens e skill de atendimento; automação de produção ainda não implementada.

## 1. Direção

O pós-venda deve ajudar cada loja a colocar o escopo contratado em operação, resolver obstáculos e perceber valor antes de oferecer adicionais. A primeira entrega é uma operação utilizável e conferida com o cliente, não uma sequência de mensagens.

Começar com um piloto manual assistido por IA. Usar os eventos reais da loja para decidir a próxima ação. Os dias abaixo são pontos de revisão propostos, não mensagens obrigatórias nem prazos comerciais prometidos.

**Primeiro resultado proposto:** cardápio conferido, canal próprio publicado, pedido de teste identificado e fluxo acompanhado pela equipe. Depois, confirmar o primeiro pedido real concluído. Para quem contratou PDV ou outro módulo, definir o resultado correspondente no início. Um pedido de teste não comprova venda real.

O modelo de implantação e ativação se inspira nos marcos de configuração, ativação e uso da [Intercom](https://www.intercom.com/blog/customer-milestones-framework/). Os critérios acima são propostas específicas para o Veddi, ainda sem validação de impacto na retenção.

## 2. Evidência local e lacunas

| Evidência observada | Implicação |
| --- | --- |
| [Contexto comercial](CONTEXTO_PROSPECCAO_VEDDI.md) descreve canal próprio e módulos opcionais | Orientar somente o que foi contratado e habilitado para aquela filial |
| `OpportunityFollowUp::next()` encerra acompanhamento de `convertido` | Criar jornada de cliente separada do funil de prospecção |
| `ConversationSkill::PATH` carrega apenas `conversa-ate-reuniao` | A skill nova é material reutilizável; salvar o arquivo não muda o bot |
| `OutboundMessagePolicy` revalida destinatário, pausa e tomada humana | Preservar essas proteções e acrescentar autorização e estado específicos do pós-venda |
| Documentos locais não confirmam horários, SLA, migração e equipamentos por cliente | Não prometer prazo, atendimento contínuo, migração ou compatibilidade sem confirmação |

O repositório atual é o ZapLeads. Cliente do Veddi não se confunde com a `Empresa` assinante do ZapLeads. Também não se deve presumir que o billing do ZapLeads representa a assinatura comercial de um restaurante no Veddi.

**Antes do piloto:** preencher responsável por implantação, canal oficial de suporte, horário de atendimento, escalonamento técnico, política de cancelamento vigente e links oficiais. Confirmar contrato, filial, módulos e contato autorizado. Os preços do perfil local não substituem o contrato do cliente.

Não há evidência suficiente sobre churn, tamanho da carteira, tempo de implantação ou satisfação atuais. Medir a linha de base antes de fixar metas comerciais.

## 3. Jornada e próxima ação

| Momento proposto | Ação e comportamento | Evidência de conclusão | Responsável |
| --- | --- | --- | --- |
| Contratação confirmada | Receber contexto da venda; confirmar objetivo e contato operacional | Escopo, responsável e próximo passo registrados | Comercial entrega; pós-venda assume |
| D0 ou próximo horário combinado | Acolher e perguntar qual operação precisa funcionar primeiro | Objetivo do cliente e janela de atendimento confirmados | Pós-venda |
| D1–D3 | Configurar apenas o necessário para essa operação; ensinar uma tarefa por vez | Checklist conferido, impedimentos e dependências registrados | Implantação e cliente |
| Antes de divulgar | Conferir catálogo, horários, área/taxa de entrega e meios contratados; acompanhar teste | Teste identificado e validado; nenhum pedido fictício contado como receita | Implantação |
| Primeiro uso real | Acompanhar recebimento e conclusão da operação escolhida | Evento real ou confirmação do cliente, com origem explícita | Pós-venda |
| D7 | Revisar o principal bloqueio ou a primeira rotina de uso | Próxima ação, dono e data; sem repetir tarefa concluída | Pós-venda |
| D14 | Ensinar uma melhoria ligada ao objetivo e ao módulo contratado | Cliente consegue executar a tarefa | Pós-venda |
| D30 | Rever resultado, dificuldade e satisfação; ajustar plano | Resumo factual, resposta opcional e próximo marco | Pós-venda |
| Depois de D30 | Revisão mensal ou por sinal de dificuldade, respeitando preferência | Necessidade concreta, sem mensagem automática vazia | Pós-venda |
| Renovação/cobrança | Comunicar apenas evento financeiro confirmado | Situação consultada na fonte de cobrança correta | Financeiro |

Dias contam da contratação confirmada, no fuso da loja. Se o cliente pedir início futuro, registrar a data combinada e reorganizar a jornada. Não substituir esse acordo pela cadência padrão.

**Checklist de implantação:** acesso com permissão adequada; filial correta; itens/preços/adicionais conferidos; disponibilidade e horários; entrega/retirada; pagamento contratado; equipe treinada no fluxo escolhido; teste; publicação; responsável e suporte conhecidos. Fiscal, impressão e equipamentos exigem validação específica quando contratados. Não gerar transação real, emissão fiscal ou cobrança para testar sem autorização e ambiente apropriados.

## 4. Jeito de falar e se comportar

- Falar em português do Brasil, com respeito e clareza. Adaptar formalidade e tamanho ao cliente, sem copiar erros ou forçar intimidade.
- Identificar o atendimento do Veddi. Não inventar nome de atendente. Se perguntarem, informar que há automação e oferecer atendimento humano.
- Responder a dúvida primeiro. Fazer no máximo uma pergunta por mensagem e oferecer um próximo passo pequeno.
- Evitar textos longos, elogios automáticos, culpa pelo baixo uso e perguntas repetidas. Não recomeçar o diagnóstico já registrado na venda.
- Em suporte, explicar uma ação por vez. Enviar um link pertinente com uma frase sobre o que ele resolve. Não despejar vídeos ou catálogo de módulos.
- Em reclamação, reconhecer o impacto e coletar o mínimo para agir. Não discutir, vender adicional ou atribuir culpa antes de investigar.
- Dizer o que está confirmado, o que falta verificar e qual ação foi realmente executada. Não dizer “encaminhei”, “corrigimos” ou “cancelado” sem registro correspondente.
- Não prometer faturamento, redução percentual de custos, funcionamento de integração ou data de correção sem evidência.
- Respeitar horários preferidos e evitar pico de operação. Usar a preferência declarada; não presumir que todas as lojas têm o mesmo horário.
- Não pedir senha, código de autenticação, cartão ou base de consumidores pelo chat. Solicitar somente evidência necessária, com dados ocultos.

Mensagens prontas e situações difíceis estão no [roteiro de atendimento](ROTEIRO_POS_VENDA_VEDDI.md).

## 5. Atendimento de problemas

| Situação | Conduta | Saída necessária |
| --- | --- | --- |
| Operação parada, pedidos ou pagamentos afetados | Suspender dicas e ofertas; abrir atendimento prioritário com humano | Dono do caso, impacto, evidência e próxima atualização combinada |
| Dúvida de uso | Consultar instrução aprovada da versão e módulo do cliente | Um passo verificável; conferir se resolveu |
| Possível erro | Registrar filial, horário, fluxo afetado e evidência mínima | Ticket ou tarefa vinculada; não repetir tentativas arriscadas |
| Cobrança divergente | Conferir contrato e fonte financeira | Financeiro responsável; sem cobrança ou estorno duplicado |
| Baixo uso | Confirmar disponibilidade dos dados e rotina da loja | Uma ajuda concreta ou contato em data escolhida |
| Cancelamento | Atender o pedido primeiro; motivo opcional | Cancelamento comprovado ou passos oficiais e responsável, sem barreiras |

**Proposta de triagem interna, sujeita à capacidade:** operação parada recebe tratamento imediato durante a cobertura confirmada; dúvida sem bloqueio entra na fila normal. SLA público só deve existir depois de definidos equipe, cobertura e medição. Não afirmar suporte 24 horas.

Enquanto um problema estiver aberto, o mesmo responsável mantém o contexto. Informar a próxima atualização apenas quando houver compromisso executável. Após a solução, pedir confirmação e registrar causa e prevenção quando conhecidas.

## 6. Retenção, cobrança e expansão

Separar cancelamento por decisão do cliente de perda por falha de pagamento. Usar sinais observáveis para oferecer ajuda; não atribuir intenção com base em login isolado. Dados ausentes ou antigos significam informação insuficiente.

No cancelamento, pesquisa e alternativa são opcionais. Pausa, desconto ou redução de plano só podem ser apresentados quando disponíveis e autorizados. Na cobrança, usar evento e link oficiais; não inventar prazo de bloqueio, retentativas ou consequência contratual. Esses critérios seguem a skill [churn-prevention](https://skills.sh/coreyhaines31/marketingskills/churn-prevention), consultada como referência, sem adoção de seus benchmarks.

**Regras propostas para o piloto, ainda não preditivas:**

- Implantação sem avanço na data combinada: tarefa humana para entender o impedimento.
- Erro que impede operar, reclamação ou cancelamento: prioridade humana; bloquear campanhas e expansão.
- Redução relevante de uso: investigar apenas com telemetria recente e baseline comparável. Conferir feriados, fechamento, volume pequeno e sazonalidade.
- Sem telemetria: perguntar sobre a experiência; nunca escrever “vi que você não está usando”.
- Expansão: somente após necessidade declarada, operação estável e ausência de bloqueio. Explicar preço e dependências confirmados antes da decisão.
- Indicação e depoimento: pedir depois de resultado reconhecido pelo cliente. Publicação e contato com indicado exigem permissões próprias.

## 7. WhatsApp, dados e links

A [política oficial do WhatsApp](https://business.whatsapp.com/policy) exige permissão para contatos e respeito à saída. Na Business Platform, mensagens fora da janela de atendimento de 24 horas exigem templates aprovados. Essas condições não devem ser tratadas como equivalentes em todos os provedores. O código local tem Wuzapi; sua existência não comprova uso da API oficial nem conformidade contratual.

Registrar finalidade, destinatário, origem e data da permissão. Contratação não autoriza todas as campanhas. Pedido de parada cancela automações incompatíveis; se necessário, combinar outro canal para assuntos contratuais. Não alternar números para contornar bloqueios.

Base legal de tratamento e permissão do canal são verificações distintas. Documentar necessidade e finalidade dos dados com apoio do [guia da ANPD](https://www.gov.br/anpd/pt-br/centrais-de-conteudo/materiais-educativos-e-publicacoes/guia_orientativo_hipoteses_legais_tratamento_de_dados_pessoais_legitimo_interesse). Não assumir legítimo interesse para toda comunicação.

**Registro mínimo de material de ajuda:** título, necessidade atendida, URL, módulo/versão, responsável, última revisão e situação de validação. Priorizar: primeiro pedido; horários e pausas; entrega e retirada; adicionais; consulta de pedidos; suporte; cobrança e cancelamento. São materiais a produzir ou confirmar, não tutoriais já disponíveis.

Links de acesso, suporte, cobrança e cancelamento devem vir de configuração aprovada. Validar HTTPS, domínio, destino e acesso do cliente. Não inventar caminho, telefone ou link `wa.me`. Redirecionamento para login deve ser explicado. HTTP 200 sozinho não comprova conteúdo correto nem autorização.

O navegador de pesquisa não conseguiu abrir o site, mas a verificação HTTP posterior conseguiu acessar as páginas públicas e conferir seus títulos. Recursos disponíveis:

- [Site oficial](https://veddi.com.br/): apresentação do produto, não uma central de suporte.
- [Pedidos pelo link exclusivo](https://veddi.com.br/modulos/link-de-pedidos.html): explicação pública desse módulo, não um tutorial operacional completo.

As duas páginas apontam para acesso ao aplicativo e WhatsApp comercial. Isso não confirma canal de pós-venda, cobertura de atendimento nem procedimento da conta. Validar esses destinos e permissões antes de configurá-los nas mensagens. Não foi realizado login nem contato com o número publicado.

## 8. Implementação proposta no sistema

1. **Piloto manual:** usar planilha ou tarefa interna com cliente, filial, contato autorizado, escopo, objetivo, etapa, bloqueio, responsável, próxima ação e data. Não precisa comprar outra ferramenta para começar.
2. **Vinculação comercial:** criar vínculo entre lead convertido e cliente externo do Veddi. Confirmar o evento de contratação na fonte correta; mudança manual de status sozinha não comprova pagamento.
3. **Jornada própria:** manter estado comercial, implantação, atendimento e assinatura em dimensões separadas. Um cliente pode estar ativo e com suporte aberto; “em risco” não substitui estado da assinatura.
4. **Eventos:** registrar contrato confirmado, implantação iniciada, teste concluído, primeiro uso real, revisão e cancelamento. Receber telemetria por integração autenticada com isolamento por empresa/filial e deduplicação por origem e ID.
5. **Roteamento:** conta contratada recebe atendimento pós-venda, não convite de prospecção. Usar a skill nova somente após vínculo confiável e seleção explícita no código; ela não está carregada hoje.
6. **Tarefas:** gerar uma próxima ação com dono e prazo. Unicidade por cliente, jornada e marco; mudança de etapa invalida lembretes antigos. Não reutilizar diretamente `OpportunityTask`, pois a reconciliação comercial cancela tarefas incompatíveis.
7. **Envio:** reaproveitar proteções compartilhadas sem usar qualificação comercial como autorização de suporte. Revalidar finalidade, permissão, canal, empresa, destinatário, tomada humana e estado no último instante antes do provedor.
8. **Recuperação:** evento repetido não duplica tarefa ou mensagem. Entrega incerta vai para reconciliação; indisponibilidade não libera todos os lembretes vencidos. Ações financeiras continuam no sistema responsável.

**Aceites antes da automação:** nenhum cliente contratado volta à prospecção; eventos de teste não viram venda; nenhuma mensagem cruza empresas; parada e tomada humana bloqueiam fila; links não aprovados não saem; cancelamento não dispara oferta; retries não duplicam envios. Testar também fornecedor fora do ar, evento fora de ordem e telemetria sem atualização.

## 9. Piloto e medição

**Semana 1:** confirmar lacunas operacionais, selecionar até cinco clientes com contexto conhecido, preparar links e registrar baseline. Começar com quem aceita acompanhamento; não disparar para toda a base.

**Semana 2:** executar implantação assistida, registrar dúvidas e revisar mensagens antes do envio. Fazer teste acompanhado no ambiente apropriado e coletar confirmação de uso real.

**Semana 3:** revisar bloqueios, esforço por cliente e sinais de abandono. Ajustar instruções que geram dúvida; não automatizar sequência que ainda exige improviso frequente.

**Semana 4:** revisar resultados e decidir quais tarefas podem ser automatizadas. Se não houver clientes disponíveis, executar ensaio interno e manter resultados comerciais como não medidos.

| Métrica | Definição |
| --- | --- |
| Implantação concluída | Clientes com checklist validado / clientes cujo prazo de implantação venceu |
| Ativação em 7 dias | Clientes com primeiro uso real em até 7 dias / contratantes da coorte com 7 dias completos |
| Tempo até primeiro valor | Mediana entre contratação e marco real; informar também quantidade ainda não ativada |
| Próxima ação definida | Clientes em acompanhamento com dono e prazo válidos / clientes em acompanhamento |
| Satisfação após resolução | Respostas 4–5 / respostas válidas de 1–5; informar quantidade e taxa de resposta |
| Cancelamento mensal | Clientes ativos no início do mês que cancelaram no mês / clientes ativos no início |
| Retenção D30 | Clientes da coorte ainda ativos no D30 / contratantes da coorte com 30 dias completos |
| Esforço | Minutos de implantação e atendimento por cliente e por motivo |

Não estabelecer taxa de sucesso sem baseline. Medir pedidos reais e capacidade de operar; mensagens enviadas e logins não bastam. Registrar cancelamentos voluntários e financeiros separadamente. Comparar coortes maduras e indicar amostras pequenas.

**Critério inicial de avanço:** responsáveis e links confirmados; casos sem bloqueio de segurança ou contato indevido; checklist compreensível; próxima ação registrada em todos os casos ativos. Impacto em retenção exige observação posterior.

## 10. Materiais e execução desta sessão

- [Roteiro e mensagens](ROTEIRO_POS_VENDA_VEDDI.md).
- [Skill de pós-venda](../resources/ai/skills/pos-venda-veddi/SKILL.md), preparada para uso assistido e futura integração.
- [Validação e limites](VALIDACAO_POS_VENDA_VEDDI.md).
- [Sebrae: guia de pós-venda](https://www.sebraeplay.com.br/content/como-usar-o-pos-venda-a-seu-favor), para formação da equipe e acesso a orientação empresarial.

Pesquisa, leitura de código, criação dos materiais e verificações locais foram executadas. O piloto comercial, a integração, a publicação de tutoriais e os disparos dependem da execução operacional descrita acima; não ocorreram nesta sessão.
