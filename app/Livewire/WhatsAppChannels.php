<?php

namespace App\Livewire;

use App\Models\Empresa;
use App\Models\WhatsAppChannel;
use App\Services\ChannelHealthService;
use App\Services\WhatsApp\ChannelLinker;
use App\Services\WhatsApp\WuapiException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The empresa's WhatsApp numbers. "Conectar WhatsApp" creates a wuapi account and shows its QR code
 * (or a pairing code) until the phone links it; the list reconnects, disconnects and removes them.
 */
class WhatsAppChannels extends Component
{
    /** While linking, the account is read again every few seconds: the QR code rotates. */
    public const LINKING_STATUSES = ['initializing', 'qr_ready', 'authenticating'];

    #[Locked]
    public int $empresaId;

    public bool $showForm = false;
    #[Locked]
    public ?int $editingId = null;

    public string $nome = '';
    public int $limiteDiario = 30;
    public bool $isDefault = false;
    public bool $usePairingCode = false;
    public string $pairingPhone = '';

    /** The channel whose QR code (or pairing code) is on screen. */
    #[Locked]
    public ?int $linkingId = null;
    #[Locked]
    public ?string $qrCodeUrl = null;
    #[Locked]
    public ?string $pairingCode = null;
    #[Locked]
    public ?string $pairingCodeExpiresAt = null;

    protected function rules(): array
    {
        return [
            'nome'         => 'required|string|max:100',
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

    public function cancelar(): void
    {
        $this->resetForm();
    }

    /** Creates the wuapi account and opens the panel with its QR code. */
    public function conectar(ChannelLinker $linker): void
    {
        $this->validate();

        try {
            $channel = $linker->connect(
                Empresa::findOrFail($this->empresaId),
                trim($this->nome),
                $this->limiteDiario,
                $this->isDefault,
                $this->usePairingCode ? $this->pairingPhone : null,
            );
        } catch (InvalidArgumentException) {
            $this->addError('pairingPhone', __('messages.whatsapp_pairing_phone_invalid'));
            return;
        } catch (WuapiException $e) {
            $this->flashFailure($e);
            return;
        }

        $this->resetForm();
        $this->linkingId = $channel->id;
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
        } catch (WuapiException $e) {
            Log::warning('wuapi account not read while linking', ['whatsapp_channel_id' => $channel->id, 'code' => $e->errorCode]);
            return; // the next poll tries again
        }

        if ($channel->fresh()->status === 'ready') {
            session()->flash('success', __('messages.whatsapp_connect_done', ['numero' => $channel->fresh()->numero, 'canal' => $channel->nome]));
            $this->closeLink();
            return;
        }

        $this->qrCodeUrl = $account['qrCodeUrl'] ?? null;
        if (!empty($account['pairingCode'])) {
            $this->pairingCode = $account['pairingCode'];
            $this->pairingCodeExpiresAt = $account['pairingCodeExpiresAt'] ?? null;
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
            $code = $linker->requestPairingCode($channel, $this->pairingPhone);
        } catch (InvalidArgumentException) {
            $this->addError('pairingPhone', __('messages.whatsapp_pairing_phone_invalid'));
            return;
        } catch (WuapiException $e) {
            $e->errorCode === 'already_linked' ? $this->refreshLink($linker) : $this->flashFailure($e);
            return;
        }

        $this->pairingCode = $code['code'] ?? null;
        $this->pairingCodeExpiresAt = $code['expiresAt'] ?? null;
    }

    /** The link expired (15 minutes) or dropped for good: a new session and QR code. */
    public function gerarNovoQr(ChannelLinker $linker): void
    {
        $channel = $this->linkingChannel();
        if ($channel) {
            $this->reconnect($channel, $linker);
        }
    }

    public function reconectar(int $id, ChannelLinker $linker): void
    {
        $this->reconnect($this->wuapiChannel($id), $linker);
    }

    public function desconectar(int $id, ChannelLinker $linker): void
    {
        $channel = $this->wuapiChannel($id);

        try {
            $linker->disconnect($channel);
        } catch (WuapiException $e) {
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

        try {
            $linker->remove($channel);
        } catch (WuapiException $e) {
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
        $this->limiteDiario = $channel->limite_diario_prospeccao;
        $this->isDefault = $channel->is_default;
        $this->showForm = true;
    }

    public function salvar(): void
    {
        $this->validate();
        $channel = $this->channel((int) $this->editingId);

        DB::transaction(function () use ($channel) {
            if ($this->isDefault) {
                WhatsAppChannel::where('empresa_id', $this->empresaId)->update(['is_default' => false]);
            }
            $channel->update([
                'nome'                     => trim($this->nome),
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

        DB::transaction(function () use ($channel) {
            WhatsAppChannel::where('empresa_id', $this->empresaId)->update(['is_default' => false]);
            $channel->update(['is_default' => true]);
        });
    }

    /** Prospecting was paused on the number (ban, opt-outs): the user decides it can go on. */
    public function retomarProspeccao(int $id): void
    {
        $channel = $this->channel($id);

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
            ->orderByDesc('is_default')
            ->orderBy('nome')
            ->get();

        $linking = $this->linkingId ? $channels->firstWhere('id', $this->linkingId) : null;
        $empresa = Empresa::find($this->empresaId);

        return view('livewire.whatsapp-channels', [
            'channels'      => $channels,
            'linking'       => $linking,
            'linkState'     => $linking ? $this->linkState($linking) : null,
            'country'       => $empresa?->country ?: 'BR',
            'codeExpiresAt' => $this->pairingCodeExpiresAt
                ? Carbon::parse($this->pairingCodeExpiresAt)->setTimezone($empresa?->timezone ?: config('app.timezone'))
                : null,
        ]);
    }

    /** waiting (keep polling), expired (offer a new QR code) or lost (dropped for another reason). */
    private function linkState(WhatsAppChannel $channel): string
    {
        return match (true) {
            in_array($channel->status, self::LINKING_STATUSES, true) => 'waiting',
            in_array($channel->disconnect_reason, ['link_timeout', 'qr_timeout'], true) => 'expired',
            $channel->status === 'disconnected' && !in_array($channel->disconnect_reason, ChannelLinker::NEEDS_RECONNECT, true) => 'waiting',
            default => 'lost',
        };
    }

    private function reconnect(WhatsAppChannel $channel, ChannelLinker $linker): void
    {
        try {
            $linker->reconnect($channel);
        } catch (WuapiException $e) {
            $this->flashFailure($e);
            return;
        }

        $this->qrCodeUrl = $this->pairingCode = $this->pairingCodeExpiresAt = null;
        $this->linkingId = $channel->id;
        $this->refreshLink($linker);
    }

    private function linkingChannel(): ?WhatsAppChannel
    {
        return $this->linkingId
            ? WhatsAppChannel::where('empresa_id', $this->empresaId)->where('provider', WhatsAppChannel::PROVIDER_WUAPI)->find($this->linkingId)
            : null;
    }

    private function channel(int $id): WhatsAppChannel
    {
        return WhatsAppChannel::where('empresa_id', $this->empresaId)->findOrFail($id);
    }

    private function wuapiChannel(int $id): WhatsAppChannel
    {
        return WhatsAppChannel::where('empresa_id', $this->empresaId)
            ->where('provider', WhatsAppChannel::PROVIDER_WUAPI)
            ->whereNotNull('wuapi_account_id')
            ->findOrFail($id);
    }

    private function flashFailure(WuapiException $e): void
    {
        Log::warning('wuapi refused a channel action', ['empresa_id' => $this->empresaId, 'code' => $e->errorCode, 'status' => $e->status]);

        session()->flash('error', match (true) {
            $e->status === 402                              => __('messages.whatsapp_connect_plan_limit'),
            $e->errorCode === 'unsupported_proxy_location' => __('messages.whatsapp_connect_no_location'),
            default                                         => __('messages.whatsapp_connect_failed', ['code' => $e->errorCode ?? $e->status ?? '?']),
        });
    }

    private function closeLink(): void
    {
        $this->linkingId = null;
        $this->qrCodeUrl = $this->pairingCode = $this->pairingCodeExpiresAt = null;
    }

    private function resetForm(): void
    {
        $this->showForm = false;
        $this->editingId = null;
        $this->nome = '';
        $this->limiteDiario = 30;
        $this->isDefault = false;
        $this->usePairingCode = false;
        $this->pairingPhone = '';
        $this->resetValidation();
    }
}
