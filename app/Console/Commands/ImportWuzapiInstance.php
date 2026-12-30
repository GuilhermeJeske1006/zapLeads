<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Services\WhatsApp\ChannelLinker;
use App\Services\WhatsApp\WuzapiException;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Turns a WuzAPI instance created outside the app (e.g. on the WuzAPI dashboard, already linked)
 * into a channel of an empresa: its webhook now points here, signed with a new key.
 */
class ImportWuzapiInstance extends Command
{
    protected $signature = 'wuzapi:import
        {empresa : id of the empresa that gets the channel}
        {--token= : the instance token (default: WUZAPI_USER_TOKEN)}
        {--nome=WhatsApp : channel name}
        {--funcao=comercial : comercial, suporte or vendas}
        {--default : make it the empresa\'s default channel}';

    protected $description = 'Import an existing WuzAPI instance (by its token) as a WhatsApp channel of an empresa';

    public function handle(ChannelLinker $linker): int
    {
        $empresa = Empresa::find($this->argument('empresa'));
        if (!$empresa) {
            $this->error('Empresa not found.');
            return self::FAILURE;
        }

        $token = (string) ($this->option('token') ?: config('services.wuzapi.user_token'));
        if ($token === '') {
            $this->error('Pass --token or set WUZAPI_USER_TOKEN.');
            return self::FAILURE;
        }

        try {
            $channel = $linker->import($empresa, $token, (string) $this->option('nome'), (bool) $this->option('default'), (string) $this->option('funcao'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        } catch (WuzapiException $e) {
            $this->error("WuzAPI refused: {$e->errorCode} ({$e->getMessage()})");
            return self::FAILURE;
        }

        $this->info("Channel {$channel->id} \"{$channel->nome}\" of {$empresa->nome}: instance {$channel->provider_account_id}, status {$channel->status}" . ($channel->numero ? ", {$channel->numero}" : '') . '.');
        if ($channel->status !== 'ready') {
            $this->line('Link the number in Minha Empresa → Conectar WhatsApp (Reconectar).');
        }

        return self::SUCCESS;
    }
}
