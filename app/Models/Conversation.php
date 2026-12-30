<?php

namespace App\Models;

use App\Support\Phone;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\WhatsAppChannel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Conversation extends Model
{
    use HasFactory;

    protected $fillable = [
        'empresa_id', 'channel_scope_id', 'whatsapp_channel_id', 'agent_id', 'lead_id', 'telefone', 'telefone_e164', 'provider_user_id', 'nome_contato',
        'last_message', 'last_message_at', 'last_inbound_at', 'unread_count', 'status', 'perfil_nome',
        'papel_contato', 'papel_declarado', 'automation_mode', 'human_requested_at', 'human_taken_at',
        'silencio_message_id', 'silencio_desde', 'silencio_cutucado_em', 'silencio_avisado_em', 'etapa_bot', 'qualificacao',
        'handoff_case_id',
    ];

    protected $casts = [
        'channel_scope_id' => 'integer',
        'last_message_at' => 'datetime',
        'last_inbound_at' => 'datetime',
        'human_requested_at' => 'datetime',
        'human_taken_at' => 'datetime',
        'silencio_desde' => 'datetime',
        'silencio_cutucado_em' => 'datetime',
        'silencio_avisado_em' => 'datetime',
        'qualificacao' => 'array',
    ];

    protected $attributes = ['automation_mode' => 'bot', 'channel_scope_id' => 0];

    public function scopeForAutomation(\Illuminate\Database\Eloquent\Builder $query): void
    {
        $query->whereDoesntHave('whatsappChannel', fn ($channels) => $channels
            ->whereIn('funcao', WhatsAppChannel::FUNCOES_MANUAIS));
    }

    /** $handingOver: the reply that asked for a person still goes out; a person who took over wins. */
    public function botMayReply(bool $handingOver = false): bool
    {
        $modes = $handingOver ? ['bot', 'awaiting_human'] : ['bot'];

        return in_array($this->automation_mode, $modes, true) && $this->status !== 'blocked'
            && !$this->whatsappChannel?->isManual() && $this->empresa?->operacao_pausada_at === null;
    }

    public function requestHuman(): void
    {
        // Checked in the database: this model may be older than a person's takeover.
        static::whereKey($this->getKey())->where('automation_mode', 'bot')
            ->update(['automation_mode' => 'awaiting_human', 'human_requested_at' => now()]);
        $this->refresh();
    }

    public function takeOver(): void
    {
        $this->update(['automation_mode' => 'human', 'human_taken_at' => now()]);
        // The open case is now someone's.
        if ($this->handoff_case_id) {
            HandoffCase::whereKey($this->handoff_case_id)->where('status', HandoffCase::ABERTO)->update([
                'status' => HandoffCase::EM_ATENDIMENTO, 'assumido_em' => now(), 'atendente_id' => auth()->id(),
            ]);
        }
    }

    /** Back to the bot: an open case is recorded as handed back (resolved cases stay resolved). */
    public function returnToBot(): void
    {
        if ($this->status !== 'blocked' && !$this->whatsappChannel?->isManual()) {
            if ($this->handoff_case_id) {
                HandoffCase::whereKey($this->handoff_case_id)->whereIn('status', HandoffCase::OPEN)
                    ->update(['status' => HandoffCase::DEVOLVIDO, 'encerrado_em' => now()]);
            }
            $this->update(['automation_mode' => 'bot', 'human_requested_at' => null, 'human_taken_at' => null, 'handoff_case_id' => null]);
        }
    }

    public function handoffCase(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(HandoffCase::class);
    }

    protected static function booted(): void
    {
        static::saving(function (Conversation $conversation) {
            // A hidden number ("lid:...") has no E.164: the conversation is found by telefone.
            if ($conversation->isDirty('telefone') && !$conversation->isDirty('telefone_e164')) {
                $conversation->telefone_e164 = Phone::isLid($conversation->telefone)
                    ? null
                    : Phone::canonical($conversation->telefone, $conversation->empresa?->country ?? 'BR');
            }
        });
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function whatsappChannel(): BelongsTo
    {
        return $this->belongsTo(WhatsAppChannel::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /** WhatsApp accepts free text only within 24h of the contact's last message; after that, a template. */
    public function isSessionOpen(): bool
    {
        return $this->last_inbound_at !== null && $this->last_inbound_at->gt(now()->subDay());
    }

    public function getDisplayNameAttribute(): string
    {
        return $this->nome_contato ?? $this->telefone;
    }
}
