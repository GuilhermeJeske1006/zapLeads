<?php

namespace App\Services\WhatsApp;

use App\Models\Empresa;
use App\Models\WhatsAppChannel;
use App\Services\Autopilot\IncidentService;
use App\Services\ChannelHealthService;
use App\Services\WhatsApp\Contracts\WhatsAppProvider;
use App\Support\Phone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * A channel's WuzAPI instance: creating it and linking the number (QR code or pairing code),
 * keeping its link state from webhooks, the screen and the hourly sync, and unlinking it.
 * Each instance has its own token and webhook signing key, kept encrypted on the channel.
 */
class ChannelLinker
{
    /** Disconnections the session does not recover from on its own: the user must reconnect. */
    public const NEEDS_RECONNECT = ['logged_out', 'temporary_ban', 'client_outdated', 'qr_timeout'];

    public function __construct(
        private readonly WhatsAppProvider $provider,
        private readonly ChannelHealthService $health,
    ) {}

    /**
     * Creates the instance and the channel, and starts the session that shows the QR code.
     * The first channel that can send becomes the default.
     *
     * @throws WuzapiException
     */
    public function connect(
        Empresa $empresa,
        string $nome,
        int $limiteDiario,
        bool $isDefault,
        ?int $agentId = null,
        ?string $handoffWhatsapp = null,
        string $funcao = WhatsAppChannel::FUNCAO_COMERCIAL,
        ?string $assistenteNome = null,
    ): WhatsAppChannel
    {
        $token = Str::random(48);
        $hmacKey = Str::random(64);
        $account = $this->provider->createAccount("falabs-e{$empresa->id}-" . Str::lower(Str::random(8)), $token, $hmacKey);

        $channel = $this->createChannel($empresa, $isDefault, [
            'agent_id'                 => $agentId,
            'funcao'                   => $funcao,
            'assistente_nome'          => $assistenteNome,
            'provider_account_id'      => $account['id'],
            'provider_token'           => $token,
            'webhook_hmac_key'         => $hmacKey,
            'status'                   => 'initializing',
            'nome'                     => $nome,
            'handoff_whatsapp'         => $handoffWhatsapp,
            'limite_diario_prospeccao' => $limiteDiario,
        ]);

        $this->provider->connect($channel);

        return $channel;
    }

    /**
     * An instance created outside the app (e.g. on the WuzAPI dashboard), found by its token:
     * its webhook now points here, signed with a new key.
     *
     * @throws WuzapiException
     * @throws InvalidArgumentException when no instance has the token, or a channel already uses it
     */
    public function import(Empresa $empresa, string $token, string $nome, bool $isDefault, string $funcao = WhatsAppChannel::FUNCAO_COMERCIAL): WhatsAppChannel
    {
        if (!in_array($funcao, WhatsAppChannel::FUNCOES, true)) {
            throw new InvalidArgumentException('Unknown channel role. Use comercial, suporte or vendas.');
        }
        $account = $this->provider instanceof WuzapiProvider ? $this->provider->findAccountByToken($token) : null;
        if (!$account || empty($account['id'])) {
            throw new InvalidArgumentException('No WuzAPI instance has this token');
        }
        if (WhatsAppChannel::where('provider', WhatsAppChannel::PROVIDER_WUZAPI)->where('provider_account_id', (string) $account['id'])->exists()) {
            throw new InvalidArgumentException("WuzAPI instance {$account['id']} is already a channel");
        }

        $hmacKey = Str::random(64);
        $channel = $this->createChannel($empresa, $isDefault, [
            'funcao'              => $funcao,
            'provider_account_id' => (string) $account['id'],
            'provider_token'      => $token,
            'webhook_hmac_key'    => $hmacKey,
            'nome'                => $nome,
        ]);

        $this->provider->configureWebhook($channel, $hmacKey);
        $this->provider->connect($channel);
        $this->refresh($channel);

        return $channel;
    }

    /**
     * Reads the instance's state: whether the phone is linked, the current QR code.
     *
     * @param ?string $reason why it changed, from the webhook event that triggered the read
     * @return array{connected: bool, loggedIn: bool, qrCodeUrl: ?string, phone: ?string}
     */
    public function refresh(WhatsAppChannel $channel, ?string $reason = null): array
    {
        $account = $this->provider->getAccount($channel);
        $this->apply($channel, $account, $reason);

        return $account;
    }

    /**
     * The instance's state on its channel, in the screen's words: ready (linked and connected),
     * qr_ready, initializing or disconnected (with why, when known). A temporary ban pauses
     * prospecting: the number was sending like a machine.
     *
     * @param array{connected: bool, loggedIn: bool, qrCodeUrl: ?string, phone: ?string} $account
     */
    public function apply(WhatsAppChannel $channel, array $account, ?string $reason = null): void
    {
        $status = match (true) {
            $account['loggedIn'] && $account['connected'] => 'ready',
            !$account['loggedIn'] && $account['qrCodeUrl'] !== null => 'qr_ready',
            $account['connected'] && !$account['loggedIn'] => 'initializing',
            default => 'disconnected',
        };

        if ($status === 'ready' && $channel->status !== 'ready') {
            $channel->last_connected_at = now();
        }

        $channel->status = $status;
        $channel->disconnect_reason = match (true) {
            $status === 'ready' => null,
            $reason !== null => $reason,
            $status === 'disconnected' => $channel->disconnect_reason,
            default => null,
        };
        if ($account['phone']) {
            if ($channel->numero !== $account['phone']) {
                $channel->profile_name = null;
                Cache::forget("whatsapp-profile:{$channel->id}");
            }
            $channel->numero = $account['phone'];
        }
        $channel->save();

        if ($reason === 'temporary_ban') {
            $this->health->pause($channel, 'temporary_ban');
        }

        $empresa = $channel->empresa;
        if ($empresa) {
            $incidents = app(IncidentService::class);
            if ($status === 'ready') {
                $incidents->resolve($empresa, "channel:{$channel->id}");
            } elseif ($status === 'disconnected' && in_array($channel->disconnect_reason, self::NEEDS_RECONNECT, true) && $empresa->piloto_ativo) {
                $incident = $incidents->open($empresa, "channel:{$channel->id}", [
                    'channel_id' => $channel->id,
                    'reason' => $channel->disconnect_reason,
                ], 'critical');
                $incidents->alert($empresa, $incident);
            }
        }
    }

    /** Starts the session again: a lost link gets a new QR code. */
    public function reconnect(WhatsAppChannel $channel): void
    {
        $this->provider->connect($channel);
        $this->refresh($channel);
    }

    /** @throws InvalidArgumentException when $phone can't be read */
    public function requestPairingCode(WhatsAppChannel $channel, string $phone): string
    {
        $e164 = Phone::canonical($phone, $channel->empresa?->country ?? 'BR')
            ?? throw new InvalidArgumentException('Unreadable phone for the pairing code');

        return $this->provider->requestPairingCode($channel, $e164);
    }

    /** Unlinks the phone; reconnecting asks for a new QR code. */
    public function disconnect(WhatsAppChannel $channel): void
    {
        $this->provider->logoutAccount($channel);
        $channel->update(['status' => 'disconnected', 'disconnect_reason' => 'logged_out']);
    }

    /** Deletes the instance on WuzAPI, then the channel. Conversations keep their history. */
    public function remove(WhatsAppChannel $channel): void
    {
        if ($channel->provider === WhatsAppChannel::PROVIDER_WUZAPI && $channel->provider_account_id) {
            try {
                $this->provider->deleteAccount($channel);
            } catch (WuzapiException $e) {
                if ($e->errorCode !== 'not_found') {
                    throw $e;
                }
            }
        }

        $channel->delete();
    }

    /**
     * Reads every linked channel's instance, in case a webhook was missed.
     *
     * @return ?int channels read, null without a WuzAPI server configured
     */
    public function syncAll(): ?int
    {
        if (!config('services.wuzapi.base_url')) {
            return null;
        }

        $read = 0;
        WhatsAppChannel::where('provider', WhatsAppChannel::PROVIDER_WUZAPI)->whereNotNull('provider_account_id')
            ->each(function (WhatsAppChannel $channel) use (&$read) {
                try {
                    $this->refresh($channel);
                    $read++;
                    if ($channel->ativo
                        && $channel->last_connected_at !== null
                        && $channel->status === 'disconnected'
                        && !in_array($channel->disconnect_reason, self::NEEDS_RECONNECT, true)) {
                        try {
                            $this->reconnect($channel);
                        } catch (WuzapiException $e) {
                            Log::warning('WuzAPI auto-reconnect failed', ['whatsapp_channel_id' => $channel->id, 'code' => $e->errorCode]);
                        }
                    }
                } catch (WuzapiException $e) {
                    Log::warning('WuzAPI instance not read', ['whatsapp_channel_id' => $channel->id, 'code' => $e->errorCode]);
                }
            });

        return $read;
    }

    /** @param array<string, mixed> $attributes */
    private function createChannel(Empresa $empresa, bool $isDefault, array $attributes): WhatsAppChannel
    {
        return DB::transaction(function () use ($empresa, $isDefault, $attributes) {
            $manual = in_array($attributes['funcao'] ?? null, WhatsAppChannel::FUNCOES_MANUAIS, true);
            $default = !$manual && ($isDefault || !$empresa->whatsappChannels()->sendable()->automatable()->exists());
            if ($default) {
                $empresa->whatsappChannels()->update(['is_default' => false]);
            }

            return WhatsAppChannel::create([
                'empresa_id' => $empresa->id,
                'provider'   => WhatsAppChannel::PROVIDER_WUZAPI,
                'is_default' => $default,
                'ativo'      => true,
                ...$attributes,
            ]);
        });
    }
}
