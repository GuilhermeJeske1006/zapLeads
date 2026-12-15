<?php

namespace Tests\Feature\Enrichment;

use App\Models\Empresa;
use App\Models\Lead;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\Enrichment\EnrichmentContext;
use App\Services\Enrichment\LeadEnrichmentService;
use App\Services\Enrichment\Steps\ContactResolverStep;
use App\Services\Prospecting\OutreachWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Who the lead's WhatsApp most likely belongs to (config/enrichment.php) and how to write to it. */
class ContactScoringTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.google_places.key' => '']);
        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil']);
    }

    public function test_a_mei_owner_on_whatsapp_is_written_to_directly(): void
    {
        $lead = $this->resolve(['porte' => 'MEI'], function (EnrichmentContext $ctx) {
            $ctx->addPhone('(47) 99691-8841', 'cnpj_receita_mei', decisor: true);
            $ctx->whatsapp['+5547996918841'] = ['tem' => true, 'business_name' => null];
        });

        // MEI registry 60 + mobile 15 + a person's WhatsApp 10
        $this->assertSame([85, 'direto'], [$lead->contact_confidence, $lead->estrategia]);
        $contact = $lead->contacts()->sole();
        $this->assertSame([true, null, true], [$contact->tem_whatsapp, $contact->business_name, $contact->is_primary]);
        $this->assertNotNull($contact->verificado_em);
    }

    public function test_a_number_two_sources_agree_on_scores_higher(): void
    {
        $lead = $this->resolve([], function (EnrichmentContext $ctx) {
            $ctx->addPhone('+55 47 99999-8888', 'google_places');
            $ctx->addPhone('(47) 99999-8888', 'website_tel');
            $ctx->addPhone('(47) 98888-7777', 'website_tel');
        });

        $this->assertSame(55, $lead->contacts()->where('valor_e164', '+5547999998888')->sole()->confianca);  // 25 + 15 + 15
        $this->assertSame(40, $lead->contacts()->where('valor_e164', '+5547988887777')->sole()->confianca);  // 25 + 15
        $this->assertSame(['+5547999998888', 'pedir_indicacao'], [$lead->telefone_e164, $lead->estrategia]);
    }

    public function test_a_number_without_whatsapp_scores_zero_and_is_never_the_primary(): void
    {
        $lead = $this->resolve([], function (EnrichmentContext $ctx) {
            $ctx->addPhone('+5547999998888', 'website_wa_link', whatsapp: true);   // an old link
            $ctx->addPhone('+55 47 98888-7777', 'google_places');
            $ctx->whatsapp['+5547999998888'] = ['tem' => false, 'business_name' => null];
        });

        $stale = $lead->contacts()->where('valor_e164', '+5547999998888')->sole();
        $this->assertSame([0, 'telefone', false, false], [$stale->confianca, $stale->tipo, $stale->tem_whatsapp, $stale->is_primary]);
        $this->assertSame('+5547988887777', $lead->telefone_e164);
    }

    public function test_a_company_profile_means_asking_for_the_owner(): void
    {
        $business = $this->resolve([], function (EnrichmentContext $ctx) {
            $ctx->addPhone('+5547999998888', 'website_wa_link', whatsapp: true);
            $ctx->whatsapp['+5547999998888'] = ['tem' => true, 'business_name' => 'Studio Bella'];
        });
        $person = $this->resolve([], function (EnrichmentContext $ctx) {
            $ctx->addPhone('+5547999998888', 'website_wa_link', whatsapp: true);
            $ctx->whatsapp['+5547999998888'] = ['tem' => true, 'business_name' => null];
        });

        $this->assertSame([60, 'pedir_indicacao', 'Studio Bella'], [$business->contact_confidence, $business->estrategia, $business->contacts()->sole()->business_name]);
        $this->assertSame([70, 'direto'], [$person->contact_confidence, $person->estrategia]);
    }

    public function test_a_big_company_is_not_written_to_as_if_it_were_the_owner(): void
    {
        $landline = $this->resolve(['porte' => 'DEMAIS'], function (EnrichmentContext $ctx) {
            $ctx->addPhone('(47) 3322-1100', 'google_places');
            $ctx->whatsapp['+554733221100'] = ['tem' => true, 'business_name' => 'Rede Bella'];
        });
        $mobile = $this->resolve(['porte' => 'DEMAIS'], function (EnrichmentContext $ctx) {
            $ctx->addPhone('+5547999998888', 'website_wa_link', whatsapp: true);
            $ctx->whatsapp['+5547999998888'] = ['tem' => true, 'business_name' => null];
        });

        $this->assertSame([0, null], [$landline->contact_confidence, $landline->estrategia], '25 - 20 is below the minimum');
        $this->assertSame([50, 'pedir_indicacao'], [$mobile->contact_confidence, $mobile->estrategia]); // 45 + 15 + 10 - 20
    }

    public function test_weights_come_from_config_and_rescoring_needs_no_new_search(): void
    {
        $lead = $this->resolve([], function (EnrichmentContext $ctx) {
            $ctx->addPhone('+55 47 99999-8888', 'google_places');
        });
        $this->assertSame([40, 'pedir_indicacao'], [$lead->contact_confidence, $lead->estrategia]);

        config(['enrichment.pontuacao.base.google_places' => 60]);
        $this->artisan('leads:rescore-contacts')->assertSuccessful();

        $this->assertSame([75, 'direto'], [$lead->fresh()->contact_confidence, $lead->fresh()->estrategia]);
    }

    public function test_enrichment_checks_the_numbers_on_the_empresas_whatsapp(): void
    {
        $this->channel();
        $this->fakeWuzapi(['wuzapi.test/user/check' => Http::response(['code' => 200, 'success' => true, 'data' => ['Users' => [
            ['IsInWhatsapp' => true, 'JID' => '5547999998888@s.whatsapp.net', 'Query' => '5547999998888', 'VerifiedName' => ''],
        ]]])]);
        $lead = $this->lead(['telefone' => '+55 47 99999-8888', 'external_source' => 'google_places']);

        app(LeadEnrichmentService::class)->enrich($lead);
        app(LeadEnrichmentService::class)->enrich($lead->fresh());

        $contact = $lead->contacts()->sole();
        $this->assertSame([true, 50], [$contact->tem_whatsapp, $contact->confianca]); // Google 25 + mobile 15 + a person's 10
        Http::assertSentCount(1); // the second run used the answer already given
        Http::assertSent(fn (Request $request) => $request['Phone'] === ['5547999998888']);
    }

    public function test_without_a_linked_whatsapp_or_while_rate_limited_numbers_stay_unchecked(): void
    {
        $this->fakeWuzapi();
        $lead = $this->lead(['telefone' => '+55 47 99999-8888', 'external_source' => 'google_places']);

        app(LeadEnrichmentService::class)->enrich($lead);
        $this->assertNull($lead->contacts()->sole()->tem_whatsapp);
        Http::assertNothingSent();

        $this->channel();
        $this->fakeWuzapi(['wuzapi.test/user/check' => Http::response(['code' => 429, 'error' => 'rate-overlimit'], 429, ['Retry-After' => '120'])]);
        app(LeadEnrichmentService::class)->enrich($lead->fresh());
        app(LeadEnrichmentService::class)->enrich($lead->fresh());

        Http::assertSentCount(1); // paused after the 429
        $this->assertTrue(Cache::has('whatsapp:check:paused'));
        $this->assertSame([null, 'partial', 40], [$lead->contacts()->sole()->tem_whatsapp, $lead->fresh()->enrichment_status, $lead->fresh()->contact_confidence]);
    }

    public function test_the_first_message_knows_the_strategy_and_the_owners_name(): void
    {
        $lead = $this->lead(['estrategia' => 'pedir_indicacao', 'decisor_nome' => 'Carla Souza', 'decisor_cargo' => 'Sócio-Administrador']);

        $data = OutreachWriter::leadData($lead);

        $this->assertSame('pedir_indicacao', $data['estrategia']);
        $this->assertSame('Carla', $data['decisor_primeiro_nome']);
    }

    private function resolve(array $attributes, callable $signals): Lead
    {
        $lead = $this->lead($attributes);
        $ctx = new EnrichmentContext($lead, 'BR');
        $signals($ctx);

        app(ContactResolverStep::class)->run($lead, $ctx);
        $lead->save();

        return $lead->fresh();
    }

    private function lead(array $attributes = []): Lead
    {
        return Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Studio Bella', 'telefone' => '', 'source' => 'internet', ...$attributes]);
    }

    private function channel(): WhatsAppChannel
    {
        return WhatsAppChannel::create([
            'empresa_id' => $this->empresa->id, 'provider_account_id' => 'acc_1', 'provider_token' => 'token-acc_1', 'nome' => 'Vendas',
            'numero' => '+5547900000001', 'is_default' => true, 'ativo' => true, 'status' => 'ready',
        ]);
    }
}
