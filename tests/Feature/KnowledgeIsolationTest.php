<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentChunk;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Agents\AgentService;
use App\Services\Knowledge\KnowledgeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class KnowledgeIsolationTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $sent = [];

    public function test_knowledge_search_never_leaks_cross_tenant_enforces_retention(): void
    {
        [, $empresaA] = $this->userWithEmpresa();
        [, $empresaB] = $this->userWithEmpresa();

        $knowledge = app(KnowledgeService::class);
        $baseA = $knowledge->createBase($empresaA, 'FAQ A', 'Políticas da empresa A', retentionDays: 7);
        $baseB = $knowledge->createBase($empresaB, 'FAQ B', 'Segredos da empresa B');

        $docA = $knowledge->ingest($baseA, 'Política de Garantia', str_repeat('Garantia de 12 meses para instalação residencial. ', 15), 'manual-garantia.pdf');
        $knowledge->ingest($baseB, 'Contrato Confidencial B', 'Garantia secreta exclusiva do tenant B com código X999.', 'segredo-b.pdf');

        // Chunking created multiple chunks with source_ref.
        $this->assertGreaterThanOrEqual(2, $docA->chunks()->count());

        // Searching Tenant A while deliberately passing BOTH baseA and baseB IDs returns ONLY Tenant A!
        $hits = $knowledge->search($empresaA, 'garantia segredo X999', [$baseA->id, $baseB->id]);
        $this->assertNotEmpty($hits);
        foreach ($hits as $hit) {
            $this->assertSame($baseA->id, $hit['knowledge_base_id']);
            $this->assertStringNotContainsString('X999', $hit['content']);
            $this->assertSame('manual-garantia.pdf', $hit['source_ref']);
        }

        // Agent cannot be configured with another tenant's knowledge base.
        $agentService = app(AgentService::class);
        try {
            $agentService->create($empresaA, 'Agente', ['instrucoes' => 'Oi', 'base_conhecimento_ids' => [$baseB->id]]);
            $this->fail('Expected InvalidArgumentException for cross-tenant knowledge base.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // Reindex updates chunks; retention purge removes expired documents.
        $knowledge->reindex($docA, 'Política atualizada: garantia de 24 meses.');
        $updatedHits = $knowledge->search($empresaA, '24 meses garantia', [$baseA->id]);
        $this->assertStringContainsString('24 meses', $updatedHits[0]['content']);

        $docA->update(['expires_at' => now()->subMinute()]);
        $this->assertSame(1, $knowledge->purgeExpired());
        $this->assertSame(Document::STATUS_DELETED, $docA->fresh()->status);
        $this->assertSame(0, DocumentChunk::where('document_id', $docA->id)->count());
        $this->assertSame([], $knowledge->search($empresaA, '24 meses garantia', [$baseA->id]));
    }

    /** @return array{User, Empresa} */
    private function userWithEmpresa(array $overrides = []): array
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);

        return [$user, Empresa::create(array_merge(['user_id' => $user->id, 'nome' => 'Empresa ' . $user->id], $overrides))];
    }
}
