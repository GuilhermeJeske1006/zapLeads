<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureOnboardingComplete
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return $next($request);
        }

        if ($user->isMasterAdmin() || $user->onboarding_completed_at || filled($user->resolvedEmpresa()?->nome)) {
            return $next($request);
        }

        return redirect()->route('onboarding.empresa');
    }
}
