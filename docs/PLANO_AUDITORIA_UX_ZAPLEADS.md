# Plano de auditoria de UX e front-end do ZapLeads

## Diagnóstico inicial

A prioridade é encurtar o caminho entre encontrar um lead, atender a conversa e registrar o próximo passo. A segunda é tornar a implantação de uma empresa previsível, com contexto e estado claros entre configuração, revisão e piloto. O sistema já tem componentes compartilhados, navegação adaptável e suporte a foco e Escape em partes do painel. A auditoria deve aproveitar essa base.

A primeira passagem usou Chrome via Playwright sobre o commit `059069d`, em uma cópia local com SQLite e dados fictícios. Foram **170 visitas a 42 caminhos e variantes de URL**. Houve 166 respostas HTTP 200, três acessos negados esperados e um 404 para uma marca inexistente. A matriz incluiu visitante, proprietário, operador, superadmin, admin de marca e usuário em onboarding. As larguras de 320, 390, 768 e 1440 px foram aplicadas a visitante, proprietário e superadmin. As demais sessões foram abertas em 1440 px. Parte dos fluxos foi exercitada por cliques e formulários. A cobertura de renderização é mais ampla que a cobertura ponta a ponta.

Foram aplicadas as skills investigate-first, UI/UX Design Review, responsive-design e playwright. Recursos externos do navegador ficaram bloqueados e nenhum worker foi iniciado. A validação de mapas, Receita, IA, WhatsApp, DNS, TLS e entrega de e-mail depende de fixtures ou de homologação com provedores. Leitores de tela, dispositivos físicos, espanhol e volume de produção ainda precisam de cobertura dedicada.

O cadastro fictício concluiu o onboarding e abriu o Dashboard. O catálogo capturou um contato e devolveu o link de WhatsApp. No painel, foram exercitados o filtro de Leads, a abertura e o fechamento do dossiê e dos modais, a conversa móvel, a troca de mês e de empresa, o histórico de Prospecção até a revisão e a seleção de lead no Simulador. O wizard do superadmin alternou entre os três modos. O menu móvel recebeu foco ao abrir e fechou com Escape.

## Achados priorizados

| Prioridade | Evidência | Mudança proposta |
|---|---|---|
| Alta | Em uma conversa aberta, o botão de envio tem só um SVG, sem nome acessível no DOM. O campo de mensagem depende do placeholder. [Chat](../resources/views/livewire/chat/chat-panel.blade.php#L341) | Rotular campo e botão, anunciar envio, falha e retentativa. Verificar uso com teclado, leitor de tela e teclado virtual. |
| Alta | O status da chave de IA ultrapassa a largura do conteúdo em Empresa e na aba Dados do Estúdio, em 15 px a 390 px e 85 px a 320 px. A faixa de status na aba Agentes ultrapassa 21 px a 320 px. [Configurações](../resources/views/empresa/partials/settings.blade.php#L45) · [Agentes](../resources/views/livewire/platform/agents-manager.blade.php#L20) | Permitir quebra nos indicadores de status e verificar rótulos longos em marca personalizada, espanhol e zoom. |
| Alta | Em Piloto, clicar no nome do lead de uma reunião retornou HTTP 500 e o dossiê permaneceu fechado. O evento envia `leadId` e o listener recebe `id`. [Botão da reunião](../resources/views/livewire/autopilot/autopilot-panel.blade.php#L256) · [Listener](../app/Livewire/Leads/LeadDossier.php#L66) | Corrigir a ligação e validar o caminho reunião → dossiê → retorno à lista. |
| Alta | Piloto apresenta **Ligar**, **Ativar operação**, **Ativar modo 100% autônomo** e **Pausar toda automação** na mesma tela. Operações também aparece como rota própria e aba da Plataforma. [Piloto](../resources/views/livewire/autopilot/autopilot-panel.blade.php#L19) · [Rotas](../routes/web.php#L112) | Mapear efeitos e permissões antes de fundir controles. Dar a cada ação um nome pelo seu efeito, mostrar o estado atual e oferecer um ponto principal de operação. |
| Média | Na lista de Leads, **Excluir todos** disputa espaço com **Adicionar lead** e **Recalcular scores**. A busca por “Maria” filtrou a lista corretamente. [Leads](../resources/views/livewire/leads/leads-table.blade.php#L19) | Deixar adicionar como ação principal, agrupar manutenção e mover exclusão em massa para um ponto que mostre escopo e confirmação. |
| Média | Em Prospecção, o botão **Buscar clientes** fica abaixo da primeira dobra em 1440 × 900 com a configuração testada. A tela exibe **Buscas salvas** e **Buscas recentes** na entrada. [Prospecção](../resources/views/livewire/prospecting/prospecting-wizard.blade.php#L19) | Testar uma entrada com cliente, fonte e área, filtros avançados agrupados e um único acesso ao histórico. No progresso, explicitar a próxima ação e a diferença entre rascunho e envio. |
| Média | Calendário e Produtos repetem o mesmo título de nível 1. As telas de recuperação e redefinição de senha abertas na passagem inicial ficaram sem `h1`. [Calendário](../resources/views/livewire/agenda/calendar-panel.blade.php#L4) · [Produtos](../resources/views/produtos/index.blade.php#L8) | Usar o cabeçalho do layout para o título principal e manter títulos de seção em níveis coerentes. |
| Média | Com a CDN bloqueada, Leads gerou `ReferenceError: L is not defined`, embora a lista e o filtro continuassem utilizáveis. [Dependência do mapa](../resources/views/leads/index.blade.php#L3) | Tratar indisponibilidade do mapa e manter a busca e os filtros utilizáveis. Medir se vale empacotar a dependência ou carregá-la ao abrir o mapa. |
| Média | O Estúdio do superadmin tem nove abas. A criação oferece três modos e o menu administrativo tem **Operações & Empresas** e **Empresas** como destinos distintos. [Abas](../resources/views/platform/studio.blade.php#L9) · [Wizard](../resources/views/livewire/admin/create-tenant-wizard.blade.php#L24) · [Menu](../resources/views/layouts/partials/nav.blade.php#L18) | Testar uma entrada de implantação centrada em Projeto e próximo passo. Manter links diretos para configurações e medir se os modos de criação reduzem tempo para perfis diferentes. |

## Matriz de telas e jornadas

| Área | Telas e variantes | Percurso para homologação |
|---|---|---|
| Acesso e conta | Login, cadastro, onboarding da empresa, recuperação, redefinição, verificação, confirmação de senha, perfil e 403 | Cadastro → empresa → primeiro uso. Testar erros, localização negada, link expirado, retorno após login, troca de idioma e saída. |
| Catálogo e loja | Catálogo público, Produtos e Minha Empresa | Publicar e ocultar produto → abrir catálogo móvel → preencher contato → handoff para WhatsApp. Testar loja vazia, campos inválidos e geolocalização negada. |
| Trabalho diário | Dashboard, Leads, dossiê, Chat e Calendário | Achar lead → abrir dossiê → abrir conversa → assumir atendimento → registrar agendamento → voltar ao lead. Cobrir lista vazia e cheia, busca, filtros, teclado e reconexão. |
| Prospecção | Perfil, histórico, resultados, revisão de abordagens, fila, quadro de acompanhamento e Simulador | Iniciar ou reabrir busca → selecionar resultados → revisar → aprovar ou descartar → acompanhar. Exercitar Mapas e Receita, zero resultados, fila demorada, falha parcial, retentativa e simulação com dados fictícios. |
| Operação da empresa | Piloto automático, vendedores, reuniões, limites, Calendário e conexões, WhatsApp em Minha Empresa, Conhecimento, Equipe e Operações | Identificar pré-requisito → configurar canal e agenda → iniciar piloto → supervisionar → pausar ou recuperar. Comparar proprietário, admin da empresa e operador. |
| Administração | Operações & Empresas, Empresas, Nova Empresa, Agentes & Fluxos, Custos e Marcas e Domínios | Provisionar empresa → alternar empresa → abrir Estúdio → acompanhar saúde, quota e custos. Exercitar fluxos guiado, rápido e IA, exportação, estados de marca e domínio e confirmações administrativas. |
| Estúdio do superadmin | Projeto, Dados, Agentes IA, Fluxos, Integrações, Templates, Conhecimento, Equipe e Operações | Briefing → projeto em rascunho → configurar agente, fluxo e base → simular → publicar → homologar → piloto → ativar ou voltar à revisão. Cobrir versões, rollback, ações com aprovação e perda de conexão. |
| Marca e navegação | Painel da marca, menu desktop e móvel, troca de empresa, idioma e perfil | Navegar como admin de marca e empresa, com módulos diferentes e empresa única ou múltiplas. Comparar nome da empresa ativa, abas, permissões, links diretos e botão Voltar. |

## Ordem de execução

1. **Baseline e correções verificáveis.** Reproduzir cada achado com rota, perfil, largura, passos e evidência. Priorizar dossiê da reunião, composição do chat, quebra de layout e hierarquia de títulos. Usar Chrome, Safari móvel e Android. Rodar axe em estados abertos e testar foco e anúncios com VoiceOver. Referência para reflow, foco, contraste, nomes acessíveis, status e tamanho de alvo. [WCAG 2.2 Quick Reference](https://www.w3.org/WAI/WCAG22/quickref/)
2. **Trabalho diário.** Medir quantas ações, mudanças de tela e retornos são necessários para achar um lead, atender e agendar. Testar um protótipo com histórico único de prospecção, ação principal clara e retorno que preserve filtro, posição e empresa ativa. Medir tempo de carregamento, quantidade de requisições Livewire, renderização de mapas e resposta a interações. Validar com listas pequenas e grandes.
3. **Implantação e operação.** Comparar o fluxo atual com um protótipo que mostra o próximo passo e o motivo de cada bloqueio. Começar por Nova Empresa → Projeto → Simulação → Piloto. Mapear os controles de pausa e ativação por efeito e por perfil. Validar publicação, rollback e recuperação com integrações de teste.
4. **Regressão por papel e dispositivo.** Cobrir português e espanhol, identidade de marca, permissões, teclado, zoom, conexão lenta e retornos após erro. Reexecutar as jornadas usando a mesma massa e registrar o antes e depois.

### Critérios de saída

- Cada jornada principal tem um caminho reproduzível, com resultado, perfil, largura e evidência.
- A 320 px, nenhuma página principal exige rolagem horizontal. A rolagem local fica reservada a conteúdo que exige duas dimensões, como mapas e tabelas extensas.
- Cada ação principal tem nome acessível, foco visível e feedback de progresso, sucesso ou erro. Modais devolvem foco ao acionador. No toque, priorizar áreas de 44 × 44 px nos controles principais.
- Os protótipos reduzem ações ou tempo nas tarefas avaliadas. Registrar a linha de base, o resultado e qualquer contrapartida observada em testes com operadores e administradores.
- O piloto identifica empresa, canal, estado e efeito da próxima ação. Trocas de empresa, permissões de edição e confirmações críticas são validadas pelos fluxos normais do produto.

## Aplicação e validação

Aplicadas as correções do dossiê da reunião, nomes acessíveis do chat, área dos botões de composição, quebra de linha com Shift+Enter, feedback de carregamento e validação do campo de mensagem. Os indicadores de status e o upload de material agora cabem em telas estreitas. Calendário e Produtos usam títulos de seção, e recuperação e redefinição de senha ganharam título principal. A indisponibilidade do mapa apresenta uma mensagem e permite continuar pela lista.

Leads passou a destacar Adicionar lead e reunir manutenção em Mais ações, com escopo explícito. Prospecção usa histórico único, filtros recolhíveis e ação de busca fixa durante a rolagem do formulário. O histórico foi corrigido para abrir dentro da tela móvel. No Piloto, os controles de prospecção têm nomes específicos e os controles gerais ficam em uma seção expansível com os efeitos descritos. O menu administrativo usa Operações, e o Estúdio oferece acesso direto ao acompanhamento da implantação. As novas mensagens voltadas à empresa têm tradução em espanhol.

Validação executada em cópia isolada com dados fictícios.

- Build Vite concluído.
- PHPUnit concluído com 67 testes e 322 assertions.
- Nova passagem por 170 combinações de rota, perfil e largura, sem HTTP 500, erro JavaScript ou overflow do conteúdo principal.
- Dossiê da reunião abriu com HTTP 200. Chat móvel, busca de leads, fechamento de modais, troca de mês e empresa, catálogo, cadastro e onboarding, edição de produto, seleção de lead no Simulador e modos do wizard foram exercitados.
- Histórico de Prospecção testado separadamente após a correção móvel, abrindo resultados e avançando à revisão.
- Verificação de whitespace concluída com git diff --check.

A homologação com dispositivos físicos, leitores de tela e provedores externos continua pendente. A tradução em espanhol foi incluída, mas a matriz completa nesse idioma ainda precisa de execução. Medições com usuários, volume de produção e comparação de tempo por tarefa também permanecem no roteiro. Os testes locais validam renderização e os percursos descritos, sem comprovar ganho de produtividade dos usuários.
