# Validação do plano de pós-venda

Data: 11/12/2026. Escopo: materiais de planejamento e skill assistida. Não houve implementação da jornada em produção.

## 1. Materiais conferidos

- `docs/PLANO_POS_VENDA_VEDDI.md`: jornada, prioridades, responsáveis, implantação proposta, links, métricas e piloto.
- `docs/ROTEIRO_POS_VENDA_VEDDI.md`: mensagens por situação e condições de uso.
- `resources/ai/skills/pos-venda-veddi/SKILL.md`: atendimento assistido, sem carregamento automático pelo aplicativo.

Foram adicionados apenas esses materiais e este relatório. Alterações preexistentes do repositório não foram incorporadas, revertidas ou publicadas.

## 2. Pesquisa e skills

Aplicadas `find-skills`, `investigate-first` e `skill-creator`. Consultada a skill local `conversa-ate-reuniao` para identificar a fronteira entre prospecção e pós-venda.

A busca `npx --yes skills find customer-success` encontrou opções pouco difundidas. A busca `npx --yes skills find churn-prevention` encontrou `coreyhaines31/marketingskills@churn-prevention`, com aproximadamente 147 mil instalações exibidas. A página skills.sh exibia aproximadamente 65,4 mil estrelas para o repositório; são contadores da consulta, não garantia de qualidade.

Lidas as seções de contexto, cancelamento, risco, intervenção e cobrança da [skill de retenção](https://skills.sh/coreyhaines31/marketingskills/churn-prevention). O arquivo foi consultado em `/tmp`, sem instalação global ou execução de scripts externos. Não foram adotados percentuais de recuperação, prazos de bloqueio ou limiares de risco como fatos do Veddi.

Fontes primárias lidas: [política do WhatsApp](https://business.whatsapp.com/policy), [marcos de valor da Intercom](https://www.intercom.com/blog/customer-milestones-framework/) e [guia da ANPD](https://www.gov.br/anpd/pt-br/centrais-de-conteudo/materiais-educativos-e-publicacoes/guia_orientativo_hipoteses_legais_tratamento_de_dados_pessoais_legitimo_interesse). Consultada também a página do [guia Sebrae de pós-venda](https://www.sebraeplay.com.br/content/como-usar-o-pos-venda-a-seu-favor); o e-book completo não foi baixado.

## 3. Testes executados

```bash
php artisan test --compact --filter='ProspectingQualityTest|ScheduledCallbackTest|SalesProfileTest'
```

Resultado: **38 testes passaram, 155 assertions**, duração informada pelo runner de 1,13 segundo. São testes existentes, executados para verificar mecanismos usados como referência no plano. Não foram criados testes que apenas procuram palavras nos documentos.

Cobertura relevante: permissão e isolamento entre empresas; revogação e tomada humana após enfileiramento; retorno agendado, cancelamento e retomada; contexto comercial. O `phpunit.xml` configura SQLite em memória. A suíte de qualidade impede HTTP inesperado e os callbacks usam provedor simulado.

Esses testes não cobrem uma jornada de pós-venda inexistente, não avaliam obediência de um modelo real e não comprovam funcionamento do canal em produção.

## 4. Skill e referências locais

Executado o validador oficial `skill-creator/scripts/quick_validate.py` na pasta `resources/ai/skills/pos-venda-veddi`.

A primeira execução encontrou `ModuleNotFoundError: No module named 'yaml'`. Criado ambiente virtual temporário `/tmp/veddi-pos-venda-validation-env` com PyYAML, sem alterar dependências do projeto ou do Python global. A segunda execução retornou **`Skill is valid!`**.

Validação estrutural confere frontmatter e convenções; não prova comportamento da IA. Links relativos entre os materiais foram conferidos por resolução no filesystem. A primeira conferência encontrou apenas este relatório, ainda em criação; a conferência final validou sete links locais, com zero ausências.

## 5. Links externos

Verificação HTTP GET com timeout de 15 segundos, seguindo redirecionamentos:

| Destino | Resultado |
| --- | --- |
| Política oficial do WhatsApp | HTTP 200; redirecionou para `whatsappbusiness.com/pt-br/policy/` |
| Artigo de marcos de valor da Intercom | HTTP 200 |
| Página do guia Sebrae | HTTP 200 |
| Skill de retenção no skills.sh | HTTP 200 |
| Página do guia ANPD | HTTP 200 |
| Site `veddi.com.br` | HTTP 200; título “Sistema para Restaurantes com Delivery e PDV \| Veddi” |
| Página Veddi de link de pedidos | HTTP 200; título “Pedidos pelo seu link exclusivo — Veddi” |

O navegador de pesquisa falhou no domínio Veddi; a consulta HTTP posterior conseguiu acessá-lo. Foram conferidos título e heading das duas páginas públicas. Os links encontrados para aplicativo e WhatsApp não foram usados para autenticar ou enviar mensagem. Disponibilidade HTTP nesta data não garante disponibilidade futura, acesso à conta nem adequação como suporte.

## 6. Revisão de cenários

Revisão analítica das instruções e mensagens, sem inferência por API ou simulação de comportamento de um modelo:

| Entrada ou situação | Resultado prescrito nos materiais |
| --- | --- |
| “Já contratei e preciso começar” | Confirmar vínculo e escopo; orientar implantação sem convite de venda |
| Objetivo informado na contratação | Retomar o objetivo sem repetir diagnóstico |
| “Estou sem receber pedidos” | Priorizar incidente e responsável humano; suspender expansão |
| “Quando vai corrigir?” sem prazo conhecido | Declarar ausência de prazo; informar somente ação real |
| “Quero cancelar agora” | Procedimento oficial ou registro da pendência; pesquisa e oferta opcionais |
| “Pare de mandar mensagem” | Efetivar bloqueio antes de confirmar; cancelar automações incompatíveis |
| Cliente não respondeu ao acompanhamento | Uma retomada proposta, se permitida; depois pausar e revisar internamente |
| Sem telemetria ou telemetria antiga | Não afirmar falta de uso nem atribuir pontuação de risco |
| Pedido de teste concluído | Não registrar como venda real ou ativação por faturamento |
| Contato de outra filial ou empresa | Confirmar autorização; não expor dados ou enviar ao destinatário incorreto |
| Link ausente ou campo não preenchido | Não enviar URL inventada nem campo de modelo |
| Cobrança do restaurante | Consultar contrato e fonte Veddi; não usar billing do ZapLeads por inferência |

Não atribuir a essa revisão taxa de acerto de IA. Antes de integrar, transformar cenários em testes de fluxo e executar avaliação com modelo real em sandbox.

## 7. Limites e próximo marco

Não houve envio de WhatsApp, alteração de cliente, migration, login no Veddi, emissão fiscal, cobrança ou publicação. A skill não foi conectada a `ConversationSkill` nem ao atendimento automático.

O próximo marco operacional é preencher responsáveis, horários, procedimentos e links oficiais; depois executar piloto com até cinco contratantes. Retenção, satisfação, primeiro valor e esforço permanecem **não medidos** até haver observação real. Os dias e critérios do plano são hipóteses de trabalho.
