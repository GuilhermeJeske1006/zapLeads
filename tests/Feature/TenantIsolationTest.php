<?php

namespace Tests\Feature;

use Anthropic\Client as AnthropicClient;
use App\Livewire\Leads\LeadDossier;
use App\Livewire\Leads\OutreachQueue;
use App\Livewire\Store\ProdutoManager;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\EmpresaUser;
use App\Models\Lead;
use App\Models\OutreachDraft;
use App\Models\Produto;
use App\Models\User;
use App\Services\AIService;
use App\Services\Tenancy\TenantContext;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class TenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_context_runs_isolated_and_cleans_up_even_on_exception(): void
    {
        [, $empresaA] = $this->userWithEmpresa();
        [, $empresaB] = $this->userWithEmpresa();
        $tenants = app(TenantContext::class);

        $this->assertFalse($tenants->has());
        $this->assertNull($tenants->id());

        $inside = $tenants->runAs($empresaA, function () use ($tenants, $empresaA, $empresaB) {
            $this->assertSame($empresaA->id, $tenants->id());
            $this->assertSame("tenant:{$empresaA->id}:metrics", $tenants->cacheKey('metrics'));
            $this->assertSame("tenants/{$empresaA->id}/logos/a.png", $tenants->storagePath('logos/a.png'));

            try {
                $tenants->runAs($empresaB, function () use ($tenants, $empresaB) {
                    $this->assertSame($empresaB->id, $tenants->id());
                    throw new RuntimeException('boom');
                });
            } catch (RuntimeException) {
                // Expected: outer tenant must be restored.
            }

            return $tenants->id();
        });

        $this->assertSame($empresaA->id, $inside);
        $this->assertFalse($tenants->has());
        $this->assertNull($tenants->id());
    }

    public function test_tenant_context_rejects_storage_path_traversal_and_missing_tenant(): void
    {
        $tenants = app(TenantContext::class);

        try {
            $tenants->requireId();
            $this->fail('Expected RuntimeException when no tenant is set.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        [, $empresa] = $this->userWithEmpresa();
        $this->expectException(InvalidArgumentException::class);
        $tenants->storagePath('../other/secret.png', $empresa);
    }

    public function test_http_middleware_sets_tenant_from_auth_ignores_client_input_and_clears_after(): void
    {
        [$userA, $empresaA] = $this->userWithEmpresa();
        [, $empresaB] = $this->userWithEmpresa();

        Route::middleware(['web', 'auth'])->get('/_test/tenant-echo', function (TenantContext $tenants) {
            return response()->json(['tenant_id' => $tenants->id()]);
        });

        $response = $this->actingAs($userA)
            ->withHeaders(['X-Tenant-Id' => (string) $empresaB->id, 'X-Empresa-Id' => (string) $empresaB->id])
            ->get('/_test/tenant-echo?tenant_id=' . $empresaB->id . '&empresa_id=' . $empresaB->id);

        $response->assertOk()->assertExactJson(['tenant_id' => $empresaA->id]);
        // Cleared after the request finishes so nothing leaks to subsequent calls.
        $this->assertNull(app(TenantContext::class)->id());
    }

    public function test_membership_and_backfill_command_are_idempotent_and_block_orphans(): void
    {
        [$userA, $empresaA] = $this->userWithEmpresa();
        [$userB, $empresaB] = $this->userWithEmpresa();
        $operator = User::factory()->create(['onboarding_completed_at' => now()]);

        // Legacy 1:1 owner works even before backfill.
        $this->assertTrue($userA->belongsToEmpresa($empresaA));
        $this->assertSame(EmpresaUser::ROLE_OWNER, $userA->roleIn($empresaA));
        $this->assertFalse($userA->belongsToEmpresa($empresaB));
        $this->assertNull($userA->roleIn($empresaB));

        // Explicit membership grants scoped access only to that empresa.
        EmpresaUser::create(['empresa_id' => $empresaA->id, 'user_id' => $operator->id, 'role' => EmpresaUser::ROLE_OPERATOR]);
        $this->assertTrue($operator->belongsToEmpresa($empresaA));
        $this->assertSame(EmpresaUser::ROLE_OPERATOR, $operator->roleIn($empresaA));
        $this->assertSame($empresaA->id, $operator->resolvedEmpresa()?->id);
        $this->assertFalse($operator->belongsToEmpresa($empresaB));

        // Dry run creates nothing.
        $this->artisan('tenancy:backfill-memberships', ['--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseMissing('empresa_users', ['empresa_id' => $empresaA->id, 'user_id' => $userA->id]);

        // Real backfill populates owners for both empresas.
        $this->artisan('tenancy:backfill-memberships')->assertSuccessful();
        $this->assertDatabaseHas('empresa_users', ['empresa_id' => $empresaA->id, 'user_id' => $userA->id, 'role' => EmpresaUser::ROLE_OWNER]);
        $this->assertDatabaseHas('empresa_users', ['empresa_id' => $empresaB->id, 'user_id' => $userB->id, 'role' => EmpresaUser::ROLE_OWNER]);
        $countAfterFirst = EmpresaUser::count();

        // Re-running with small chunks is idempotent.
        $this->artisan('tenancy:backfill-memberships', ['--chunk' => 1])
            ->expectsOutputToContain('Criados: 0 | Já existentes: 2 | Bloqueados: 0')
            ->assertSuccessful();
        $this->assertSame($countAfterFirst, EmpresaUser::count());
    }

    public function test_cross_tenant_livewire_access_and_model_tampering_are_blocked(): void
    {
        [$userA, $empresaA] = $this->userWithEmpresa();
        [, $empresaB] = $this->userWithEmpresa();

        $foreignLead = Lead::create(['empresa_id' => $empresaB->id, 'nome' => 'Lead B', 'telefone' => '+5547999990001']);
        $foreignDraft = OutreachDraft::create([
            'empresa_id' => $empresaB->id, 'lead_id' => $foreignLead->id, 'status' => 'draft', 'etapa' => 0, 'texto_final' => 'Oi B',
        ]);
        $foreignProduto = Produto::create(['empresa_id' => $empresaB->id, 'nome' => 'Produto B', 'preco' => 99.90, 'ativo' => true]);

        // LeadDossier ignores foreign lead id.
        Livewire::actingAs($userA)->test(LeadDossier::class, ['empresa' => $empresaA])
            ->call('abrir', $foreignLead->id)
            ->assertSet('leadId', null);

        // OutreachQueue throws ModelNotFoundException on foreign draft.
        try {
            Livewire::actingAs($userA)->test(OutreachQueue::class, ['empresa' => $empresaA])
                ->call('salvarTexto', $foreignDraft->id, 'Hack');
            $this->fail('Expected ModelNotFoundException for foreign draft.');
        } catch (ModelNotFoundException) {
            $this->assertSame('Oi B', $foreignDraft->fresh()->texto_final);
        }

        // ProdutoManager throws ModelNotFoundException on foreign product.
        try {
            Livewire::actingAs($userA)->test(ProdutoManager::class, ['empresa' => $empresaA])
                ->call('delete', $foreignProduto->id);
            $this->fail('Expected ModelNotFoundException for foreign product.');
        } catch (ModelNotFoundException) {
            $this->assertDatabaseHas('produtos', ['id' => $foreignProduto->id]);
        }

        // #[Locked] prevents replacing empresa from the browser.
        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::actingAs($userA)->test(ProdutoManager::class, ['empresa' => $empresaA])
            ->set('empresa', $empresaB);
    }

    public function test_broadcast_channels_block_cross_tenant_and_allow_members(): void
    {
        [$userA, $empresaA] = $this->userWithEmpresa();
        [$userB, $empresaB] = $this->userWithEmpresa();
        $memberA = User::factory()->create(['onboarding_completed_at' => now()]);
        EmpresaUser::create(['empresa_id' => $empresaA->id, 'user_id' => $memberA->id, 'role' => EmpresaUser::ROLE_OPERATOR]);

        $convA = Conversation::create(['empresa_id' => $empresaA->id, 'telefone' => '+5547911110000', 'status' => 'active']);
        $convB = Conversation::create(['empresa_id' => $empresaB->id, 'telefone' => '+5547922220000', 'status' => 'active']);

        require base_path('routes/channels.php');
        $channels = Broadcast::getChannels();

        $chatAuth = $channels['empresa.{empresaId}.chat'];
        $prospAuth = $channels['empresa.{empresaId}.prospecting'];
        $convAuth = $channels['conversation.{conversationId}'];

        $this->assertTrue($chatAuth($userA, $empresaA->id));
        $this->assertTrue($chatAuth($memberA, $empresaA->id));
        $this->assertFalse($chatAuth($userB, $empresaA->id));

        $this->assertTrue($prospAuth($userA, $empresaA->id));
        $this->assertFalse($prospAuth($userB, $empresaA->id));

        $this->assertTrue($convAuth($userA, $convA->id));
        $this->assertTrue($convAuth($memberA, $convA->id));
        $this->assertFalse($convAuth($userA, $convB->id));
        $this->assertFalse($convAuth($userB, $convA->id));
    }

    public function test_ai_campaign_suggestion_cache_is_segregated_by_tenant(): void
    {
        [, $empresaA] = $this->userWithEmpresa();
        [, $empresaB] = $this->userWithEmpresa();

        $responses = [
            $this->claudeJson(['mensagem' => 'Campanha A', 'horario' => '09:00', 'segmentacao' => 'A']),
            $this->claudeJson(['mensagem' => 'Campanha B', 'horario' => '14:00', 'segmentacao' => 'B']),
        ];
        $stack = HandlerStack::create(new MockHandler($responses));
        $this->app->instance(AnthropicClient::class, new AnthropicClient(
            apiKey: 'test-key',
            requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0],
        ));

        $ai = app(AIService::class);
        $tenants = app(TenantContext::class);

        $resA = $tenants->runAs($empresaA, fn () => $ai->sugerirCampanha([], 'Promoção'));
        $resB = $tenants->runAs($empresaB, fn () => $ai->sugerirCampanha([], 'Promoção'));

        $this->assertSame('Campanha A', $resA['mensagem']);
        $this->assertSame('Campanha B', $resB['mensagem']);
    }

    /** @return array{User, Empresa} */
    private function userWithEmpresa(): array
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);

        return [$user, Empresa::create(['user_id' => $user->id, 'nome' => 'Empresa ' . $user->id])];
    }

    private function claudeJson(array $payload): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_' . uniqid(), 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-4-5-20251001',
            'content' => [['type' => 'text', 'text' => json_encode($payload)]],
            'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 50, 'output_tokens' => 30],
        ]));
    }
}
