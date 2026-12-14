<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Clonable initial configuration template; updates never overwrite live tenant customizations. */
class SolutionTemplate extends Model
{
    protected $fillable = ['slug', 'nome', 'descricao', 'versao', 'config', 'ativo'];

    protected $casts = [
        'versao' => 'integer',
        'config' => 'array',
        'ativo' => 'boolean',
    ];
}
