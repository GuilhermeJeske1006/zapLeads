<?php

namespace App\Services\PostSale;

use App\Models\Conversation;
use App\Models\CustomerMilestone;
use App\Models\HandoffCase;
use App\Models\VeddiCliente;

/**
 * What the official number's agent knows about a confirmed Veddi customer: stage, branches,
 * modules and milestones from real events, plus the post-sale skill. Nothing for a prospect,
 * a commercial number or a phone no event has tied to a customer.
 */
class PostSaleContext
{
    public const SKILL = 'ai/skills/pos-venda-veddi/SKILL.md';

    public function for(Conversation $conversation): ?string
    {
        if (!$conversation->telefone_e164 || !$conversation->whatsappChannel?->isOfficial()) {
            return null;
        }
        $cliente = VeddiCliente::where('empresa_id', $conversation->empresa_id)
            ->where('telefone_e164', $conversation->telefone_e164)->latest('ultimo_evento_em')->first();
        if (!$cliente) {
            return null;
        }

        $milestones = $cliente->milestones()
            ->whereNotIn('marco', [CustomerMilestone::WELCOME_SENT, CustomerMilestone::FIRST_ORDER_SENT])
            ->orderBy('occurred_at')->get()
            ->mapWithKeys(fn (CustomerMilestone $m) => [$m->marco => $m->occurred_at->toDateString()]);

        $facts = array_filter([
            'loja' => $cliente->nome,
            'etapa' => $cliente->etapa,
            'filiais' => array_column($cliente->filiais ?? [], 'nome') ?: null,
            'modulos' => $cliente->modulos ?: null,
            'marcos' => $milestones->all() ?: null,
            'caso_aberto' => HandoffCase::open()->where('conversation_id', $conversation->id)->exists() ?: null,
        ], fn ($v) => $v !== null && $v !== '');

        $locale = $conversation->empresa?->locale ?: 'pt_BR';

        return __('post_sale.context_header', [], $locale) . ":\n" . json_encode($facts, JSON_UNESCAPED_UNICODE)
            . "\nINSTRUCOES_DE_POS_VENDA:\n" . self::skill();
    }

    /** The skill's guidance, without its front matter, operator-only section and references. */
    public static function skill(): string
    {
        static $text = null;
        if ($text !== null) {
            return $text;
        }
        $content = (string) @file_get_contents(resource_path(self::SKILL));
        $content = preg_replace('/^---.*?---\s*/s', '', $content) ?? '';
        $content = preg_replace('/\n## (Saída de trabalho assistido|Referências).*?(?=\n## |\z)/s', '', $content) ?? '';

        return $text = trim($content);
    }
}
