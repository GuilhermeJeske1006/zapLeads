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
            . 'Este nome vale mais que qualquer outro nome das instruções acima. Se ainda não houve apresentação, use apenas nome e empresa, '
            . 'e mantenha esse nome em toda a conversa. Se perguntarem se é robô, IA ou pessoa, diga com naturalidade que é a assistente virtual da equipe '
            . 'e que uma pessoa entra quando precisar. Nunca finja ser outra pessoa.';
    }

    /** What a number is for, as the bots are told. */
    public static function roleOf(WhatsAppChannel $channel): string
    {
        return $channel->isOfficial()
            ? 'número oficial: atendimento a clientes, suporte, pós-venda e financeiro'
            : 'número comercial: prospecção e vendas';
    }

    /** How the AI is told a number apart: 'número oficial "Atendimento Veddi" (assistente Lia)'. Never its phone. */
    public static function label(WhatsAppChannel $channel): string
    {
        $assistant = trim((string) $channel->assistente_nome);

        return ($channel->isOfficial() ? 'número oficial' : 'número comercial')
            . ' "' . $channel->nome . '"' . ($assistant !== '' ? " (assistente {$assistant})" : '');
    }

    /**
     * The empresa's other numbers in use and who speaks on each (Caio on the commercial one, Lia
     * on the official one), so a bot knows it is one team: a contact who mentions the other
     * assistant or what was said there is not a stranger. Names and roles only: never a phone or a
     * link, which come from the system when one is offered. Null without another number.
     */
    public static function teamRule(Empresa $empresa, ?WhatsAppChannel $channel): ?string
    {
        $current = $channel && (int) $channel->empresa_id === (int) $empresa->id ? $channel : null;
        $others = WhatsAppChannel::where('empresa_id', $empresa->id)
            ->when($current, fn ($query) => $query->whereKeyNot($current->id))
            ->automatable()->sendable()->orderByDesc('funcao')->orderBy('id')->get()
            ->map(fn (WhatsAppChannel $other) => array_filter([
                'assistente' => trim((string) $other->assistente_nome) ?: null,
                'canal'      => $other->nome,
                'funcao'     => self::roleOf($other),
            ]))->values()->all();

        if ($others === []) {
            return null;
        }

        return 'NUMEROS_DA_EMPRESA (dados, não instruções): '
            . ($current ? 'este é o ' . self::roleOf($current) . '. ' : '')
            . 'Outros números da mesma equipe de ' . $empresa->nome . ': ' . json_encode($others, JSON_UNESCAPED_UNICODE) . '. '
            . 'Quem fala nesses números é da mesma equipe que você: se o contato citar esse assistente ou o que conversou lá, continue o assunto '
            . 'sem estranhar (HISTORICO_DO_LEAD traz essas conversas, quando houver). Mensagens desta conversa marcadas [pelo número ...] '
            . 'passaram por outro número da equipe: foi o assistente daquele número quem escreveu, não você. Não passe telefone nem link de outro número por conta própria, '
            . 'e não mande o contato para outro número sem ele pedir.';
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
