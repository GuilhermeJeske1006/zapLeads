<?php

namespace App\Http\Controllers;

use App\Services\Autopilot\OperationHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OperationHealthController
{
    public function __invoke(Request $request, OperationHealth $health): JsonResponse
    {
        $token = (string) config('operations.health_token');
        abort_unless($token !== '' && hash_equals($token, (string) $request->bearerToken()), 404);

        try {
            $report = $health->report();
        } catch (\Throwable) {
            $report = ['healthy' => false, 'checks' => ['storage' => ['healthy' => false]]];
        }

        return response()->json($report, $report['healthy'] ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }
}
