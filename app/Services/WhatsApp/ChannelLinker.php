<?php

namespace App\Services\WhatsApp;

use App\Models\Empresa;
use App\Models\WhatsAppChannel;
use App\Services\ChannelHealthService;
use App\Services\WhatsApp\Contracts\WhatsAppProvider;
use App\Support\Phone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * A channel's wuapi account: linking a number (QR code or pairing code), keeping its link state
 * from webhooks, the screen and the hourly sync, and unlinking it. Once linked, the number gets
 * the anti-ban pacing: cold outreach is what WhatsApp restricts.
 */
class ChannelLinker
{
    /** Disconnections the session does not recover from on its own: the user must reconnect. */
    public const NEEDS_RECONNECT = ['logged_out', 'connection_replaced', 'temporary_ban', 'client_outdated', 'link_timeout', 'qr_timeout'];

    public function __construct(
        private readonly WhatsAppProvider $provider,
        private readonly ChannelHealthService $health,
        private readonly ProxyLocationResolver $locations,
    ) {}

    /**
     * Creates the account (its proxy in the empresa's city) and the channel, waiting for the QR
     * code. The first channel that can send becomes the default.
     *
     * @param ?string $pairingPhone link by pairing code instead of QR code
     * @throws WuapiException
     * @throws InvalidArgumentException when $pairingPhone can't be read
     */
    public function connect(Empresa $empresa, string $nome, int $limiteDiario, bool $isDefault, ?string $pairingPhone = null): WhatsAppChannel
    {
        if ($pairingPhone !== null) {
            $pairingPhone = Phone::canonical($pairingPhone, $empresa->country ?? 'BR')
                ?? throw new InvalidArgumentException('Unreadable phone for the pairing code');
        }

        $account = $this->provider->createAccount($nome, $this->locations->for($empresa), $pairingPhone);

        try {
            return DB::transaction(function () use ($empresa, $nome, $limiteDiario, $isDefault, $account) {
                $default = $isDefault || !$empresa->whatsappChannels()->sendable()->exists();
                if ($default) {
                    $empresa->whatsappChannels()->update(['is_default' => false]);
                }

                return WhatsAppChannel::create([
                    'empresa_id'               => $empresa->id,
                    'provider'                 => WhatsAppChannel::PROVIDER_WUAPI,
                    'wuapi_account_id'         => (string) $account['id'],
                    'status'                   => $account['status'] ?? 'initializing',
                    'nome'                     => $nome,
                    'is_default'               => $default,
                    'ativo'                    => true,
                    'limite_diario_prospeccao' => $limiteDiario,
                ]);
            });
        } catch (\Throwable $e) {
            // An account nobody can see would keep a slot (and bill) on wuapi.
            rescue(fn () => $this->provider->deleteAccount((string) $account['id']), report: false);
            throw $e;
        }
    }

    /** @return array<string, mixed> the account as wuapi has it now (qrCodeUrl, pairingCode...) */
    public function refresh(WhatsAppChannel $channel): array
    {
        $account = $this->provider->getAccount($channel->wuapi_account_id);
        $this->apply($channel, $account);

        return $account;
    }

    /**
     * The account as last seen on its channel. Events arrive late and out of order: a snapshot
     * older than the one applied is ignored. A temporary ban pauses prospecting; a number that is
     * ready gets the pacing unless someone set it on wuapi.
     *
     * @param array<string, mixed> $account
     * @return bool whether it was applied
     */
    public function apply(WhatsAppChannel $channel, array $account): bool
    {
        $updatedAt = !empty($account['updatedAt']) ? Carbon::parse($account['updatedAt']) : null;
        if ($updatedAt && $channel->wuapi_updated_at && $updatedAt->lt($channel->wuapi_updated_at)) {
            return false;
        }

        $channel->fill([
            'status'            => isset($account['status']) ? mb_substr((string) $account['status'], 0, 20) : $channel->status,
            'disconnect_reason' => isset($account['disconnectReason']) ? mb_substr((string) $account['disconnectReason'], 0, 40) : null,
            'wuapi_updated_at'  => $updatedAt ?? $channel->wuapi_updated_at,
        ]);
        if (!empty($account['phone'])) {
            $channel->numero = Phone::canonical((string) $account['phone']) ?? (string) $account['phone'];
        }
        if (!empty($account['lastConnectedAt'])) {
            $channel->last_connected_at = Carbon::parse($account['lastConnectedAt']);
        }
        $channel->save();

        if ($channel->disconnect_reason === 'temporary_ban') {
            $this->health->pause($channel, 'temporary_ban');
        }

        if ($channel->status === 'ready' && !($account['pacing']['custom'] ?? false)) {
            $this->applyPacing($channel);
        }

        return true;
    }

    /** Restarts the session: a lost link gets a new QR code. */
    public function reconnect(WhatsAppChannel $channel): void
    {
        $this->apply($channel, $this->provider->reconnectAccount($channel->wuapi_account_id));
    }

    /** @return array{code: string, expiresAt: string} */
    public function requestPairingCode(WhatsAppChannel $channel, string $phone): array
    {
        $e164 = Phone::canonical($phone, $channel->empresa?->country ?? 'BR');
        if ($e164 === null) {
            throw new InvalidArgumentException('Unreadable phone for the pairing code');
        }

        return $this->provider->requestPairingCode($channel->wuapi_account_id, $e164);
    }

    /** Unlinks the phone (wuapi stops billing it); reconnecting asks for a new QR code. */
    public function disconnect(WhatsAppChannel $channel): void
    {
        $this->apply($channel, $this->provider->logoutAccount($channel->wuapi_account_id));
        $channel->update(['status' => 'disconnected', 'disconnect_reason' => 'logged_out']);
    }

    /** Deletes the account on wuapi, then the channel. Conversations keep their history. */
    public function remove(WhatsAppChannel $channel): void
    {
        if ($channel->provider === WhatsAppChannel::PROVIDER_WUAPI && $channel->wuapi_account_id) {
            try {
                $this->provider->deleteAccount($channel->wuapi_account_id);
            } catch (WuapiException $e) {
                if ($e->errorCode !== 'not_found') {
                    throw $e;
                }
            }
        }

        $channel->delete();
    }

    /**
     * Reads every linked channel's account, in case a webhook was missed.
     *
     * @return ?int channels read, null without an API key
     */
    public function syncAll(): ?int
    {
        if (!config('services.wuapi.key')) {
            return null;
        }

        $read = 0;
        WhatsAppChannel::where('provider', WhatsAppChannel::PROVIDER_WUAPI)->whereNotNull('wuapi_account_id')
            ->each(function (WhatsAppChannel $channel) use (&$read) {
                try {
                    $this->refresh($channel);
                    $read++;
                } catch (WuapiException $e) {
                    Log::warning('wuapi account not read', ['whatsapp_channel_id' => $channel->id, 'code' => $e->errorCode]);
                }
            });

        return $read;
    }

    /** A failure is only logged: the next state change or sync tries again. */
    private function applyPacing(WhatsAppChannel $channel): void
    {
        $pacing = config('services.wuapi.pacing');
        if (!$pacing['messages_per_minute'] && !$pacing['first_contact_per_minute'] && !$pacing['typing']) {
            return; // every protection off: wuapi's default
        }

        try {
            $this->provider->updatePacing($channel->wuapi_account_id, [
                'messagesPerMinute'     => (int) $pacing['messages_per_minute'],
                'firstContactPerMinute' => (int) $pacing['first_contact_per_minute'],
                'typing'                => ['enabled' => (bool) $pacing['typing']],
            ]);
        } catch (WuapiException $e) {
            Log::warning('wuapi pacing not set', ['whatsapp_channel_id' => $channel->id, 'code' => $e->errorCode]);
        }
    }
}
