<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Staff panel forms and tables refresh through Livewire, which skips the panel's
 * sign-in middleware. Load the signed-in person first, so region limits
 * (App\Support\Region) apply to those requests exactly as on a full page.
 */
class LoadPanelUser
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->hasHeader('X-Livewire')) {
            auth()->guard('web')->user();
        }

        return $next($request);
    }
}
