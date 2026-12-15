# Prospecção pela Receita Federal

## Uso

Em Prospecção, escolha a fonte **Receita Federal**. Informe UF, município e até 20 CNAEs principais, separados por vírgula. Aceita `9602501` e `9602-5/01`. Porte e período de abertura são opcionais. A busca consulta o PostgreSQL local, sem consultar mapas nem exigir coordenadas da empresa.

A tela mostra o mês e as UFs da importação concluída. A base é uma fotografia cadastral, não uma consulta em tempo real à Receita. A busca considera CNAE principal; não inclui atividades secundárias. Somente empresas brasileiras e UFs importadas podem usar essa fonte.

O importador mantém estabelecimentos ativos. Telefones cadastrais podem estar desatualizados, pertencer à contabilidade ou não ter WhatsApp. Um CNPJ encontrado não confirma quem atende o telefone nem autoriza contato comercial.

## Qualidade e identidade

- A descoberta evita duplicar CNPJ na mesma empresa usuária. A opção de somente novos pula registros já existentes.
- Uma redescoberta preserva recusas, contatos, estágio comercial e dados já registrados. Quando reutilizado, o lead passa a integrar a busca mais recente.
- Leads provenientes da Receita mantêm CNPJ e origem cadastral durante o enriquecimento.
- Para leads de mapas, telefone coincidente sozinho não confirma identidade. O cruzamento também exige nome compatível ou endereço com número, além de município compatível.
- Correspondências ambíguas continuam disponíveis para revisão humana.

A descoberta lê lotes limitados para proteger banco e memória. Uma busca pode retornar menos leads que o limite solicitado, especialmente quando muitos resultados já existem. Refine CNAE, município, porte ou período nesses casos.

## Enriquecimento e abordagem

A descoberta entra no fluxo existente de pontuação e enriquecimento automático. O dossiê registra situação, origem e horário de cada etapa. Indisponibilidade de provedor produz enriquecimento **parcial**, preservando os dados obtidos pelas demais etapas.

Ao solicitar novamente o enriquecimento de uma busca, leads parciais ou com falha podem ser reenfileirados após seis horas. Esse intervalo evita chamadas repetidas; não cria uma nova rotina periódica de retentativas.

`PROSPECTING_REQUIRE_PERMISSION=true` exige permissão registrada antes da abordagem. Dados públicos e telefone com WhatsApp não equivalem a permissão. Use o fluxo existente para registrar autorização e respeitar recusas. A descoberta não envia mensagens nem ativa o piloto automático.

A reposição automática do piloto continua usando o fluxo de mapas existente. A nova fonte cadastral é escolhida explicitamente na tela de busca. Os controles existentes de pausa e aprovação continuam aplicáveis.

## Medição

O painel compara origem, cidade, CNAE e porte na mesma coorte de aquisição do funil. Exibe leads, comparecimentos, conversões e custo de APIs por resultado. Resultados comerciais são acumulados ao longo da vida dos leads dessa coorte.

Custos diretamente associados ao lead são somados. Custos compartilhados de uma busca são divididos entre seus leads atualmente associados. Trabalho humano, infraestrutura e custos sem atribuição não entram nesse indicador. Portanto, ele não representa o custo total de aquisição.

O comparativo de abordagens usa as coortes comerciais maduras existentes, com sete dias de observação. Uma variante precisa de pelo menos 30 contatos maduros para participar da escolha de vencedora.

## Instalação e operação

Aplicar as migrações no banco principal e no banco da Receita:

```bash
php artisan migrate --path=database/migrations/2026_12_15_000002_allow_registry_search_without_coordinates.php --force
php artisan migrate --database=receita --path=database/migrations/receita/2026_12_15_000001_index_prospeccao.php --force
php artisan config:clear
```

A primeira permite buscas sem coordenadas. A segunda cria índice por UF, município, CNAE e CNPJ; sua criação pode levar tempo em bases grandes. Futuras importações também criam esse índice.

Configure `PROSPECTING_REQUIRE_PERMISSION=true` no ambiente implantado. Reinicie os workers de fila após publicar o código, conforme o processo de implantação do ambiente. Mantenha a importação cadastral atualizada e monitore etapas indisponíveis no dossiê antes de aumentar o volume.

As migrações foram aplicadas no ambiente local de desenvolvimento. Isso não publica código nem altera configurações de produção.
