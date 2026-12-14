<?php

namespace App\Console\Commands;

use App\Models\Agent;
use App\Models\Empresa;
use App\Services\Agents\AgentService;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Operator tool for the configurable agents until there is a screen for them. Nothing here
 * switches the engine on for an empresa unless --ativar is given (and AGENT_ENGINE_ENABLED is on).
 */
class ManageAgents extends Command
{
    protected $signature = 'agents:manage
                            {acao : listar | criar | rascunho | publicar | rollback | ativar | desativar | ativar-prospeccao | desativar-prospeccao}
                            {empresa : id da empresa}
                            {--tipo=atendimento : tipo do agente (atendimento | prospeccao)}
                            {--arquivo= : JSON com a configuração, para o rascunho}
                            {--versao= : versão para o rollback}';

    protected $description = 'Agentes configuráveis: cria a partir do bot atual, publica, volta versão e liga/desliga por empresa.';

    public function handle(AgentService $agents): int
    {
        $empresa = Empresa::find($this->argument('empresa'));
        if (!$empresa) {
            $this->error('Empresa não encontrada.');

            return self::FAILURE;
        }
        $tipo = (string) $this->option('tipo');
        if (!in_array($tipo, [Agent::TIPO_ATENDIMENTO, Agent::TIPO_PROSPECCAO], true)) {
            $this->error('--tipo deve ser atendimento ou prospeccao.');

            return self::FAILURE;
        }

        $agent = Agent::where('empresa_id', $empresa->id)->where('tipo', $tipo)->oldest('id')->first();

        try {
            switch ($this->argument('acao')) {
                case 'listar':
                    break;
                case 'criar':
                    if ($agent) {
                        $this->error("A empresa já tem o agente #{$agent->id} ({$tipo}).");

                        return self::FAILURE;
                    }
                    $agent = $tipo === Agent::TIPO_PROSPECCAO
                        ? $agents->create($empresa, 'Prospecção', [
                            'objetivo' => 'Conduzir respostas de prospecção respeitando o playbook e agenda da empresa.',
                            'instrucoes' => trim((string) $empresa->ai_persona) !== '' ? mb_substr(trim((string) $empresa->ai_persona), 0, 4000) : 'Seja consultivo, breve e objetivo.',
                        ], Agent::TIPO_PROSPECCAO)
                        : $agents->createFromLegacy($empresa);
                    $this->info("Agente #{$agent->id} ({$tipo}) criado com a versão 1 em rascunho.");
                    break;
                case 'rascunho':
                    $file = (string) $this->option('arquivo');
                    $config = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
                    if (!is_array($config)) {
                        throw new InvalidArgumentException('--arquivo precisa apontar para um JSON válido.');
                    }
                    $version = $agents->saveDraft($this->requireAgent($agent), $config);
                    $this->info("Rascunho da versão {$version->versao} salvo.");
                    break;
                case 'publicar':
                    $version = $agents->publish($this->requireAgent($agent));
                    $this->info("Versão {$version->versao} publicada.");
                    break;
                case 'rollback':
                    $version = $agents->rollback($this->requireAgent($agent), (int) $this->option('versao'));
                    $this->info("Versão {$version->versao} publicada de novo.");
                    break;
                case 'ativar':
                case 'desativar':
                    $empresa->update(['agent_engine_ativo' => $this->argument('acao') === 'ativar']);
                    $this->info('Motor de agentes ' . ($empresa->agent_engine_ativo ? 'ligado' : 'desligado') . ' para a empresa.'
                        . (config('agents.engine_enabled') ? '' : ' Atenção: AGENT_ENGINE_ENABLED está desligado; o bot atual continua respondendo.'));
                    break;
                case 'ativar-prospeccao':
                case 'desativar-prospeccao':
                    $empresa->update(['agent_prospecting_ativo' => $this->argument('acao') === 'ativar-prospeccao']);
                    $this->info('Adaptador de prospecção ' . ($empresa->agent_prospecting_ativo ? 'ligado' : 'desligado') . ' para a empresa.'
                        . (config('agents.prospecting_enabled') ? '' : ' Atenção: AGENT_PROSPECTING_ENABLED está desligado; a prospecção legada continua ativa.'));
                    break;
                default:
                    $this->error('Ação desconhecida.');

                    return self::FAILURE;
            }
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->summary($empresa->refresh(), $agent?->refresh());

        return self::SUCCESS;
    }

    private function requireAgent(?Agent $agent): Agent
    {
        return $agent ?? throw new InvalidArgumentException('A empresa não tem agente: use "criar" antes.');
    }

    private function summary(Empresa $empresa, ?Agent $agent): void
    {
        $this->line('Motor: ' . ($empresa->agent_engine_ativo && config('agents.engine_enabled') ? 'agente' : 'bot atual (legado)'));
        if (!$agent) {
            return;
        }
        $this->table(['versão', 'status', 'publicada em'], $agent->versions()->orderBy('versao')->get()
            ->map(fn ($v) => [$v->versao . ($v->id === $agent->published_version_id ? ' *' : ''), $v->status, $v->published_at?->toDateTimeString() ?? '-'])
            ->all());
    }
}
