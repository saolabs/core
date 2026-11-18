<?php

namespace Saola\Core\Routing;

use Illuminate\Http\Request;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;

/**
 * Route name → context, and the URL rule of href() (docs/CONTEXT_DOMAINS_AND_HREF_PLAN_2026-11-18.md §2.5).
 *
 * The context of a route is read from its name: a context's routes are named under its `as` (`web.study.show`), so
 * this also covers contexts declared `'spa' => false`, which never reach the SPA table.
 *
 * Octane: the index is built once, on first use after the routes are pushed, and never changes; it holds nothing of a
 * request. The current context and host are read from the Request passed to url() on every call.
 */
class RouteIndex
{
    /** @var array<string, array{0: LaravelRoute, 1: ?string, 2: list<string>}>|null */
    private ?array $routes = null;

    /** @var array<string, list<string>> name without the context prefix → full names */
    private array $short = [];

    /** @var array<string, string> context `as` → slug, longest first */
    private array $prefixes = [];

    public function url(string $name, array $params = [], array $options = [], ?Request $request = null): string
    {
        $this->build();
        $request = $request?->route() ? $request : null; // a console/queue "request" has no route: treat as none
        $current = $this->currentContext($request, $options);
        $full = $this->resolve($name, $current, $request !== null || isset($options['context']));
        [$route, $target, $targetHosts] = $this->routes[$full];

        $contexts = Registry::getContexts();
        $host = $request ? strtolower($request->getHost()) : null;

        $sameHost = $targetHosts === [] || in_array($host, $targetHosts, true);
        if ($request && $target === $current && $sameHost && empty($options['absolute'])) {
            return $this->path($route, $params, $host);
        }

        $primary = null;
        if ($targetHosts !== []) {
            $use = in_array($host, $targetHosts, true) ? $host : $targetHosts[0];
        } elseif ($host !== null && ! isset(ContextHosts::table($contexts)[$host])) {
            $use = $host;
        } else {
            $primary = $this->primary();
            $use = $primary['host'];
        }

        $scheme = $primary['scheme'] ?? $request?->getScheme() ?? (parse_url((string) config('app.url'), PHP_URL_SCHEME) ?: 'https');
        // The current host keeps the request's port; another host takes the primary URL's port, else the request's
        // (dev: app.localhost:8099 next to localhost:8099).
        // Only a non-default port is carried (http :80 must not become https :80).
        $requestPort = $request && ! in_array((int) $request->getPort(), [80, 443], true) ? $request->getPort() : null;
        $port = $use === $host ? $requestPort : ($primary['port'] ?? $requestPort);
        $default = $scheme === 'https' ? 443 : 80;

        return $scheme.'://'.$use.($port && (int) $port !== $default ? ':'.$port : '').$this->path($route, $params, $use);
    }

    /**
     * What the client's href() needs on a page of $context (plan §2.7): routes of the other contexts it may link to,
     * per their links rule ($viewer: the signed-in user of a private bootstrap, null for a public one), the contexts
     * involved with their hosts, and the primary origin. Include a page route here when its host list overrides the
     * context's, so the client can use the override alongside its existing SPA route.
     *
     * @return array{context: string, links: array<string, array{0: string, 1: string, 2?: list<string>}>, contexts: array<string, array{as: string, hosts: list<string>}>, primary: string}
     */
    public function clientLinks(string $context, ?\Illuminate\Contracts\Auth\Authenticatable $viewer = null): array
    {
        $this->build();
        $declared = Registry::getContexts();
        $allowed = [];
        foreach ($declared as $slug => $declaration) {
            if ($slug === $context) {
                continue;
            }
            $rule = $declaration->getLinksRule();
            $allowed[$slug] = $rule === 'public'
                || (str_starts_with($rule, 'ability:') && $viewer !== null
                    && \Illuminate\Support\Facades\Gate::forUser($viewer)->allows(substr($rule, 8)));
        }

        $links = [];
        foreach ($this->routes as $name => [$route, $slug, $hosts]) {
            if ($slug === null) {
                continue;
            }
            $overridesHosts = $hosts !== $declared[$slug]->getHosts();
            if (($allowed[$slug] ?? false) || ($slug === $context && $overridesHosts)) {
                $link = [$slug, '/'.ltrim($route->uri(), '/')];
                if ($overridesHosts) {
                    $link[] = $hosts;
                }
                $links[$name] = $link;
            }
        }
        ksort($links);

        $contexts = [];
        foreach ($declared as $slug => $declaration) {
            // This page, the linked contexts, and every host owner (the client must know which hosts are claimed).
            if ($slug === $context || ($allowed[$slug] ?? false) || $declaration->getHosts() !== []) {
                $contexts[$slug] = ['as' => (string) ($declaration->as ?? $slug), 'hosts' => $declaration->getHosts()];
            }
        }
        $primary = $this->primary();

        return [
            'context' => $context,
            'links' => $links,
            'contexts' => $contexts,
            'primary' => ($primary['scheme'] ?? (parse_url((string) config('app.url'), PHP_URL_SCHEME) ?: 'https')).'://'
                .$primary['host'].($primary['port'] ? ':'.$primary['port'] : ''),
        ];
    }

    private function build(): void
    {
        if ($this->routes !== null) {
            return;
        }
        $contexts = Registry::getContexts();
        foreach ($contexts as $slug => $context) {
            $as = (string) ($context->as ?? '');
            if ($as !== '') {
                $this->prefixes[$as] = $slug;
            }
        }
        uksort($this->prefixes, fn ($a, $b) => strlen($b) <=> strlen($a));

        $this->routes = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $name = $route->getName();
            if ($name === null || isset($this->routes[$name])) {
                continue;
            }
            $context = null;
            foreach ($this->prefixes as $as => $slug) {
                if (str_starts_with($name, $as.'.')) {
                    $context = $slug;
                    $this->short[substr($name, strlen($as) + 1)][] = $name;
                    break;
                }
            }
            $hosts = ContextHosts::forRoute($route) ?? ($context === null ? [] : $contexts[$context]->getHosts());
            $this->routes[$name] = [$route, $context, $hosts];
        }
    }

    private function currentContext(?Request $request, array $options): ?string
    {
        $name = $request?->route()?->getName();
        if ($name !== null && isset($this->routes[$name])) {
            return $this->routes[$name][1];
        }
        if ($request) {
            $owner = ContextHosts::table(Registry::getContexts())[strtolower($request->getHost())] ?? null;
            if ($owner !== null) {
                return $owner;
            }
        }

        return $options['context'] ?? null;
    }

    private function resolve(string $name, ?string $current, bool $hasContext): string
    {
        if (isset($this->routes[$name])) {
            return $name;
        }
        $as = $current !== null ? array_search($current, $this->prefixes, true) : false;
        if ($as !== false && isset($this->routes["{$as}.{$name}"])) {
            return "{$as}.{$name}";
        }
        if (! $hasContext) {
            throw new HrefException("href(«{$name}»): no request and no 'context' option, so only full route names are accepted.");
        }
        $matches = $this->short[$name] ?? [];
        if (count($matches) === 1) {
            return $matches[0];
        }
        if ($matches !== []) {
            throw new HrefException("href(«{$name}») is ambiguous: ".implode(', ', $matches).'. Use the full name.');
        }
        throw new HrefException("href(«{$name}»): route not defined.");
    }

    /** Path + query through Laravel's generator (same encoding, `{opt?}`, extra keys → query). */
    private function path(LaravelRoute $route, array $params, ?string $host): string
    {
        if (str_contains((string) $route->getDomain(), '{'.ContextHosts::PARAMETER.'}')) {
            $params[ContextHosts::PARAMETER] = $host;
        }

        return app('url')->toRoute($route, $params, false);
    }

    /** @return array{host: string, port: ?int, scheme: ?string} `sao.primary_host`, else the host of APP_URL. */
    private function primary(): array
    {
        $value = (string) (config('sao.primary_host') ?: config('app.url') ?: 'localhost');
        $parts = parse_url(str_contains($value, '://') ? $value : '//'.$value) ?: [];

        return ['host' => strtolower($parts['host'] ?? 'localhost'), 'port' => $parts['port'] ?? null, 'scheme' => $parts['scheme'] ?? null];
    }
}
