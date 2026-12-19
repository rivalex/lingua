<?php

declare(strict_types=1);

/**
 * The localized routes options read from the environment.
 *
 * @param  array<string, string>  $env
 * @return array<string, mixed>
 */
function localizedRoutesConfig(array $env = []): array
{
    foreach ($env as $name => $value) {
        $_ENV[$name] = $_SERVER[$name] = $value;
    }

    try {
        $config = require __DIR__.'/../../../config/lingua.php';
    } finally {
        foreach (array_keys($env) as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }

    return $config['routes']['localized'];
}

it('keeps the defaults when the environment sets nothing', function (): void {
    expect(localizedRoutesConfig())->toBe([
        'hide_default_locale' => false,
        'accept_language' => true,
    ]);
});

it('reads both options from the environment', function (): void {
    expect(localizedRoutesConfig([
        'LINGUA_HIDE_DEFAULT_LOCALE' => 'true',
        'LINGUA_ACCEPT_LANGUAGE' => 'false',
    ]))->toBe([
        'hide_default_locale' => true,
        'accept_language' => false,
    ]);
});
