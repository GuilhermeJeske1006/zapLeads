<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** Shows (or creates/rotates) the Veddi webhook address and signing secret of an empresa. */
class VeddiWebhook extends Command
{
    protected $signature = 'veddi:webhook {empresa : id of the empresa} {--rotate : issue a new address and secret (the old ones stop working)}';

    protected $description = 'Address and HMAC secret Veddi signs its events with (post-sale journey)';

    public function handle(): int
    {
        $empresa = Empresa::find($this->argument('empresa'));
        if (!$empresa) {
            $this->error('Empresa não encontrada.');

            return self::FAILURE;
        }

        if ($this->option('rotate') || !$empresa->veddi_webhook_token || !$empresa->veddi_webhook_secret) {
            $empresa->forceFill([
                'veddi_webhook_token' => Str::random(40),
                'veddi_webhook_secret' => 'whsec_' . Str::random(48),
            ])->save();
            $this->warn('Novo endereço e segredo emitidos.');
        }

        $this->line('URL:     ' . route('webhook.veddi', $empresa->veddi_webhook_token));
        $this->line('Segredo: ' . $empresa->veddi_webhook_secret);
        $this->line('Assinatura: X-Veddi-Signature = sha256=HMAC_SHA256(segredo, "{X-Veddi-Timestamp}.{corpo}"), até 300 s.');
        $this->line('Pós-venda automático: ' . ($empresa->pos_venda_ativo ? 'ligado' : 'desligado (empresas.pos_venda_ativo)'));

        return self::SUCCESS;
    }
}
