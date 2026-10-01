<?php

namespace App\Console\Commands;

use App\Models\WhatsAppChannel;
use App\Services\ChannelHealthService;
use App\Services\WhatsApp\ChannelLinker;
use Illuminate\Console\Command;

class CheckWhatsAppChannels extends Command
{
    protected $signature = 'whatsapp:check-channels';

    protected $description = "Read each channel's link state from wuapi and pause prospecting on numbers at risk (scheduled hourly)";

    public function handle(ChannelHealthService $health, ChannelLinker $linker): int
    {
        $synced = $linker->syncAll();
        $this->info($synced === null ? 'wuapi accounts not read (no API key).' : "Channels synced from wuapi: {$synced}.");

        WhatsAppChannel::where('ativo', true)->whereNull('prospeccao_pausada_em')->each(fn (WhatsAppChannel $channel) => $health->checkOptOutRate($channel));

        $paused = WhatsAppChannel::whereNotNull('prospeccao_pausada_em')->count();
        $this->info("Channels with prospecting paused: {$paused}.");

        return self::SUCCESS;
    }
}
