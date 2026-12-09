<?php

declare(strict_types=1);

namespace Ipsocode\Scribe\Matching;

use Hypervel\Routing\Route;
use Hypervel\Support\Facades\Route as RouteFacade;
use Hypervel\Support\Str;
use Hypervel\Telescope\Telescope;
use Ipsocode\Scribe\Tools\RoutePatternMatcher;

class RouteMatcher implements RouteMatcherInterface
{
    /**
     * @param array<int, array<string, mixed>> $routeRules
     * @return array<int, MatchedRoute>
     */
    public function getRoutes(array $routeRules = []): array
    {
        return $this->getRoutesToBeDocumented($routeRules);
    }

    /**
     * @param array<int, array<string, mixed>> $routeRules
     * @return array<int, MatchedRoute>
     */
    private function getRoutesToBeDocumented(array $routeRules): array
    {
        $allRoutes = $this->getAllRoutes();

        $matchedRoutes = [];

        foreach ($routeRules as $routeRule) {
            $includes = $routeRule['include'] ?? [];

            foreach ($allRoutes as $route) {
                if ($this->shouldExcludeRoute($route, $routeRule)) {
                    continue;
                }

                if ($this->shouldIncludeRoute($route, $routeRule, $includes)) {
                    // A route matching several rules is documented once.
                    $matchedRoutes[spl_object_id($route)] ??= new MatchedRoute($route);
                }
            }
        }

        return array_values($matchedRoutes);
    }

    /**
     * @return array<int, Route>
     */
    private function getAllRoutes(): array
    {
        return RouteFacade::getRoutes()->getRoutes();
    }

    /**
     * @param array<string, mixed> $routeRule
     * @param array<int, string> $mustIncludes
     */
    private function shouldIncludeRoute(Route $route, array $routeRule, array $mustIncludes): bool
    {
        if (RoutePatternMatcher::matches($route, $mustIncludes)) {
            return true;
        }

        $domainsToMatch = $routeRule['match']['domains'] ?? [];
        $pathsToMatch = array_map(
            fn (string $prefix) => $prefix === '/' ? $prefix : ltrim($prefix, '/'),
            $routeRule['match']['prefixes'] ?? [],
        );

        return Str::is($domainsToMatch, $route->getDomain()) && Str::is($pathsToMatch, $route->uri());
    }

    /**
     * @param array<string, mixed> $routeRule
     */
    private function shouldExcludeRoute(Route $route, array $routeRule): bool
    {
        $excludes = $routeRule['exclude'] ?? [];

        // Exclude this package's routes.
        $excludes[] = 'scribe';
        $excludes[] = 'scribe.*';

        // Exclude the MCP server's path too, since its GET and DELETE routes have no name.
        // @phpstan-ignore hypervel.untypedConfigRead (any truthy value counts)
        if (config('scribe.mcp.enabled')) {
            $excludes[] = ltrim(config()->string('scribe.mcp.path'), '/');
        }

        // Exclude Telescope's routes when Telescope is installed.
        if (class_exists(Telescope::class)) {
            $excludes[] = 'telescope/*';
        }

        return RoutePatternMatcher::matches($route, $excludes);
    }
}
