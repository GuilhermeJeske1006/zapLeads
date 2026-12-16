# ZapLeads

Plataforma para agências configurarem atendimento, prospecção e automações no WhatsApp por empresa. Cada empresa tem membros e permissões próprios, agentes versionados, base de conhecimento, integrações, workflows e canais. Marcas e domínios personalizados são opcionais.

O app usa Laravel 12, PHP 8.2+, Livewire 4, Vite e SQLite no ambiente local. O fluxo de atendimento recebe eventos autenticados do canal e processa respostas em fila. A integração com a Receita usa uma conexão PostgreSQL separada.

## Ambiente local

Em uma cópia nova do repositório, com Composer, Node.js e a extensão PHP SQLite instalados:

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
npm ci
npm run build
php artisan serve
```

Use uma base de desenvolvimento e mantenha credenciais fora do Git. O arquivo `.env.example` lista as configurações de filas, broadcast, IA e provedores de WhatsApp. Antes de subir workers ou scheduler com um canal real, valide a operação em uma empresa piloto. [Runbook de operação](docs/evolution/OPERATIONS_RUNBOOK.md)

## Projeto e piloto

- No superadmin, gere uma prévia a partir de um briefing ou use um template no wizard. Crie o projeto em rascunho com o bot desligado e as versões de agente e workflow pendentes de publicação.
- Na aba **Projeto** do Estúdio, revise a configuração e simule o atendimento com a base de conhecimento da empresa. A simulação pode consumir IA quando configurada com um modelo real. Ela não envia WhatsApp nem executa ferramentas.
- Publique as versões aprovadas e valide canal, opt-out, encaminhamento humano, fila e scheduler. Para domínio personalizado, verifique DNS e TLS.
- Inicie o piloto com um canal e um telefone de teste. Confirme a entrega da resposta da versão aprovada para concluir a ativação. Use **Voltar para revisão** para pausar. [Homologação e rollback](docs/evolution/EXECUCAO_PLANO_AGENCIA.md)

As integrações usam ferramentas associadas à empresa. Configure credenciais por empresa, valide parâmetros, defina aprovação para escritas e teste no sandbox do serviço. WuzAPI, WhatsApp Cloud API e Twilio têm contratos distintos de webhook e envio. Confirme o fluxo específico do canal antes da ativação.

No Estúdio do superadmin, descreva um agente, fluxo, integração, ferramenta, base de conhecimento ou campo personalizado. Digite, use o ditado quando disponível no navegador ou anexe um áudio. Revise a transcrição e gere a prévia para preencher o formulário. Salve o agente ou fluxo como rascunho. Integrações e ferramentas geradas são salvas pausadas, com credenciais preenchidas no formulário de integração. Anexos de áudio usam o provedor configurado em `TRANSCRIPTION_PROVIDER`.

## Testes

```bash
php -d memory_limit=1G vendor/bin/phpunit
php -d memory_limit=1G vendor/bin/phpunit --filter 'AgentRouterTest|AgentEngineTest|AutonomousFlowTest|TenantIsolationTest'
npm run build
```

O PHPUnit usa SQLite em memória. Os testes de atendimento usam clientes falsos para IA e WhatsApp. Os testes da Receita usam a instância PostgreSQL de teste se disponível.

- [Arquitetura](docs/evolution/ARCHITECTURE.md)
- [Auditoria e roteiro da agência](docs/auditoria-plano-zapleads-agencia.md)
- [Evidências da execução](docs/evolution/EXECUCAO_PLANO_AGENCIA.md)
