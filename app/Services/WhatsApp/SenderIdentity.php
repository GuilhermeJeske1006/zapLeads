<?php

namespace App\Services\WhatsApp;

use App\Models\Empresa;
use App\Models\WhatsAppChannel;
use App\Services\WhatsAppService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class SenderIdentity
{
    public function name(Empresa $empresa, ?WhatsAppChannel $channel = null): string
    {
        $channel ??= $empresa->defaultChannel();
        // The assistant named for this number (Lia, Caio) speaks as itself.
        if ($channel && (int) $channel->empresa_id === (int) $empresa->id && trim((string) $channel->assistente_nome) !== '') {
            return trim($channel->assistente_nome);
        }
        if ($channel && (int) $channel->empresa_id === (int) $empresa->id) {
            if ($channel->canSend()) {
                // Cache misses too, so an unavailable name doesn't cause a request per message.
                Cache::remember("whatsapp-profile:{$channel->id}", now()->addMinutes(5), function () use ($channel) {
                    try {
                        $name = app(WhatsAppService::class)->providerFor($channel)->getProfileName($channel);
                        if ($name !== null && trim($name) !== '') {
                            $channel->update(['profile_name' => mb_substr(trim($name), 0, 255)]);
                        }
                    } catch (WuzapiException $e) {
                        Log::debug('WhatsApp sender profile unavailable', ['whatsapp_channel_id' => $channel->id, 'code' => $e->errorCode]);
                    }

                    return true;
                });
                $channel->refresh();
            }

            if (trim((string) $channel->profile_name) !== '') {
                return trim($channel->profile_name);
            }
        }

        return trim((string) $empresa->nome_vendedor) ?: 'Lucas';
    }
}
