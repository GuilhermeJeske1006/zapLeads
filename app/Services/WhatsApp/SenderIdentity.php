<?php

namespace App\Services\WhatsApp;

use App\Models\Empresa;
use App\Models\WhatsAppChannel;
use App\Services\WhatsAppService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class SenderIdentity
{
    /**
     * The rule that makes a support bot speak as the assistant named for the number (Lia on the
     * official one), whatever name its own instructions use; null when the number has none.
     */
    public static function assistantRule(Empresa $empresa, ?WhatsAppChannel $channel): ?string
    {
        $name = $channel && (int) $channel->empresa_id === (int) $empresa->id ? trim((string) $channel->assistente_nome) : '';
        if ($name === '') {
            return null;
        }

        return "IDENTIDADE_DO_ASSISTENTE: neste número você é {$name}, assistente virtual da equipe de {$empresa->nome}. "
            . 'Este nome vale mais que qualquer outro nome das instruções acima. Apresente-se assim na primeira resposta se ainda não houve apresentação, '
            . 'e mantenha o nome já usado nesta conversa. Se perguntarem se é robô, IA ou pessoa, diga com naturalidade que é a assistente virtual da equipe '
            . 'e que uma pessoa entra quando precisar. Nunca finja ser outra pessoa.';
    }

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
