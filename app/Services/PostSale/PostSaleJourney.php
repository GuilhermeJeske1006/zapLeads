<?php

namespace App\Services\PostSale;

use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Conversation;
use App\Models\CustomerMilestone;
use App\Models\HandoffCase;
use App\Models\Message;
use App\Models\VeddiCliente;
use App\Models\WhatsAppChannel;
use App\Services\Prospecting\ContactPermissionService;
use App\Models\ContactPermission;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The post-sale actions of spec §8 that are confirmed by an event: a welcome once a trial or
 * contract starts, and a word on the first real order. Each goes once (its own milestone is the
 * claim), from the official number only, with empresas.pos_venda_ativo on. Nothing goes to a
 * cancelled customer, to a contact who opted out, or while a case is open with them.
 * Checklists, low use and D7/D14/D30 need data Veddi doesn't send yet.
 */
class PostSaleJourney
{
    public const PURPOSE = 'post_sale';

    public function __construct(private readonly ContactPermissionService $permissions) {}

    /** @return string|null the milestone of what was queued, or null when nothing went */
    public function advance(VeddiCliente $cliente): ?string
    {
        $empresa = $cliente->empresa;
        if (!$empresa?->pos_venda_ativo || $empresa->operacao_pausada_at
            || $cliente->etapa === VeddiCliente::ETAPA_CANCELADO || !$cliente->telefone_e164) {
            return null;
        }

        $started = $cliente->hasMilestone(CustomerMilestone::TRIAL) || $cliente->hasMilestone(CustomerMilestone::ACTIVATED);
        $next = match (true) {
            $started && !$cliente->hasMilestone(CustomerMilestone::WELCOME_SENT) => CustomerMilestone::WELCOME_SENT,
            $cliente->hasMilestone(CustomerMilestone::WELCOME_SENT) && $cliente->hasMilestone(CustomerMilestone::FIRST_ORDER)
                && !$cliente->hasMilestone(CustomerMilestone::FIRST_ORDER_SENT) => CustomerMilestone::FIRST_ORDER_SENT,
            default => null,
        };
        if ($next === null || !$this->mayWrite($cliente)) {
            return null;
        }

        $channel = WhatsAppChannel::where('empresa_id', $empresa->id)->where('funcao', WhatsAppChannel::FUNCAO_OFICIAL)
            ->sendable()->orderByDesc('is_default')->orderBy('id')->first();
        if (!$channel) {
            return null;
        }

        $locale = $empresa->locale ?: 'pt_BR';
        $text = $next === CustomerMilestone::WELCOME_SENT
            ? __('post_sale.welcome', [
                'nome' => $cliente->contato_nome ? ', ' . strtok($cliente->contato_nome, ' ') : '',
                'apresentacao' => $channel->assistente_nome
                    ? __('post_sale.intro_named', ['assistente' => $channel->assistente_nome, 'empresa' => $empresa->nome], $locale)
                    : __('post_sale.intro', ['empresa' => $empresa->nome], $locale),
                'loja' => $cliente->nome ?: __('post_sale.your_store', [], $locale),
            ], $locale)
            : __('post_sale.first_order', ['loja' => $cliente->nome ?: __('post_sale.your_store', [], $locale)], $locale);

        return DB::transaction(function () use ($cliente, $channel, $next, $text) {
            try {
                CustomerMilestone::create([
                    'empresa_id' => $cliente->empresa_id, 'veddi_cliente_id' => $cliente->id,
                    'marco' => $next, 'occurred_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                return null;
            }

            $conversation = $this->conversation($cliente, $channel);
            $message = Message::create([
                'conversation_id' => $conversation->id,
                'sender' => 'user',
                'message' => $text,
                'type' => 'text',
                'status' => 'sending',
                'automation_purpose' => self::PURPOSE,
            ]);
            $conversation->forceFill(['last_message' => $text, 'last_message_at' => now()])->save();
            SendWhatsAppMessageJob::dispatch($message)->afterCommit();

            return $next;
        });
    }

    /** No opt-out, no blocked conversation, no person on it, no open case. */
    public function mayWrite(VeddiCliente $cliente): bool
    {
        $phone = $cliente->telefone_e164;
        if ($this->permissions->blocks($cliente->empresa_id, $phone, ContactPermission::PURPOSE_OPERATIONAL)
            || $cliente->lead?->isOptedOut()) {
            return false;
        }
        $conversations = Conversation::where('empresa_id', $cliente->empresa_id)->where('telefone_e164', $phone)->get();
        if ($conversations->contains(fn (Conversation $c) => $c->status === 'blocked' || $c->automation_mode !== 'bot')) {
            return false;
        }

        return !HandoffCase::open()->where('empresa_id', $cliente->empresa_id)
            ->whereIn('conversation_id', $conversations->pluck('id'))->exists();
    }

    /** The customer's conversation on the official number; an existing one moves there (the contact is a customer now). */
    private function conversation(VeddiCliente $cliente, WhatsAppChannel $channel): Conversation
    {
        $phone = $cliente->telefone_e164;
        $existing = Conversation::where('empresa_id', $cliente->empresa_id)->where('telefone_e164', $phone)
            ->where('whatsapp_channel_id', $channel->id)->latest('last_message_at')->first();
        if ($existing) {
            return $existing;
        }

        $conversation = Conversation::firstOrCreate([
            'empresa_id' => $cliente->empresa_id,
            'channel_scope_id' => $channel->agent_id ? $channel->id : 0,
            'telefone_e164' => $phone,
        ], [
            'telefone' => $phone,
            'lead_id' => $cliente->lead_id,
            'nome_contato' => $cliente->contato_nome ?: $cliente->nome,
            'status' => 'active',
            'whatsapp_channel_id' => $channel->id,
        ]);
        $conversation->forceFill(['whatsapp_channel_id' => $channel->id])->save();

        return $conversation;
    }
}
