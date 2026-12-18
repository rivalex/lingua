<?php

declare(strict_types=1);

namespace Rivalex\Lingua\Routing;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\UrlGenerator;
use Rivalex\Lingua\Support\InstalledLocales;

/**
 * Rewrites the path of a URL generated for a `Route::lingua()` route.
 *
 * `route('courses')` is built from the localized variant, whose URI carries the default
 * locale's slug: this swaps in the current locale's slug and, with `hide_default_locale`,
 * drops the default locale segment. Every other path is returned unchanged.
 */
final class LocalizedPathFormatter
{
    /**
     * Characters Laravel's route URL generator leaves unencoded in a parameter value.
     *
     * @var array<string, string>
     */
    private const UNENCODED = [
        '%2F' => '/',
        '%40' => '@',
        '%3A' => ':',
        '%3B' => ';',
        '%2C' => ',',
        '%3D' => '=',
        '%2B' => '+',
        '%21' => '!',
        '%2A' => '*',
        '%7C' => '|',
    ];

    public function __construct(
        private readonly InstalledLocales $installed,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * Compose the formatter with the one the application had already set on the generator.
     */
    public static function install(UrlGenerator $url, Container $container): void
    {
        $previous = $url->pathFormatter();

        $url->formatPathUsing(
            static fn (string $path, ?Route $route = null): string => $container->make(self::class)($previous($path, $route), $route),
        );
    }

    public function __invoke(string $path, ?Route $route): string
    {
        $lingua = $route?->getAction('lingua');

        if ($route === null || ! is_array($lingua) || ($lingua['variant'] ?? null) !== 'localized') {
            return $path;
        }

        $locale = explode('/', ltrim($path, '/'), 2)[0];
        $slugs = $lingua['slugs'] ?? null;

        if (is_array($slugs) && is_string($slugs[$locale] ?? null)) {
            $path = $this->translate($path, $route, $locale, $slugs[$locale]);
        }

        $default = $this->installed->default() ?? (string) $this->config->get('lingua.default_locale', 'en');

        if ($locale === $default && $this->config->get('lingua.routes.localized.hide_default_locale', false)) {
            return '/'.(explode('/', ltrim($path, '/'), 2)[1] ?? '');
        }

        return $path;
    }

    /**
     * Fill the `{parameter}` placeholders of a URI with the given values.
     *
     * @param  array<string, mixed>  $parameters
     */
    public function fill(string $uri, array $parameters): string
    {
        $filled = preg_replace_callback('#(/?)\{(\w+)\??\}#', static function (array $match) use ($parameters): string {
            $value = $parameters[$match[2]] ?? null;

            if (! is_scalar($value) || (string) $value === '') {
                return '';
            }

            return $match[1].strtr(rawurlencode((string) $value), self::UNENCODED);
        }, $uri);

        return (string) $filled;
    }

    /**
     * The path of the same route and parameters under the locale's own slug.
     */
    private function translate(string $path, Route $route, string $locale, string $uri): string
    {
        // Bind a copy: the route may be the one handling the current request.
        $bound = clone $route;
        $bound->bind(Request::create($path));

        $parameters = $bound->originalParameters();

        if (($parameters['locale'] ?? null) !== $locale) {
            return $path;
        }

        unset($parameters['locale']);

        return '/'.$locale.'/'.$this->fill($uri, $parameters);
    }
}
