<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Models\HandoffCase;
use App\Services\Prospecting\InviteExperiment;
use App\Services\Prospecting\ProspectingPlaybook;
use App\Services\WhatsApp\ChannelDirectory;
use App\Support\Phone;
use Illuminate\Console\Command;

/** Turns an empresa's prospecting playbook on or off. Changes configuration only: nothing is sent. */
class ProspectingPlaybookCommand extends Command
{
    protected $signature = 'prospeccao:playbook {empresa : id da empresa}
        {--ativar : liga o playbook Veddi}
        {--desativar : volta ao comportamento padrão}
        {--canal= : id do canal comercial de prospecção (obrigatório ao ativar)}
        {--assistente=Ana : nome na apresentação}
        {--marca= : marca na apresentação (padrão: Veddi)}
        {--vendas= : WhatsApp do vendedor (vendas e pós-venda)}
        {--suporte= : WhatsApp do suporte}
        {--sem-d10 : sem a despedida D10 (ficam D2 e D5)}
        {--realizada= : protocolo de uma demonstração que aconteceu (conta no teste do convite)}
        {--relatorio : resultados do teste A/B do convite}';

    protected $description = 'Configura o playbook de prospecção de uma empresa (Veddi: Ana, destinos de repasse, cadência até D30)';

    public function handle(): int
    {
        $empresa = Empresa::find($this->argument('empresa'));
        if (!$empresa) {
            $this->error('Empresa não encontrada.');

            return self::FAILURE;
        }

        if ($this->option('desativar')) {
            $empresa->forceFill(['playbook_prospeccao' => null])->save();
            $this->info("Playbook desligado para {$empresa->nome}.");

            return self::SUCCESS;
        }

        if ($this->option('ativar')) {
            $config = ['chave' => ProspectingPlaybook::VEDDI, 'assistente' => trim((string) $this->option('assistente')) ?: 'Ana'];
            if (filled($this->option('marca'))) {
                $config['marca'] = trim((string) $this->option('marca'));
            }
            if ($this->option('sem-d10')) {
                $config['d10'] = false;
            }
            $manual = app(ChannelDirectory::class)->manualChannels($empresa);
            foreach (['vendas' => 'vendas_telefone', 'suporte' => 'suporte_telefone'] as $option => $key) {
                if (array_key_exists($option, $manual)) {
                    if (!$manual[$option]) {
                        $this->error("Conecte o número de {$option} antes de ativar.");
                        return self::FAILURE;
                    }
                    continue;
                }
                $phone = Phone::canonical((string) $this->option($option), $empresa->country ?: 'BR');
                if (!$phone) {
                    $this->error("Informe um telefone válido em --{$option}.");

                    return self::FAILURE;
                }
                $config[$key] = $phone;
            }
            // Required: the playbook speaks for one number only.
            $channel = filled($this->option('canal'))
                ? $empresa->whatsappChannels()->prospecting()->find($this->option('canal'))
                : null;
            if (!$channel) {
                $this->error('Informe em --canal um número comercial desta empresa.');

                return self::FAILURE;
            }
            $config['canal_id'] = $channel->id;
            $empresa->forceFill(['playbook_prospeccao' => $config])->save();
        }

        if (filled($this->option('realizada'))) {
            $case = HandoffCase::where('empresa_id', $empresa->id)->where('protocolo', $this->option('realizada'))
                ->where(fn ($query) => $query->where('motivo', 'demonstracao')->orWhereNotNull('detalhes->demo_pedida'))->first();
            if (!$case) {
                $this->error('Não há demonstração com esse protocolo.');

                return self::FAILURE;
            }
            $case->update(['detalhes' => [...(array) $case->detalhes, 'reuniao_realizada_em' => now()->toIso8601String()]]);
            $this->info("Demonstração {$case->protocolo} marcada como realizada.");

            return self::SUCCESS;
        }

        if ($this->option('relatorio')) {
            $rows = [];
            foreach (app(InviteExperiment::class)->report($empresa) as $variant => $row) {
                $rows[] = [InviteExperiment::VARIANTS[$variant], ...array_values($row),
                    $row['expostos'] ? round($row['reunioes_realizadas'] / $row['expostos'], 3) : '-'];
            }
            $this->table(['Convite', 'Expostos', 'Respostas úteis', 'Recusas', 'Pedidos de saída', 'Demos pedidas', 'Reuniões realizadas', 'Reuniões/exposto'], $rows);
            $this->line('Sem conclusão automática: compare só com volume real nas duas variantes.');

            return self::SUCCESS;
        }

        $this->line(json_encode($empresa->fresh()->playbook_prospeccao, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
