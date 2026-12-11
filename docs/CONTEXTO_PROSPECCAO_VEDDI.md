# Contexto comercial e prospecção do Veddi

Validado em 11/12/2026 no código e material comercial locais. Empresa selecionada pelo usuário: Veddi.

## Evidências e escopo

- Perfil comercial existente no banco SQLite local do ZapLeads.
- Produto: `/Users/guilhermejeske/projetos/veddi/sistema/config/plans.php` e `app/Services/Company/AddonModulePricing.php`.
- Dependências e valores adicionais: `config/pdv.php`, `fiscal.php`, `waiter.php`, `kiosk.php`, `stock.php` e `connecttef.php` nesse repositório.
- Conteúdo de módulos e FAQ: `/Users/guilhermejeske/projetos/veddi/veddi-landing/scripts/modules_data.py` e `index.html`.
- Integrações: seções 99Food e Keeta de `sistema/CLAUDE.md`; a existência de código não comprova habilitação comercial em produção.
- O site público não pôde ser aberto pela ferramenta de pesquisa. As conclusões comerciais abaixo usam as fontes locais, não uma auditoria do ambiente publicado.

Os preços do perfil coincidem com os valores padrão do código e a landing local. Variáveis de ambiente e condições comerciais publicadas podem divergir. Não foi alterado o repositório do produto Veddi.

## Diagnóstico do perfil anterior

O perfil concentrava funcionalidades e preços na descrição e no diferencial. Não havia contexto separado para dependências, perguntas frequentes ou tratamento do contato. Não havia provas sociais cadastradas.

A dor era apresentada como fato geral, incluindo uma faixa de comissão de marketplaces. Isso não comprova quanto um prospect paga nem como ele opera. O novo perfil trata esses cenários como hipóteses a validar.

## Oferta e módulos mapeados

| Grupo | Conteúdo e condição | Quando investigar |
| --- | --- | --- |
| Canal próprio | Cardápio, link de pedidos, adicionais, delivery/retirada/consumo local, pagamentos online e cupons | Pedidos manuais, necessidade de canal próprio |
| Rotina dos pedidos | Agendamento, pausas, feriados e aceite com avisos | Organização de pedidos e disponibilidade |
| Gestão | Equipe/permissões, dashboard, relatórios, itens vendidos e carteira | Visibilidade de vendas e rotina da equipe |
| PDV | Mesas, comandas, caixa, divisão da conta, impressão e filas de produção; adicional | Salão, balcão e caixa |
| Garçom | Pedidos pelo celular; adicional, exige PDV na mesma filial | Atendimento nas mesas |
| Totem e maquininha | Autoatendimento e pagamento integrado; cobranças e equipamento próprios | Fila e atendimento no balcão |
| Fiscal | NFC-e; adicional e requisitos fiscais | Necessidade de emissão fiscal |
| Estoque Geral | Insumos, embalagens, fichas técnicas, XML NF-e, compras e CMV; adicional ou combo | Controle de insumos e custos |
| Marketplaces | iFood/99Food dependem de aprovação e conexão; Keeta consta como futura na landing | Uso confirmado de marketplace |

Não abrir a conversa listando módulos. Escolher o assunto pelo sinal disponível e validar a necessidade antes de explicar o recurso.

## Condições registradas no perfil

- Plano base: R$99/mês com uma filial; R$79/mês por filial adicional.
- Ativação: R$99 uma única vez, junto à primeira mensalidade após o teste.
- Teste: sete dias sem cartão, uma filial e pedidos ilimitados. Módulos pagos são liberados depois da assinatura.
- Adicionais por filial/mês: PDV R$99; Garçom R$99; Fiscal R$149; Totem R$199; Estoque Geral R$49.
- Estoque Geral incluso com PDV e Fiscal ativos na mesma filial.
- Maquininha integrada: R$60/mês por aparelho; exige PDV e Smart POS compatível.
- Totem: até três aparelhos por filial. Equipamento e condições de pagamento precisam ser considerados.
- Sem comissão do Veddi no canal próprio não significa ausência de taxas financeiras ou de credenciadora.

## Público, tratamento e abordagem

Público informado: pizzarias, hamburguerias, restaurantes, marmitarias, lanchonetes, sushi, açaí/sucos e delivery de comida. Manter exclusões já cadastradas. Dentro desses segmentos, investigar canal de pedidos e operação; não presumir dor ou capacidade de investimento.

Procurar dono, sócio operacional, gerente ou responsável por pedidos/delivery/salão. O cargo depende do assunto. Não presumir que a recepção decide nem que o nome encontrado no cadastro identifica quem está no WhatsApp.

Usar português do Brasil, tratamento por você e linguagem profissional. Confirmar identidade antes de cumprimentar pelo primeiro nome. Uma pergunta por mensagem, sem apelidos, gênero presumido ou familiaridade inventada.

Exemplos de abertura, para adaptação aos fatos disponíveis:

- Roteamento: “Oi! Sou do atendimento do Veddi. Com quem posso falar sobre os pedidos e o delivery de vocês?”
- Diagnóstico neutro: “Oi! Aqui é o atendimento do Veddi. Hoje vocês recebem os pedidos por WhatsApp, link próprio ou marketplace?”
- Salão, somente quando confirmado: “O Veddi também tem PDV para mesas e comandas. Como vocês organizam os pedidos do salão hoje?”
- Sistema existente: “Entendi. O que você gostaria de melhorar no sistema que usa hoje?”
- Preço: “O plano base custa R$99/mês com uma filial e ativação única de R$99 após o teste. PDV e outros módulos são adicionais.”
- Próximo passo após interesse: “Posso te mostrar o fluxo de pedidos do Veddi pelo WhatsApp?”

Responder dúvidas antes de retomar diagnóstico. Não exigir reunião de quem quer testar ou comprar. Encerrar diante de recusa e respeitar pedidos de parada.

## Fluxo implementado no ZapLeads

`Minha Empresa → Vendas` ganhou módulos, decisor-alvo, região, condições comerciais, perguntas frequentes, limites e abordagem preferida. Os campos são opcionais e têm validação de tamanho e de chaves.

`CommercialContext` normaliza o conteúdo. `LeadScoringService::profile()` entrega o contexto à qualificação. `OutreachWriter::empresaData()` o entrega à abordagem inicial, indicação e follow-up. `ReplyPlaybook` usa o mesmo contexto nas respostas de prospecção; o atendimento geral também recebe os dados comerciais.

As instruções distinguem oferta do vendedor, fatos do lead e hipóteses de dor. As preferências de tratamento não autorizam inventar funcionalidades ou ignorar limites. A política de identidade exige confirmação antes do cumprimento por nome.

## Aplicação e validação

- Perfil estruturado: `docs/contexto-comercial/veddi.json`.
- Aplicada somente a migration `2026_12_11_000005_add_commercial_context_to_empresas.php` no SQLite local.
- Atualizados apenas descrição, problema resolvido, diferencial e contexto comercial da empresa Veddi.
- Backup anterior em `storage/app/private/contexto-comercial/veddi-20261211-161257.json`, com permissão 0600.
- Conferida a igualdade entre valores gravados e o arquivo de contexto.
- 80 testes passaram, com 322 assertions: SalesProfile, OutreachWriter, AIService, LeadScoring, Referral e ScheduledCallback.
- Testes de IA usam respostas simuladas. Validam integração e regras enviadas; não medem conversão nem garantem obediência de um modelo real.

## Informações ainda necessárias

Região de atendimento não foi preenchida: a cidade cadastrada não comprova cobertura. Também precisam ser confirmados horários e canais de suporte, formato/prazo de implantação, migração de dados, equipamentos homologados, disponibilidade real das integrações por loja e condições financeiras vigentes.

Provas sociais continuam vazias até existirem casos autorizados e verificáveis. Não preencher com números de demonstração ou exemplos fictícios.

Mensagens já geradas e avaliações anteriores dos leads não foram reescritas. O contexto novo participa das próximas gerações e qualificações. Publicação do código e migration em outros ambientes não foram executadas.
