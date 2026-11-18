<?php

namespace Saola\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Saola\Core\Routing\ContextHosts;

/**
 * A context answering on several hosts is registered under the domain `{saolaHost}`. Laravel would pass that
 * parameter to every controller action as its first argument; it is dropped here, before the controller runs.
 */
class ForgetHostParameter
{
    public function handle(Request $request, Closure $next)
    {
        $request->route()?->forgetParameter(ContextHosts::PARAMETER);

        return $next($request);
    }
}
