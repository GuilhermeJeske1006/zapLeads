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

- No superadmin, gere uma prévia a partir de um briefing. Revise o plano e crie o projeto em rascunho. A criação assistida deixa o bot desligado e as versões de agente e workflow em rascunho.
- Use o estúdio para simular o atendimento com a base de conhecimento da empresa. A simulação pode consumir IA quando configurada com um modelo real. Ela não envia WhatsApp nem executa ferramentas.
- Valide canal, opt-out, encaminhamento humano, fila e scheduler. Para domínio personalizado, verifique DNS e TLS.
- Publique as versões aprovadas e habilite o motor apenas para a empresa piloto. `AGENT_ENGINE_ENABLED`, `AGENT_PROSPECTING_ENABLED`, `AGENT_WORKFLOWS_ENABLED` e `WHITE_LABEL_ENABLED` ficam desligadas por padrão. [Ativação e rollback](docs/evolution/MIGRATION.md)

As integrações usam ferramentas associadas à empresa. Configure credenciais por empresa, valide parâmetros, defina aprovação para escritas e teste no sandbox do serviço. WuzAPI, WhatsApp Cloud API e Twilio têm contratos distintos de webhook e envio. Confirme o fluxo específico do canal antes da ativação.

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
