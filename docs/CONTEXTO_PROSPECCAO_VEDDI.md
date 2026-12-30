# Contexto comercial e prospecção do Veddi

Perfil revisado em 30/12/2026 para a empresa Veddi no SQLite local.

## Fontes oficiais

Foram consultadas as 36 páginas do [mapa do site](https://veddi.com.br/sitemap.xml), incluindo os sete segmentos e as páginas de módulos. A revisão atualiza o levantamento local de 11/12/2026.

- [Preços](https://veddi.com.br/precos.html) e [termos](https://veddi.com.br/termos-de-uso.html) sustentam valores, testes e dependências. A tabela indica conferência em 23/12/2026.
- [Marketplaces](https://veddi.com.br/modulos/marketplaces.html), [WhatsApp](https://veddi.com.br/modulos/whatsapp.html) e [Financeiro](https://veddi.com.br/modulos/financeiro.html) detalham as integrações, a funcionalidade em desenvolvimento e o módulo adicional.
- [Contato](https://veddi.com.br/contato.html), [cancelamento](https://veddi.com.br/politica-cancelamento.html), [privacidade](https://veddi.com.br/politica-privacidade.html) e [entrega](https://veddi.com.br/politica-entrega.html) orientam as respostas de atendimento.
- A persona, o encaminhamento de suporte e a abordagem por segmento seguem a configuração interna. O telefone público é o contato geral.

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
| Marketplaces | iFood, 99Food e Keeta incluídos, sujeitos à aprovação e conexão por loja | Uso confirmado de marketplace |
| Financeiro | Contas, conciliação, repasses, fluxo de caixa, DRE e estimativa de impostos | Controle financeiro |
| WhatsApp | Avisos autorizados via Meta. Pedidos por conversa em desenvolvimento | Atendimento pelo celular |

Não abrir a conversa listando módulos. Escolher o assunto pelo sinal disponível e validar a necessidade antes de explicar o recurso.

## Condições registradas no perfil

- Plano base: R$99/mês com uma filial; R$79/mês por filial adicional.
- Ativação: R$99 uma única vez, junto à primeira mensalidade após o teste.
- Teste: sete dias sem cartão, uma filial e pedidos ilimitados. O teste da conta exclui adicionais. Cada módulo elegível tem teste separado de 14 dias por empresa em filial ativa, sujeito aos pré-requisitos. Expira sem cobrança se não contratado.
- Adicionais por filial/mês: PDV R$99; Garçom R$99; Fiscal R$149; Totem R$199, Estoque Geral R$49 e Financeiro R$49.
- Estoque Geral incluso com PDV e Fiscal ativos na mesma filial.
- Maquininha integrada: R$60/mês por aparelho; exige PDV e Smart POS compatível.
- Totem: até três aparelhos por filial. Equipamento e condições de pagamento precisam ser considerados.
- Sem comissão do Veddi no canal próprio não significa ausência de taxas financeiras ou de credenciadora.

## Público, tratamento e abordagem

Público informado: pizzarias, hamburguerias, restaurantes, marmitarias, lanchonetes, sushi, açaí/sucos e delivery de comida. Manter exclusões já cadastradas. Dentro desses segmentos, investigar canal de pedidos e operação; não presumir dor ou capacidade de investimento.

Procurar dono, sócio operacional, gerente ou responsável por pedidos/delivery/salão. O cargo depende do assunto. Não presumir que a recepção decide nem que o nome encontrado no cadastro identifica quem está no WhatsApp.

Usar português do Brasil, tratamento por você e linguagem profissional. Confirmar identidade antes de cumprimentar pelo primeiro nome. Uma pergunta por mensagem, sem apelidos, gênero presumido ou familiaridade inventada.

Exemplos de abertura, para adaptação aos fatos disponíveis:

- Roteamento: “Oi! Sou a Ana da Veddi. Com quem posso falar sobre os pedidos e o delivery de vocês?”
- Diagnóstico neutro: “Oi! Aqui é a Ana da Veddi. Hoje vocês recebem os pedidos por WhatsApp, link próprio ou marketplace?”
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
- O perfil inclui as informações da empresa, público, oferta, diferenciais, links de cadastro e os sete campos de contexto comercial.
- A revisão local abrange também os documentos de planos, objeções, suporte a marketplaces e cancelamento. A reindexação usa o serviço de conhecimento da aplicação.
- As mudanças valem para novas consultas. Mensagens anteriores, exclusões de segmentos, roteamento e permissões de envio permanecem inalterados.

## Informações ainda necessárias

Confirmar cobertura por localidade, horários de suporte, implantação, migração, modelos de equipamentos e habilitação de cada loja. A sede em Maringá não determina a área atendida.

Provas sociais continuam vazias até existirem casos autorizados e verificáveis. As telas de exemplo usam dados fictícios.
