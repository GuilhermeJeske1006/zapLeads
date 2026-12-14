<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomFieldDefinition extends Model
{
    public const ENTITIES = ['lead', 'conversation'];
    public const TYPES = ['string', 'integer', 'number', 'boolean', 'enum', 'date'];

    protected $fillable = ['empresa_id', 'entity_type', 'key', 'label', 'field_type', 'options', 'required', 'ativo'];

    protected $casts = [
        'options' => 'array',
        'required' => 'boolean',
        'ativo' => 'boolean',
    ];
}
