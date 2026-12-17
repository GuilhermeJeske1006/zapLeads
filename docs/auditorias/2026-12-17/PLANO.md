# FA labs | Auditoria do fluxo e plano de melhoria
17 de dezembro de 2026 · ambiente local · versão do diretório de trabalho

**Decisão recomendada** — Manter a implantação em revisão até obter uma resposta entregue pela versão aprovada. A prioridade é alinhar o que o painel anuncia com o que o cliente consegue usar. Há suporte para gerar e revisar projetos. Os registros locais ainda não comprovam operação de ponta a ponta.

## Aplicação local do plano

Os achados e os números da auditoria inicial aparecem abaixo como referência histórica. Esta seção registra as mudanças posteriores. A implantação continua em revisão.

| Área | Aplicado e verificável localmente | Pendente |
|---|---|---|
| Cadastro e prospecção | O cadastro manual valida o número, oferece abrir o contato existente e bloqueia repetição do nome e telefone na mesma empresa. Outro nome exige confirmação de telefone compartilhado. O filtro de distância aceita uma opção por vez. A busca permite salvar o perfil comercial. Cadastro, edição por IA e briefing usam o limite de 818 caracteres para cliente ideal. | Revisar importações que convergem para o mesmo telefone após enriquecimento. Confirmar os números dos dez cadastros sinalizados. |
| Campos personalizados | A criação protege a chave por empresa e entidade, inclusive quando arquivada. A tela mostra uso e impede mudar o tipo ou retirar opções quando há valores salvos. | Validar equivalência dos campos comerciais com cada empresa antes de migrar. Manter os históricos e as definições sem uso até essa decisão. |
| Jornada do cliente | O início indica a próxima ação para perfil ou WhatsApp e exige canal com estado ready para dispensar a orientação de conexão. O horário do bot ganhou configuração independente da agenda. A tela de canais exibe limite e verificação. A lista de leads mostra próxima tarefa e prazo e salva as preferências de telefone e localização por usuário, empresa e navegador. | Validar com cinco pessoas, concluir revisão de acessibilidade e consolidar os demais dados comuns do assistente. |
| Superadmin | Preparar, Configurar e Operar agrupam as nove abas do Estúdio. Os dois modos compartilham o formulário de proprietário. A criação abre em rascunho por padrão. A lista mostra etapa e configuração do canal. A exclusão fica em Mais ações. O motor respeita o bloqueio global. A ausência de execuções deixa de aparecer como sucesso. | Validar a navegação com usuários novos. O painel diferencia canal conectado, canal a reconectar e configuração ausente. Confirmar entrega em piloto antes de publicar para outros clientes. |
| Domínios | A rotina de verificação inclui pendentes. O painel apresenta instrução, datas e bloqueia o botão de TLS antes da verificação DNS. | Publicar registros no provedor, verificar DNS, instalar certificado no modo manual e testar HTTPS e isolamento por host. |
| Integrações | A interface salva conexões pausadas e exige teste válido para ativar. Alterações relevantes invalidam o teste e resultados antigos são descartados. Há suporte a Basic, mapeamento de entrada, seleção de campos de retorno por caminho JSON e prévia local da requisição com dados fictícios. | Homologar a execução por operação em sandbox, validar os caminhos escolhidos com os provedores reais. A prévia não faz chamada externa. |

### Dados locais e validação operacional

- O backup SQLite anterior à consolidação ficou fora do repositório em `~/.local/share/fa-backups/leads-20261217-145742.sqlite`. A cópia contém dados privados. Restaurar em uma base separada para consulta, pois substituí-la sobre o banco atual descartaria alterações posteriores.
- O cadastro 1116 incorporou o histórico de uso da API do 1124. Os dois tinham o mesmo nome, telefone, CNPJ e empresa, mas IDs distintos na Overture. Comparei os contatos, sócios e a tarefa aberta antes de remover a cópia. Restaram 361 leads, sem outro grupo com essa combinação completa. A integridade SQLite e as chaves estrangeiras passaram.
- Os dez registros sem telefone válido aparecem no novo filtro. Somente dois têm números alternativos, ambos fixos com confiança de 30. Não os promovi a WhatsApp. Mantive as chaves e ajustei cinco rótulos locais sem valores preenchidos para diferenciar porte comercial, observações sobre o decisor, confirmação pela equipe, nota do vendedor e sistemas utilizados.
- Habilitei `WHITE_LABEL_LOCAL_PREVIEW=true` no ambiente local. A prévia exige ambiente local, conexão de loopback, subdomínio de empresa registrado com final `.localhost` e marca ativa. Não altera a verificação pública. No Chrome a 375 px, o login e a configuração de marca retornaram HTTP 200 para veddi, alfa e gjtech. Um endereço desconhecido retornou HTTP 404 nas duas rotas. O exemplo de configuração mantém a prévia desligada.
- O WuzAPI local rejeitou os tokens dos canais 3 e 4 com HTTP 401. O servidor confirmou que eles não estavam cadastrados. Desativei esses canais e criei o canal padrão 5, Teste local, com limite de uma prospecção ao dia. A sessão gerou QR e expirou sem pareamento. A operação da empresa 2 continuou pausada. Para parear, abrir Minha Empresa, WhatsApp, Teste local, Reconectar e ler o novo QR no telefone autorizado.
- A conexão Veddi está pausada e sem token Bearer. O teste local interrompeu antes da requisição. O último teste externo registrado retornou HTTP 404 no caminho `/health`. Confirmar a rota do provedor e cadastrar o token antes de repetir. Não habilitar automações somente com base na prévia.

### Testes após as mudanças

- PHPUnit passou com 935 testes e 4.868 verificações. O build de produção do Vite e a verificação de espaços do Git passaram.
- O roteiro `scripts/qa-fluxos.cjs` percorreu 13 rotas de proprietário e 7 de superadmin com os idiomas português e espanhol selecionados. Em cada rota, mediu a largura do documento em 320, 375, 390, 768, 1366 e 1440 px. Nas 240 combinações, não houve largura excedente no documento, erro HTTP local capturado ou exceção JavaScript. A medição não detecta todos os cortes internos nem garante tradução completa.
- No Chrome, o roteiro cadastrou um lead, tentou repetir o cadastro e confirmou o bloqueio. Verificou a persistência das colunas após recarregar a página. Abriu as nove abas do Estúdio e criou uma empresa em rascunho. Avançou para revisão, baixou e leu o pacote JSON e pausou e retomou a empresa fictícia. O teste revelou e permitiu corrigir o erro de motivo opcional ausente nos dois painéis.
- Para reproduzir, use uma cópia local isolada com Playwright, Chrome, contas fictícias owner@example.test e admin@example.test com senha de fábrica, empresa 1 de slug demo e onboarding concluído. Execute `QA_BASE=http://127.0.0.1:18747 node scripts/qa-fluxos.cjs` com o servidor nessa porta. O roteiro cria registros nessa cópia.
- A validação externa de DNS, TLS, entrega de WhatsApp e integrações com credenciais reais permanece pendente. A publicação e o piloto têm cobertura automatizada no backend. A homologação completa pelo navegador ainda depende de canal pareado e atendimento validado.

## Evidência e limites da auditoria inicial

- Comparei o README, rotas, telas, serviços e testes. Rodei PHPUnit com SQLite em memória. Passaram 927 testes com 4.776 verificações. Migrações e build Vite passaram em cópia isolada.
- Entrei como superadmin e proprietário fictícios no Chrome via Playwright. Abri 20 caminhos em 375 × 812 e 1366 × 812. Todos terminaram em HTTP 200, inclusive o atalho Agentes que abriu o Estúdio da única empresa. Sem erros JavaScript capturados ou largura excedente no corpo da página. Isso não exclui cortes internos.
- [Capturas de celular](375sheet.png) e [capturas de computador](1366sheet.png) mostram a primeira tela, com dados mínimos. Configuração padrão na cópia. Consultei separadamente a base local e o DNS em modo de leitura. As contagens abaixo são locais e abrangem empresas distintas.
- A suíte cobre comportamentos com serviços simulados. Não houve envio real, chamada paga de IA, alteração de DNS, emissão de certificado ou escrita em ERP. Produção, qualidade de respostas reais e facilidade percebida por clientes continuam sem homologação. Não há certificação WCAG.
- O navegador cobriu login e navegação. Cadastro inicial, permissões de membros, ações de formulários, publicação, webhooks e recuperação de erros têm evidência parcial de código ou testes. Faltam percursos visuais completos com dados densos, marcas, espanhol e aparelhos reais.

## Promessas e lacunas

| Promessa | Evidência | Consequência e decisão |
|---|---|---|
| Criar em rascunho e revisar antes de operar | A geração por IA desliga publicação. No assistente manual, agencyDraft inicia falso e botAtivo verdadeiro. A opção de rascunho exige marcação. | O template pode ser publicado fora da revisão. Tornar rascunho padrão em Rápido e Guiado. Separar criação e ativação. |
| Gerar a partir de texto ou áudio | Testes cobrem transcrição, prévia, edição, expiração, resposta truncada, agente, fluxo, integração, ferramenta, base e campo. Integração e ferramenta geradas ficam pausadas. | Mostrar por item o que foi sugerido, salvo, publicado, conectado e testado. Uma prévia preenchida ainda depende de salvamento. Validar conteúdo com briefing real autorizado. |
| Operar com agente configurável | Com motor global desligado, a tela oferece ativação e confirma sucesso ao mudar apenas a empresa. O motor exige ambas as chaves. A chave global está ligada no ambiente local original. | Mostrar estado efetivo, versão em uso e motivo de fallback. Evitar confirmar ativação indisponível. |
| Medir sucesso e custo | Com zero execuções, Operações mostra 100% de sucesso. Custos usam preço de tabela. | Exibir “Sem execuções”, período e amostra. Identificar custo estimado no cartão e CSV. |
| Publicar após teste válido | Reproduzi em base isolada com resultado positivo simulado. Trocar token e caminho de teste manteve last_test_ok verdadeiro. O checklist aceita esse campo. | Uma credencial nova pode herdar aprovação. Invalidar o teste na edição e exigir nova verificação da configuração vigente. |
| Usar domínio próprio | 3 subdomínios de empresa pendentes, nenhum TLS ativo. O resolvedor da aplicação não encontrou o TXT esperado em nenhum. Esse tipo dispensa CNAME na regra atual. | Nenhum dos três está pronto. O comando horário ignora pendentes. Orientar a primeira verificação e separar falha de propriedade, roteamento e certificado. |
| Atender pelo WhatsApp | Dois canais WuzAPI habilitados, ambos desconectados. Scheduler e dois workers com sinais recentes. As 15 falhas de envio registradas são históricas, de maio. | Habilitado não garante conexão. Mostrar reconexão e última entrega. Não reenviar a fila histórica sem revisão. |
| Replicar e ativar projetos | Dois projetos em rascunho, um em revisão. Há versão publicada em 6 de 14 agentes e 3 de 8 fluxos. | Contagens não provam geração incompleta. Comparar itens esperados e criados por projeto, incluindo dependências e versões. |

### Onde confirmar no repositório

- Criação e geração em `app/Livewire/Admin/CreateTenantWizard.php:101,609-620`, `app/Services/Admin/AiAutoSetupService.php:469` e `tests/Feature/AiAutoSetupAndRecommendedImprovementsTest.php`.
- Ativação em `app/Livewire/Platform/AgentsManager.php:242`, `app/Services/Agents/AgentEngine.php:132` e `app/Services/Operations/ObservabilityService.php:65`.
- Validação em `app/Services/Tools/IntegrationHub.php:54-71,147-164` e `app/Services/Agency/ProjectDeployment.php:159-175`. O checklist também exige todos os domínios ativos, inclusive se houver um cadastro antigo desativado. Definir quais endereços o projeto exige e testar a substituição.
- DNS em `app/Models/Domain.php:104`, `app/Services/WhiteLabel/DomainService.php:101`, `app/Console/Commands/RefreshDomains.php:22` e `routes/console.php:44`. Testes de isolamento em `WhiteLabelDomainFixesTest`.

## Layout e jornada do cliente

A sequência em quatro etapas da prospecção e o aviso de agenda desligada dão boas referências para as outras telas. No celular, a primeira tela perde espaço para indicadores, filtros e termos técnicos. A principal melhoria é indicar uma ação útil em cada estado.

| Área observada | Mudança proposta | Como aceitar |
|---|---|---|
| Login, início e empresa | Na primeira entrada, substituir quatro indicadores zerados por “Complete sua empresa”, “Conecte o WhatsApp” ou “Teste o atendimento”, conforme o estado. Adiar coordenadas e opções avançadas. | Primeiro passo visível sem rolar a 375 px. Voltar mantém progresso. |
| Produtos e loja pública | Distinguir catálogo vazio de loja pronta. Oferecer prévia após cadastrar produto. Garantir contato mesmo sem geolocalização. | Publicar produto fictício e conferir mensagem, destinatário e marca com localização negada. |
| Leads e prospecção | Recolher filtros secundários. Manter busca, contagem e etapa atual visíveis. Mostrar destinatários, limite e aprovação antes do envio. | Localizar lead, revisar e cancelar sem disparo. Preservar filtros ao retornar. |
| Piloto automático e calendário | Converter pendências em links para configuração. Distinguir automação de prospecção do piloto de atendimento. | Resolver agenda desligada e voltar ao ponto inicial. Conferir horário, responsável e conflito de reserva. |
| Chat e simulador | Explicar o chat vazio. Distinguir simulação de prospecção e teste da versão no Estúdio. Mostrar custo possível e efeitos antes de executar. | Cliente identifica se haverá envio e sabe assumir conversa e pausar o bot. |
| Operações, equipe e perfil | Trocar “Acionar Kill Switch” por “Pausar automações” com escopo e retomada. Corrigir texto em inglês no perfil PT. | Proprietário entende impacto e operador sem permissão não altera configuração. |
| Superadmin, empresas e custos | Separar Excluir de Editar. Manter resumo por empresa com bloqueio e próximo passo. Destacar empresa atual antes de editar ou exportar. | Alternar duas empresas sem misturar dados. CSV respeita empresa e período. |
| Nova empresa, Estúdio e domínios | Oferecer um caminho guiado padrão. No celular, reduzir cabeçalho e nove abas a etapas com tarefas avançadas agrupadas. Encurtar títulos truncados. | A primeira tela mostra empresa, etapa e ação. Retomar após erro sem perder briefing ou edições. |

Validar também 320, 390, 768 e 1440 px, zoom de 200%, teclado, foco de modais, leitor de tela, contraste das cores personalizadas, áreas de toque e mensagens de erro. Repetir em PT e ES com nomes longos, listas cheias, carregamento lento e conexão interrompida.

## Integrações e personalização

A única integração HTTP local usa Bearer, está pausada e o último teste falhou. A causa precisa ser reproduzida no ambiente de teste do serviço. A plataforma oferece GET, POST, PUT, PATCH e DELETE, parâmetros tipados, ferramentas internas e aprovação para escritas críticas. O teste de conexão faz GET no caminho de saúde ou na raiz. Um 200 na raiz pública não comprova acesso ao recurso protegido.

| Família | Validação de entrega |
|---|---|
| HTTP, CRM e ERP | Disponibilizar teste por ferramenta com entrada fictícia, resposta mascarada e campos esperados. Começar por consulta de estoque e uma escrita aprovada em sandbox. Cobrir 401, 403, 429, timeout, resposta inválida e repetição sem duplicidade. |
| Credenciais | Formulário e gerador oferecem sem autenticação, Bearer e chave em cabeçalho. O modelo também conhece Basic. Completar usuário e senha no formulário se necessário. Priorizar OAuth 2.0 com renovação apenas para provedores que exigirem. |
| Personalização por empresa | Mapear campos internos para caminho, consulta, corpo e retorno. Permitir prévia, versões, regras de aprovação, escopo por agente e cópia de configuração sem segredos. Testar dois clientes com campos e credenciais distintos. |
| WhatsApp | Homologar WuzAPI com pareamento, queda e reconexão. Para Cloud API, verificar desafio, assinatura, template e entrega. Para Twilio, verificar assinatura, remetente e retorno de status. Em cada um, deduplicar evento e confirmar empresa, opt-out e atendimento humano. |
| IA, áudio e conhecimento | Usar um briefing de atendimento e outro de vendas. Comparar texto e áudio com lista esperada de agentes, regras, campos e ferramentas. Testar pergunta coberta, pergunta sem resposta e encaminhamento. Conferir consumo por empresa. |
| Fontes e agenda | Validar busca em mapas e Receita com base conhecida, deduplicação, ausência de resultados e indisponibilidade. Conferir reunião no calendário e feed ICS após reagendar e cancelar. |

## Revisão de campos, formulários e tabelas

Amostra local de 5 empresas e 362 leads. Comparei colunas SQLite, preenchimento agregado, formulários Blade, validações Livewire e serviços que leem ou gravam os valores. Os números são da base de desenvolvimento. Uma coluna vazia pode ser necessária para outro provedor ou para uma etapa futura. Não houve remoção nem fusão de dados.

### P0 · Corrigir inconsistências antes de ampliar o cadastro

| Achado verificado | Decisão proposta | Teste de aceite |
|---|---|---|
| Dois leads da mesma empresa têm nome, telefone E.164 e CNPJ idênticos. O cadastro manual remove caracteres e chama Lead::create sem procurar correspondência. A origem da duplicação não foi determinada. | Ao sair do telefone, buscar na empresa atual pelo número normalizado e comparar CNPJ quando disponível. Oferecer “Abrir cadastro” ou “Revisar diferenças”. Mostrar por que houve correspondência. | Duplo clique e duas requisições simultâneas não repetem a mesma criação. Empresas diferentes e filiais que compartilham telefone continuam permitidas. Nenhum dado de outra empresa aparece. |
| Dez leads têm telefone vazio e E.164 nulo. No formulário manual, texto obrigatório passa pela validação antes de remover caracteres. | Validar o resultado da normalização antes de salvar manualmente. Para importados, exibir “Sem telefone” e oferecer enriquecimento. | Letras e pontuação isolada não geram contato manual. Leads sem número continuam pesquisáveis e fora da seleção de envio. |
| Cliente ideal aceita 500 caracteres no perfil e 255 na edição por IA. O briefing corta em 255. A busca aceita até 10 itens de 80. Há um perfil com 284 caracteres. | Usar o mesmo componente de lista e validador nos quatro caminhos. Proposta de até 10 itens de 80, com adaptação para textos existentes e revisão explícita dos excedentes. | Abrir, revisar e salvar o perfil de 284 caracteres sem perder conteúdo. Testar 255, 256, 500 e 10 itens completos. Não dividir automaticamente textos com vírgulas ambíguas. |
| Criar campo com chave existente chama updateOrCreate por empresa, entidade e chave. Pode alterar tipo, opções ou reativar uma definição existente. | Separar criar e editar. Na criação manual ou por IA, exibir a definição existente e exigir escolha explícita. Verificar compatibilidade dos valores antes de mudar tipo. | Repetir uma chave não muda a definição anterior. Permitir a mesma chave em outra empresa. Testar também um campo arquivado. |

**Revisão do par duplicado.** Comparar os dois registros e listar conversas, reuniões, tarefas, campos, origens e envios vinculados. Escolher o cadastro principal com confirmação humana. Preservar histórico e qualquer bloqueio de contato. Simular a consolidação, verificar contagens e preparar reversão antes de gravar. Não criar restrição única apenas por telefone.

Evidências em `app/Livewire/Leads/LeadsTable.php:291-311`, `app/Models/Lead.php:102-111`, `app/Livewire/SalesProfile.php:76-78`, `app/Livewire/Admin/EditCompanyWithAi.php:225`, `app/Services/Admin/BriefingCompanyProfile.php:15,39`, `app/Livewire/Prospecting/ProspectingWizard.php:218-219,268-277` e `app/Services/Templates/CustomFieldService.php:25-48`.

### P1 · Reaproveitar campos antes de criar outros

A base contém 18 definições personalizadas ativas e zero valores gravados em `custom_field_values`. Há edição no dossiê e no chat. A ausência de valores não comprova defeito. O Estúdio deve mostrar onde cada campo aparece, quantos registros o utilizam e quais agentes, fluxos ou integrações dependem dele.

| Campo atual | Uso recomendado |
|---|---|
| porte_empresa e leads.porte | Se ambos usarem a mesma classificação, preencher o nativo. Se a equipe usar faixas próprias, rotular “Porte comercial” e documentar a escala. |
| decisor e decisor_nome / decisor_cargo | Substituir a entrada combinada pelos dois campos nativos. Manter cargo_contato separado quando a pessoa atendida não decide a compra. |
| decisor_identificado | Se indicar confirmação humana, usar “Decisor confirmado” com opção “Ainda não verificado”. Não inferir confirmação só porque há um nome. |
| pontuacao_lead e lead_score | Exibir a pontuação calculada em leitura. Se houver avaliação humana, chamar de “Nota do vendedor” e explicar que o piloto ordena pela calculada. |
| sistema_utilizado e sistemas_utilizados | Estão em empresas distintas. Propor “Sistemas utilizados” com seleção múltipla nos novos templates. Manter mapeamento das chaves anteriores por integração. |
| segmento, etapa_jornada e status | Segmento repetido em duas empresas é esperado. Manter etapa de pós-venda separada da etapa de venda. Mostrar cada uma no fluxo correspondente. |
| telefone e telefone_e164 | Um campo editável. Exibir o formato internacional como prévia calculada. Preservar entrada e valor normalizado para busca e envio. |
| cidade, endereco e municipio() | Identificar “Cidade da busca” e “Município do contato”. Na lista priorizar o município do contato, com indicação quando vier da busca. |
| Empresa, canal, avisos e transferência | Rotular “WhatsApp público da loja”, “Número que envia”, “Quem recebe alertas” e “Atendimento humano”. Mostrar destino efetivo quando houver herança. |
| Horário do bot e agenda | O atendimento e o acompanhamento leem bot_horario_inicio/fim, vazios nas cinco empresas. Não encontrei editor regular desses horários. Oferecer “Atender sempre” ou “Definir horário”, com fuso. Separar disponibilidade para reuniões. |

Referências em `Lead::municipio`, `LeadScoringService`, `AutopilotService`, `OwnerWhatsAppNotifier`, `PublicCatalogoController`, `InboundMessageService`, `SilenceFollowUp`, `LeadDossier` e `ChatPanel`.

### P1 · Fluxo e formulários propostos

1. **Cadastrar empresa uma vez.** Iniciar com nome, país, WhatsApp público e proprietário novo ou existente. Exibir moeda, idioma e fuso sugeridos para revisão. Pedir dados de marca, endereço, cobrança e limites quando a função correspondente for configurada. Manter rascunho recuperável.
2. **Revisar o que a IA preencheu.** Mostrar valor atual e sugestão lado a lado. Permitir aceitar por campo. Antes de criar um campo, pesquisar por chave, rótulo e equivalentes nativos. Oferecer “Usar campo existente” como primeira opção.
3. **Completar o perfil comercial.** Pedir o que vende, para quem e oferta principal. Deixar provas, diferenciais, exclusões e abordagem por segmento em “Refinar abordagem”. Na busca, distinguir “Só nesta busca” de “Salvar como padrão”. Preservar a cópia histórica da busca.
4. **Conectar e testar.** Escolher provedor antes de pedir credenciais. Compartilhar nome, limite diário, agente, transferência e canal padrão entre WuzAPI e Cloud. Exibir só os dados específicos do provedor escolhido. Limpar segredos ao trocar de provedor.
5. **Operar pelo próximo passo.** Cadastro rápido de lead com nome e telefone. Levar os demais campos ao dossiê, agrupados por etapa. Solicitar dados obrigatórios quando necessários para avançar. Mostrar qual campo falta e manter a entrada em caso de erro.

Os modos Rápido e Guiado repetem 20 vínculos de formulário no assistente. São caminhos alternativos, sem evidência de 20 colunas duplicadas. Extrair componentes compartilhados para proprietário, empresa, publicação, limites e cobrança. Aplicar as mesmas regras nos dois modos. Em canais, reaproveitar os cinco controles comuns. Conferir em `resources/views/livewire/admin/create-tenant-wizard.blade.php` e `resources/views/livewire/whatsapp-channels.blade.php`.

### P1 · Tabelas orientadas à ação

| Tela | Colunas visíveis sugeridas | Ação principal |
|---|---|---|
| Leads | Nome e município, contato, etapa, próxima ação e prazo | Abrir dossiê. Exibir “Sem próxima ação” se não houver tarefa. Agrupar os dois filtros de distância em “Sem filtro”, “Raio da empresa” ou “Outro local”. |
| Empresas | Empresa, responsável, implantação, bloqueio e última atividade | Continuar implantação. Mover exclusão para menu separado. |
| Campos personalizados | Rótulo, entidade, tipo, registros preenchidos e dependências | Reutilizar ou editar. Mostrar chave técnica nos detalhes. |
| Canais | Número e provedor, conexão, última verificação, limite diário e agente | Conectar, testar ou corrigir conforme estado. |
| Integrações e domínios | Nome, empresa, estado, última verificação e pendência | Abrir a correção específica. Ocultar tokens e segredos. |

No celular, priorizar identificação, pendência e uma ação por linha. Abrir detalhes sob demanda. Preservar filtros, ordenação e página ao voltar. Testar listas vazias, nomes longos e 100 registros. Permitir colunas personalizadas por empresa sem carregar os valores linha por linha.

### P2 · Campos sem uso aparente e limpeza segura

- Em canais, encontrei gravação de `limite_mensagens` e `saude_verificada_em` em `ChannelHealthService`, sem leitura direta identificada na interface. Aproveitar em diagnóstico, mostrando “Não informado” se o provedor não fornecer. Separar limite do provedor e limite diário escolhido pela equipe.
- Não encontrei consumidor direto de `users.stripe_id`, `pm_type`, `pm_last_four` e `trial_ends_at` no código da aplicação examinado. Quatro usuários têm dados nos três primeiros campos. Há cinco assinaturas e cinco itens locais. Conferir dependências externas, exportações e histórico antes de propor aposentadoria. Manter fora do cadastro comum.
- Medir preenchimento, leitura, edição e dependências por empresa durante um ciclo de operação, sem registrar valores sensíveis. Arquivar primeiro. Só remover após validar consumidores, exportar dados, testar restauração e confirmar que nenhuma regra ativa depende do campo.

## Ordem de execução e critérios de saída

1. **P0 · Dados e formulários — executar os quatro testes da revisão de campos.** Priorizar prevenção de duplicatas, validação de telefone, preservação do perfil e proteção das definições existentes. Revisar o par identificado sem fusão automática.
2. **P0 · Backend e QA — impedir falso positivo.** Criar testes de regressão para criação manual, motor global desligado, zero execuções e troca de segredo, URL, cabeçalho ou caminho. Salvar resultado associado à versão da configuração. Recusar resultado tardio de versão anterior. Exigir credencial quando aplicável antes de ativar. Aceite com todos os casos verdes e nenhuma publicação automática no caminho padrão.
3. **P0 · Infraestrutura e suporte — recuperar uma empresa piloto.** Escolher um canal autorizado e um endereço. Publicar o TXT indicado pelo painel, conferir resolução do host e clicar em verificar. Para domínio externo, conferir também CNAME. No modo manual, instalar certificado no proxy e confirmar TLS pelo painel. Validar login, marca, catálogo e bloqueio de outra empresa. Repetir para os outros dois endereços necessários. Aceite com DNS verificado, HTTPS válido e isolamento comprovado por endereço.
4. **P0 · Operação e QA — comprovar atendimento.** Reconectar um número de teste, validar integração em sandbox, simular versão, aprovar, publicar e abrir piloto. Registrar identificador da mensagem, versão, horário e comprovante de entrega. Testar duplicidade, pedido de parada, transferência humana e retorno à revisão. Interromper na primeira divergência e confirmar que novos envios cessam.
5. **P1 · Produto e interface — simplificar as duas jornadas.** Aplicar a revisão de campos, formulários e tabelas. Implementar início orientado, Estúdio por etapa, estados vazios e textos da tabela. Testar com cinco usuários novos. Meta proposta de quatro concluindo sem ajuda a primeira configuração e a localização de um lead. Registrar tempo, erros e pedidos de ajuda. Nenhuma ativação acidental.
6. **P1 · Integrações — homologar por operação.** Implementar mapeamento e teste de ferramenta. Entregar primeiro um ERP ou CRM prioritário. Marcar cada combinação de provedor e operação como disponível, configurada, testada ou homologada, com data e evidência. Expandir aos demais conforme demanda.
7. **P2 · QA contínuo — proteger a entrega.** Automatizar cadastro, criação, revisão, publicação, pausa e retomada no navegador. Incluir duas empresas, dois papéis, dois idiomas e múltiplas larguras. Monitorar desconexões, expiração TLS, testes desatualizados e falhas de entrega. Reexecutar a suíte a cada mudança.

**Condição para ampliar o piloto** — concluir os quatro itens P0 para a configuração usada. Registrar por empresa o responsável, ambiente, versão, resultado, evidência sem dados pessoais e procedimento de retorno. Um provedor não testado permanece sem homologação.
