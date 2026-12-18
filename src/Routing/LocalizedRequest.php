<?php

declare(strict_types=1);

namespace Rivalex\Lingua\Routing;

use Illuminate\Routing\Route;

/**
 * The page request of a localized route, recorded by the localizing middleware.
 *
 * Bound as a scoped instance: it holds the route, locale, path and query string of
 * the request being served, and resets between Octane requests and queue jobs.
 */
final class LocalizedRequest
{
    private ?Route $route = null;

    private ?string $locale = null;

    private ?string $path = null;

    private ?string $query = null;

    public function set(Route $route, string $locale, string $path, ?string $query): void
    {
        $this->route = $route;
        $this->locale = $locale;
        $this->path = $path;
        $this->query = $query;
    }

    public function route(): ?Route
    {
        return $this->route;
    }

    public function locale(): ?string
    {
        return $this->locale;
    }

    public function path(): ?string
    {
        return $this->path;
    }

    public function query(): ?string
    {
        return $this->query;
    }

    public function isLocalized(): bool
    {
        return $this->route !== null;
    }
}
