<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One reminder of one meeting version: "meeting:{id}:v{versao}:{24h|1h}" is unique. */
class MeetingReminderLog extends Model
{
    protected $table = 'meeting_reminders';

    protected $fillable = ['meeting_id', 'chave', 'resultado'];
}
