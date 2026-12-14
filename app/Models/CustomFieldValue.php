<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomFieldValue extends Model
{
    protected $fillable = ['empresa_id', 'entity_type', 'entity_id', 'field_key', 'value_json'];

    protected $casts = [
        'entity_id' => 'integer',
        'value_json' => 'array',
    ];
}
