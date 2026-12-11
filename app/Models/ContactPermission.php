<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContactPermission extends Model
{
    protected $fillable = ['empresa_id', 'telefone_e164', 'purpose', 'source', 'evidence', 'recorded_by', 'granted_at', 'expires_at', 'revoked_at'];

    protected $casts = ['granted_at' => 'datetime', 'expires_at' => 'datetime', 'revoked_at' => 'datetime'];
}
