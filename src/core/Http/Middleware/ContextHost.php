<?php

namespace Saola\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Saola\Core\Routing\ContextHosts;
use Saola\Core\Routing\Registry;

/**
 * Keeps a host that a context claims for that context (docs/CONTEXT_DOMAINS_AND_HREF_PLAN_2026-11-18.md §2.3).
 *
 * A route of a context without hosts matches every host, so `appdomain.vn/agents` would answer with a page of `web`.
 * This middleware sits on every context group as `ContextHost:<context>` (added by RouteMethods once any context
 * declares hosts) and answers 404 when the request's host belongs to another context, unless that context shares
 * this one (`'shares' => ['api']`) or the path is listed in `sao.host_shared_paths` (sign-in, bootstrap script…).
 *
 * Stateless: the host comes from the request, the table from the declarations made at boot. Safe under Octane.
 */
class ContextHost
{
    public function handle(Request $request, Closure $next, string $context)
    {
        $contexts = Registry::getContexts();
        $owner = ContextHosts::table($contexts)[strtolower($request->getHost())] ?? null;
        if ($owner === null || $owner === $context) {
            return $next($request);
        }
        if (in_array($context, $contexts[$owner]->getShares(), true)) {
            return $next($request);
        }
        $shared = config('sao.host_shared_paths', []);
        if ($shared && $request->is(...$shared)) {
            return $next($request);
        }
        abort(404);
    }
}
