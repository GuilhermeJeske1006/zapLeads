<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A conversation handed to a person, with a protocol the contact can quote on the official number. */
class HandoffCase extends Model
{
    public const ABERTO = 'aberto';
    public const EM_ATENDIMENTO = 'em_atendimento';
    public const RESOLVIDO = 'resolvido';
    public const DEVOLVIDO = 'devolvido';

    public const OPEN = [self::ABERTO, self::EM_ATENDIMENTO];

    /** Closed list of reasons (spec §7) => default severity. */
    public const MOTIVOS = [
        'demonstracao'           => 'media',
        'duvida_sem_fonte'       => 'baixa',
        'resposta_contraditoria' => 'media',
        'erro_repetido'          => 'media',
        'pedido_humano'          => 'baixa',
        'negociacao'             => 'media',
        'cancelamento'           => 'alta',
        'cobranca'               => 'alta',
        'privacidade'            => 'alta',
        'operacao_parada'        => 'alta',
        'seguranca'              => 'alta',
        'reclamacao'             => 'media',
        'diagnostico_tecnico'    => 'media',
        'outro'                  => 'baixa',
    ];

    public const GRAVIDADES = ['baixa', 'media', 'alta'];

    protected $fillable = [
        'empresa_id', 'conversation_id', 'lead_id', 'whatsapp_channel_id', 'motivo', 'gravidade', 'resumo',
        'tentativas', 'protocolo', 'status', 'chave_dedupe', 'atendente_id', 'assumido_em', 'encerrado_em', 'escalado_em', 'destino', 'detalhes',
    ];

    protected $attributes = [
        'status'     => self::ABERTO,
        'gravidade'  => 'media',
        'tentativas' => 1,
    ];

    protected $casts = [
        'tentativas'   => 'integer',
        'assumido_em'  => 'datetime',
        'encerrado_em' => 'datetime',
        'escalado_em'  => 'datetime',
        'detalhes'     => 'array',
    ];

    /** A free-text reason (a workflow's, a person's) read into the closed list. */
    public static function classify(?string $text): string
    {
        $text = mb_strtolower((string) $text);
        foreach ([
            'operacao_parada' => '/opera[cç][aã]o parad|fora do ar|sistema parad|n[aã]o (abre|funciona)|ca[ií]u/u',
            'seguranca'       => '/seguran[cç]a|invas[aã]o|vazamento|hacke|senha (roubada|vazada)/u',
            'cobranca'        => '/cobran[cç]a|boleto|fatura|cobrad[oa] (a mais|errad)|estorno|reembolso/u',
            'cancelamento'    => '/cancel(ar|amento) (o |do )?(contrato|plano|assinatura)/u',
            'reclamacao'      => '/reclama|insatisf|p[eé]ssimo/u',
            'negociacao'      => '/desconto|negocia|condi[cç][aã]o especial/u',
            'diagnostico_tecnico' => '/erro|bug|integra[cç][aã]o|n[aã]o sincroniza/u',
            'pedido_humano'   => '/humano|atendente|falar com (uma )?pessoa/u',
        ] as $motivo => $pattern) {
            if (preg_match($pattern, $text)) {
                return $motivo;
            }
        }

        return 'outro';
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(WhatsAppChannel::class, 'whatsapp_channel_id');
    }

    public function atendente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'atendente_id');
    }

    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', self::OPEN);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }
}
