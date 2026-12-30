<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The number each approach reached: a follow-up only goes to that one. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outreach_attempts', function (Blueprint $table) {
            $table->string('telefone_e164', 32)->nullable();
        });

        // API attempts left a message; assisted ones stay unknown.
        DB::table('outreach_attempts')
            ->join('messages', 'messages.outreach_draft_id', '=', 'outreach_attempts.outreach_draft_id')
            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->whereNotNull('conversations.telefone_e164')
            ->select('outreach_attempts.id', 'conversations.telefone_e164')
            ->orderBy('outreach_attempts.id')
            ->chunk(500, fn ($rows) => $rows->each(fn ($row) => DB::table('outreach_attempts')
                ->where('id', $row->id)->update(['telefone_e164' => $row->telefone_e164])));
    }

    public function down(): void
    {
        Schema::table('outreach_attempts', function (Blueprint $table) {
            $table->dropColumn('telefone_e164');
        });
    }
};
