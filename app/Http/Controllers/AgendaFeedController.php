<?php

namespace App\Http\Controllers;

use App\Models\Empresa;
use App\Models\Meeting;
use App\Services\Agenda\IcsCalendar;
use Illuminate\Http\Response;

/**
 * The agenda as a calendar the owner subscribes to from Google Calendar, Outlook or the phone.
 * Calendar apps can't log in: the secret in the URL is the credential (regenerated in /piloto).
 */
class AgendaFeedController extends Controller
{
    public function __invoke(string $token, IcsCalendar $ics): Response
    {
        $empresa = Empresa::where('agenda_token', $token)->firstOrFail();

        $meetings = $empresa->meetings()
            ->where('status', '!=', Meeting::CANCELLED)
            ->where('starts_at', '>=', now()->subDays(30))
            ->with('lead', 'seller')
            ->orderBy('starts_at')
            ->get();

        app()->setLocale($empresa->locale ?: 'pt_BR');

        return response($ics->render($meetings, "{$empresa->nome} - " . config('app.name')), 200, [
            'Content-Type'  => 'text/calendar; charset=utf-8',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }
}
