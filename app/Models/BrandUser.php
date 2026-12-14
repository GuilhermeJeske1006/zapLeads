<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Authorized Brand Admin membership (can only manage Empresas under its assigned Brand). */
class BrandUser extends Model
{
    public const ROLE_ADMIN = 'admin';
    public const ROLE_VIEWER = 'viewer';

    public const ROLES = [
        self::ROLE_ADMIN,
        self::ROLE_VIEWER,
    ];

    protected $table = 'brand_users';

    protected $fillable = ['brand_id', 'user_id', 'role'];

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
