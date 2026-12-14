<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/** White label visual identity and default module set. Stores escaped plain values only, never raw HTML/JS. */
class Brand extends Model
{
    public const THEMES = ['dark', 'light'];

    protected $fillable = [
        'slug',
        'nome',
        'logo_path',
        'favicon_path',
        'cor_primaria',
        'cor_fundo',
        'tema',
        'login_titulo',
        'login_subtitulo',
        'suporte_email',
        'suporte_url',
        'termos_url',
        'modulos',
        'ativo',
    ];

    protected $casts = [
        'modulos' => 'array',
        'ativo' => 'boolean',
    ];

    protected $attributes = [
        'cor_primaria' => '#16a34a',
        'cor_fundo' => '#030712',
        'tema' => 'dark',
        'ativo' => true,
    ];

    public function domains(): HasMany
    {
        return $this->hasMany(Domain::class);
    }

    public function empresas(): HasMany
    {
        return $this->hasMany(Empresa::class);
    }

    public function brandUsers(): HasMany
    {
        return $this->hasMany(BrandUser::class);
    }

    public function logoUrl(): string
    {
        return $this->logo_path
            ? Storage::disk('public')->url($this->logo_path)
            : asset('brand/logo.png');
    }

    public function faviconUrl(): string
    {
        return $this->favicon_path
            ? Storage::disk('public')->url($this->favicon_path)
            : asset('favicon/favicon.ico');
    }
}
