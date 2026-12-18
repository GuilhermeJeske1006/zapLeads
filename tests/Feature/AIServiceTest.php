<?php

namespace Tests\Feature;

use Anthropic\Client as AnthropicClient;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\OutreachDraft;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Jobs\AutoRespondJob;
use App\Notifications\ProspectNeedsYou;
use Illuminate\Support\Facades\Notification;
use App\Services\AIService;
use App\Services\Prospecting\OutreachService;
use App\Services\Prospecting\ReplyPlaybook;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class AIServiceTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $sent = [];

    public function test_keywords_use_fast_tier_with_a_json_schema(): void
    {
        $this->fakeClaude([$this->answer(['keywords' => ['padaria', ' confeitaria ', '', 'padaria']])]);

        $keywords = app(AIService::class)->gerarKeywordsProspeccao('Fornecedor de embalagens', 'Padarias');

        $this->assertSame(['padaria', 'confeitaria'], $keywords);
        $body = $this->sentBody();
        $this->assertSame('claude-haiku-4-5-20251001', $body['model']);
        $this->assertSame('json_schema', $body['output_config']['format']['type']);
        $this->assertArrayNotHasKey('effort', $body['output_config']);
        $this->assertArrayNotHasKey('fallbacks', $body);
    }

    public function test_place_categories_are_chosen_from_the_list_by_the_fast_tier(): void
    {
        $this->fakeClaude([$this->answer(['categorias' => ['bakery', 'inventada', 'bakery'], 'nomes' => [' padaria ', '']])]);

        $result = app(AIService::class)->escolherCategoriasLocais('Fornecedor de embalagens', 'Padarias', null, ['bakery' => 12, 'cafe' => 3]);

        $this->assertSame(['categorias' => ['bakery'], 'nomes' => ['padaria']], $result);
        $body = $this->sentBody();
        $this->assertSame('claude-haiku-4-5-20251001', $body['model']);
        $this->assertStringContainsString('bakery (12), cafe (3)', $body['messages'][0]['content']);
        $this->assertArrayNotHasKey('effort', $body['output_config']);
    }

    public function test_first_message_uses_quality_tier_with_cached_seller_data_and_three_angles(): void
    {
        $this->fakeClaude([$this->answer([
            'dor_hipotese' => 'Clientes desistem quando ninguém responde o WhatsApp',
            'variantes'    => [
                ['angulo' => 'observacao', 'mensagem' => ' Oi! Vi a nota 4,8 de vocês. Seria absurdo te mostrar uma ideia? ', 'gancho_usado' => 'Nota 4,8'],
                ['angulo' => 'roteamento', 'mensagem' => 'É com você que falo sobre a agenda? Se não fizer sentido, me avisa aqui que não mando mais.', 'gancho_usado' => ''],
                ['angulo' => 'roteamento', 'mensagem' => 'Duplicada?', 'gancho_usado' => null],
            ],
        ])]);

        $result = app(AIService::class)->gerarAbordagem(['nome' => 'Agenda Fácil', 'nome_vendedor' => 'Mariana'], ['nome' => 'Studio Bella', 'nota_google' => 4.8], 'pt_BR', ['variante observacao: passou de 300 caracteres']);

        $this->assertSame('Clientes desistem quando ninguém responde o WhatsApp', $result['dor_hipotese']);
        $this->assertSame([
            ['angulo' => 'observacao', 'mensagem' => 'Oi! Vi a nota 4,8 de vocês. Seria absurdo te mostrar uma ideia?', 'gancho_usado' => 'Nota 4,8'],
            ['angulo' => 'roteamento', 'mensagem' => 'É com você que falo sobre a agenda?', 'gancho_usado' => null],
        ], $result['variantes']);

        $body = $this->sentBody();
        $this->assertSame('claude-sonnet-5-5', $body['model']);
        $this->assertSame('low', $body['output_config']['effort']);
        $this->assertSame('default', $body['fallbacks']);
        $this->assertGreaterThanOrEqual(2000, $body['max_tokens']);
        $this->assertSame('server-side-fallback-2026-07-01', $this->sent[0]['request']->getHeaderLine('anthropic-beta'));
        // Seller data sits in the system prompt, cached; the lead goes in the user message.
        $this->assertSame(['type' => 'ephemeral'], $body['system'][0]['cache_control']);
        $this->assertStringContainsString('"nome": "Agenda Fácil"', $body['system'][0]['text']);
        $this->assertStringContainsString('"nome_vendedor": "Mariana"', $body['system'][0]['text']);
        $this->assertStringContainsString('apresente-se brevemente', $body['system'][0]['text']);
        $this->assertStringContainsString('Studio Bella', $body['messages'][0]['content']);
        $this->assertStringContainsString('passou de 300 caracteres', $body['messages'][0]['content']);
        $this->assertSame(AIService::ANGULOS, $body['output_config']['format']['schema']['properties']['variantes']['items']['properties']['angulo']['enum']);
    }

    public function test_auto_select_first_message_requests_single_profile_matched_variant_with_angle_history(): void
    {
        $this->fakeClaude([$this->answer([
            'dor_hipotese' => 'Recepção centraliza pedidos manualmente',
            'variantes'    => [
                ['angulo' => 'roteamento', 'mensagem' => 'Oi, sou a Mariana, da Agenda Fácil. Com quem falo sobre os agendamentos?', 'gancho_usado' => null],
                ['angulo' => 'dor_do_segmento', 'mensagem' => 'Extra ignorada?', 'gancho_usado' => null],
            ],
        ])]);

        $history = ['vencedor' => 'observacao', 'angulos' => ['observacao' => ['envios' => 30, 'conversoes' => 6, 'taxa_pct' => 20.0]]];
        $result = app(AIService::class)->gerarAbordagem(
            ['nome' => 'Agenda Fácil', 'nome_vendedor' => 'Mariana'],
            ['nome' => 'Studio Bella', 'estrategia' => 'pedir_indicacao'],
            'pt_BR',
            autoSelect: true,
            historicoAngulos: $history,
        );

        $this->assertCount(1, $result['variantes']);
        $this->assertSame('roteamento', $result['variantes'][0]['angulo']);

        $body = $this->sentBody();
        $this->assertSame(1500, $body['max_tokens']);
        $this->assertStringContainsString('APENAS 1 variante', $body['messages'][0]['content']);
        $this->assertStringContainsString('<historico_de_conversao_por_angulo>', $body['messages'][0]['content']);
        $this->assertStringContainsString('"vencedor":"observacao"', $body['messages'][0]['content']);
    }

    public function test_reply_to_a_prospect_follows_the_outreach_playbook(): void
    {
        $this->fakeClaude([$this->prospectReply('Que bom! Como vocês marcam hoje?'), $this->answer('Oi! Em que posso ajudar?')]);
        $empresa = Empresa::create([
            'user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil', 'oferta_de_entrada' => 'Demo de 10 minutos',
            'nome_vendedor' => 'Mariana',
            'contexto_comercial' => ['modulos' => 'Agenda com lembretes', 'limites_oferta' => 'Não oferece prontuário'],
        ]);
        $lead = Lead::create(['empresa_id' => $empresa->id, 'nome' => 'Studio Bella', 'telefone' => '+55 47 99999-8888']);
        OutreachDraft::create([
            'empresa_id' => $empresa->id, 'lead_id' => $lead->id, 'status' => 'sent', 'etapa' => 0,
            'texto_final' => 'Oi! Vocês ainda marcam horário só pelo WhatsApp?', 'dor_hipotese' => 'Perde clientes sem resposta',
        ]);
        $prospect = Conversation::create(['empresa_id' => $empresa->id, 'telefone' => '+5547999998888', 'status' => 'active']);
        $customer = Conversation::create(['empresa_id' => $empresa->id, 'telefone' => '+5547988887777', 'status' => 'active']);
        $ai = app(AIService::class);

        $this->assertSame('Que bom! Como vocês marcam hoje?', $ai->gerarMensagem($prospect));
        $ai->gerarMensagem($customer);

        $system = $this->sentBody(0)['system'];
        $this->assertStringContainsString('CONTEXTO DE PROSPECÇÃO', $system);
        $this->assertStringContainsString('"nome_vendedor":"Mariana"', $system);
        $this->assertStringContainsString('Preserve o nome já usado', $system);
        $this->assertStringContainsString('Agenda com lembretes', $system);
        $this->assertStringContainsString('Não oferece prontuário', $system);
        $this->assertStringContainsString('Agenda com lembretes', $this->sentBody(1)['system']);
        $this->assertStringContainsString('# Conversa até a reunião', $system);
        $this->assertStringNotContainsString('source: https://', $system);
        $this->assertStringContainsString('Demo de 10 minutos', $system);
        $this->assertStringContainsString('Perde clientes sem resposta', $system);
        $this->assertStringContainsString('Oi! Vocês ainda marcam horário só pelo WhatsApp?', $system);
        $this->assertStringNotContainsString('CONTEXTO DE PROSPECÇÃO', $this->sentBody(1)['system']);
    }

    public function test_the_companys_number_is_only_asked_for_the_owners_contact(): void
    {
        $this->fakeClaude([$this->prospectReply('Obrigado!'), $this->prospectReply('Que bom! Como vocês marcam hoje?')]);
        $empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil']);
        // The company's number passed the owner's on: the lead is written to there now.
        $lead = Lead::create(['empresa_id' => $empresa->id, 'nome' => 'Studio Bella', 'telefone' => '+55 47 99691-8841', 'estrategia' => 'direto']);
        OutreachDraft::create(['empresa_id' => $empresa->id, 'lead_id' => $lead->id, 'status' => 'sent', 'etapa' => 0, 'texto_final' => 'Com quem falo sobre agendamentos?']);
        $company = Conversation::create(['empresa_id' => $empresa->id, 'lead_id' => $lead->id, 'telefone' => '+554733334444', 'status' => 'active']);
        $owner = Conversation::create(['empresa_id' => $empresa->id, 'lead_id' => $lead->id, 'telefone' => '+5547996918841', 'status' => 'active']);
        $ai = app(AIService::class);

        $ai->gerarMensagem($company);
        $ai->gerarMensagem($owner);

        $this->assertStringContainsString('Este número é da empresa (atendimento), não do decisor', $this->sentBody(0)['system']);
        $this->assertStringNotContainsString('Este número é da empresa', $this->sentBody(1)['system']);
    }

    public function test_the_reply_is_told_where_the_number_came_from(): void
    {
        $this->fakeClaude([$this->prospectReply('Oi!'), $this->prospectReply('Oi!')]);
        [$conversation, $lead] = $this->prospect();
        $ai = app(AIService::class);

        $lead->update(['source' => 'internet']);
        $ai->gerarMensagem($conversation->fresh());
        $lead->update(['source' => 'manual']);
        $ai->gerarMensagem($conversation->fresh());

        $this->assertStringContainsString('ORIGEM_DO_NUMERO: informações públicas', $this->sentBody(0)['system']);
        $this->assertStringContainsString('ORIGEM_DO_NUMERO: os dados não dizem', $this->sentBody(1)['system']);
        $this->assertSame('leitura', $this->sentBody()['output_config']['format']['schema']['required'][0]);
    }

    public function test_message_to_a_referred_contact_uses_quality_tier_and_the_lead_data(): void
    {
        $this->fakeClaude([$this->answer(['mensagem' => 'Oi! A equipe do Studio Bella me passou seu contato. Posso te mostrar uma ideia para a agenda?'])]);

        $text = app(AIService::class)->gerarMensagemIndicacao(['nome' => 'Agenda Fácil'], ['nome' => 'Studio Bella', 'indicado_pela_equipe' => true], 'pt_BR');

        $this->assertSame('Oi! A equipe do Studio Bella me passou seu contato. Posso te mostrar uma ideia para a agenda?', $text);
        $body = $this->sentBody();
        $this->assertSame(['claude-sonnet-5-5', 'low'], [$body['model'], $body['output_config']['effort']]);
        $this->assertStringContainsString('passando este contato', $body['messages'][0]['content']);
        $this->assertStringContainsString('"indicado_pela_equipe": true', $body['messages'][0]['content']);
        $this->assertStringContainsString('pedir_indicacao', $body['system'][0]['text']);
    }

    public function test_a_reply_that_breaks_the_rules_twice_is_not_sent_but_the_meeting_is_kept(): void
    {
        $bad = fn () => $this->prospectReply('Fechado! Veja em www.exemplo.com, 30% mais clientes.', 'agendada', 'quinta à tarde');
        $this->fakeClaude([$bad(), $bad()]);
        [$conversation] = $this->prospect();
        $ai = app(AIService::class);

        $reply = $ai->conduzirProspeccao($conversation, ReplyPlaybook::for($conversation));

        $this->assertSame(['leitura' => '', 'mensagem' => '', 'etapa' => 'agendada', 'reuniao_quando' => 'quinta à tarde', 'reuniao_inicio' => null, 'reuniao_cancelada' => false, 'papel_declarado' => null], $reply);
        $this->assertCount(2, $this->sent);
        $this->assertStringContainsString('tem link', $this->sentBody(1)['messages'][0]['content']);
    }

    public function test_only_a_role_the_contact_can_declare_comes_back(): void
    {
        $this->fakeClaude([
            $this->answer(['etapa' => 'diagnostico', 'mensagem' => 'Entendi! Com quem falo sobre isso?', 'papel_declarado' => 'funcionario']),
            $this->answer(['etapa' => 'diagnostico', 'mensagem' => 'Entendi! Como vocês fazem hoje?', 'papel_declarado' => 'admin']),
        ]);
        [$conversation] = $this->prospect();
        $ai = app(AIService::class);

        $this->assertSame('funcionario', $ai->conduzirProspeccao($conversation, ReplyPlaybook::for($conversation))['papel_declarado']);
        $this->assertNull($ai->conduzirProspeccao($conversation, ReplyPlaybook::for($conversation))['papel_declarado']);
    }

    public function test_the_bot_books_the_meeting_the_prospect_accepted(): void
    {
        $this->fakeClaude([$this->prospectReply('Combinado, quinta à tarde. Alguém da equipe confirma o horário.', 'agendada', 'quinta à tarde')]);
        $this->fakeWuzapi();
        [$conversation, $lead] = $this->prospect();
        $conversation->empresa->update(['bot_ativo' => true]);
        $conversation->messages()->create(['sender' => 'lead', 'message' => 'Pode ser quinta à tarde', 'type' => 'text', 'status' => 'delivered']);

        AutoRespondJob::dispatchSync($conversation, 'Pode ser quinta à tarde');

        $lead->refresh();
        $this->assertSame(['reuniao', 'quinta à tarde'], [$lead->status, $lead->reuniao_quando]);
        $this->assertNotNull($lead->reuniao_combinada_em);
        $this->assertStringContainsString('contato: Pode ser quinta à tarde', $this->sentBody()['messages'][0]['content']);
    }

    public function test_prospect_replay_sends_one_reply_without_simulating_typing(): void
    {
        Sleep::fake();
        $reply = str_repeat('a', 150);
        $this->fakeClaude([$this->prospectReply($reply)]);
        $this->fakeWuzapi();
        [$conversation] = $this->prospect();
        $conversation->empresa->update(['bot_ativo' => true]);
        WhatsAppChannel::create(['empresa_id' => $conversation->empresa_id, 'provider_account_id' => '7', 'provider_token' => 'token-7', 'nome' => 'Vendas', 'ativo' => true]);

        $inbound = $conversation->messages()->create([
            'sender' => 'lead', 'message' => 'Como funciona?', 'type' => 'text', 'status' => 'delivered',
        ]);
        AutoRespondJob::dispatchSync($conversation, $inbound->message, $inbound->id);
        AutoRespondJob::dispatchSync($conversation, $inbound->message, $inbound->id);

        Sleep::assertSequence([]);
        $requests = Http::recorded()->filter(fn (array $pair) => str_contains($pair[0]->url(), '/chat/'))->values();
        $paths = $requests->map(fn (array $pair) => parse_url($pair[0]->url(), PHP_URL_PATH))->all();
        $this->assertSame(['/chat/send/text'], $paths);
        $this->assertCount(1, $this->sent);
        $this->assertDatabaseHas('messages', ['sender' => 'user', 'reply_to_message_id' => $inbound->id, 'status' => 'sent']);
    }

    public function test_the_owner_is_emailed_once_per_meeting(): void
    {
        Notification::fake();
        [, $lead] = $this->prospect();
        $outreach = app(OutreachService::class);

        $outreach->bookMeeting($lead, 'quinta à tarde');
        $outreach->bookMeeting($lead, 'Quinta à tarde');
        Notification::assertSentToTimes($lead->empresa->user, ProspectNeedsYou::class, 1);

        $outreach->bookMeeting($lead, 'sexta de manhã [clique](http://golpe.example)');
        Notification::assertSentToTimes($lead->empresa->user, ProspectNeedsYou::class, 2);

        app()->setLocale('pt_BR');
        $mail = (new ProspectNeedsYou($lead, ProspectNeedsYou::MEETING))->toMail($lead->empresa->user);
        $this->assertStringContainsString('Studio Bella', $mail->subject);
        $this->assertStringContainsString('sexta de manhã clique', $mail->subject);
        $this->assertStringNotContainsString('golpe.example', $mail->subject . implode(' ', $mail->introLines));
    }

    public function test_the_owner_is_emailed_when_the_bot_needs_a_person_without_repeating(): void
    {
        Notification::fake();
        $this->fakeClaude([
            $this->prospectReply('Alguém da equipe te responde por aqui.', 'humano'),
            $this->prospectReply('Alguém da equipe já vai responder.', 'humano'),
        ]);
        $this->fakeWuzapi();
        [$conversation, $lead] = $this->prospect();
        $conversation->empresa->update(['bot_ativo' => true]);

        AutoRespondJob::dispatchSync($conversation, 'Quero falar com uma pessoa');
        AutoRespondJob::dispatchSync($conversation, 'Oi?');

        Notification::assertSentToTimes($lead->empresa->user, ProspectNeedsYou::class, 1);
        Notification::assertSentTo($lead->empresa->user, ProspectNeedsYou::class, fn (ProspectNeedsYou $n) => $n->motivo === ProspectNeedsYou::HUMAN);
    }

    public function test_a_failed_reply_asks_for_a_person_and_an_auto_reply_does_not(): void
    {
        Notification::fake();
        $this->fakeClaude([$this->prospectReply('', 'automatica')]);
        [$conversation, $lead] = $this->prospect();
        $conversation->empresa->update(['bot_ativo' => true]);

        AutoRespondJob::dispatchSync($conversation, 'Digite 1 para agendar');
        Notification::assertNothingSent();

        // No answer left in the fake: the call fails.
        AutoRespondJob::dispatchSync($conversation, 'Como funciona?');
        Notification::assertSentTo($lead->empresa->user, ProspectNeedsYou::class);
    }

    public function test_a_meeting_never_moves_a_lead_back_in_the_funnel(): void
    {
        [, $lead] = $this->prospect();
        $lead->update(['status' => 'proposta']);

        app(OutreachService::class)->bookMeeting($lead, 'sexta de manhã');

        $this->assertSame(['proposta', null], [$lead->fresh()->status, $lead->fresh()->reuniao_quando]);
    }

    /** @return array{0: Conversation, 1: Lead} a lead we wrote to first, and their conversation */
    private function prospect(): array
    {
        $empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil']);
        $lead = Lead::create(['empresa_id' => $empresa->id, 'nome' => 'Studio Bella', 'telefone' => '+55 47 99999-8888', 'status' => 'respondeu']);
        OutreachDraft::create(['empresa_id' => $empresa->id, 'lead_id' => $lead->id, 'status' => 'sent', 'etapa' => 0, 'texto_final' => 'Como vocês marcam hoje?']);

        return [Conversation::create(['empresa_id' => $empresa->id, 'lead_id' => $lead->id, 'telefone' => '+5547999998888', 'status' => 'active']), $lead];
    }

    private function prospectReply(string $mensagem, string $etapa = 'diagnostico', ?string $quando = null): Response
    {
        return $this->answer(['etapa' => $etapa, 'mensagem' => $mensagem, 'reuniao_quando' => $quando]);
    }

    public function test_truncated_answer_is_discarded(): void
    {
        $this->fakeClaude([$this->answer('{"keywords": ["padar', stopReason: 'max_tokens')]);

        $this->assertSame([], app(AIService::class)->gerarKeywordsProspeccao('Fornecedor', 'Padarias'));
    }

    public function test_only_text_after_a_fallback_switch_is_the_answer(): void
    {
        $this->fakeClaude([new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-4-8',
            'content' => [
                ['type' => 'text', 'text' => 'Desculpe, não posso'],
                ['type' => 'fallback', 'from' => ['model' => 'claude-sonnet-5-5'], 'to' => ['model' => 'claude-opus-4-8'], 'trigger' => ['type' => 'refusal']],
                ['type' => 'text', 'text' => 'Mensagem final'],
            ],
            'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ]))]);

        $this->assertSame('Mensagem final', app(AIService::class)->text('quality', 'sys', 'oi'));
    }

    public function test_evaluates_every_lead_in_batches_and_one_bad_batch_does_not_lose_the_rest(): void
    {
        $leads = array_map(fn (int $id) => ['id' => $id, 'nome' => "Lead {$id}", 'categorias' => ['bakery'], 'nota_google' => 4.5], range(1, 40));
        $row = fn (int $id, int $fit, int $dor = 30, ?string $gancho = null) => [
            'id' => $id, 'fit' => $fit, 'motivo' => 'Padaria no raio', 'dor' => $dor, 'dor_provavel' => null, 'gancho' => $gancho,
        ];

        $this->fakeClaude([
            $this->answer(['leads' => [
                ...array_map(fn (int $id) => $row($id, 70), range(1, 13)),
                $row(14, 80, dor: -5, gancho: '   '),
                $row(15, 150, dor: 120, gancho: 'Nota 4,5 com 30 avaliações'),
                $row(999, 90),
            ]]),
            $this->answer('{"leads": [', stopReason: 'max_tokens'),
            $this->answer(['leads' => array_map(fn (int $id) => $row($id, 40), range(31, 40))]),
        ]);

        $evaluated = collect(app(AIService::class)->avaliarLeads(['o_que_faz' => 'Embalagens', 'cliente_ideal' => 'Padarias'], $leads))->keyBy('id');

        $this->assertCount(3, $this->sent);
        $this->assertCount(25, $evaluated);
        $this->assertSame([100, 100, 'Nota 4,5 com 30 avaliações'], [$evaluated[15]['fit'], $evaluated[15]['dor'], $evaluated[15]['gancho']]);
        $this->assertSame([0, null], [$evaluated[14]['dor'], $evaluated[14]['gancho']]);
        $this->assertFalse($evaluated->has(999));
        $this->assertFalse($evaluated->has(20));
        $this->assertSame(40, $evaluated[40]['fit']);

        $body = $this->sentBody();
        $this->assertSame('claude-haiku-4-5-20251001', $body['model']);
        $this->assertArrayNotHasKey('effort', $body['output_config']);
        $this->assertStringContainsString('Padarias', $body['messages'][0]['content']);
        $schema = $body['output_config']['format']['schema']['properties']['leads']['items'];
        $this->assertSame(['id', 'fit', 'motivo', 'dor', 'dor_provavel', 'gancho'], $schema['required']);
        $this->assertSame([['type' => 'string'], ['type' => 'null']], $schema['properties']['gancho']['anyOf']);
    }

    public function test_keywords_avoid_excluded_segments(): void
    {
        $this->fakeClaude([$this->answer(['keywords' => ['salão de beleza']])]);

        app(AIService::class)->gerarKeywordsProspeccao('Agenda online', 'Salões', 'franquias');

        $this->assertStringContainsString('Não gere termos destes segmentos: franquias', $this->sentBody()['messages'][0]['content']);
    }

    public function test_reply_classification_uses_fast_tier_and_rejects_unknown_intents(): void
    {
        $this->fakeClaude([$this->answer(['intencao' => 'opt_out']), $this->answer(['intencao' => 'talvez'])]);
        $ai = app(AIService::class);

        $this->assertSame('opt_out', $ai->classificarRespostaProspeccao('Me tira dessa lista'));
        $this->assertNull($ai->classificarRespostaProspeccao('Hmm'));

        $body = $this->sentBody();
        $this->assertSame('claude-haiku-4-5-20251001', $body['model']);
        $this->assertSame(
            ['opt_out', 'objection', 'interest', 'other'],
            $body['output_config']['format']['schema']['properties']['intencao']['enum'],
        );
        $this->assertArrayNotHasKey('effort', $body['output_config']);
    }

    public function test_web_research_returns_the_text_and_every_source_url(): void
    {
        $this->fakeClaude([new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
            'content' => [
                ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'Studio Bella Blumenau WhatsApp']],
                ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => [
                    ['type' => 'web_search_result', 'url' => 'https://guiablumenau.com.br/studio-bella', 'title' => 'Studio Bella', 'encrypted_content' => 'x', 'page_age' => null],
                ]],
                ['type' => 'text', 'text' => 'O WhatsApp é (47) 99999-8888.', 'citations' => [
                    ['type' => 'web_search_result_location', 'url' => 'https://www.instagram.com/studiobella.blu/', 'title' => 'Instagram', 'cited_text' => '99999-8888', 'encrypted_index' => 'y'],
                ]],
            ],
            'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 900, 'output_tokens' => 80],
        ]))]);
        config(['services.enrichment.web_research_max_uses' => 2]);

        $research = app(AIService::class)->pesquisarContatosNaWeb('Studio Bella', 'Blumenau', null);

        $this->assertSame('O WhatsApp é (47) 99999-8888.', $research['texto']);
        $this->assertSame(['https://guiablumenau.com.br/studio-bella', 'https://www.instagram.com/studiobella.blu/'], $research['urls']);
        $body = $this->sentBody();
        $this->assertSame('claude-sonnet-5-5', $body['model']);
        $this->assertEquals([['type' => 'web_search_20260209', 'name' => 'web_search', 'max_uses' => 2]], $body['tools']);
        $this->assertArrayNotHasKey('format', $body['output_config']);
    }

    public function test_campaign_suggestion_is_not_cached_when_the_call_fails(): void
    {
        $this->fakeClaude([
            new Response(500, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"api_error","message":"boom"}}'),
            $this->answer(['mensagem' => 'Promoção de pães', 'horario' => '9h às 11h', 'segmentacao' => 'Padarias próximas']),
        ]);
        $ai = app(AIService::class);

        $this->assertSame([], $ai->sugerirCampanha([['id' => 1, 'is_nearby' => true, 'lead_score' => 50]]));
        $this->assertSame('9h às 11h', $ai->sugerirCampanha([['id' => 1, 'is_nearby' => true, 'lead_score' => 50]])['horario']);
    }

    public function test_callback_schema_and_parser_preserve_the_requested_recipient_and_local_time(): void
    {
        $request = ['acao' => 'agendar', 'quando' => '2026-12-12 14:00',
            'outro_contato' => true, 'telefone' => '+5547996918841', 'nome' => 'João'];
        $this->fakeClaude([$this->answer([
            'leitura' => 'Pediu retorno com João.', 'etapa' => 'retorno', 'mensagem' => 'Combinado.',
            'reuniao_quando' => null, 'reuniao_inicio' => null, 'reuniao_cancelada' => false, 'retorno' => $request,
        ])]);
        [$conversation] = $this->prospect();
        $conversation->empresa->update(['timezone' => 'America/Sao_Paulo']);
        $reply = app(AIService::class)->conduzirProspeccao($conversation->fresh(), ReplyPlaybook::for($conversation->fresh()));

        $this->assertSame($request, $reply['retorno']);
        $schema = $this->sentBody()['output_config']['format']['schema'];
        $this->assertContains('retorno', $schema['required']);
        $this->assertSame(['acao', 'quando', 'outro_contato', 'telefone', 'nome'], $schema['properties']['retorno']['required']);
        $this->assertStringContainsString('FUSO: America/Sao_Paulo', $this->sentBody()['system']);
    }

    /** @param array<int, Response> $responses */
    private function fakeClaude(array $responses): void
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));

        $this->app->instance(AnthropicClient::class, new AnthropicClient(
            apiKey: 'test-key',
            requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0],
        ));
    }

    private function answer(array|string $content, string $stopReason = 'end_turn'): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_' . uniqid(), 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-4-5-20251001',
            'content' => [['type' => 'text', 'text' => is_array($content) ? json_encode($content) : $content]],
            'stop_reason' => $stopReason, 'stop_sequence' => null,
            'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
        ]));
    }

    private function sentBody(int $index = 0): array
    {
        return json_decode((string) $this->sent[$index]['request']->getBody(), true);
    }
}
