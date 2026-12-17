<?php

namespace App\Http\Controllers;

use App\Models\CalendarConnection;
use App\Models\Empresa;
use App\Services\Agenda\Google\CalendarException;
use App\Services\Agenda\Google\GoogleCalendarBusy;
use App\Services\Agenda\Google\GoogleCalendarClient;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * /calendario/google: connects the empresa's own Google calendar, or one seller's, with offline
 * access. The state ties Google's answer to this session, empresa and seller.
 */
class GoogleCalendarController extends Controller
{
    private const SESSION = 'google_calendar_oauth';

    public function connect(Request $request, GoogleCalendarClient $google, TenantContext $tenants): RedirectResponse
    {
        $empresa = $this->empresa($request, $tenants);
        if (!$google->configured()) {
            return $this->back('error', __('calendar.google_not_configured'));
        }
        $sellerId = $request->integer('vendedor') ?: null;
        if ($sellerId !== null && !$empresa->sellers()->whereKey($sellerId)->exists()) {
            abort(404);
        }

        $state = Str::random(40);
        $request->session()->put(self::SESSION, ['state' => $state, 'empresa_id' => $empresa->id, 'seller_id' => $sellerId, 'at' => now()->getTimestamp()]);

        return redirect()->away($google->authUrl($state));
    }

    public function callback(Request $request, GoogleCalendarClient $google, TenantContext $tenants): RedirectResponse
    {
        $empresa = $this->empresa($request, $tenants);
        $pending = $request->session()->pull(self::SESSION);
        if (!is_array($pending) || !hash_equals((string) $pending['state'], (string) $request->query('state'))
            || (int) $pending['empresa_id'] !== (int) $empresa->id || now()->getTimestamp() - (int) $pending['at'] > 900) {
            return $this->back('error', __('calendar.google_state_invalid'));
        }
        if ($request->filled('error') || !$request->filled('code')) {
            return $this->back('error', __('calendar.google_denied'));
        }

        try {
            $tokens = $google->exchange((string) $request->query('code'));
        } catch (CalendarException) {
            return $this->back('error', __('calendar.google_failed'));
        }
        $missing = array_diff(['https://www.googleapis.com/auth/calendar.events', 'https://www.googleapis.com/auth/calendar.freebusy'], $tokens['scopes']);
        if ($tokens['scopes'] !== [''] && $tokens['scopes'] !== [] && $missing !== []) {
            return $this->back('error', __('calendar.google_scopes_missing'));
        }

        $sellerId = $pending['seller_id'] ? (int) $pending['seller_id'] : null;
        if ($sellerId !== null && !$empresa->sellers()->whereKey($sellerId)->exists()) {
            abort(404);
        }

        DB::transaction(function () use ($empresa, $sellerId, $tokens) {
            $existing = CalendarConnection::where('empresa_id', $empresa->id)->where('provedor', CalendarConnection::GOOGLE)
                ->when($sellerId, fn ($q) => $q->where('seller_id', $sellerId), fn ($q) => $q->whereNull('seller_id'))
                ->lockForUpdate()->get();
            $connection = $existing->first() ?? new CalendarConnection(['empresa_id' => $empresa->id, 'seller_id' => $sellerId]);
            $existing->skip(1)->each->delete();
            $connection->fill([
                'conta_email'     => $tokens['email'],
                'access_token'    => $tokens['access_token'],
                // Google sends a refresh token only on the first consent; keep the old one otherwise.
                'refresh_token'   => $tokens['refresh_token'] ?: $connection->refresh_token,
                'token_expira_em' => $tokens['expires_at'],
                'status'          => CalendarConnection::ATIVO,
                'ultimo_erro'     => null,
            ])->save();
            GoogleCalendarBusy::forget($connection);
        });

        return $this->back('success', __('calendar.google_connected'));
    }

    private function empresa(Request $request, TenantContext $tenants): Empresa
    {
        return $tenants->empresa() ?? $request->user()?->resolvedEmpresa() ?? abort(403);
    }

    private function back(string $type, string $message): RedirectResponse
    {
        return redirect()->to(route('agenda.index') . '#agenda-connections')->with("calendar_{$type}", $message);
    }
}
