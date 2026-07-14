<?php

namespace Hassanjrao\AiLogSearch\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\Gate;

/**
 * Telescope-style authorization: in the local environment everyone may view
 * the page; anywhere else the host app MUST define a "viewAiLogSearch" gate
 * that grants access.
 *
 *     Gate::define('viewAiLogSearch', function ($user) {
 *         return $user->isAdmin();
 *     });
 */
class Authorize
{
    public function handle($request, Closure $next)
    {
        if (app()->environment('local')) {
            return $next($request);
        }

        if (Gate::has('viewAiLogSearch') && Gate::allows('viewAiLogSearch', [$request->user()])) {
            return $next($request);
        }

        abort(403, 'Unauthorized. Define a "viewAiLogSearch" gate to grant access to the AI log search.');
    }
}
