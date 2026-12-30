<?php

namespace Tests\Feature;

use Anthropic\Client as AnthropicClient;
use App\Jobs\AutoRespondJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\HandoffCase;
use App\Models\Lead;
use App\Models\Message;
use App\Models\OpportunityTask;
use App\Models\OutreachDraft;
use App\Models\ScheduledCallback;
use App\Models\SequenceEnrollment;
use App\Models\WhatsAppChannel;
use App\Notifications\ProspectNeedsYou;
use App\Services\AIService;
use App\Services\InboundMessageService;
use App\Services\Prospecting\ConversationActions;
use App\Services\Prospecting\InviteExperiment;
use App\Services\Prospecting\OpportunityFollowUp;
use App\Services\Prospecting\OutreachException;
use App\Services\Prospecting\OutreachService;
use App\Services\Prospecting\PlaybookConversation;
use App\Services\Prospecting\ProspectingPlaybook;
use App\Services\Simulator\ProspectingSimulator;
use App\Services\Simulator\SimulatorSandbox;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/** Veddi's playbook end to end: the real pipeline, with Claude and WhatsApp faked. */
class VeddiFlowTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private const SALES = '+5544991886565';
    private const SUPPORT = '+5544920073195';
    private const PLAYBOOK = ['chave' => 'veddi', 'assistente' => 'Ana', 'marca' => 'Veddi', 'vendas_telefone' => self::SALES, 'suporte_telefone' => self::SUPPORT];
    private const OPENING = 'Oi, sou a Ana da Veddi! Quem cuida dos pedidos aí?';
    private const NEUTRAL = 'Entendi. Como vocês recebem os pedidos hoje?';
    private const LEAD = ProspectingSimulator::LEAD_PHONE;

    private string $dir;

    /** @var list<array<string, mixed>> next answers of the reply schema, in order */
    private array $replies = [];

    private string $opening = self::OPENING;

    private ?string $extraVariant = null;

    private string $followUp = 'Os pedidos chegam mais pelo WhatsApp ou pelo balcão?';

    /** What the opt-out classifier answers. */
    private string $intent = 'other';

    /** @var list<string> */
    private array $systems = [];

    private int $empresaId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/veddi-flow-test-' . uniqid();
        config(['simulator.path' => $this->dir, 'simulator.enabled' => true, 'services.anthropic.key' => 'test']);
        $this->fakeWuzapi();
        $this->fakeClaude();
        $this->app->setLocale('pt_BR');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    // Opening

    public function test_the_opening_presents_ana_and_a_variant_without_it_is_refused(): void
    {
        $this->extraVariant = 'Oi! Quem cuida dos pedidos aí?';
        $this->start(approve: false);

        $draft = $this->sim()->snapshot($this->empresaId)['drafts'][0];
        $this->assertNotEmpty($draft['variantes']);
        foreach ($draft['variantes'] as $variante) {
            $this->assertStringContainsString('Ana da Veddi', $variante['mensagem']);
            $this->assertLessThanOrEqual(300, mb_strlen($variante['mensagem']));
            $this->assertSame(1, substr_count($variante['mensagem'], '?'));
            $this->assertDoesNotMatchRegularExpression('/https?:|wa\.me|www\./', $variante['mensagem']);
        }
        $this->assertStringContainsString('REGRAS DA VEDDI', implode("\n", $this->systems));
    }

    public function test_insufficient_data_never_sends_an_invented_opening(): void
    {
        $this->opening = 'Oi, sou a Ana da Veddi! Vocês perdem 30 pedidos por dia?';
        $this->start(approve: false, lead: ['nome' => 'Lanchonete', 'estrategia' => 'direto']);

        $snapshot = $this->sim()->snapshot($this->empresaId);
        $this->assertSame('failed', $snapshot['drafts'][0]['status']);
        $this->assertSame([], $snapshot['conversations']);
    }

    // The decision table

    public function test_already_has_a_system_asks_once_and_closes(): void
    {
        $this->start();
        $first = $this->say('Já tenho sistema', ['mensagem' => 'Legal! Sobra alguma etapa feita na mão?']);
        $this->assertSame(['Legal! Sobra alguma etapa feita na mão?'], $first);

        $last = $this->say('Não, está tudo certo assim', ['mensagem' => 'Que bom. Obrigada pela conversa!', 'etapa' => 'encerrada']);
        $this->assertCount(1, $last);
        $this->assertSame([], $this->cases());
        $this->assertCadenceStopped();
    }

    public function test_price_with_a_source_is_answered(): void
    {
        $this->start(empresa: ['contexto_comercial' => ['condicoes_comerciais' => 'Plano Veddi: R$99/mês com 1 filial.']]);

        $sent = $this->say('Quanto custa?', ['mensagem' => 'O plano é R$99/mês com 1 filial.']);

        $this->assertSame(['O plano é R$99/mês com 1 filial.'], $sent);
        $this->assertSame([], $this->cases());
    }

    public function test_price_without_a_source_goes_to_sales(): void
    {
        $this->start();

        $sent = $this->say('Quanto custa?', ['mensagem' => 'Quem confirma é o vendedor.', 'destino' => 'vendas', 'motivo_repasse' => 'sem_fonte']);

        $this->assertHandedOver('duvida_sem_fonte', 'vendas', $sent);
    }

    public function test_an_invented_price_never_reaches_the_contact(): void
    {
        $this->start();
        $invented = ['mensagem' => 'Custa R$59 por mês.'];
        $this->replies = [$invented, $invented];

        $sent = $this->say('Quanto custa?');

        $this->assertStringNotContainsString('59', implode(' ', $sent));
        $this->assertHandedOver('erro_repetido', 'vendas', $sent);
    }

    public function test_discount_goes_straight_to_sales_without_a_promise(): void
    {
        $this->start();

        $sent = $this->say('Se der desconto, fecho');

        $this->assertHandedOver('negociacao', 'vendas', $sent);
        $this->assertStringNotContainsStringIgnoringCase('desconto', $sent[0]);
    }

    public function test_demo_without_a_day_asks_first_and_keeps_one_task(): void
    {
        $this->start();

        $ask = $this->say('Quero ver uma demonstração');
        $this->assertSame([__('conversation.demo_preference', [], 'pt_BR')], $ask);
        $this->assertCount(1, $this->cases());
        $this->assertSame('vendas', $this->cases()[0]['detalhes']['notificado_destino']);
        $this->assertFalse($this->sim()->snapshot($this->empresaId)['conversations'][0]['awaiting_human']);

        $sent = $this->say('quinta à tarde');

        $case = $this->assertHandedOver('demonstracao', 'vendas', $sent);
        $this->assertSame('quinta à tarde', $case['detalhes']['preferencia']);
        $this->assertSame('Aguardando confirmação do vendedor.', $case['detalhes']['proximo_passo']);
        $this->assertStringContainsString('aguardando confirmação do vendedor', $sent[0]);
    }

    public function test_demo_with_day_and_period_is_handed_over_at_once(): void
    {
        $this->start();

        $sent = $this->say('Quero uma demonstração sexta de manhã');

        $case = $this->assertHandedOver('demonstracao', 'vendas', $sent);
        $this->assertStringContainsString('sexta de manhã', $case['detalhes']['preferencia']);
    }

    /** Not a day nor a period: Ana must not tell the contact a preference was noted. */
    #[DataProvider('notAPreference')]
    public function test_after_asking_the_day_an_unrelated_text_is_not_a_preference(string $text): void
    {
        $this->start();
        $this->say('Quero ver uma demonstração');

        $sent = $this->say($text, ['mensagem' => 'Claro. Qual dia e período ficam melhor?']);

        $this->assertStringNotContainsString('Anotei sua preferência', implode(' ', $sent));
        $this->assertFalse($this->sim()->snapshot($this->empresaId)['conversations'][0]['awaiting_human']);
        $this->assertArrayNotHasKey('preferencia', $this->cases()[0]['detalhes']);
    }

    public static function notAPreference(): array
    {
        return [['ok'], ['como assim'], ['quanto custa'], ['boa tarde'], ['vou ver aqui'],
            ['Não, obrigado'], ['vou ver'], ['bom dia'], ['me manda o preço'], ['hoje não'], ['vocês funcionam no domingo?']];
    }

    #[DataProvider('preferences')]
    public function test_after_asking_the_day_an_answer_is_a_preference(string $text): void
    {
        $this->start();
        $this->say('Quero ver uma demonstração');

        $case = $this->assertHandedOver('demonstracao', 'vendas', $this->say($text));

        $this->assertSame($text, $case['detalhes']['preferencia']);
    }

    public static function preferences(): array
    {
        return [['Manhã é melhor'], ['depois do almoço'], ['no fim do dia'], ['pode ser amanhã?'], ['dia 5 às 14h'], ['semana que vem']];
    }

    public function test_a_preference_only_the_ai_understood_completes_the_demo(): void
    {
        $this->start();
        $this->say('Quero ver uma demonstração');

        $sent = $this->say('quando fecharmos o movimento', [
            'preferencia' => 'quando fechar o movimento', 'destino' => 'vendas', 'motivo_repasse' => 'demonstracao',
        ]);

        $this->assertHandedOver('demonstracao', 'vendas', $sent);
    }

    public function test_asking_for_the_seller_hands_over_without_a_time(): void
    {
        $this->start();

        $case = $this->assertHandedOver('pedido_humano', 'vendas', $this->say('Quero falar com o vendedor'));

        $this->assertArrayNotHasKey('preferencia', $case['detalhes']);
    }

    public function test_a_customer_with_a_stuck_till_goes_to_support(): void
    {
        $this->start();

        $sent = $this->say('Já sou cliente e meu caixa travou');

        $this->assertHandedOver('diagnostico_tecnico', 'suporte', $sent);
        $this->assertStringContainsString('suporte', $sent[0]);
    }

    public function test_call_me_friday_is_one_callback_and_no_handover(): void
    {
        $this->start();
        $callback = ['mensagem' => 'Combinado.', 'etapa' => 'retorno', 'retorno' => [
            'acao' => 'agendar', 'quando' => null, 'outro_contato' => false, 'telefone' => null, 'nome' => null,
        ]];

        $sent = $this->say('Me chama sexta', $callback);
        $this->say('Sexta, tá?', $callback);

        $this->assertSame([__('callbacks.need_time', [], 'pt_BR')], $sent);
        $this->assertSame(1, $this->inside(fn () => ScheduledCallback::whereIn('status', ScheduledCallback::ACTIVE)->count()));
        $this->assertSame([], $this->cases());
        $this->assertCadenceStopped();
    }

    public function test_not_interested_closes_without_insisting(): void
    {
        $this->start();
        $this->intent = 'objection';

        $sent = $this->say('Não tenho interesse');

        $this->assertSame([__('conversation.declined', [], 'pt_BR')], $sent);
        $this->assertSame([], $this->cases());
        $this->assertCadenceStopped();
        $this->assertFalse($this->sim()->advanceFollowUp($this->empresaId));
    }

    public function test_stop_sending_blocks_every_commercial_contact(): void
    {
        $this->start();
        $this->intent = 'opt_out';

        $this->say('pare de mandar');

        $snapshot = $this->sim()->snapshot($this->empresaId);
        $this->assertTrue($snapshot['lead']['opted_out']);
        $this->assertTrue($snapshot['conversations'][0]['blocked']);
        $this->assertSame([], $this->say('oi?'));
        $this->assertCadenceStopped();
        $this->expectException(OutreachException::class);
        $this->inside(fn () => app(OutreachService::class)->request(Lead::sole()));
    }

    public function test_unclear_intent_twice_goes_to_triage(): void
    {
        $this->start();
        $unclear = ['mensagem' => 'Não entendi bem. Você quer saber do sistema?', 'intencao_incerta' => true];

        $first = $this->say('aquilo lá', $unclear);
        $this->assertSame([$unclear['mensagem']], $first);
        $this->assertSame([], $this->cases());

        $case = $this->assertHandedOver('duvida_sem_fonte', 'vendas', $this->say('é, o negócio', $unclear));
        $this->assertStringContainsString('Triagem', $case['resumo']);
    }

    public function test_a_future_module_is_left_to_the_seller(): void
    {
        $this->start();

        $sent = $this->say('Vocês já têm totem de autoatendimento?', [
            'mensagem' => 'O vendedor confirma esse ponto.', 'destino' => 'vendas', 'motivo_repasse' => 'sem_fonte', 'modulo' => 'totem',
        ]);

        $case = $this->assertHandedOver('duvida_sem_fonte', 'vendas', $sent);
        $this->assertSame('totem', $case['detalhes']['modulo']);
        $this->assertStringContainsString('futuro', implode("\n", $this->systems));
    }

    public function test_ana_never_offers_a_time_nor_books_a_meeting(): void
    {
        $this->start();
        $booking = ['mensagem' => 'Marquei sua demonstração amanhã.', 'etapa' => 'agendada', 'reuniao_quando' => 'terça 10h'];
        $this->replies = [$booking, $booking];

        $sent = $this->say('Fechado então');

        $this->assertStringNotContainsString('Marquei', implode(' ', $sent));
        $this->assertNull($this->sim()->snapshot($this->empresaId)['lead']['reuniao_quando']);
        $this->assertStringNotContainsString('HORARIOS_LIVRES:', implode("\n", $this->systems));
    }

    public function test_a_promise_to_call_the_owner_does_not_hand_the_front_desk_over(): void
    {
        $this->start(lead: ['nome' => 'Cantina Teste', 'estrategia' => 'pedir_indicacao']);
        $this->replies = [['mensagem' => 'Obrigada! A equipe vai chamar ele por lá.', 'etapa' => 'abertura']];

        $sent = $this->say('o dono é o Carlos, 47 98888-7777');

        $this->assertSame([], $this->cases());
        $this->assertSame(['Obrigada!'], $sent);
        $this->assertFalse($this->sim()->snapshot($this->empresaId)['conversations'][0]['awaiting_human']);
    }

    public function test_a_front_desk_asking_to_be_called_is_still_handed_over(): void
    {
        $this->start(lead: ['nome' => 'Cantina Teste', 'estrategia' => 'pedir_indicacao']);
        $this->replies = [['mensagem' => 'Claro! A equipe vai ligar.', 'etapa' => 'abertura']];

        $this->say('pede pra alguém me ligar');

        $this->assertCount(1, $this->cases());
    }

    public function test_a_text_to_forward_always_carries_the_owner_link(): void
    {
        $this->start(lead: ['nome' => 'Cantina Teste', 'estrategia' => 'pedir_indicacao']);
        $this->replies = [['mensagem' => 'Claro, é sobre os pedidos pelo WhatsApp.', 'etapa' => 'abertura']];

        $sent = $this->say('manda o texto q eu encaminho pra ele');

        $code = $this->inside(fn () => Lead::firstOrFail()->ponte_codigo);
        $this->assertNotNull($code);
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('https://wa.me/', $sent[0]);
        $this->assertStringContainsString($code, $sent[0]);
    }

    public function test_a_follow_up_never_proposes_an_hour(): void
    {
        $playbook = $this->playbook();

        foreach (['Faz sentido mostrar isso por aqui às 18h?', 'Se quiser, pode me chamar por aqui, de preferência entre 18h e 23h.', 'Posso te ligar às 15:30?'] as $message) {
            $this->assertContains('horario', $playbook->followUpViolations($message, 'valor'), $message);
        }
        foreach (['No pico das 19h o pedido costuma se perder?', 'O pedido que chega às 20h aparece no painel.'] as $message) {
            $this->assertNotContains('horario', $playbook->followUpViolations($message, 'valor'), $message);
        }
    }

    // Conversation quality

    public function test_the_front_desk_never_reads_our_sending_rules(): void
    {
        $this->start(lead: ['nome' => 'Cantina Teste', 'estrategia' => 'pedir_indicacao']);
        $this->replies = [['mensagem' => 'Valeu pela ajuda. Como só falamos com quem nos procura, pode pedir pro Carlos tocar no link?', 'etapa' => 'abertura']];

        $this->assertSame(['Valeu pela ajuda. Pode pedir pro Carlos tocar no link?'], $this->say('fala com o carlos ele que é o dono'));
    }

    public function test_the_owner_arriving_by_the_link_is_greeted_and_told_who_writes(): void
    {
        [$empresa, $channel, $lead] = $this->real();
        $this->replies = [['mensagem' => 'Como vocês conferem o comprovante do PIX?', 'etapa' => 'diagnostico']];
        $code = app(\App\Services\Prospecting\OwnerBridge::class)->codeFor($lead);

        $conversation = app(InboundMessageService::class)->store($channel, '+5547966665555',
            "Olá! Sou responsável pela Cantina e quero saber mais. Código {$code}", 'ponte-1', 'Carlos')->conversation;

        $this->assertStringStartsWith('Oi! Aqui é a Ana da Veddi. Como vocês conferem',
            (string) $conversation->messages()->where('sender', '!=', 'lead')->value('message'));
        $this->assertStringContainsString('PRIMEIRA RESPOSTA A QUEM DECIDE', implode("\n", $this->systems));
    }

    public function test_wanting_to_sign_up_is_e_mailed_to_the_owner_once(): void
    {
        Notification::fake();
        [$empresa, $channel, $lead] = $this->real();

        $this->inbound($channel, $lead, 'Quero contratar agora.', reply: false);
        $this->inbound($channel, $lead, 'como faço pra assinar?', reply: false);

        Notification::assertSentToTimes($empresa->user, ProspectNeedsYou::class, 1);
        Notification::assertSentTo($empresa->user, ProspectNeedsYou::class,
            fn (ProspectNeedsYou $n) => $n->motivo === ProspectNeedsYou::PURCHASE
                && str_contains($n->toMail($empresa->user)->subject, 'quer contratar'));
    }

    #[DataProvider('purchaseTalk')]
    public function test_what_counts_as_wanting_to_sign_up(string $text, bool $expected): void
    {
        $this->assertSame($expected, ConversationActions::wantsToBuy($text), $text);
    }

    public static function purchaseTalk(): array
    {
        return [
            ['Quero contratar agora.', true], ['vamos fechar o plano', true], ['como faço pra assinar?', true],
            ['me manda o link pra assinatura', true], ['gostaria de contratar', true],
            ['não quero contratar', false], ['antes de assinar quero ver', false], ['vamos fechar a cozinha às 23h', false],
            ['quero comprar uma pizza', false], ['quanto custa?', false],
        ];
    }

    // Take-ups

    public function test_silence_runs_d0_d2_d5_d10_and_day_30_is_only_internal(): void
    {
        $this->start();
        $steps = [
            1 => 'Os pedidos chegam mais pelo WhatsApp ou pelo balcão?',
            2 => 'No painel, o pedido online avisa a equipe até alguém aceitar. Faz sentido por aí?',
            3 => 'Vou encerrar por aqui. Se precisar, é só chamar. Um abraço!',
        ];
        foreach ($steps as $etapa => $text) {
            $this->followUp = $text;
            $this->travel(3)->days();
            $this->assertTrue($this->sim()->advanceFollowUp($this->empresaId), "D etapa {$etapa}");
            $draft = $this->sim()->snapshot($this->empresaId)['drafts'][0];
            $this->assertSame([$etapa, 'draft', $text], [$draft['etapa'], $draft['status'], $draft['texto']]);
            $this->sim()->approve($this->empresaId, $draft['id'], $draft['texto'], null);
        }

        $snapshot = $this->sim()->snapshot($this->empresaId);
        $this->assertSame([self::OPENING, ...array_values($steps)], array_column($snapshot['conversations'][0]['messages'], 'texto'));
        $this->assertSame('completed', $snapshot['cadence']['status']);
        $this->assertFalse($this->sim()->advanceFollowUp($this->empresaId));

        $this->travel(30)->days();
        $task = $this->inside(function () {
            app(OpportunityFollowUp::class)->reconcile(Empresa::sole());

            return OpportunityTask::where('status', 'open')->sole()->only('kind', 'dono');
        });
        $this->assertSame(['kind' => 'd30_review', 'dono' => OpportunityTask::DONO_HUMANO], $task);
        $this->assertCount(4, $this->sim()->snapshot($this->empresaId)['conversations'][0]['messages']);
        $this->assertSame([], $this->sim()->snapshot($this->empresaId)['drafts']);
    }

    public function test_a_reply_before_the_approval_of_a_follow_up_cancels_it(): void
    {
        $this->start();
        $this->travel(3)->days();
        $this->sim()->advanceFollowUp($this->empresaId);
        $draft = $this->sim()->snapshot($this->empresaId)['drafts'][0];

        $this->say('Oi, pode falar');
        try {
            $this->sim()->approve($this->empresaId, $draft['id'], $draft['texto'], null);
        } catch (OutreachException) {
        }

        $texts = array_column($this->sim()->snapshot($this->empresaId)['conversations'][0]['messages'], 'texto');
        $this->assertNotContains($draft['texto'], $texts);
        $this->assertSame([], $this->sim()->snapshot($this->empresaId)['drafts']);
    }

    // Destination, reprocessing and isolation (the real database: the sandbox's WhatsApp never fails)

    public function test_a_destination_without_a_phone_keeps_the_case_open_and_alerts(): void
    {
        [, $channel, $lead] = $this->real(['suporte_telefone' => '']);

        $this->inbound($channel, $lead, 'Já sou cliente e meu caixa travou');

        $case = HandoffCase::sole();
        $this->assertContains($case->status, HandoffCase::OPEN);
        $this->assertSame('sem_destino', $case->detalhes['falha']);
        $this->assertDatabaseHas('automation_incidents', ['key' => "handoff_destino:{$case->id}"]);
        $this->assertSame(
            __('conversation.handoff_support_no_contact', ['protocolo' => $case->protocolo], 'pt_BR'),
            Message::where('sender', 'user')->latest('id')->value('message'),
        );
    }

    public function test_a_failing_send_to_the_destination_keeps_the_case_open_and_alerts(): void
    {
        $this->fakeWuzapi(['wuzapi.test/chat/send/text' => fn ($request) => str_contains($request['Phone'], '44991886565')
            ? Http::response(['code' => 500, 'success' => false], 500)
            : Http::response(['code' => 200, 'success' => true, 'data' => ['Id' => $request['Id'] ?? 'x']])]);
        [, $channel, $lead] = $this->real();

        $this->inbound($channel, $lead, 'Quero falar com o vendedor');

        $case = HandoffCase::sole();
        $this->assertContains($case->status, HandoffCase::OPEN);
        $this->assertSame('envio', $case->detalhes['falha']);
        $this->assertArrayNotHasKey('notificado_destino', $case->detalhes);
        $this->assertDatabaseHas('automation_incidents', ['key' => "handoff_destino:{$case->id}"]);
    }

    public function test_an_unavailable_channel_sends_nothing_and_keeps_the_task(): void
    {
        [$empresa, $channel, $lead] = $this->real();
        $conversation = $this->inbound($channel, $lead, 'oi', reply: false);
        $channel->update(['status' => 'disconnected']);
        $message = $conversation->messages()->where('sender', 'lead')->sole();
        $message->update(['message' => 'Quero falar com o vendedor']);
        Http::swap(new \Illuminate\Http\Client\Factory($this->app['events']));
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['code' => 500, 'success' => false], 500)]);

        AutoRespondJob::dispatchSync($conversation, $message->message, $message->id);

        $case = HandoffCase::where('empresa_id', $empresa->id)->sole();
        $this->assertContains($case->status, HandoffCase::OPEN);
        $this->assertSame('envio', $case->detalhes['falha']);
        $this->assertDatabaseHas('automation_incidents', ['key' => "handoff_destino:{$case->id}"]);
    }

    public function test_reprocessing_neither_answers_nor_hands_over_twice(): void
    {
        [, $channel, $lead] = $this->real();
        $conversation = $this->inbound($channel, $lead, 'Quero falar com o vendedor', 'evt-1');
        $message = $conversation->messages()->where('sender', 'lead')->sole();
        $before = [Message::count(), Http::recorded()->count()];

        app(InboundMessageService::class)->store($channel, $lead->telefone_e164, 'Quero falar com o vendedor', 'evt-1', null);
        AutoRespondJob::dispatchSync($conversation->fresh(), $message->message, $message->id);
        AutoRespondJob::dispatchSync($conversation->fresh(), $message->message, $message->id);

        $this->assertSame($before, [Message::count(), Http::recorded()->count()]);
        $this->assertSame(1, HandoffCase::count());
        $this->assertSame(1, Http::recorded(fn ($r) => str_contains((string) ($r['Phone'] ?? ''), '44991886565'))->count());
    }

    public function test_the_single_task_carries_who_what_and_where(): void
    {
        [, $channel, $lead] = $this->real();
        $this->replies = [['mensagem' => 'Entendi. Quer ver um exemplo por aqui?', 'etapa' => 'convite', 'dor_confirmada' => true,
            'dificuldade' => 'pedido passa batido no pico', 'modulo' => 'pedido online', 'objecao' => 'equipe pequena']];
        $this->inbound($channel, $lead, 'No pico às vezes passa um pedido');
        $this->inbound($channel, $lead, 'Quero falar com o vendedor');

        $case = HandoffCase::sole();
        $this->assertSame('vendas', $case->destino);
        foreach (['responsavel' => self::SALES, 'contato' => $lead->telefone_e164, 'nome' => $lead->nome,
            'dificuldade' => 'pedido passa batido no pico', 'modulo' => 'pedido online', 'objecao' => 'equipe pequena'] as $key => $value) {
            $this->assertSame($value, $case->detalhes[$key], $key);
        }
        $this->assertSame('vendas', $case->detalhes['notificado_destino']);
        $team = Http::recorded(fn ($r) => str_contains((string) ($r['Phone'] ?? ''), '44991886565'))->first()[0]['Body'];
        foreach ([$case->protocolo, 'pedido passa batido', $lead->telefone_e164, 'Quero falar com o vendedor'] as $piece) {
            $this->assertStringContainsString($piece, $team);
        }
    }

    public function test_stop_on_one_number_blocks_the_others(): void
    {
        [$empresa, $channel, $lead] = $this->real();
        $other = $this->channel($empresa);
        $other->update(['numero' => '+5547999990001', 'is_default' => false]);
        $this->inbound($channel, $lead, 'oi');
        $this->intent = 'opt_out';

        $this->inbound($channel, $lead, 'pare de mandar');
        $ours = fn () => Message::where('sender', '!=', 'lead')->count();
        $before = $ours();
        $second = $this->inbound($other, $lead, 'ola');

        $this->assertTrue($lead->fresh()->isOptedOut());
        $this->assertSame('blocked', $second->status);
        $this->assertSame($before, $ours());
    }

    public function test_an_empresa_without_the_playbook_behaves_as_before(): void
    {
        [, $veddiChannel, $veddiLead] = $this->real();
        $other = $this->empresa(['nome' => 'Outra', 'bot_ativo' => true]);
        $channel = $this->channel($other);
        $lead = $this->lead($other);
        $this->approached($lead);
        $this->replies = [['mensagem' => 'Claro! Como vocês marcam hoje?']];

        $this->inbound($channel, $lead, 'Quero falar com o vendedor');

        $this->assertSame('Claro! Como vocês marcam hoje?', Message::where('sender', 'user')->latest('id')->value('message'));
        $this->assertSame(0, HandoffCase::where('empresa_id', $other->id)->count());
        $this->assertStringNotContainsString('REGRAS DA VEDDI', implode("\n", $this->systems));

        $this->inbound($veddiChannel, $veddiLead, 'Quero falar com o vendedor');
        $this->assertSame([$veddiLead->empresa_id], HandoffCase::pluck('empresa_id')->all());
    }

    // The invitation A/B

    public function test_the_invitation_is_split_only_after_a_confirmed_difficulty_and_reported(): void
    {
        [$empresa, $channel, $first] = $this->real();
        $leads = [$first, $this->approachedLead($empresa), $this->approachedLead($empresa), $this->approachedLead($empresa)];
        $invite = ['mensagem' => 'Entendi. Posso te mostrar?', 'etapa' => 'convite', 'dor_confirmada' => true];

        $this->replies = [$invite];
        $a = $this->inbound($channel, $leads[0], 'No pico passa pedido');
        $this->replies = [$invite];
        $b = $this->inbound($channel, $leads[1], 'A gente se perde no pico');
        // No difficulty said: not exposed.
        $this->replies = [['dor_confirmada' => false] + $invite];
        $c = $this->inbound($channel, $leads[2], 'oi');
        // Asked on their own: never exposed.
        $d = $this->inbound($channel, $leads[3], 'Quero uma demonstração quinta à tarde');

        $variants = [$a->fresh()->qualificacao['convite']['variante'], $b->fresh()->qualificacao['convite']['variante']];
        sort($variants);
        $this->assertSame(['demonstracao', 'exemplo'], $variants);
        foreach ([$a, $b] as $conversation) {
            $text = $conversation->messages()->where('sender', 'user')->latest('id')->value('message');
            $this->assertSame('Entendi. ' . InviteExperiment::VARIANTS[$conversation->fresh()->qualificacao['convite']['variante']], $text);
        }
        $this->assertArrayNotHasKey('convite', $c->fresh()->qualificacao ?? []);
        $this->assertArrayNotHasKey('convite', $d->fresh()->qualificacao ?? []);

        // Accepting the demo invitation is a demo request; the example one is not.
        $this->travel(1)->minutes();
        $asked = $a->fresh()->qualificacao['convite']['variante'] === 'demonstracao' ? [$a, $leads[0]] : [$b, $leads[1]];
        $this->inbound($channel, $asked[1], 'sim, quero');
        $this->assertSame(PlaybookConversation::DEMO_ASKED, $asked[0]->fresh()->qualificacao['demo']);
        $this->inbound($channel, $asked[1], 'quinta à tarde');
        $case = HandoffCase::where('conversation_id', $asked[0]->id)->sole();

        $this->artisan("prospeccao:playbook {$empresa->id} --realizada={$case->protocolo}")->assertSuccessful();
        $report = app(InviteExperiment::class)->report($empresa->fresh());
        $this->assertSame([1, 1, 1], [$report['demonstracao']['expostos'], $report['demonstracao']['demonstracoes'], $report['demonstracao']['reunioes_realizadas']]);
        $this->assertSame([1, 0, 0], [$report['exemplo']['expostos'], $report['exemplo']['demonstracoes'], $report['exemplo']['reunioes_realizadas']]);
        $this->assertSame(0, Artisan::call('prospeccao:playbook', ['empresa' => $empresa->id, '--relatorio' => true]));
        $output = Artisan::output();
        foreach ([...array_values(InviteExperiment::VARIANTS), 'Reuniões realizadas', 'Sem conclusão automática'] as $piece) {
            $this->assertStringContainsString($piece, $output);
        }
    }

    #[DataProvider('notAnAcceptance')]
    public function test_a_question_after_the_demo_invitation_is_not_an_acceptance(string $text): void
    {
        [, $channel, $lead] = $this->real();
        $conversation = $this->inbound($channel, $lead, 'oi', reply: false);
        $conversation->messages()->create(['sender' => 'user', 'message' => InviteExperiment::VARIANTS['demonstracao'], 'type' => 'text', 'status' => 'sent']);

        $this->assertNull(app(PlaybookConversation::class)->rules($conversation->fresh(), $text));
    }

    public static function notAnAcceptance(): array
    {
        return [['Ok, mas quanto custa?'], ['Quero saber o preço antes'], ['pode ser depois, te falo'], ['ok, vou ver depois'],
            ['Claro que não'], ['Por favor, não insista'], ['ok, obrigado'], ['sim?'], ['Depois a gente marca']];
    }

    #[DataProvider('acceptances')]
    public function test_a_short_yes_to_the_demo_invitation_is_an_acceptance(string $text): void
    {
        [, $channel, $lead] = $this->real();
        $conversation = $this->inbound($channel, $lead, 'oi', reply: false);
        $conversation->messages()->create(['sender' => 'user', 'message' => InviteExperiment::VARIANTS['demonstracao'], 'type' => 'text', 'status' => 'sent']);

        $this->assertSame('demonstracao', app(PlaybookConversation::class)->rules($conversation->fresh(), $text)['motivo'] ?? null);
    }

    public static function acceptances(): array
    {
        return [['sim'], ['pode ser'], ['quero sim, obrigado'], ['bora, quinta à tarde'], ['ok, depois das 15h']];
    }

    // One task through several reasons

    public function test_a_later_reason_ends_the_wait_and_keeps_the_demo_on_record(): void
    {
        [$empresa, $channel, $lead] = $this->real();
        $conversation = $this->inbound($channel, $lead, 'Quero uma demonstração');
        $invite = ['variante' => 'exemplo', 'em' => now()->subMinute()->toDateTimeString()];
        $conversation->forceFill(['qualificacao' => $conversation->qualificacao + ['convite' => $invite]])->save();

        $this->inbound($channel, $lead, 'Quero falar com o vendedor');

        $state = $conversation->fresh()->qualificacao;
        $this->assertArrayNotHasKey('demo', $state);
        $this->assertTrue($state['pediu_demo']);
        $case = HandoffCase::sole();
        $this->assertSame('pedido_humano', $case->motivo);
        $this->assertNotEmpty($case->detalhes['demo_pedida']);
        $this->assertSame(['demonstracao'], $case->detalhes['motivos_anteriores']);
        $this->assertSame(1, app(InviteExperiment::class)->report($empresa->fresh())['exemplo']['demonstracoes']);
        $this->artisan("prospeccao:playbook {$empresa->id} --realizada={$case->protocolo}")->assertSuccessful();
        $this->assertNotEmpty($case->fresh()->detalhes['reuniao_realizada_em']);
    }

    public function test_a_second_demo_request_without_a_day_does_not_claim_a_preference(): void
    {
        $this->start();
        $this->say('Quero uma demonstração');

        $sent = $this->say('quero a demonstração');

        $this->assertHandedOver('demonstracao', 'vendas', $sent);
        $this->assertStringNotContainsString('preferência', $sent[0]);
    }

    public function test_the_seller_is_told_at_the_ask_and_again_with_the_preference(): void
    {
        [, $channel, $lead] = $this->real();

        $this->inbound($channel, $lead, 'Quero uma demonstração');
        $this->assertCount(1, $this->toSeller());
        $this->inbound($channel, $lead, 'quinta à tarde');

        $this->assertCount(2, $this->toSeller());
        $this->assertStringContainsString('quinta à tarde', $this->toSeller()->last()[0]['Body']);
        $this->assertSame(1, HandoffCase::count());
    }

    // The handover message always reaches the contact

    public function test_a_message_arriving_while_the_seller_is_told_does_not_drop_the_answer(): void
    {
        $this->fakeWuzapi(['wuzapi.test/chat/send/text' => function ($request) {
            if (str_contains($request['Phone'], '44991886565')) {
                Conversation::sole()->messages()->create(['sender' => 'lead', 'message' => 'alô?', 'type' => 'text', 'status' => 'delivered']);
            }

            return Http::response(['code' => 200, 'success' => true, 'data' => ['Id' => $request['Id'] ?? 'x']]);
        }]);
        [, $channel, $lead] = $this->real();

        $this->inbound($channel, $lead, 'Quero falar com o vendedor');

        $this->assertProtocolSent();
    }

    public function test_the_daily_limit_still_tells_the_contact_where_to_go(): void
    {
        [, $channel, $lead] = $this->real();
        $conversation = $this->inbound($channel, $lead, 'oi', reply: false);
        foreach (range(1, AutoRespondJob::DAILY_LIMIT) as $i) {
            $conversation->messages()->create(['sender' => 'user', 'message' => "r{$i}", 'type' => 'text', 'status' => 'sent', 'ai_generated' => true]);
        }

        $this->inbound($channel, $lead, 'e aí?');

        $this->assertSame('erro_repetido', HandoffCase::sole()->motivo);
        $this->assertProtocolSent();
    }

    public function test_a_second_unheard_voice_note_still_tells_the_contact_where_to_go(): void
    {
        [, $channel, $lead] = $this->real();
        $conversation = $this->inbound($channel, $lead, 'oi', reply: false);
        $note = fn () => $conversation->messages()->create(['sender' => 'lead', 'message' => '[áudio]', 'type' => 'audio', 'status' => 'delivered']);

        $first = $note();
        AutoRespondJob::dispatchSync($conversation->fresh(), $first->message, $first->id);
        $this->assertSame(0, HandoffCase::count());
        $second = $note();
        AutoRespondJob::dispatchSync($conversation->fresh(), $second->message, $second->id);

        $this->assertSame('erro_repetido', HandoffCase::sole()->motivo);
        $this->assertProtocolSent();
    }

    public function test_an_ai_failure_still_tells_the_contact_where_to_go(): void
    {
        [, $channel, $lead] = $this->real();
        $this->replies = [['etapa' => 'inexistente'], ['etapa' => 'inexistente']];

        $this->inbound($channel, $lead, 'Como funciona o pedido online?');

        $this->assertSame('erro_repetido', HandoffCase::sole()->motivo);
        $this->assertProtocolSent();
    }

    // What the AI may not write

    #[DataProvider('times')]
    public function test_only_offering_or_confirming_a_time_is_refused(string $message, bool $refused): void
    {
        $violations = $this->playbook()->replyViolations($message, 'oi');

        $this->assertSame($refused, in_array('horario', $violations, true), $message);
    }

    public static function times(): array
    {
        return [
            ['Amanhã às 10h funciona pra você?', true],
            ['Combinado, sexta às 15h o vendedor te chama.', true],
            ['Fechado, quinta de manhã está marcado.', true],
            ['Posso te mostrar na quinta às 14h?', true],
            ['Pode ser às 15h?', true],
            ['O cliente escolhe o horário e o pedido fica agendado.', false],
            ['No horário de pico, sexta à noite, o painel avisa a equipe.', false],
            ['O pedido agendado para amanhã às 10h aparece no painel.', false],
            ['O vendedor confirma o horário com você.', false],
        ];
    }

    public function test_a_written_phone_number_is_refused_but_a_link_is_not(): void
    {
        $playbook = $this->playbook();

        foreach (['Fale com o suporte no 99188-6565.', 'Liga no (44) 9 9188 6565', 'É o +55 44 92007-3195'] as $message) {
            $this->assertContains('telefone', $playbook->replyViolations($message, 'oi'), $message);
            $this->assertContains('telefone', $playbook->followUpViolations($message, 'valor'), $message);
            $this->assertContains('telefone', $playbook->openingViolations('Ana da Veddi. ' . $message), $message);
        }
        $this->assertSame([], $playbook->replyViolations('Pode encaminhar: https://wa.me/5544991886565?text=ABC123456789', 'oi'));
        $this->assertSame([], $playbook->replyViolations('O plano é R$1.299,00 ao ano.', 'oi'));
    }

    public function test_a_phone_number_the_ai_writes_never_reaches_the_contact(): void
    {
        $this->start(empresa: ['contexto_comercial' => ['perguntas_frequentes' => 'Suporte: 99188-6565']]);
        $reply = ['mensagem' => 'O suporte atende no 99188-6565.'];
        $this->replies = [$reply, $reply];

        $sent = $this->say('Como é o suporte?');

        $this->assertStringNotContainsString('99188-6565', implode(' ', $sent));
    }

    public function test_follow_ups_ask_one_thing_at_most_and_the_goodbye_nothing(): void
    {
        $playbook = $this->playbook();

        $this->assertSame(['multiple_questions'], $playbook->followUpViolations('É no balcão? Ou no WhatsApp?', 'valor'));
        $this->assertSame(['pergunta_no_encerramento'], $playbook->followUpViolations('Encerro por aqui, tudo bem?', 'encerramento'));
        $this->assertSame([], $playbook->followUpViolations('Vou encerrar por aqui. Um abraço!', 'encerramento'));
        $this->assertSame([], $playbook->followUpViolations('É mais no balcão?', 'valor'));
    }

    public function test_she_may_present_herself_again_when_asked_who_is_writing(): void
    {
        $playbook = $this->playbook();
        $again = 'Sou a Ana, assistente virtual da Veddi.';

        foreach (['Quem é?', 'É uma pessoa?', 'É um humano?', 'Estou falando com o quê?', 'é robô?'] as $asked) {
            $this->assertSame([], $playbook->replyViolations($again, $asked), $asked);
        }
        $this->assertSame(['apresentacao_repetida'], $playbook->replyViolations($again, 'Como funciona?'));
    }

    public function test_without_a_price_table_the_playbook_quotes_only_the_commercial_context(): void
    {
        $this->start();
        $this->say('Quanto custa?');

        $this->assertStringContainsString('Cite só valores que estão em contexto_comercial', implode("\n", $this->systems));
    }

    // Configuration

    public function test_the_command_needs_a_channel_and_the_brand_defaults_to_veddi(): void
    {
        $empresa = $this->empresa(['nome' => 'Restaurantes SC Ltda']);
        $channel = $this->channel($empresa);
        $options = "--ativar --vendas=44991886565 --suporte=44920073195";

        $this->artisan("prospeccao:playbook {$empresa->id} {$options}")->assertFailed();
        $this->assertNull($empresa->fresh()->playbook_prospeccao);

        $this->artisan("prospeccao:playbook {$empresa->id} {$options} --canal={$channel->id}")->assertSuccessful();
        $this->assertSame('Ana da Veddi', ProspectingPlaybook::for($empresa->fresh(), $channel)->introduction());
    }

    // Plausible restaurant talk must not become a handover

    #[DataProvider('discoveryPhrases')]
    public function test_discovery_talk_is_left_to_the_ai(string $text): void
    {
        $this->assertNull(app(PlaybookConversation::class)->rules(new Conversation, $text));
    }

    public static function discoveryPhrases(): array
    {
        return [
            ['A gente tem desconto na primeira compra pelo app'],
            ['Aqui a gente faz desconto no balcão'],
            ['Hoje tem desconto na pizza'],
            ['O sistema de vocês tem desconto por item?'],
            ['Queria dar desconto no balcão e o sistema atual não deixa'],
            ['Quero fazer desconto na comanda sem chamar o gerente'],
            ['O cliente chama o atendente e faz o pedido'],
            ['No salão o cliente chama o atendente pelo botão'],
            ['Preciso falar com a pessoa que cuida disso'],
            ['Preciso falar com alguém do financeiro antes'],
            ['Somos clientes do iFood e lá sempre dá erro'],
            ['Já sou cliente de outro sistema e ele trava muito'],
            ['O sistema que a gente usa trava no pico'],
            ['Agora não dá pra ver demonstração'],
            ['Não pode fazer demo agora'],
            ['A gente faz demonstração de pratos na vitrine'],
            ['Somos clientes do iFood e o erro é sempre deles'],
            ['Sou assinante do iFood e deu erro'],
            ['Já sou cliente, tenho uma dúvida'],
            ['Não sou cliente da Veddi, o problema é outro'],
            ['Tem desconto progressivo no cardápio?'],
            ['Como faço para dar desconto pro freguês?'],
            ['Bem-vindo à Pizzaria Bella! Hoje tem desconto'],
            ['Não vou fazer demonstração'],
            ['Depois a gente marca'],
            ['Depois a gente marca a demonstração'],
            ['Manda a demonstração por aqui?'],
            ['Preciso falar com alguém antes de decidir'],
            ['Preciso falar com a pessoa responsável aqui primeiro'],
        ];
    }

    #[DataProvider('clearRequests')]
    public function test_clear_requests_are_still_decided_by_the_rules(string $text, string $motivo): void
    {
        $this->assertSame($motivo, app(PlaybookConversation::class)->rules(new Conversation, $text)['motivo'] ?? null);
    }

    public static function clearRequests(): array
    {
        return [
            ['Se der desconto, fecho', 'negociacao'],
            ['Tem desconto?', 'negociacao'],
            ['E faz algum desconto?', 'negociacao'],
            ['Com desconto eu assino', 'negociacao'],
            ['Me dá um desconto', 'negociacao'],
            ['Quero um desconto', 'negociacao'],
            ['Consegue fazer por menos, faz por menos', 'negociacao'],
            ['Quero ver uma demonstração', 'demonstracao'],
            ['Podemos marcar uma demo?', 'demonstracao'],
            ['Quero falar com o vendedor', 'vendedor'],
            ['Posso falar com uma pessoa?', 'vendedor'],
            ['Me chama um atendente', 'vendedor'],
            ['Chama o vendedor', 'vendedor'],
            ['Quero falar com alguém', 'vendedor'],
            ['Já sou cliente e meu caixa travou', 'suporte'],
            ['Somos clientes da Veddi e a impressora parou', 'suporte'],
            ['Já sou cliente de vocês, preciso de ajuda', 'suporte'],
            ['Uso a Veddi e o caixa travou', 'suporte'],
            ['Uso a Veddi no caixa e travou', 'suporte'],
            ['Consegue um desconto?', 'negociacao'],
            ['Se der desconto eu fecho', 'negociacao'],
            ['Faz por menos?', 'negociacao'],
            ['Tem alguma condição especial?', 'negociacao'],
            ['Me faz um desconto na mensalidade', 'negociacao'],
            ['Pode me passar pro vendedor', 'vendedor'],
        ];
    }

    // Helpers

    private function start(bool $approve = true, array $empresa = [], array $lead = ['nome' => 'Cantina Teste', 'estrategia' => 'direto']): void
    {
        $company = $this->empresa($empresa + [
            'nome' => 'Veddi', 'bot_ativo' => true, 'playbook_prospeccao' => self::PLAYBOOK,
            'descricao_empresa' => 'Sistema de pedidos para restaurantes', 'tipo_cliente_alvo' => 'restaurantes',
        ]);
        $this->channel($company);
        $this->empresaId = $company->id;
        // Agenda on: even so, Ana books nothing.
        $this->sim()->start($company, [], $lead, true);
        if ($approve) {
            $draft = $this->sim()->snapshot($company->id)['drafts'][0];
            $this->assertSame('draft', $draft['status'], (string) $draft['erro']);
            $this->sim()->approve($company->id, $draft['id'], self::OPENING, null);
        }
    }

    private function sim(): ProspectingSimulator
    {
        return app(ProspectingSimulator::class);
    }

    private function inside(\Closure $callback): mixed
    {
        return app(SimulatorSandbox::class)->run($this->empresaId, $callback);
    }

    /** The prospect writes; returns what Ana sent because of it. */
    private function say(string $text, array $reply = []): array
    {
        if ($reply !== []) {
            array_unshift($this->replies, $reply);
        }
        $before = count($this->outbound());
        $this->sim()->reply($this->empresaId, self::LEAD, $text, null);

        return array_slice($this->outbound(), $before);
    }

    private function outbound(): array
    {
        $messages = $this->sim()->snapshot($this->empresaId)['conversations'][0]['messages'] ?? [];

        return array_values(array_column(array_filter($messages, fn (array $m) => !$m['lead']), 'texto'));
    }

    private function cases(): array
    {
        return $this->inside(fn () => HandoffCase::all()->map(fn (HandoffCase $c) => $c->only('motivo', 'destino', 'detalhes', 'resumo', 'status', 'protocolo'))->all());
    }

    private function assertHandedOver(string $motivo, string $destino, array $sent): array
    {
        $cases = $this->cases();
        $this->assertCount(1, $cases);
        $case = $cases[0];
        $phone = $destino === 'suporte' ? self::SUPPORT : self::SALES;
        $this->assertSame([$motivo, $destino], [$case['motivo'], $case['destino']]);
        $this->assertSame($phone, $case['detalhes']['responsavel']);
        $this->assertSame(self::LEAD, $case['detalhes']['contato']);
        $this->assertSame($destino, $case['detalhes']['notificado_destino']);
        $this->assertContains($case['status'], HandoffCase::OPEN);
        $this->assertCount(1, $sent);
        $this->assertStringContainsString($case['protocolo'], $sent[0]);
        $this->assertStringContainsString('wa.me/' . ltrim($phone, '+'), $sent[0]);
        $this->assertStringNotContainsStringIgnoringCase('histórico', $sent[0]);
        $this->assertTrue($this->sim()->snapshot($this->empresaId)['conversations'][0]['awaiting_human']);
        // Ana is paused: the next message gets no answer and no second task.
        $this->assertSame([], $this->say('ok'));
        $this->assertCount(1, $this->cases());

        return $case;
    }

    private function assertCadenceStopped(): void
    {
        $this->assertSame(0, $this->inside(fn () => SequenceEnrollment::where('status', 'active')->count()));
        $this->assertSame(0, $this->inside(fn () => OutreachDraft::whereIn('status', OutreachDraft::PENDING)->count()));
    }

    /** @return array{0: Empresa, 1: WhatsAppChannel, 2: Lead} */
    private function real(array $playbook = []): array
    {
        $empresa = $this->empresa(['nome' => 'Veddi', 'bot_ativo' => true, 'playbook_prospeccao' => $playbook + self::PLAYBOOK]);
        $channel = $this->channel($empresa);

        return [$empresa, $channel, $this->approachedLead($empresa)];
    }

    private function approachedLead(Empresa $empresa): Lead
    {
        $lead = $this->lead($empresa);
        $this->approached($lead);

        return $lead;
    }

    private function inbound(WhatsAppChannel $channel, Lead $lead, string $text, ?string $id = null, bool $reply = true): Conversation
    {
        return app(InboundMessageService::class)
            ->store($channel, $lead->telefone_e164, $text, $id ?? uniqid('in-', true), null, dispatchAutoReply: $reply)
            ->conversation->fresh();
    }

    private function playbook(): ProspectingPlaybook
    {
        return ProspectingPlaybook::for((new Empresa)->forceFill(['playbook_prospeccao' => self::PLAYBOOK]));
    }

    private function toSeller(): \Illuminate\Support\Collection
    {
        return Http::recorded(fn ($r) => str_contains((string) ($r['Phone'] ?? ''), '44991886565'))->values();
    }

    private function assertProtocolSent(): void
    {
        $protocol = HandoffCase::sole()->protocolo;
        $message = Message::where('sender', 'user')->latest('id')->first();
        $this->assertStringContainsString($protocol, $message->message);
        $this->assertNotSame('failed', $message->status, (string) $message->error_code);
        $this->assertNotEmpty(Http::recorded(fn ($r) => str_contains((string) ($r['Body'] ?? ''), $protocol)
            && !str_contains((string) ($r['Phone'] ?? ''), '44991886565'))->all());
    }

    private function fakeClaude(): void
    {
        $handler = function (RequestInterface $request) {
            $body = json_decode((string) $request->getBody(), true);
            $system = $body['system'] ?? '';
            $this->systems[] = is_string($system) ? $system : implode("\n", array_column($system, 'text'));
            $schema = array_keys($body['output_config']['format']['schema']['properties'] ?? []);

            $data = match (true) {
                in_array('variantes', $schema, true) => [
                    'dor_hipotese' => 'perde pedido no pico',
                    'variantes'    => array_map(fn (string $angulo, int $i) => [
                        'angulo' => $angulo, 'mensagem' => $i === 0 && $this->extraVariant ? $this->extraVariant : $this->opening, 'gancho_usado' => null,
                    ], AIService::ANGULOS, array_keys(AIService::ANGULOS)),
                ],
                in_array('etapa', $schema, true) => (array_shift($this->replies) ?? []) + [
                    'mensagem' => self::NEUTRAL, 'etapa' => 'diagnostico',
                    'reuniao_quando' => null, 'reuniao_inicio' => null, 'reuniao_cancelada' => false,
                    'dor_confirmada' => false, 'dificuldade' => '', 'modulo' => '', 'objecao' => '', 'preferencia' => '',
                    'proximo_passo' => '', 'destino' => 'nenhum', 'motivo_repasse' => 'nenhum', 'intencao_incerta' => false,
                ],
                $schema === ['mensagem'] => ['mensagem' => $this->followUp],
                default => ['intencao' => $this->intent],
            };

            return new FulfilledPromise(new Response(200, ['content-type' => 'application/json'], json_encode([
                'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => $body['model'],
                'content' => [['type' => 'text', 'text' => json_encode($data)]],
                'stop_reason' => 'end_turn', 'stop_sequence' => null,
                'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
            ])));
        };

        $this->app->instance(AnthropicClient::class, new AnthropicClient(
            apiKey: 'test-key',
            requestOptions: ['transporter' => new GuzzleClient(['handler' => HandlerStack::create($handler)]), 'maxRetries' => 0],
        ));
    }
}
