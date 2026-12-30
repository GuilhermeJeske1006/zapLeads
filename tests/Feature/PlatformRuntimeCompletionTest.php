<?php

namespace Tests\Feature;

use App\Livewire\Platform\KnowledgeManager;
use App\Models\Document;
use App\Models\Empresa;
use App\Models\EmpresaUser;
use App\Models\User;
use App\Services\Knowledge\KnowledgeService;
use App\Support\Net\DnsResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class PlatformRuntimeCompletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(DnsResolver::class, new class extends DnsResolver {
            public function resolve(string $host): array
            {
                if (filter_var($host, FILTER_VALIDATE_IP)) {
                    return [$host];
                }

                return match (strtolower($host)) {
                    'api.cliente.example' => ['93.184.216.34'],
                    default => [],
                };
            }
        });
    }

    private function createTenant(string $nome, array $empresaOverrides = []): array
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = Empresa::create(array_merge([
            'user_id' => $user->id,
            'nome' => $nome,
            'slug' => Str::slug($nome) . '-' . Str::lower(Str::random(4)),
            'bot_ativo' => true,
            'ativo' => true,
        ], $empresaOverrides));

        EmpresaUser::create([
            'empresa_id' => $empresa->id,
            'user_id' => $user->id,
            'role' => EmpresaUser::ROLE_OWNER,
        ]);

        return [$user, $empresa];
    }

    public function test_knowledge_manager_accepts_safe_text_uploads_and_rejects_disallowed_extensions(): void
    {
        [$user, $empresa] = $this->createTenant('KB Upload');
        $base = app(KnowledgeService::class)->createBase($empresa, 'Manuais');

        $this->actingAs($user);

        // Disallowed extension (.php) is rejected.
        $badFile = UploadedFile::fake()->createWithContent('shell.php', '<?php echo 1;');
        Livewire::test(KnowledgeManager::class, ['empresa' => $empresa])
            ->set('docArquivo', $badFile)
            ->call('ingestDocument')
            ->assertHasErrors(['docArquivo']);
        $this->assertSame(0, Document::count());

        // Valid Markdown upload extracts content, defaults title/source_ref and indexes chunks.
        $goodFile = UploadedFile::fake()->createWithContent('politica-garantia.md', "# Garantia\nGarantia total de 12 meses contra defeitos de fabricação.");
        Livewire::test(KnowledgeManager::class, ['empresa' => $empresa])
            ->set('docArquivo', $goodFile)
            ->call('ingestDocument')
            ->assertHasNoErrors()
            ->assertSee('indexado');

        $doc = Document::where('empresa_id', $empresa->id)->firstOrFail();
        $this->assertSame('politica-garantia', $doc->titulo);
        $this->assertSame('politica-garantia.md', $doc->source_ref);
        $this->assertGreaterThan(0, $doc->chunks()->count());

        // Purge expired & delete base work cleanly.
        Livewire::test(KnowledgeManager::class, ['empresa' => $empresa])
            ->call('purgeExpired')
            ->assertSee('Nenhum documento expirado')
            ->call('deleteBase', $base->id)
            ->assertSee('excluída');
        $this->assertSame(0, \App\Models\KnowledgeBase::where('empresa_id', $empresa->id)->count());
    }
}
