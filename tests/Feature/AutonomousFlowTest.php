<?php

namespace Tests\Feature;

use Anthropic\Client as AnthropicClient;
use App\Jobs\SendOutreachDraftJob;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\OutreachDraft;
use App\Models\ProspectingSearch;
use App\Models\WhatsAppChannel;
use App\Notifications\ProspectNeedsYou;
use Carbon\CarbonImmutable;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Psr\Http\Message\RequestInterface;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/**
 * The whole autonomous funnel with the real code: places copy → autopilot search → enrichment →
 * first message → send → the contact's reply on the webhook → meeting agreed. Only Claude and
 * WuzAPI are fakes.
 */
class AutonomousFlowTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private const OPENING = 'Oi! Vi a Barbearia do Zé. Vocês marcam horário só pelo WhatsApp?';

    private string $dir;

    /** @var list<array<string, mixed>> request bodies sent to Claude */
    private array $claude = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'America/Sao_Paulo')->utc());
        $this->dir = sys_get_temp_dir() . '/flow-test-' . uniqid();
        File::makeDirectory($this->dir);
        config([
            'places.provider' => 'overture', 'places.database' => "{$this->dir}/places.sqlite", 'places.ufs' => ['SC'],
            'places.release' => '2026-11-18.0',
            'services.anthropic.key' => 'test', 'services.cnpj.providers' => [], 'services.enrichment.web_research' => false,
            'twilio.lookup_enabled' => false, 'broadcasting.default' => 'null',
        ]);
        Notification::fake();
        $this->fakeWuzapi();
        $this->fakeClaude();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_from_an_empty_base_to_an_agreed_meeting(): void
    {
        $this->import(['a' => '+5547999990001', 'b' => '+5547999990002']);
        $empresa = $this->empresa([
            'tipo_cliente_alvo' => 'barbearias', 'piloto_ativo' => true, 'piloto_abordagens_dia' => 1,
            'prospeccao_envio_automatico' => true, 'bot_ativo' => true,
        ]);
        $channel = $this->channel($empresa);
        $channel->update(['webhook_hmac_key' => 'hmac-key']);

        // Round 1: nothing to approach yet, so it searches.
        $this->artisan('autopilot:run')->assertSuccessful();

        $search = ProspectingSearch::sole();
        $this->assertSame('done', $search->status, (string) $search->error);
        $this->assertSame(2, Lead::count());

        Lead::all()->each(fn (Lead $lead) => $this->permit($lead));

        // Round 2: one first message (the daily limit), written and sent without review.
        $this->travel(10)->minutes();
        $this->artisan('autopilot:run')->assertSuccessful();

        $draft = OutreachDraft::sole();
        $this->assertSame('approved', $draft->status);
        $this->assertTrue($draft->scheduled_for->betweenIncluded(now()->addMinutes(2), now()->addMinutes(5)));
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/chat/send/text'));

        // The synchronous test queue runs delayed jobs early. Run the job again at its reserved slot.
        $this->travelTo($draft->scheduled_for);
        SendOutreachDraftJob::dispatchSync($draft->id);
        $draft->refresh();
        $this->assertSame('sent', $draft->status, (string) $draft->erro);
        $lead = $draft->lead->fresh();
        $this->assertSame('abordado', $lead->status);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/chat/send/text') && $request['Body'] === self::OPENING);

        // The contact accepts a time; the team confirms it.
        $this->travel(1)->hours();
        $this->deliver($channel, $lead->telefone_e164, 'pode ser quinta às 15h');

        $this->assertSame(['reuniao', 'quinta às 15h'], [$lead->fresh()->status, $lead->fresh()->reuniao_quando]);
        $this->assertSame('Combinado: quinta às 15h.', Message::where('sender', 'user')->latest('id')->value('message'));
        Notification::assertSentTo($empresa->user, ProspectNeedsYou::class, fn ($n) => $n->motivo === ProspectNeedsYou::MEETING);
    }

    public function test_the_next_autopilot_search_brings_only_places_not_seen(): void
    {
        $this->import(['a' => '+5547999990001', 'b' => '+5547999990002']);
        $empresa = $this->empresa(['tipo_cliente_alvo' => 'barbearias', 'piloto_ativo' => true]);
        $this->channel($empresa);
        Lead::create(['empresa_id' => $empresa->id, 'nome' => 'Já conhecida', 'telefone' => '+5547999990001', 'source' => 'manual', 'status' => 'descartado']);

        $this->artisan('autopilot:run')->assertSuccessful();

        $this->assertSame(1, ProspectingSearch::sole()->results_count);
        $this->assertEqualsCanonicalizing([null, 'b'], Lead::pluck('external_id')->all());
        $this->assertSame('descartado', Lead::where('nome', 'Já conhecida')->value('status'));
    }

    private function deliver(WhatsAppChannel $channel, string $from, string $text): void
    {
        $digits = ltrim($from, '+');
        $body = json_encode(['userID' => $channel->provider_account_id, 'type' => 'Message', 'event' => [
            'Info' => [
                'ID' => '3EB0IN1', 'Chat' => "{$digits}@s.whatsapp.net", 'Sender' => "{$digits}@s.whatsapp.net",
                'IsFromMe' => false, 'IsGroup' => false, 'PushName' => 'Zé', 'Timestamp' => now()->toIso8601String(),
            ],
            'Message' => ['conversation' => $text],
        ]]);

        $this->call('POST', '/webhook/wuzapi', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HMAC_SIGNATURE' => hash_hmac('sha256', $body, 'hmac-key'),
        ], content: $body)->assertSuccessful();
    }

    /** Answers each call by the schema it asks for, whatever the order. */
    private function fakeClaude(): void
    {
        $handler = function (RequestInterface $request) {
            $body = json_decode((string) $request->getBody(), true);
            $this->claude[] = $body;
            $fields = array_keys($body['output_config']['format']['schema']['properties'] ?? []);

            $answer = match (true) {
                in_array('categorias', $fields, true) => ['categorias' => ['barber_shop'], 'nomes' => []],
                in_array('etapa', $fields, true) => [
                    'etapa' => 'agendada', 'mensagem' => 'Combinado: quinta às 15h.', 'reuniao_quando' => 'quinta às 15h',
                ],
                in_array('variantes', $fields, true) => [
                    'variantes' => array_map(fn ($angulo) => ['angulo' => $angulo, 'mensagem' => self::OPENING, 'gancho_usado' => null], ['observacao', 'dor_do_segmento', 'roteamento']),
                    'dor_hipotese' => 'agenda manual',
                ],
                in_array('leads', $fields, true) => ['leads' => Lead::pluck('id')->map(fn ($id) => [
                    'id' => $id, 'fit' => 90, 'motivo' => 'barbearia', 'dor' => 70, 'dor_provavel' => null, 'gancho' => null,
                ])->all()],
                default => [],
            };

            return new FulfilledPromise(new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'msg_' . uniqid(), 'type' => 'message', 'role' => 'assistant', 'model' => $body['model'],
                'content' => [['type' => 'text', 'text' => json_encode($answer)]],
                'stop_reason' => 'end_turn', 'stop_sequence' => null,
                'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
            ])));
        };

        $this->app->instance(AnthropicClient::class, new AnthropicClient(
            apiKey: 'test-key',
            requestOptions: ['transporter' => new GuzzleClient(['handler' => HandlerStack::create($handler)]), 'maxRetries' => 0],
        ));
    }

    /** @param  array<string, string>  $places  id => phone, all barber shops next to the empresa */
    private function import(array $places): void
    {
        $lines = [];
        foreach ($places as $id => $phone) {
            $lines[] = json_encode([
                'id' => $id, 'nome' => "Barbearia {$id}", 'categoria' => 'barber_shop', 'alternativas' => null,
                'lat' => -26.9194, 'lng' => -49.0661, 'confidence' => 0.9, 'phones' => [$phone], 'websites' => null,
                'rua' => 'Rua XV, 1', 'cidade' => 'Blumenau', 'regiao' => 'BR-SC', 'cep' => '89010000',
            ]);
        }
        file_put_contents($file = "{$this->dir}/export.ndjson", implode("\n", $lines) . "\n");

        $this->artisan('places:import', ['--arquivo' => $file])->assertSuccessful();
    }
}
