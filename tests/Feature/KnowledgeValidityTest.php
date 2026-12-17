<?php

namespace Tests\Feature;

use App\Livewire\Platform\KnowledgeManager;
use App\Models\Document;
use App\Models\Empresa;
use App\Models\EmpresaUser;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\Autopilot\OperationHealth;
use App\Services\Knowledge\KnowledgeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class KnowledgeValidityTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['onboarding_completed_at' => now()]);
        $this->empresa = Empresa::create(['user_id' => $this->user->id, 'nome' => 'Veddi', 'slug' => 'veddi-kv', 'ativo' => true]);
        EmpresaUser::create(['empresa_id' => $this->empresa->id, 'user_id' => $this->user->id, 'role' => EmpresaUser::ROLE_OWNER]);
    }

    public function test_a_document_past_its_validity_leaves_the_search(): void
    {
        $knowledge = app(KnowledgeService::class);
        $base = $knowledge->createBase($this->empresa, 'Comercial');
        $doc = $knowledge->ingest($base, 'Tabela de planos', 'Plano mensal R$ 99 por filial, filial extra R$ 79.', null, [
            'tipo' => Document::TIPO_PRECO, 'valido_ate' => now()->addDays(10), 'responsavel' => 'Comercial',
        ]);

        $this->assertSame('Comercial', $doc->responsavel);
        $this->assertNotNull($doc->revisado_em);
        $this->assertNotEmpty($knowledge->search($this->empresa, 'plano mensal filial', [$base->id]));
        $this->assertCount(1, $knowledge->validPrices($this->empresa));

        $this->travel(11)->days();

        $this->assertSame([], $knowledge->search($this->empresa, 'plano mensal filial', [$base->id]));
        $this->assertCount(0, $knowledge->validPrices($this->empresa));
    }

    public function test_a_price_document_needs_an_end_date(): void
    {
        $knowledge = app(KnowledgeService::class);
        $base = $knowledge->createBase($this->empresa, 'Comercial');

        $this->expectException(InvalidArgumentException::class);
        $knowledge->ingest($base, 'Preços', 'Plano R$ 99.', null, ['tipo' => Document::TIPO_PRECO]);
    }

    public function test_a_general_document_never_counts_as_a_price(): void
    {
        $knowledge = app(KnowledgeService::class);
        $base = $knowledge->createBase($this->empresa, 'FAQ');
        $knowledge->ingest($base, 'FAQ', 'O teste grátis dura 7 dias.');

        $this->assertCount(0, $knowledge->validPrices($this->empresa));
    }

    public function test_the_manager_requires_a_validity_for_prices_and_saves_it(): void
    {
        $base = app(KnowledgeService::class)->createBase($this->empresa, 'Comercial');
        $this->actingAs($this->user);

        Livewire::test(KnowledgeManager::class, ['empresa' => $this->empresa])
            ->set('selectedBaseId', $base->id)
            ->set('docTitulo', 'Preços')
            ->set('docConteudo', 'Plano R$ 99.')
            ->set('docTipo', 'preco')
            ->call('ingestDocument')
            ->assertHasErrors(['docValidoAte']);
        $this->assertSame(0, Document::count());

        Livewire::test(KnowledgeManager::class, ['empresa' => $this->empresa])
            ->set('selectedBaseId', $base->id)
            ->set('docTitulo', 'Preços')
            ->set('docConteudo', 'Plano R$ 99.')
            ->set('docTipo', 'preco')
            ->set('docValidoAte', now()->addMonth()->toDateString())
            ->set('docResponsavel', 'Guilherme')
            ->call('ingestDocument')
            ->assertHasNoErrors();

        $doc = Document::firstOrFail();
        $this->assertSame(Document::TIPO_PRECO, $doc->tipo);
        $this->assertSame('Guilherme', $doc->responsavel);
        $this->assertTrue($doc->valido_ate->isFuture());
    }

    public function test_stale_webhooks_are_a_warning_not_an_outage(): void
    {
        $make = fn (array $attrs) => WhatsAppChannel::create(array_merge([
            'empresa_id' => $this->empresa->id, 'provider' => WhatsAppChannel::PROVIDER_WUZAPI,
            'provider_account_id' => uniqid('acc_'), 'provider_token' => uniqid('tok_'), 'nome' => 'Canal',
            'numero' => '+55479' . random_int(10000000, 99999999), 'ativo' => true,
        ], $attrs));

        $make(['ultimo_webhook_em' => now()->subHour()]);
        $make(['ultimo_webhook_em' => now()->subDays(5)]);
        $make([]);
        $make(['ativo' => false]);

        $report = app(OperationHealth::class)->report();
        $this->assertSame(2, $report['warnings']['stale_webhooks']);
    }

    public function test_touch_webhook_writes_at_most_once_a_minute(): void
    {
        $channel = WhatsAppChannel::create([
            'empresa_id' => $this->empresa->id, 'provider' => WhatsAppChannel::PROVIDER_WUZAPI,
            'provider_account_id' => 'acc_t', 'provider_token' => 'tok_t', 'nome' => 'Canal', 'ativo' => true,
        ]);

        $channel->touchWebhook();
        $first = $channel->fresh()->ultimo_webhook_em;
        $this->assertNotNull($first);

        $this->travel(30)->seconds();
        $channel->fresh()->touchWebhook();
        $this->assertTrue($channel->fresh()->ultimo_webhook_em->equalTo($first));

        $this->travel(2)->minutes();
        $channel->fresh()->touchWebhook();
        $this->assertTrue($channel->fresh()->ultimo_webhook_em->gt($first));
    }
}
