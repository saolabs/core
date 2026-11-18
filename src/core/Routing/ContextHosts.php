<?php

namespace Saola\Core\Routing;

use Illuminate\Routing\Route;

/**
 * Hosts a context (or module) answers on, declared as `'domain' => 'app.example.com'` or a list of hosts
 * (docs/CONTEXT_DOMAINS_AND_HREF_PLAN_2026-11-18.md §2.1–2.2). The first host is the canonical one.
 *
 * One host becomes the group's Laravel domain. A list becomes `{saolaHost}` constrained to exactly those hosts, so
 * every route is registered once (unique names, route:cache works); ForgetHostParameter keeps that parameter away
 * from controller actions.
 *
 * Pure functions over immutable declarations: nothing here depends on a request, so it is safe under Octane.
 */
final class ContextHosts
{
    public const PARAMETER = 'saolaHost';

    /**
     * The hosts of a declaration, lower-cased, without port or scheme, without duplicates, in order.
     *
     * @return list<string>
     */
    public static function normalize(mixed $domain): array
    {
        $hosts = [];
        foreach (is_array($domain) ? $domain : [$domain] as $value) {
            if (! is_string($value) || trim($value) === '') {
                continue;
            }
            $host = strtolower(trim($value));
            $host = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $host);   // «https://app.test» is a host too
            $host = preg_replace('#[/:].*$#', '', $host);                 // Laravel matches the host without port or path
            if ($host !== '' && ! in_array($host, $hosts, true)) {
                $hosts[] = $host;
            }
        }

        return $hosts;
    }

    /**
     * The Laravel group domain and its constraint: [domain, wheres]. [null, []] when the node has no host.
     *
     * @param  list<string>  $hosts
     * @return array{0: ?string, 1: array<string, string>}
     */
    public static function routeDomain(array $hosts): array
    {
        if ($hosts === []) {
            return [null, []];
        }
        if (count($hosts) === 1) {
            return [$hosts[0], []];
        }

        return ['{'.self::PARAMETER.'}', [self::PARAMETER => implode('|', array_map(fn (string $host) => preg_quote($host, '#'), $hosts))]];
    }

    /** @return list<string>|null Hosts fixed by the registered route, if any. */
    public static function forRoute(Route $route): ?array
    {
        $domain = $route->getDomain();
        if ($domain === null) {
            return null;
        }
        if (!str_contains($domain, '{')) {
            return self::normalize($domain);
        }
        if ($domain === '{'.self::PARAMETER.'}' && isset($route->wheres[self::PARAMETER])) {
            // Saola's host constraints are ordered lists of preg_quote()'d hostnames.
            $constraint = $route->wheres[self::PARAMETER];
            $hosts = self::normalize(array_map('stripslashes', explode('|', $constraint)));
            if (self::routeDomain($hosts) === [$domain, [self::PARAMETER => $constraint]]) {
                return $hosts;
            }
        }

        return null;
    }

    /**
     * Host → context slug for every context that declares hosts. Two contexts may not claim the same host.
     *
     * @param  array<string, Context>  $contexts
     * @return array<string, string>
     */
    public static function table(array $contexts): array
    {
        $table = [];
        foreach ($contexts as $slug => $context) {
            foreach ($context->getHosts() as $host) {
                if (isset($table[$host]) && $table[$host] !== $slug) {
                    throw new \LogicException("Host «{$host}» is claimed by both context «{$table[$host]}» and «{$slug}».");
                }
                $table[$host] = $slug;
            }
        }

        return $table;
    }
}
