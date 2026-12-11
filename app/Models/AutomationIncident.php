<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AutomationIncident extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'details' => 'array',
        'attempts' => 'integer',
        'next_retry_at' => 'datetime',
        'last_alerted_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];
}
