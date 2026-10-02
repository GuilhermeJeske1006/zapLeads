<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\WhatsAppChannel;

class Empresa extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'nome',
        'whatsapp',
        'endereco',
        'cidade',
        'country',
        'timezone',
        'currency',
        'locale',
        'latitude',
        'longitude',
        'raio_atendimento',
        'slug',
        'logo',
        'ativo',
        'descricao_empresa',
        'tipo_cliente_alvo',
        'bot_ativo',
        'bot_horario_inicio',
        'bot_horario_fim',
        'ai_persona',
        'prospeccao_envio_automatico',
        'oferta_principal',
        'problema_que_resolve',
        'diferencial',
        'provas_sociais',
        'oferta_de_entrada',
        'segmentos_excluidos',
    ];

    protected $casts = [
        'prospeccao_envio_automatico' => 'boolean',
        'provas_sociais' => 'array',
    ];

    protected $attributes = [
        'country'  => 'BR',
        'timezone' => 'America/Sao_Paulo',
        'currency' => 'BRL',
        'locale'   => 'pt_BR',
    ];

    public static array $countryDefaults = [
        'BR' => ['timezone' => 'America/Sao_Paulo', 'currency' => 'BRL', 'locale' => 'pt_BR'],
        'AR' => ['timezone' => 'America/Argentina/Buenos_Aires', 'currency' => 'ARS', 'locale' => 'es'],
    ];

    public function currencySymbol(): string
    {
        return match ($this->currency) {
            'ARS' => '$',
            default => 'R$',
        };
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function produtos(): HasMany
    {
        return $this->hasMany(Produto::class);
    }

    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function sequences(): HasMany
    {
        return $this->hasMany(Sequence::class);
    }

    public function whatsappChannels(): HasMany
    {
        return $this->hasMany(WhatsAppChannel::class);
    }

    public function whatsappTemplates(): HasMany
    {
        return $this->hasMany(WhatsAppTemplate::class);
    }

    public function outreachDrafts(): HasMany
    {
        return $this->hasMany(OutreachDraft::class);
    }

    public function outreachAttempts(): HasMany
    {
        return $this->hasMany(OutreachAttempt::class);
    }

    public function prospectingSearches(): HasMany
    {
        return $this->hasMany(ProspectingSearch::class);
    }

    /** The channel messages leave through when nothing picks one: active and with a WuzAPI instance. */
    public function defaultChannel(): ?WhatsAppChannel
    {
        return $this->whatsappChannels()
            ->sendable()
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();
    }

    /** Null without a logo: the screens show the initial or an icon instead. */
    public function getLogoUrlAttribute(): ?string
    {
        return $this->logo ? asset('storage/' . $this->logo) : null;
    }
}
