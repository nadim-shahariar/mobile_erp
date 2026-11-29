<?php

namespace App\Http\Middleware;

use App\Domain\Installation\InstallationState;
use Closure;
use Illuminate\Http\Request;

class PrepareInstallation
{
    public function handle(Request $request, Closure $next)
    {
        if (! config('installation.enabled')) {
            return $next($request);
        }
        $installed = app(InstallationState::class)->installed();
        if (! $installed) {
            config(['session.driver' => 'file', 'cache.default' => 'file', 'queue.default' => 'sync']);
            if (! $request->is('install', 'install/*', 'up')) {
                return redirect('/install');
            }
        } elseif ($request->is('install', 'install/*')) {
            return redirect('/login');
        }

        return $next($request);
    }
}
