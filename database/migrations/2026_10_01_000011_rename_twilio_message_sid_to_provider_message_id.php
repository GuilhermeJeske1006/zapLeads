<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->move('twilio_message_sid', 'provider_message_id');
    }

    public function down(): void
    {
        $this->move('provider_message_id', 'twilio_message_sid');
    }

    /** Renames the column and gives its index the matching name (it still carried "zapi_message_id"). */
    private function move(string $from, string $to): void
    {
        $index = collect(Schema::getIndexes('messages'))->first(fn (array $index) => $index['columns'] === [$from] && !$index['primary']);

        Schema::table('messages', function (Blueprint $table) use ($index, $from, $to) {
            if ($index) {
                $table->dropIndex($index['name']);
            }
            $table->renameColumn($from, $to);
        });

        Schema::table('messages', function (Blueprint $table) use ($to) {
            $table->index($to);
        });
    }
};
