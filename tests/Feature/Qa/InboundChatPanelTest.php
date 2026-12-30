<?php

namespace Tests\Feature\Qa;

use App\Livewire\Chat\ChatPanel;
use App\Models\Conversation;
use App\Repositories\ConversationRepository;
use Carbon\CarbonImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PDO;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class InboundChatPanelTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    public function test_times_are_the_empresas_and_initials_and_line_breaks_survive(): void
    {
        // 01:30 UTC on the 12th is 22:30 of the 11th in São Paulo.
        $this->travelTo(CarbonImmutable::parse('2026-12-12 01:30', 'UTC'));
        $empresa = $this->empresa(['timezone' => 'America/Sao_Paulo']);
        $conversation = Conversation::create([
            'empresa_id' => $empresa->id, 'telefone' => '+5544999998888', 'status' => 'active',
            'nome_contato' => 'água na boca', 'last_message_at' => now(),
        ]);
        $conversation->messages()->create(['sender' => 'lead', 'message' => "linha um\nlinha dois", 'type' => 'text', 'status' => 'delivered']);
        $this->actingAs($empresa->user);

        $html = Livewire::test(ChatPanel::class)->call('selectConversation', $conversation->id)->html();

        $this->assertStringContainsString('22:30', $html);
        $this->assertStringNotContainsString('01:30', $html);
        $this->assertStringContainsString('Á', $html);
        $this->assertStringNotContainsString("\u{FFFD}", $html);
        $this->assertStringContainsString('whitespace-pre-wrap', $html);
    }

    /** Production is Postgres, where LIKE is case-sensitive: "maria" must still find "Maria". */
    public function test_the_search_ignores_case_on_postgres(): void
    {
        $empresa = $this->empresa();
        DB::extend('pg_grammar', fn () => new PostgresConnection(new PDO('sqlite::memory:')));
        config(['database.connections.pg_grammar' => ['driver' => 'pg_grammar', 'database' => ':memory:']]);
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('pg_grammar');

        try {
            $queries = DB::connection('pg_grammar')->pretend(
                fn () => app(ConversationRepository::class)->getForEmpresa($empresa, 'maria'),
            );
        } finally {
            DB::setDefaultConnection($default);
        }

        $this->assertStringContainsString('ilike', $queries[0]['query']);
    }
}
