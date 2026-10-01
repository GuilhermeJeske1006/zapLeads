<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /** Numbers are plain E.164 now ("+5547..."); "whatsapp:" was Twilio's addressing. */
    public function up(): void
    {
        $this->rewrite(
            DB::table('whatsapp_channels')->where('numero', 'like', 'whatsapp:%'),
            fn (string $numero) => substr($numero, strlen('whatsapp:')),
        );
    }

    /** Only Twilio rows had the prefix; wuapi rows stay plain. */
    public function down(): void
    {
        $this->rewrite(
            DB::table('whatsapp_channels')->where('provider', 'twilio')->whereNotNull('numero')->where('numero', 'not like', 'whatsapp:%'),
            fn (string $numero) => 'whatsapp:' . $numero,
        );
    }

    /** A rewrite that would collide with another channel of the same empresa (unique) is skipped. */
    private function rewrite(Builder $query, Closure $map): void
    {
        foreach ($query->get(['id', 'empresa_id', 'numero']) as $channel) {
            $numero = $map($channel->numero);

            $taken = DB::table('whatsapp_channels')
                ->where('empresa_id', $channel->empresa_id)
                ->where('numero', $numero)
                ->where('id', '!=', $channel->id)
                ->exists();

            if ($taken) {
                Log::warning('Channel number left as is: another channel of the empresa has it', ['whatsapp_channel_id' => $channel->id, 'numero' => $numero]);
                continue;
            }

            DB::table('whatsapp_channels')->where('id', $channel->id)->update(['numero' => $numero]);
        }
    }
};
