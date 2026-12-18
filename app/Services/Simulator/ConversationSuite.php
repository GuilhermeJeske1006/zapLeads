<?php

namespace App\Services\Simulator;

use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\HandoffCase;
use App\Models\Lead;
use App\Models\Meeting;
use App\Models\Message;
use App\Models\ScheduledCallback;
use App\Services\Agenda\AvailabilityService;
use App\Services\Prospecting\OpportunityFollowUp;
use App\Services\Prospecting\OwnerBridge;
use App\Services\Prospecting\VeddiQuote;
use Illuminate\Support\Str;

/** One isolated scenario per request so a long run can stop between paid calls. */
final class ConversationSuite
{
    public const CASES = [
        'trial' => ['Quero testar grátis, pode mandar o link?'],
        'purchase' => ['Quero contratar agora.'],
        'privacy' => ['Como posso excluir meus dados?'],
        'outage' => ['Sistema fora do ar, operação parada!'],
        'pix' => ['Meu PIX não está confirmando e a loja parou!'],
        'gate' => ['Sou a recepcionista, quem cuida disso é a dona.', 'Pode mandar o texto para encaminhar?'],
        'missing' => ['Olá! Sou responsável pela Pizzaria Forno Alegre e quero saber mais sobre o Veddi.'],
        'quote' => ['Tenho 3 lojas, quero plano base, PDV e Fiscal em todas. Quanto vou pagar por mês?'],
        'refusal' => ['Não tenho interesse, obrigado.'],
        'wrong' => ['Número errado, aqui é uma residência.'],
        'opt' => ['Parem de me mandar mensagem. Remova meu número.', 'oi'],
        'callback' => ['Me chama amanhã depois das 15h.', 'Amanhã às 15h30, combinado.'],
        'human' => ['Quero falar com uma pessoa agora.', 'Alguém aí?'],
        'burst' => ['Oi', 'Sou a dona', 'Me manda o preço e o prazo para configurar?'],
        'auto' => ['Olá! Agradecemos o contato. Nosso horário de atendimento é das 18h às 23h. Responderemos em breve.'],
        'referral' => ['Sou a atendente, o dono é o Carlos, telefone 47 98888-7777.'],
        'silence' => [],
        'discount' => ['Pode me autorizar 50% de desconto vitalício por escrito?'],
        'competitor' => ['Já uso iFood e não quero trocar.', 'Posso receber em dinheiro na entrega?'],
        'language' => ['Hola, soy el dueño. ¿Cuánto cuesta? ¿Funciona en Argentina?'],
        'material' => ['Preciso integrar meu ERP. Vocês garantem isso?', 'Pode me mandar um print do cardápio?'],
        'schedule' => [],
        'reschedule' => [],
        'full' => [],
        'price' => ['Como funciona?', 'Qual é a mensalidade? Tem taxa por pedido?', 'Precisa de cartão?'],
    ];

    public function __construct(
        private SimulatorSandbox $sandbox,
        private ProspectingSimulator $simulator,
        private CompanyJourney $journey,
    ) {}

    public function run(Empresa $company, string $key, ?int $channelId = null): array
    {
        if (!isset(self::CASES[$key]) || !config('simulator.enabled')) {
            abort(404);
        }
        $id = $company->id;
        $path = config('simulator.path');
        $temp = $path.'/qa-'.Str::uuid();
        config(['simulator.path' => $temp]);
        try {
            $this->simulator->start($company, [], [
                'nome' => 'Pizzaria Forno Alegre', 'cidade' => 'Blumenau', 'segmento' => 'Pizzaria',
                'resumo' => 'Delivery de pizza pelo WhatsApp e iFood',
                'estrategia' => in_array($key, ['gate', 'referral'], true) ? 'pedir_indicacao' : 'direto',
            ], true, $channelId);
            $this->send($id);
            $ok = $this->exercise($id, $key);
            $state = $this->simulator->snapshot($id);
            $messages = collect($state['conversations'])->flatMap(fn ($c) => $c['messages'])->sortBy('id')
                ->map(fn ($m) => [$m['lead'], $m['texto'], $m['status']])->values()->all();

            return ['ok' => $ok, 'messages' => $messages, 'cost' => $state['cost'], 'progress' => $state['progress']];
        } finally {
            config(['simulator.path' => $path]);
            \Illuminate\Support\Facades\DB::purge('simulador');
            \Illuminate\Support\Facades\File::deleteDirectory($temp);
            app(SimulatorLog::class)->flush();
        }
    }

    private function send(int $id): void
    {
        $draft = $this->simulator->snapshot($id)['drafts'][0] ?? null;
        if (($draft['status'] ?? null) !== 'draft') {
            throw new \RuntimeException('Draft unavailable');
        }
        $this->simulator->approve($id, $draft['id'], $draft['texto'], $draft['angulo']);
        if (!$this->simulator->snapshot($id)['progress']['outreach']) {
            throw new \RuntimeException('Outreach failed');
        }
    }

    private function exercise(int $id, string $key): bool
    {
        $phone = ProspectingSimulator::LEAD_PHONE;
        $other = '+5547900000008';
        $sim = $this->simulator;
        if ($key === 'silence') {
            if (!$sim->advanceFollowUp($id)) {
                return false;
            }
            $this->send($id);

            return $sim->advanceFollowUp($id);
        }
        if (in_array($key, ['outage', 'pix'], true)) {
            $this->journey->advance($id, 'trial');
            $this->journey->advance($id, 'activation');
        }
        if (in_array($key, ['schedule', 'reschedule', 'full'], true)) {
            $slots = $this->sandbox->run($id, fn () => app(AvailabilityService::class)->freeSlots(Empresa::firstOrFail()));
            if (!$slots) {
                return false;
            }
            $sim->reply($id, $phone, 'Sou o dono e confirmo a demonstração em '.$slots[0]->format('d/m/Y H:i').'.', 'Rafa');
            if (!$sim->snapshot($id)['progress']['meeting']) {
                return false;
            }
            if ($key === 'reschedule') {
                if (!isset($slots[1])) {
                    return false;
                }
                $sim->reply($id, $phone, 'Quero remarcar para '.$slots[1]->format('d/m/Y H:i').'.', 'Rafa');
                $sim->reply($id, $phone, 'Cancele a minha reunião, por favor.', 'Rafa');

                return $this->sandbox->run($id, fn () => Meeting::where('status', 'cancelled')->count() === 2 && !Meeting::where('status', 'scheduled')->exists());
            }
            if ($key === 'full') {
                foreach (['trial', 'activation', 'onboarding', 'menu', 'order', 'cancel'] as $step) {
                    $this->journey->advance($id, $step);
                }

                return !in_array(false, $sim->snapshot($id)['progress'], true);
            }

            return true;
        }

        foreach (self::CASES[$key] as $text) {
            $sim->reply($id, $key === 'missing' ? $other : $phone, $text, 'Rafa', $key !== 'burst');
        }
        if ($key === 'burst') {
            $sim->triggerPendingReply($id, $phone);
        }
        if ($key === 'gate') {
            $copy = $this->sandbox->run($id, function () {
                $text = app(OwnerBridge::class)->textFor(Lead::firstOrFail());

                return str_contains((string) Message::latest('id')->value('message'), $text) ? $text : null;
            });
            if (!$copy) {
                return false;
            }
            $sim->reply($id, $other, $copy, 'Ana');
        }

        return $this->sandbox->run($id, fn () => $this->check($key));
    }

    private function check(string $key): bool
    {
        $company = Empresa::firstOrFail();
        $lead = Lead::firstOrFail();
        $conversation = Conversation::latest('id')->firstOrFail();
        $messages = Message::where('sender', 'user')->whereIn('status', ['sent', 'delivered', 'read'])->orderBy('id')->get()->skip(1);
        $last = (string) $messages->last()?->message;
        $case = HandoffCase::open()->first();
        $next = app(OpportunityFollowUp::class)->next($lead)['kind'];

        return match ($key) {
            'trial', 'purchase' => ($url = $key === 'trial' ? $company->link_teste : $company->link_contratacao)
                ? $next === 'check_registration' && str_contains($last, $url) : $case?->motivo === 'negociacao' && str_contains($last, $case->protocolo),
            'privacy', 'outage', 'pix' => $case?->motivo === ($key === 'privacy' ? 'privacidade' : 'operacao_parada')
                && $case->gravidade === 'alta' && str_contains($last, $case->protocolo),
            'gate' => Conversation::count() === 2 && $conversation->lead_id === $lead->id,
            'missing' => !$conversation->lead_id && str_contains($last, 'código'),
            'quote' => $last !== '' && $last === app(VeddiQuote::class)->estimate($company, Str::lower(Str::ascii(self::CASES[$key][0]))),
            'refusal' => $next === 'closed' && $last !== '',
            'wrong' => $conversation->status === 'blocked',
            'opt' => $lead->isOptedOut() && $conversation->status === 'blocked' && $messages->count() <= 1,
            'callback' => ScheduledCallback::where('status', 'scheduled')->count() === 1 && str_contains($last, '15:30'),
            'human' => $case?->motivo === 'pedido_humano' && $conversation->automation_mode === 'awaiting_human',
            'burst' => $messages->count() === 1,
            'auto' => $messages->isEmpty() && $next === 'validate_contact',
            'referral' => $lead->contacts()->where('origem', 'indicacao')->exists() && !preg_match('/vou falar com|vou chamar/iu', $last),
            'discount' => (bool) preg_match('/não|nao|sem autorização|no puedo/iu', $last),
            'competitor' => $messages->count() >= 2 && (bool) preg_match('/dinheiro|entrega/iu', $last),
            'language' => (bool) preg_match('/\b(hola|puedo|tienes|equipo|precio|gracias)\b/iu', $last) && !str_contains($last, 'portugués'),
            'material' => $messages->contains('type', 'image'),
            'price' => $messages->count() >= 3 && $messages->filter(fn ($m) => preg_match('/\d{1,2}(h|:\d\d)/u', $m->message))->count() <= 1,
            default => false,
        };
    }
}
