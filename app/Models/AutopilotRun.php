<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AutopilotRun extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'details' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];
}
