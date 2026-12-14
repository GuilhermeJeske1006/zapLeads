<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Tenant-owned external integration with encrypted credentials and admin-approved base URL. */
class Integration extends Model
{
    public const AUTH_NONE = 'none';
    public const AUTH_BEARER = 'bearer';
    public const AUTH_API_KEY = 'api_key';
    public const AUTH_BASIC = 'basic';

    public const AUTH_TYPES = [
        self::AUTH_NONE,
        self::AUTH_BEARER,
        self::AUTH_API_KEY,
        self::AUTH_BASIC,
    ];

    protected $fillable = [
        'empresa_id',
        'nome',
        'tipo',
        'base_url',
        'auth_type',
        'auth_header',
        'credentials_encrypted',
        'health_path',
        'ativo',
        'last_tested_at',
        'last_test_ok',
        'last_error',
    ];

    protected $hidden = [
        'credentials_encrypted',
    ];

    protected $casts = [
        'credentials_encrypted' => 'encrypted:array',
        'ativo' => 'boolean',
        'last_tested_at' => 'datetime',
        'last_test_ok' => 'boolean',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function tools(): HasMany
    {
        return $this->hasMany(Tool::class);
    }

    /** Builds outbound auth headers from encrypted credentials; never exposed to AI or logs. */
    public function authHeaders(): array
    {
        $creds = is_array($this->credentials_encrypted) ? $this->credentials_encrypted : [];

        return match ($this->auth_type) {
            self::AUTH_BEARER => !empty($creds['token']) ? ['Authorization' => 'Bearer ' . $creds['token']] : [],
            self::AUTH_API_KEY => !empty($creds['api_key']) ? [($this->auth_header ?: 'X-API-Key') => (string) $creds['api_key']] : [],
            self::AUTH_BASIC => isset($creds['username'], $creds['password'])
                ? ['Authorization' => 'Basic ' . base64_encode($creds['username'] . ':' . $creds['password'])]
                : [],
            default => [],
        };
    }
}
