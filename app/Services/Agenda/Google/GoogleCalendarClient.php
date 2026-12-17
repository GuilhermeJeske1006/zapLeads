<?php

namespace App\Services\Agenda\Google;

use App\Models\CalendarConnection;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Google Calendar over its REST API: OAuth (offline access), free/busy, and events created with
 * a client-chosen id (the meeting's uuid without dashes), so a retry after a timeout finds the
 * event instead of creating a second one.
 */
class GoogleCalendarClient
{
    public const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    public const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';
    public const API = 'https://www.googleapis.com/calendar/v3';

    public const SCOPES = [
        'openid',
        'email',
        'https://www.googleapis.com/auth/calendar.events',
        'https://www.googleapis.com/auth/calendar.freebusy',
    ];

    /** Private extended property every event we create carries. */
    public const PROPERTY = 'zapleads_meeting_id';

    private const TIMEOUT = 10;

    public function configured(): bool
    {
        return filled(config('services.google_calendar.client_id'))
            && filled(config('services.google_calendar.client_secret'))
            && filled($this->redirect());
    }

    public function redirect(): string
    {
        return (string) (config('services.google_calendar.redirect') ?: route('agenda.google.callback'));
    }

    public function authUrl(string $state): string
    {
        return self::AUTH_URL . '?' . http_build_query([
            'client_id'              => config('services.google_calendar.client_id'),
            'redirect_uri'           => $this->redirect(),
            'response_type'          => 'code',
            'scope'                  => implode(' ', self::SCOPES),
            'access_type'            => 'offline',
            'prompt'                 => 'consent',
            'include_granted_scopes' => 'true',
            'state'                  => $state,
        ]);
    }

    /**
     * The code from the consent screen, traded for tokens.
     *
     * @return array{access_token: string, refresh_token: ?string, expires_at: CarbonImmutable, email: ?string, scopes: list<string>}
     */
    public function exchange(string $code): array
    {
        $response = $this->tokenRequest([
            'grant_type'   => 'authorization_code',
            'code'         => $code,
            'redirect_uri' => $this->redirect(),
        ]);

        return [
            'access_token'  => (string) $response['access_token'],
            'refresh_token' => $response['refresh_token'] ?? null,
            'expires_at'    => CarbonImmutable::now()->addSeconds(max(60, (int) ($response['expires_in'] ?? 3600)) - 30),
            'email'         => self::emailFromIdToken($response['id_token'] ?? null),
            'scopes'        => preg_split('/\s+/', trim((string) ($response['scope'] ?? ''))) ?: [],
        ];
    }

    /**
     * Busy periods of the connection's calendar between $from and $to.
     *
     * @return list<array{int, int}> [start, end) timestamps
     */
    public function freeBusy(CalendarConnection $connection, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $response = $this->send($connection, fn (PendingRequest $http) => $http->post(self::API . '/freeBusy', [
            'timeMin' => CarbonImmutable::instance($from)->utc()->toIso8601ZuluString(),
            'timeMax' => CarbonImmutable::instance($to)->utc()->toIso8601ZuluString(),
            'items'   => [['id' => $connection->calendar_id ?: 'primary']],
        ]));
        $this->ensure($response, 'freebusy');

        $calendar = collect($response->json('calendars') ?? [])->first();
        if (!is_array($calendar) || !empty($calendar['errors'])) {
            throw new CalendarException('freebusy_calendar');
        }

        return collect($calendar['busy'] ?? [])
            ->map(fn ($period) => [CarbonImmutable::parse($period['start'])->getTimestamp(), CarbonImmutable::parse($period['end'])->getTimestamp()])
            ->filter(fn ($period) => $period[1] > $period[0])
            ->values()->all();
    }

    /** The event we created for this meeting, or null. */
    public function find(CalendarConnection $connection, string $eventId): ?array
    {
        $response = $this->send($connection, fn (PendingRequest $http) => $http->get($this->eventsUrl($connection) . '/' . rawurlencode($eventId), [
            'conferenceDataVersion' => 1,
        ]));
        if (in_array($response->status(), [404, 410], true)) {
            return null;
        }
        $this->ensure($response, 'find');
        $event = $response->json();

        return ($event['status'] ?? null) === 'cancelled' ? null : $event;
    }

    /**
     * Creates the event; when an event with this id already exists (an earlier try got through)
     * it is returned instead. Throws CalendarException(ambiguous: true) when Google may have
     * created it without answering.
     */
    public function insert(CalendarConnection $connection, array $event): array
    {
        try {
            $response = $this->send($connection, fn (PendingRequest $http) => $http->post(
                $this->eventsUrl($connection) . '?' . http_build_query(['conferenceDataVersion' => 1, 'sendUpdates' => 'none']),
                $event,
            ));
        } catch (ConnectionException) {
            throw new CalendarException('timeout', ambiguous: true);
        }
        if ($response->status() === 409) {
            return $this->find($connection, (string) $event['id']) ?? throw new CalendarException('conflict');
        }
        if ($response->serverError()) {
            throw new CalendarException('server_error', ambiguous: true);
        }
        $this->ensure($response, 'insert');

        return $response->json();
    }

    /** Removes the event; one already gone is fine. */
    public function delete(CalendarConnection $connection, string $eventId): void
    {
        $response = $this->send($connection, fn (PendingRequest $http) => $http->delete(
            $this->eventsUrl($connection) . '/' . rawurlencode($eventId) . '?sendUpdates=none',
        ));
        if (!in_array($response->status(), [404, 410], true)) {
            $this->ensure($response, 'delete');
        }
    }

    /** Gives the access back to Google; a failure only means the user removes it in their account. */
    public function revoke(CalendarConnection $connection): void
    {
        $token = $connection->refresh_token ?: $connection->access_token;
        if (!$token) {
            return;
        }
        try {
            Http::asForm()->timeout(self::TIMEOUT)->post(self::REVOKE_URL, ['token' => $token]);
        } catch (\Throwable) {
            // Nothing else to do: the tokens are deleted on our side anyway.
        }
    }

    /** An event id Google accepts (base32hex, 5–1024 chars): the uuid's hex digits. */
    public static function eventId(string $uuid): string
    {
        return strtolower(str_replace('-', '', $uuid));
    }

    private function eventsUrl(CalendarConnection $connection): string
    {
        return self::API . '/calendars/' . rawurlencode($connection->calendar_id ?: 'primary') . '/events';
    }

    /** One call with a valid access token; a 401 refreshes it and tries once more. */
    private function send(CalendarConnection $connection, \Closure $call): Response
    {
        $response = $call(Http::withToken($this->accessToken($connection))->acceptJson()->timeout(self::TIMEOUT));
        if ($response->status() === 401) {
            $response = $call(Http::withToken($this->accessToken($connection, force: true))->acceptJson()->timeout(self::TIMEOUT));
        }

        return $response;
    }

    private function accessToken(CalendarConnection $connection, bool $force = false): string
    {
        if (!$force && $connection->access_token && $connection->token_expira_em?->isFuture()) {
            return $connection->access_token;
        }
        if (!$connection->refresh_token) {
            $connection->update(['status' => CalendarConnection::REVOGADO, 'ultimo_erro' => 'no_refresh_token']);
            throw new CalendarException('revoked');
        }

        try {
            $response = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $connection->refresh_token]);
        } catch (CalendarException $e) {
            if ($e->reason === 'invalid_grant') {
                // The user took the access away in their Google account.
                $connection->update(['status' => CalendarConnection::REVOGADO, 'ultimo_erro' => 'invalid_grant']);
                throw new CalendarException('revoked');
            }
            throw $e;
        }

        $connection->update([
            'access_token'    => $response['access_token'],
            'token_expira_em' => now()->addSeconds(max(60, (int) ($response['expires_in'] ?? 3600)) - 30),
        ]);

        return (string) $response['access_token'];
    }

    private function tokenRequest(array $params): array
    {
        try {
            $response = Http::asForm()->acceptJson()->timeout(self::TIMEOUT)->post(self::TOKEN_URL, $params + [
                'client_id'     => config('services.google_calendar.client_id'),
                'client_secret' => config('services.google_calendar.client_secret'),
            ]);
        } catch (ConnectionException) {
            throw new CalendarException('timeout');
        }
        if ($response->failed() || !$response->json('access_token')) {
            throw new CalendarException($response->json('error') === 'invalid_grant' ? 'invalid_grant' : 'token');
        }

        return $response->json();
    }

    private function ensure(Response $response, string $step): void
    {
        if ($response->successful()) {
            return;
        }
        if ($response->status() === 403 && str_contains((string) $response->body(), 'insufficient')) {
            throw new CalendarException('scope');
        }

        throw new CalendarException("{$step}_{$response->status()}");
    }

    /** The account's address, from the id token Google just handed us over TLS (not used for auth). */
    private static function emailFromIdToken(?string $idToken): ?string
    {
        $parts = explode('.', (string) $idToken);
        if (count($parts) !== 3) {
            return null;
        }
        $payload = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true);
        $email = is_array($payload) ? ($payload['email'] ?? null) : null;

        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? mb_substr($email, 0, 190) : null;
    }
}
