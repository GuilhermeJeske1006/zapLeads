<?php

namespace App\Livewire\Simulator;

use App\Services\Tenancy\TenantContext;
use App\Models\Empresa;
use App\Services\Prospecting\OutreachException;
use App\Services\Simulator\CompanyJourney;
use App\Services\Simulator\ConversationSuite;
use App\Services\Simulator\ProspectingSimulator;
use App\Services\Simulator\SimulatorLog;
use Closure;
use Livewire\Component;

/** The prospecting simulator: set up a fictitious lead, send the first message and answer as the prospect. */
class SimulatorPanel extends Component
{
    /** @var array<string, string> */
    public array $profile = [];

    /** @var array<string, string> */
    public array $lead = [];

    public bool $agenda = true;

    public ?int $channelId = null;

    public ?string $leadId = null;

    /** @var array<int, string> draft id => text under edit */
    public array $textos = [];

    /** @var array<int, string> draft id => chosen angle */
    public array $angulos = [];

    public string $resposta = '';

    public string $perfilNome = '';

    public int $esperaSegundos = 0;

    public ?string $conversa = null;

    /** @var list<array{tipo: string, dados: array<string, string>}> */
    public array $eventos = [];

    public ?string $erro = null;

    public function mount(): void
    {
        $empresa = $this->empresa();

        $this->channelId = $empresa->whatsappChannels()->prospecting()->orderByDesc('is_default')->orderBy('id')->value('id');
        foreach (ProspectingSimulator::PROFILE_FIELDS as $field) {
            $this->profile[$field] = (string) $empresa->{$field};
        }
        [$this->esperaSegundos] = $empresa->replyDelayRangeSeconds();
        $this->lead = [
            'nome'       => 'Negócio Exemplo',
            'cidade'     => (string) $empresa->cidade,
            'segmento'   => '',
            'resumo'     => '',
            'decisor'    => '',
            'gancho'     => '',
            'dor'        => '',
            'estrategia' => 'direto',
        ];

        // Start from the best lead the empresa has: a made-up segment would not fit what it sells.
        $best = $empresa->leads()->whereIn('source', ['internet', 'manual'])->orderByDesc('lead_score')->first();
        if ($best) {
            $this->leadId = (string) $best->id;
            $this->updatedLeadId($this->leadId);
        }
    }

    /** Fills the form with a real lead's data. Its phone is never copied. */
    public function updatedLeadId(?string $id): void
    {
        $lead = $id ? $this->empresa()->leads()->find($id) : null;
        if (!$lead) {
            return;
        }

        $this->lead = [
            'nome'       => $lead->nome,
            'cidade'     => (string) $lead->municipio(),
            'segmento'   => (string) ($lead->dossie['segmento'] ?? ''),
            'resumo'     => (string) ($lead->dossie['resumo'] ?? ''),
            'decisor'    => (string) $lead->decisor_nome,
            'gancho'     => (string) ($lead->ai_insights['gancho'] ?? ''),
            'dor'        => (string) ($lead->ai_insights['dor_provavel'] ?? ''),
            'estrategia' => $lead->estrategia ?: 'direto',
        ];
    }

    public function iniciar(ProspectingSimulator $simulator): void
    {
        $this->validate([
            'lead.nome'       => 'required|string|max:120',
            'lead.estrategia' => 'required|in:direto,pedir_indicacao',
            'lead.*'          => 'nullable|string|max:500',
            'profile.*'       => 'nullable|string|max:2000',
        ]);

        $this->reset('textos', 'angulos', 'resposta', 'perfilNome', 'conversa', 'eventos');
        $this->act(fn (Empresa $empresa) => $simulator->start($empresa, $this->profile, $this->lead, $this->agenda, $this->channelId));
    }

    public function escolherAngulo(int $draftId, string $angulo, string $mensagem): void
    {
        $this->angulos[$draftId] = $angulo;
        $this->textos[$draftId] = $mensagem;
    }

    public function enviar(ProspectingSimulator $simulator, int $draftId): void
    {
        $texto = (string) ($this->textos[$draftId] ?? '');
        $this->act(fn (Empresa $empresa) => $simulator->approve($empresa->id, $draftId, $texto, $this->angulos[$draftId] ?? null));
        $this->conversa = null;
    }

    public function pular(ProspectingSimulator $simulator, int $draftId): void
    {
        $this->act(fn (Empresa $empresa) => $simulator->skip($empresa->id, $draftId));
    }

    public function tentarDeNovo(ProspectingSimulator $simulator, int $draftId): void
    {
        $this->act(fn (Empresa $empresa) => $simulator->retry($empresa->id, $draftId));
    }

    /** @param ?string $texto a ready-made answer; otherwise what was typed */
    public function responder(ProspectingSimulator $simulator, ?string $texto = null): void
    {
        $texto = trim($texto ?? $this->resposta);
        if ($texto === '' || $this->conversa === null) {
            return;
        }

        $this->resposta = '';
        $this->act(fn (Empresa $empresa) => $simulator->reply($empresa->id, $this->conversa, mb_substr($texto, 0, 1000), trim($this->perfilNome)));
    }

    /**
     * Sends a client message honoring the configured wait window: when esperaSegundos > 0, the
     * message is stored without firing the bot immediately so multi-message bursts and typing
     * pauses can be simulated before triggering responderPendente().
     */
    public function enviarComoCliente(ProspectingSimulator $simulator, ?string $texto = null): void
    {
        $texto = trim($texto ?? $this->resposta);
        if ($texto === '' || $this->conversa === null) {
            return;
        }

        $delay = max(0, min(600, (int) $this->esperaSegundos));
        $this->esperaSegundos = $delay;
        $this->resposta = '';
        $this->act(fn (Empresa $empresa) => $simulator->reply(
            $empresa->id,
            $this->conversa,
            mb_substr($texto, 0, 1000),
            trim($this->perfilNome),
            autoReply: $delay === 0,
        ));

        if ($delay > 0) {
            $this->dispatch('simulator-lead-sent', seconds: $delay);
        }
    }

    public function responderPendente(ProspectingSimulator $simulator): void
    {
        if ($this->conversa === null) {
            return;
        }

        $this->act(fn (Empresa $empresa) => $simulator->triggerPendingReply($empresa->id, $this->conversa));
    }

    public function devolverAoRobo(ProspectingSimulator $simulator): void
    {
        if ($this->conversa === null) {
            return;
        }

        $this->act(fn (Empresa $empresa) => $simulator->returnToBot($empresa->id, $this->conversa, replyPending: true));
    }

    public function semResposta(ProspectingSimulator $simulator): void
    {
        $this->act(function (Empresa $empresa) use ($simulator) {
            if (!$simulator->advanceFollowUp($empresa->id)) {
                $this->erro = __('simulator.no_follow_up');
            }
        });
    }

    public function executarTeste(ConversationSuite $suite, string $key): array
    {
        abort_unless(config('simulator.enabled') && isset(ConversationSuite::CASES[$key]), 404);
        set_time_limit(240);
        try {
            return $suite->run($this->empresa(), $key, $this->channelId);
        } catch (\Throwable $error) {
            report($error);

            return ['ok' => false, 'error' => true, 'messages' => [], 'cost' => null];
        }
    }

    public function avancarJornada(CompanyJourney $journey, string $step): void
    {
        $this->act(fn (Empresa $empresa) => $journey->advance($empresa->id, $step));
    }

    public function recomecar(ProspectingSimulator $simulator): void
    {
        $simulator->reset($this->empresa()->id);
        $this->reset('textos', 'angulos', 'resposta', 'perfilNome', 'conversa', 'eventos', 'erro');
    }

    public function render(ProspectingSimulator $simulator)
    {
        $empresa = $this->empresa();
        $estado = $simulator->snapshot($empresa->id);

        foreach ($estado['drafts'] ?? [] as $draft) {
            if ($draft['status'] === 'draft' && !isset($this->textos[$draft['id']])) {
                $this->textos[$draft['id']] = (string) $draft['texto'];
                $this->angulos[$draft['id']] = (string) $draft['angulo'];
            }
        }

        $conversas = collect($estado['conversations'] ?? []);
        if (!$conversas->contains('telefone', $this->conversa)) {
            $this->conversa = $conversas->last()['telefone'] ?? null;
        }

        return view('livewire.simulator.simulator-panel', [
            'estado' => $estado,
            'channels' => $empresa->whatsappChannels()->prospecting()->get(['id', 'nome', 'assistente_nome']),
            'empresaNome' => $empresa->nome,
            'next' => $estado ? app(CompanyJourney::class)->next($estado['progress']) : null,
            'checks' => app(CompanyJourney::class)->checks($empresa),
            'ativa'  => $conversas->firstWhere('telefone', $this->conversa),
            'leads'  => $empresa->leads()->orderByDesc('lead_score')->orderBy('id')->limit(50)->get(['id', 'nome']),
        ]);
    }

    private function empresa(): Empresa
    {
        return app(TenantContext::class)->empresa() ?? auth()->user()->resolvedEmpresa() ?? abort(403);
    }

    /** Runs a simulator action: AI calls take a while, and what it logged goes to the event list. */
    private function act(Closure $action): void
    {
        $this->erro = null;
        set_time_limit(180);

        try {
            $action($this->empresa());
        } catch (OutreachException $e) {
            $this->erro = __($e->messageKey());
        } catch (\Throwable $e) {
            report($e);
            $this->erro = __('simulator.failed', ['erro' => $e->getMessage()]);
        } finally {
            $this->eventos = array_slice([...app(SimulatorLog::class)->flush(), ...$this->eventos], 0, 30);
        }
    }
}
