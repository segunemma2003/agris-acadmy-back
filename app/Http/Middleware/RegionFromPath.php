<?php

namespace App\Http\Middleware;

use App\Support\Region;
use Closure;
use Illuminate\Http\Request;

/**
 * Every API endpoint is also available per region: /api/uk/courses is
 * /api/courses for the UK, /api/ng/courses for the main site. The region is
 * taken out of the path before routing and passed on as the X-Region header,
 * so there is one set of routes. Without it, /api/... is the main site.
 */
class RegionFromPath
{
    public function handle(Request $request, Closure $next)
    {
        $pattern = '#^([^?]*?/api)/(' . implode('|', array_keys(Region::SITES)) . ')(?=[/?]|$)#i';

        if (preg_match($pattern, (string) $request->server->get('REQUEST_URI'), $m)) {
            if (Region::only() && Region::only() !== strtolower($m[2])) {
                return response()->json(['success' => false, 'message' => 'This region is served from another address.'], 404);
            }

            $server = $request->server->all();
            $server['REQUEST_URI'] = $m[1] . substr($server['REQUEST_URI'], strlen($m[0]));
            $server['HTTP_X_REGION'] = strtolower($m[2]);

            // Re-initialised so the already worked out path is dropped
            $request->initialize(
                $request->query->all(),
                $request->request->all(),
                $request->attributes->all(),
                $request->cookies->all(),
                $request->files->all(),
                $server,
                $request->getContent(),
            );
        }

        return $next($request);
    }
}
