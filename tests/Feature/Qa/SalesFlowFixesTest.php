<?php

namespace Tests\Feature\Qa;

use Anthropic\Client as AnthropicClient;
use App\Jobs\AutoRespondJob;
use App\Models\Conversation;
use App\Models\HandoffCase;
use App\Models\Lead;
use App\Models\Message;
use App\Models\OutreachDraft;
use App\Models\OutreachAttempt;
use App\Models\WhatsAppChannel;
use App\Services\Handoff\HandoffService;
use App\Services\InboundMessageService;
use App\Services\Prospecting\ReferralService;
use App\Services\Prospecting\ReplyCleanup;
use App\Services\Prospecting\ReplyPlaybook;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Psr\Http\Message\RequestInterface;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/** Failures found running the sales flow with the real model: handover, referrals and e-mail. */
class SalesFlowFixesTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private const PLAYBOOK = [
        'chave' => 'veddi', 'assistente' => 'Ana', 'marca' => 'Veddi',
        'vendas_telefone' => '+5544991886565', 'suporte_telefone' => '+5544920073195',
    ];

    private const OWNER = '+5547996918841';

    /** @var array<string, mixed> */
    private array $reply = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.key' => 'test', 'services.bot.typing_max_seconds' => 0]);
        $this->fakeWuzapi();
        $this->fakeClaude();
        $this->app->setLocale('pt_BR');
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 12, 30)->setTime(10, 0)->utc());
    }

    public function test_a_question_asked_while_waiting_is_answered_without_a_second_handover(): void
    {
        [$channel, $lead] = $this->handedOver();
        $this->reply = ['mensagem' => 'Não precisa de cartão para testar.'];

        $this->inbound($channel, $lead, 'Precisa de cartão?');

        $this->assertSame('Não precisa de cartão para testar.', $this->lastAnswer());
        $this->assertSame(1, HandoffCase::count());
        $this->assertSame('awaiting_human', Conversation::firstOrFail()->automation_mode);
    }

    public function test_a_refusal_while_waiting_closes_politely_without_blocking(): void
    {
        [$channel, $lead] = $this->handedOver();

        $this->inbound($channel, $lead, 'não tenho interesse');
        $this->inbound($channel, $lead, 'não quero mais');

        $this->assertSame(1, Message::where('message', __('conversation.declined'))->count());
        $this->assertNotEmpty(HandoffCase::firstOrFail()->detalhes['recusou_em'] ?? null);
        $this->assertNull($lead->fresh()->opted_out_at);
    }

    public function test_a_stop_only_the_model_understood_is_recorded_not_just_promised(): void
    {
        [$channel, $lead] = $this->real();
        $this->reply = ['mensagem' => 'Tudo bem, não vamos mais mandar mensagens.', 'pediu_parar' => true];

        $this->inbound($channel, $lead, 'vai vender isso pra outro, vai');

        $this->assertNotNull($lead->fresh()->opted_out_at);
        $this->assertSame(0, Message::where('message', 'Tudo bem, não vamos mais mandar mensagens.')->count());
        $this->assertSame(1, Message::where('message', __('messages.opt_out_confirmation'))->count());
    }

    public function test_an_emoji_or_a_destination_without_a_reason_hands_nobody_over(): void
    {
        [$channel, $lead] = $this->real();

        $this->reply = ['mensagem' => 'Oi!', 'etapa' => 'humano', 'destino' => 'vendas', 'motivo_repasse' => 'vendedor'];
        $this->inbound($channel, $lead, '👍');
        $this->reply = ['mensagem' => 'Como vocês recebem os pedidos hoje?', 'destino' => 'vendas'];
        $this->inbound($channel, $lead, 'Entendi, pode falar');

        $this->assertSame(0, HandoffCase::count());
    }

    public function test_the_answer_survives_a_handover_asked_only_by_the_stage(): void
    {
        [$channel, $lead] = $this->real();
        $this->reply = ['mensagem' => 'Entendi.', 'etapa' => 'humano', 'resposta' => 'Nota fiscal a equipe precisa confirmar.'];

        $this->inbound($channel, $lead, 'Vocês emitem nota do meu jeito?');

        $this->assertStringStartsWith('Nota fiscal a equipe precisa confirmar.', $this->lastAnswer());
        $this->assertStringContainsString('wa.me/5544991886565', $this->lastAnswer());
    }

    public function test_an_email_to_send_material_becomes_a_task_of_the_team(): void
    {
        [$channel, $lead] = $this->real();
        $this->reply = ['mensagem' => 'Vou passar o pedido para a equipe enviar em contato@pizzaria.com.br.'];

        $this->inbound($channel, $lead, 'Manda o material no meu e-mail contato@pizzaria.com.br');

        $case = HandoffCase::firstOrFail();
        $this->assertSame('contato@pizzaria.com.br', $case->detalhes['email']);
        // The reply that names the address is sent, not refused as a link.
        $this->assertStringContainsString('contato@pizzaria.com.br', $this->lastAnswer());
        $this->assertSame('bot', Conversation::firstOrFail()->automation_mode);
    }

    public function test_an_automatic_greeting_with_an_email_opens_no_task(): void
    {
        $this->assertNull(ReplyPlaybook::emailToSendTo('Obrigado por entrar em contato! Envie seu currículo para rh@pizzaria.com.br. Responderemos em breve.'));
        $this->assertSame('a@b.com', ReplyPlaybook::emailToSendTo('me envia no a@b.com'));
    }

    public function test_a_case_for_sales_is_escalated_after_15_minutes(): void
    {
        $this->handedOver();
        $case = HandoffCase::firstOrFail();
        $this->assertSame('vendas', $case->destino);
        $case->update(['gravidade' => 'baixa']);

        $this->travel(16)->minutes();

        $this->assertSame(1, app(HandoffService::class)->escalateDue());
    }

    public function test_a_number_passed_with_time_words_is_kept_and_its_message_waits_for_the_reply(): void
    {
        [$channel, $lead] = $this->company();
        $company = $lead->telefone_e164;
        config(['prospecting.require_permission' => false]);
        Queue::fake([AutoRespondJob::class]);

        app(InboundMessageService::class)->store($channel, $company, 'O dono é o Carlos, chama ele amanhã: 47 99691-8841', uniqid('in-', true), null);

        $this->assertSame(self::OWNER, $lead->fresh()->telefone_e164);
        $this->assertSame(0, OutreachDraft::where('indicacao', true)->count());

        app(ReferralService::class)->release(Conversation::firstOrFail());

        $this->assertSame(1, OutreachDraft::where('indicacao', true)->count());
    }

    public function test_a_callback_scheduled_for_the_owner_replaces_the_first_message(): void
    {
        [$channel, $lead] = $this->company();
        config(['prospecting.require_permission' => false]);
        Queue::fake([AutoRespondJob::class]);
        app(InboundMessageService::class)->store($channel, $lead->telefone_e164, 'Fala com o dono amanhã: 47 99691-8841', uniqid('in-', true), null);

        app(ReferralService::class)->release(Conversation::firstOrFail(), callbackForOther: true);

        $this->assertSame(self::OWNER, $lead->fresh()->telefone_e164);
        $this->assertSame(0, OutreachDraft::where('indicacao', true)->count());
    }

    public function test_a_referred_number_without_permission_becomes_a_task_instead_of_a_stuck_draft(): void
    {
        [$channel, $lead] = $this->company();
        config(['prospecting.require_permission' => true]);
        $this->reply = ['mensagem' => 'Obrigada!'];

        $this->inbound($channel, $lead, 'O número do dono é 47 99691-8841');

        $this->assertSame(0, OutreachDraft::where('indicacao', true)->count());
        $this->assertStringContainsString('não há permissão', (string) HandoffCase::firstOrFail()->resumo);
    }

    public function test_the_first_message_to_a_referred_person_is_dropped_when_they_write_first(): void
    {
        [$channel, $lead] = $this->company();
        config(['prospecting.require_permission' => false]);
        Queue::fake([AutoRespondJob::class]);
        app(InboundMessageService::class)->store($channel, $lead->telefone_e164, 'O número do dono é 47 99691-8841', uniqid('in-', true), null);
        $draft = OutreachDraft::where('indicacao', true)->sole();

        app(InboundMessageService::class)->store($channel, self::OWNER, 'Oi, aqui é o dono', uniqid('in-', true), null);

        $this->assertSame('skipped', $draft->fresh()->status);
    }

    public function test_an_accountants_number_is_refused_as_the_owners(): void
    {
        [, $lead] = $this->real();
        $referrals = app(ReferralService::class);

        $this->assertTrue($referrals->refusedNumber($lead, 'Esse é o do contador: 47 99691-8841'));
        $this->assertFalse($referrals->refusedNumber($lead, 'O do dono é 47 99691-8841'));
        $this->assertFalse($referrals->refusedNumber($lead, 'Sem número aqui'));
    }

    public function test_talk_about_the_data_never_reaches_the_contact(): void
    {
        $text = 'Atendemos pizzarias. Essa informação não está nos meus dados.';

        $this->assertTrue(ReplyCleanup::talksOfData($text));
        $this->assertStringNotContainsString('meus dados', ReplyCleanup::withoutDataTalk($text));
        $this->assertFalse(ReplyCleanup::talksOfData('Seus dados ficam guardados no sistema.'));
    }

    public function test_a_referred_person_promoted_to_the_main_number_is_still_introduced_to(): void
    {
        [$channel, $lead] = $this->company();
        config(['prospecting.require_permission' => false]);
        Queue::fake([AutoRespondJob::class]);
        OutreachAttempt::create([
            'empresa_id' => $lead->empresa_id, 'lead_id' => $lead->id, 'telefone_e164' => $lead->telefone_e164,
            'outreach_draft_id' => OutreachDraft::where('lead_id', $lead->id)->value('id'), 'etapa' => 0, 'canal' => 'api', 'mensagem' => 'Oi!', 'sent_at' => now(),
        ]);
        app(InboundMessageService::class)->store($channel, $lead->telefone_e164, 'O número do dono é 47 99691-8841', uniqid('in-', true), null);
        $this->assertSame(self::OWNER, $lead->fresh()->telefone_e164);

        app(InboundMessageService::class)->store($channel, self::OWNER, 'oi?', uniqid('in-', true), null);

        $conversation = Conversation::where('telefone_e164', self::OWNER)->sole();
        $this->assertTrue(ReplyPlaybook::for($conversation)['first_contact']);
    }

    // Helpers

    /** @return array{WhatsAppChannel, Lead} */
    private function real(): array
    {
        $empresa = $this->empresa(['nome' => 'Veddi', 'bot_ativo' => true, 'playbook_prospeccao' => self::PLAYBOOK]);
        $channel = $this->channel($empresa);
        $lead = $this->lead($empresa, ['estrategia' => 'direto']);
        $this->approached($lead);

        return [$channel, $lead];
    }

    /** @return array{WhatsAppChannel, Lead} a company's landline, the owner still unknown */
    private function company(): array
    {
        [$channel, $lead] = $this->real();
        $lead->update(['telefone' => '(47) 3333-4444', 'estrategia' => 'pedir_indicacao']);
        $this->permit($lead->fresh());

        return [$channel, $lead->fresh()];
    }

    /** @return array{WhatsAppChannel, Lead} */
    private function handedOver(): array
    {
        [$channel, $lead] = $this->real();
        $this->inbound($channel, $lead, 'consegue fazer um desconto pra mim?');
        $this->assertSame(1, HandoffCase::count());

        return [$channel, $lead];
    }

    private function inbound(WhatsAppChannel $channel, Lead $lead, string $text): void
    {
        app(InboundMessageService::class)->store($channel, $lead->telefone_e164, $text, uniqid('in-', true), null);
    }

    private function lastAnswer(): string
    {
        return (string) Message::where('sender', 'user')->latest('id')->firstOrFail()->message;
    }

    private function fakeClaude(): void
    {
        $handler = function (RequestInterface $request) {
            $body = json_decode((string) $request->getBody(), true);
            $schema = array_keys($body['output_config']['format']['schema']['properties'] ?? []);
            $data = in_array('etapa', $schema, true) ? $this->reply + [
                'mensagem' => 'Entendi.', 'etapa' => 'diagnostico', 'reuniao_quando' => null,
                'dor_confirmada' => false, 'dificuldade' => '', 'modulo' => '', 'objecao' => '', 'preferencia' => '',
                'proximo_passo' => '', 'destino' => 'nenhum', 'motivo_repasse' => 'nenhum', 'intencao_incerta' => false, 'resposta' => '',
            ] : ['intencao' => 'other'];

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
