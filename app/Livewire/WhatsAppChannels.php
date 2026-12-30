<?php

namespace App\Livewire;

use App\Models\Agent;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Message;
use App\Models\WhatsAppChannel;
use App\Services\ChannelHealthService;
use App\Services\WhatsApp\ChannelDirectory;
use App\Services\WhatsApp\ChannelLinker;
use App\Services\WhatsApp\WhatsAppCloudProvider;
use App\Services\WhatsApp\WuzapiException;
use App\Support\Phone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The empresa's WhatsApp numbers. "Conectar WhatsApp" creates a WuzAPI instance and shows its QR
 * code (or a pairing code) until the phone links it; the list reconnects, disconnects and removes them.
 */
class WhatsAppChannels extends Component
{
    /** While linking, the instance is read again every few seconds: the QR code rotates. */
    public const LINKING_STATUSES = ['initializing', 'qr_ready', 'authenticating'];

    #[Locked]
    public int $empresaId;

    public bool $showForm = false;
    public bool $showCloudForm = false;
    #[Locked]
    public ?int $editingId = null;

    public string $nome = '';
    /** oficial (front desk, never prospects) or comercial (prospecting agent). */
    public string $funcao = WhatsAppChannel::FUNCAO_COMERCIAL;
    /** The assistant's name on this number ("Lia", "Caio"); empty = the company's sender identity. */
    public string $assistenteNome = '';
    public ?int $agentId = null;
    public string $handoffWhatsapp = '';
    public int $limiteDiario = 30;
    public bool $isDefault = false;
    public bool $usePairingCode = false;
    public string $pairingPhone = '';

    // Official WhatsApp Cloud API (Meta) opt-in channel form
    public string $cloudPhoneNumberId = '';
    public string $cloudAccessToken = '';
    public string $cloudNumero = '';

    /** The channel whose QR code (or pairing code) is on screen. */
    #[Locked]
    public ?int $linkingId = null;
    #[Locked]
    public ?string $qrCodeUrl = null;
    #[Locked]
    public ?string $pairingCode = null;
    /** A pairing code was asked for before the session was up: it is requested on the next read. */
    #[Locked]
    public bool $pairingPending = false;

    /** Only an existing legacy channel can keep its original role. */
    private function roles(): array
    {
        return $this->editingId && $this->channel($this->editingId)->isOfficial()
            ? [...WhatsAppChannel::FUNCOES, WhatsAppChannel::FUNCAO_OFICIAL]
            : WhatsAppChannel::FUNCOES;
    }

    protected function rules(): array
    {
        return [
            'nome'         => 'required|string|max:100',
            'funcao'       => ['required', Rule::in($this->roles())],
            'assistenteNome' => 'nullable|string|max:40',
            'limiteDiario' => 'required|integer|min:1|max:1000',
            'isDefault'    => 'boolean',
            'pairingPhone' => $this->usePairingCode && !$this->editingId ? 'required|string|max:32' : 'nullable',
        ];
    }

    public function abrirConexao(): void
    {
        $this->resetForm();
        $this->showForm = true;
    }

    public function abrirConexaoCloud(): void
    {
        $this->resetForm();
        $this->showCloudForm = true;
    }

    /** The number is only saved once Meta accepts the token for it. */
    public function conectarCloud(WhatsAppCloudProvider $cloud): void
    {
        $this->cloudPhoneNumberId = trim($this->cloudPhoneNumberId);
        $this->clearManualRouting();
        $this->validate([
            'nome'               => 'required|string|max:100',
            'cloudPhoneNumberId' => ['required', 'string', 'max:80', 'regex:/^\d+$/'],
            'cloudAccessToken'   => 'required|string|max:500',
            'cloudNumero'        => 'required|string|max:32',
            'funcao'             => ['required', Rule::in(WhatsAppChannel::FUNCOES)],
            'assistenteNome'     => 'nullable|string|max:40',
            'limiteDiario'       => 'required|integer|min:1|max:1000',
            'isDefault'          => 'boolean',
        ] + $this->routingValidationRules());

        // Inbound messages are routed by this id alone: it can't belong to two channels.
        if (WhatsAppChannel::where('provider', WhatsAppChannel::PROVIDER_CLOUD)->where('provider_account_id', $this->cloudPhoneNumberId)->exists()) {
            $this->addError('cloudPhoneNumberId', __('messages.whatsapp_cloud_duplicate'));
            return;
        }

        $empresa = Empresa::findOrFail($this->empresaId);
        $handoffWhatsapp = $this->resolveHandoffWhatsapp($empresa);
        if ($handoffWhatsapp === false) {
            return;
        }

        $channel = new WhatsAppChannel([
            'empresa_id'               => $this->empresaId,
            'agent_id'                 => $this->agentId,
            'provider'                 => WhatsAppChannel::PROVIDER_CLOUD,
            'provider_account_id'      => $this->cloudPhoneNumberId,
            'provider_token'           => trim($this->cloudAccessToken),
            'nome'                     => trim($this->nome),
            'funcao'                   => $this->funcao,
            'assistente_nome'          => $this->assistenteNomeValue(),
            'handoff_whatsapp'         => $handoffWhatsapp,
            'status'                   => 'ready',
            'ativo'                    => true,
            'last_connected_at'        => now(),
            'limite_diario_prospeccao' => $this->limiteDiario,
        ]);

        try {
            $account = $cloud->getAccount($channel);
        } catch (WuzapiException $e) {
            Log::warning('WhatsApp Cloud credentials refused', ['empresa_id' => $this->empresaId, 'code' => $e->errorCode, 'status' => $e->status]);
            $this->addError('cloudAccessToken', __('messages.whatsapp_cloud_invalid', ['code' => $e->errorCode]));
            return;
        }

        $channel->numero = Phone::canonical($account['phone'] ?? null, $empresa->country ?: 'BR')
            ?? Phone::canonical($this->cloudNumero, $empresa->country ?: 'BR');
        if ($channel->numero === null) {
            $this->addError('cloudNumero', __('messages.whatsapp_cloud_number_invalid'));
            return;
        }

        DB::transaction(function () use ($empresa, $channel) {
            $channel->is_default = !$channel->isManual()
                && ($this->isDefault || !$empresa->whatsappChannels()->sendable()->automatable()->exists());
            if ($channel->is_default) {
                $empresa->whatsappChannels()->update(['is_default' => false]);
            }
            $channel->save();
        });

        $this->resetForm();
        session()->flash('success', __('messages.whatsapp_cloud_connected'));
    }

    public function cancelar(): void
    {
        $this->resetForm();
    }

    /** Creates the WuzAPI instance and opens the panel with its QR code. */
    public function conectar(ChannelLinker $linker): void
    {
        $this->clearManualRouting();
        $this->validate($this->rules() + $this->routingValidationRules());

        $empresa = Empresa::findOrFail($this->empresaId);
        $handoffWhatsapp = $this->resolveHandoffWhatsapp($empresa);
        if ($handoffWhatsapp === false) {
            return;
        }

        $pairingPhone = $this->usePairingCode ? $this->pairingPhone : null;

        try {
            $channel = $linker->connect(
                $empresa,
                trim($this->nome),
                $this->limiteDiario,
                $this->isDefault,
                $this->agentId,
                $handoffWhatsapp,
                $this->funcao,
                $this->assistenteNomeValue(),
            );
        } catch (WuzapiException $e) {
            $this->flashFailure($e);
            return;
        }

        $this->resetForm();
        $this->linkingId = $channel->id;
        $this->pairingPhone = (string) $pairingPhone;
        $this->pairingPending = $pairingPhone !== null;
        $this->refreshLink($linker);
    }

    /** Polled while linking: the latest QR code, and the end when the phone links the number. */
    public function refreshLink(ChannelLinker $linker): void
    {
        $channel = $this->linkingChannel();
        if (!$channel) {
            $this->closeLink();
            return;
        }

        try {
            $account = $linker->refresh($channel);
        } catch (WuzapiException $e) {
            Log::warning('WuzAPI instance not read while linking', ['whatsapp_channel_id' => $channel->id, 'code' => $e->errorCode]);
            return; // the next poll tries again
        }

        if ($channel->status === 'ready') {
            session()->flash('success', __('messages.whatsapp_connect_done', ['numero' => $channel->numero, 'canal' => $channel->nome]));
            $this->closeLink();
            return;
        }

        $this->qrCodeUrl = $account['qrCodeUrl'];

        if ($this->pairingPending && $account['connected']) {
            $this->pedirCodigo($linker);
        }
    }

    /** A pairing code for the number being linked, for a phone that can't scan the QR code. */
    public function pedirCodigo(ChannelLinker $linker): void
    {
        $this->validate(['pairingPhone' => 'required|string|max:32']);

        $channel = $this->linkingChannel();
        if (!$channel) {
            return;
        }

        try {
            $this->pairingCode = $linker->requestPairingCode($channel, $this->pairingPhone) ?: null;
            $this->pairingPending = false;
        } catch (InvalidArgumentException) {
            $this->pairingPending = false;
            $this->addError('pairingPhone', __('messages.whatsapp_pairing_phone_invalid'));
        } catch (WuzapiException $e) {
            if ($e->errorCode === 'account_not_ready') {
                $this->pairingPending = true; // the session is still starting: asked again on the next read
                return;
            }
            $this->pairingPending = false;
            $e->errorCode === 'already_linked' ? $this->refreshLink($linker) : $this->flashFailure($e);
        }
    }

    /** The QR code expired or the link dropped for good: a new session and QR code. */
    public function gerarNovoQr(ChannelLinker $linker): void
    {
        $channel = $this->linkingChannel();
        if ($channel) {
            $this->reconnect($channel, $linker);
        }
    }

    public function reconectar(int $id, ChannelLinker $linker): void
    {
        $this->reconnect($this->linkedChannel($id), $linker);
    }

    public function desconectar(int $id, ChannelLinker $linker): void
    {
        $channel = $this->linkedChannel($id);

        try {
            $linker->disconnect($channel);
        } catch (WuzapiException $e) {
            $this->flashFailure($e);
            return;
        }

        if ($this->linkingId === $channel->id) {
            $this->closeLink();
        }
        session()->flash('success', __('messages.whatsapp_disconnected_done'));
    }

    public function remover(int $id, ChannelLinker $linker): void
    {
        $channel = $this->channel($id);

        if ($channel->isManual() && $this->hasHistory($channel)) {
            session()->flash('error', __('autonomy.manual_remove_history'));

            return;
        }

        if ($channel->provider === WhatsAppChannel::PROVIDER_CLOUD) {
            $channel->delete();
            session()->flash('success', __('messages.whatsapp_channel_removed'));

            return;
        }

        try {
            $linker->remove($channel);
        } catch (WuzapiException $e) {
            $this->flashFailure($e);
            return;
        }

        if ($this->linkingId === $id) {
            $this->closeLink();
        }
        session()->flash('success', __('messages.whatsapp_channel_removed'));
    }

    public function fecharVinculo(): void
    {
        $this->closeLink();
    }

    public function editar(int $id): void
    {
        $channel = $this->channel($id);

        $this->resetForm();
        $this->editingId = $channel->id;
        $this->nome = $channel->nome;
        $this->funcao = $channel->funcao ?: WhatsAppChannel::FUNCAO_COMERCIAL;
        $this->assistenteNome = (string) ($channel->assistente_nome ?? '');
        $this->limiteDiario = max(1, (int) $channel->limite_diario_prospeccao);
        $this->isDefault = $channel->is_default;
        $this->agentId = $channel->agent_id;
        $this->handoffWhatsapp = (string) ($channel->handoff_whatsapp ?? '');
        $this->showForm = true;
    }

    public function salvar(): void
    {
        $channel = $this->channel((int) $this->editingId);

        if ($channel->isManual() !== $this->manualRole() && $this->hasHistory($channel)) {
            $this->addError('funcao', __('autonomy.channel_role_history'));

            return;
        }

        $this->clearManualRouting();
        $this->validate($this->rules() + $this->routingValidationRules());
        $empresa = Empresa::findOrFail($this->empresaId);
        $handoffWhatsapp = $this->resolveHandoffWhatsapp($empresa);
        if ($handoffWhatsapp === false) {
            return;
        }

        DB::transaction(function () use ($channel, $handoffWhatsapp) {
            if ($this->isDefault) {
                WhatsAppChannel::where('empresa_id', $this->empresaId)->update(['is_default' => false]);
            }
            $channel->update([
                'agent_id'                 => $this->agentId,
                'handoff_whatsapp'         => $handoffWhatsapp,
                'nome'                     => trim($this->nome),
                'funcao'                   => $this->funcao,
                'assistente_nome'          => $this->assistenteNomeValue(),
                'limite_diario_prospeccao' => $this->limiteDiario,
                'is_default'               => $this->isDefault,
            ]);
        });

        $this->resetForm();
        session()->flash('success', __('messages.whatsapp_channel_saved'));
    }

    public function setDefault(int $id): void
    {
        $channel = $this->channel($id);

        if ($channel->isManual()) {
            return;
        }

        DB::transaction(function () use ($channel) {
            WhatsAppChannel::where('empresa_id', $this->empresaId)->update(['is_default' => false]);
            $channel->update(['is_default' => true]);
        });
    }

    /** Prospecting was paused on the number (ban, opt-outs): the user decides it can go on. */
    public function retomarProspeccao(int $id): void
    {
        $channel = $this->channel($id);

        if (!$channel->isCommercial()) {
            return;
        }

        app(ChannelHealthService::class)->resume($channel);
        session()->flash('success', __('messages.channel_resumed', ['canal' => $channel->nome]));
    }

    public function toggleAtivo(int $id): void
    {
        $channel = $this->channel($id);

        $channel->update(['ativo' => !$channel->ativo]);
    }

    public function render()
    {
        $channels = WhatsAppChannel::where('empresa_id', $this->empresaId)
            ->with('agent')
            ->orderByDesc('is_default')
            ->orderBy('nome')
            ->get();

        $linking = $this->linkingId ? $channels->firstWhere('id', $this->linkingId) : null;

        return view('livewire.whatsapp-channels', [
            'channels'  => $channels,
            'salesId'   => ChannelDirectory::manualByRole($channels)[WhatsAppChannel::FUNCAO_VENDAS]->id ?? null,
            'roles'     => $this->roles(),
            'manual'    => $this->manualRole(),
            'agents'    => !$this->manualRole() && ($this->showForm || $this->showCloudForm) ? Agent::where('empresa_id', $this->empresaId)
                ->whereIn('tipo', [Agent::TIPO_ATENDIMENTO, Agent::TIPO_PROSPECCAO])
                ->where(function ($query) {
                    $query->where(fn ($q) => $q->where('ativo', true)->whereNotNull('published_version_id'));
                    if ($this->editingId && $this->agentId) {
                        $query->orWhere('id', $this->agentId);
                    }
                })
                ->orderBy('nome')->get(['id', 'nome', 'tipo']) : collect(),
            'linking'   => $linking,
            'linkState' => $linking ? $this->linkState($linking) : null,
            'country'   => Empresa::find($this->empresaId)?->country ?: 'BR',
        ]);
    }

    /** waiting (keep polling), expired (offer a new QR code) or lost (dropped for another reason). */
    private function linkState(WhatsAppChannel $channel): string
    {
        return match (true) {
            in_array($channel->status, self::LINKING_STATUSES, true) => 'waiting',
            $channel->disconnect_reason === 'qr_timeout' => 'expired',
            $channel->status === 'disconnected' && !in_array($channel->disconnect_reason, ChannelLinker::NEEDS_RECONNECT, true) => 'waiting',
            default => 'lost',
        };
    }

    private function reconnect(WhatsAppChannel $channel, ChannelLinker $linker): void
    {
        try {
            $linker->reconnect($channel);
        } catch (WuzapiException $e) {
            $this->flashFailure($e);
            return;
        }

        $this->qrCodeUrl = $this->pairingCode = null;
        $this->pairingPending = false;
        $this->linkingId = $channel->id;
        $this->refreshLink($linker);
    }

    private function linkingChannel(): ?WhatsAppChannel
    {
        return $this->linkingId
            ? WhatsAppChannel::where('empresa_id', $this->empresaId)->where('provider', WhatsAppChannel::PROVIDER_WUZAPI)->find($this->linkingId)
            : null;
    }

    private function channel(int $id): WhatsAppChannel
    {
        return WhatsAppChannel::where('empresa_id', $this->empresaId)->findOrFail($id);
    }

    private function linkedChannel(int $id): WhatsAppChannel
    {
        return WhatsAppChannel::where('empresa_id', $this->empresaId)
            ->where('provider', WhatsAppChannel::PROVIDER_WUZAPI)
            ->whereNotNull('provider_account_id')
            ->findOrFail($id);
    }

    private function flashFailure(WuzapiException $e): void
    {
        Log::warning('WuzAPI refused a channel action', ['empresa_id' => $this->empresaId, 'code' => $e->errorCode, 'status' => $e->status]);

        session()->flash('error', __('messages.whatsapp_connect_failed', ['code' => $e->errorCode]));
    }

    private function closeLink(): void
    {
        $this->linkingId = null;
        $this->qrCodeUrl = $this->pairingCode = null;
        $this->pairingPending = false;
    }

    private function hasHistory(WhatsAppChannel $channel): bool
    {
        return Conversation::where('whatsapp_channel_id', $channel->id)->orWhere('channel_scope_id', $channel->id)->exists()
            || Message::where('whatsapp_channel_id', $channel->id)->exists();
    }

    private function manualRole(): bool
    {
        return in_array($this->funcao, WhatsAppChannel::FUNCOES_MANUAIS, true);
    }

    private function clearManualRouting(): void
    {
        if ($this->manualRole()) {
            $this->agentId = null;
            $this->handoffWhatsapp = '';
            $this->assistenteNome = '';
            $this->isDefault = false;
            $this->reset('limiteDiario');
        }
    }

    private function routingValidationRules(): array
    {
        return [
            'agentId' => ['nullable', 'integer', Rule::exists('agents', 'id')->where(
                fn ($query) => $query->where('empresa_id', $this->empresaId)->whereIn('tipo', [Agent::TIPO_ATENDIMENTO, Agent::TIPO_PROSPECCAO])
                    ->where('ativo', true)->whereNotNull('published_version_id'),
            )],
            'handoffWhatsapp' => 'nullable|string|max:32',
        ];
    }

    /** @return string|false|null canonical E.164, null when blank, false when invalid */
    private function resolveHandoffWhatsapp(Empresa $empresa): string|false|null
    {
        $raw = trim($this->handoffWhatsapp);
        if ($raw === '') {
            return null;
        }

        $canonical = Phone::canonical($raw, $empresa->country ?: 'BR');
        if ($canonical === null) {
            $this->addError('handoffWhatsapp', __('messages.whatsapp_channel_handoff_phone_invalid'));

            return false;
        }

        return $canonical;
    }

    private function assistenteNomeValue(): ?string
    {
        $nome = trim(preg_replace('/\s+/u', ' ', $this->assistenteNome) ?? '');

        return $nome === '' ? null : $nome;
    }

    private function resetForm(): void
    {
        $this->agentId = null;
        $this->handoffWhatsapp = '';
        $this->showForm = false;
        $this->showCloudForm = false;
        $this->editingId = null;
        $this->nome = '';
        $this->funcao = WhatsAppChannel::FUNCAO_COMERCIAL;
        $this->assistenteNome = '';
        $this->limiteDiario = 30;
        $this->isDefault = false;
        $this->usePairingCode = false;
        $this->pairingPhone = '';
        $this->cloudPhoneNumberId = '';
        $this->cloudAccessToken = '';
        $this->cloudNumero = '';
        $this->resetValidation();
    }
}
