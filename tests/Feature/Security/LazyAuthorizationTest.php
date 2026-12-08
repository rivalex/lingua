<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Rivalex\Lingua\Models\Language;

/*
 * A lazy component is first rendered as a placeholder, then loaded by a __lazyLoad
 * request that carries the encoded mount params. Livewire skips the boot hooks while
 * loading, so the AuthorizesLingua trait must authorize in its call, updating and
 * rendering hooks too. Each test renders the real placeholder and posts to the real
 * Livewire update endpoint, the way a browser (or an attacker) would.
 */

beforeEach(function (): void {
    $this->originalEnvironment = app()->environment();
    app()['env'] = 'production';

    // Only user 1 may manage Lingua.
    Gate::define('manage-lingua', fn ($user = null) => $user !== null && $user->getAuthIdentifier() === 1);
});

afterEach(function (): void {
    app()['env'] = $this->originalEnvironment;
});

/**
 * Render a lazy component and return its placeholder snapshot and encoded mount params.
 *
 * @return array{snapshot: string, params: string}
 */
function lazyPlaceholder(string $component): array
{
    $html = Blade::render('<livewire:'.$component.' lazy />');

    // Match on the raw markup: decoding first would turn the JSON quotes into attribute delimiters.
    preg_match('/wire:snapshot="([^"]*)"/', $html, $snapshot);
    preg_match('/__lazyLoad\((?:&#039;|\')([^&\']*)(?:&#039;|\')\)/', $html, $params);

    expect($snapshot)->toHaveCount(2, 'The lazy placeholder carries a snapshot.')
        ->and($params)->toHaveCount(2, 'The lazy placeholder carries the encoded mount params.');

    return [
        'snapshot' => html_entity_decode($snapshot[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'params' => $params[1],
    ];
}

/**
 * Post a snapshot with calls and updates to the Livewire update endpoint.
 *
 * @param  array<int, array{method: string, params: array<int, mixed>, metadata?: object}>  $calls
 * @param  array<string, mixed>  $updates
 */
function postSnapshot(string $snapshot, array $calls = [], array $updates = []): TestResponse
{
    return test()->withSession(['_token' => 'lazy-token'])->postJson(Livewire::getUpdateUri(), [
        'components' => [[
            'snapshot' => $snapshot,
            'updates' => (object) $updates,
            'calls' => $calls,
        ]],
    ], ['X-Livewire' => 'true', 'X-CSRF-TOKEN' => 'lazy-token']);
}

/**
 * Build a Livewire method call.
 *
 * @param  array<int, mixed>  $params
 * @return array{method: string, params: array<int, mixed>, metadata: object}
 */
function livewireCall(string $method, array $params = []): array
{
    return ['method' => $method, 'params' => $params, 'metadata' => (object) []];
}

/**
 * Load a lazy placeholder the way the browser does.
 *
 * @param  array{snapshot: string, params: string}  $placeholder
 */
function loadLazy(array $placeholder): TestResponse
{
    return postSnapshot($placeholder['snapshot'], [livewireCall('__lazyLoad', [$placeholder['params']])]);
}

/**
 * Assert that a request was rejected without returning component data.
 */
function assertRejected(TestResponse $response): void
{
    expect($response->status())->toBeIn([403, 419])
        ->and($response->getContent())->not->toContain('snapshot');
}

test('loading a lazy component is forbidden for a denied user and accepted for an allowed one', function (string $component): void {
    $placeholder = lazyPlaceholder($component);

    $this->actingAs(new GenericUser(['id' => 2]));
    $denied = loadLazy($placeholder);
    $denied->assertForbidden();
    expect($denied->getContent())->not->toContain('snapshot');

    $this->actingAs(new GenericUser(['id' => 1]));
    loadLazy($placeholder)->assertOk();
})->with(['lingua::language.sort', 'lingua::language.table', 'lingua::languages']);

test('a lazy placeholder replayed with a method call is rejected and changes nothing', function (): void {
    Language::factory()->create(['code' => 'it', 'is_default' => false]);
    Language::factory()->create(['code' => 'fr', 'is_default' => false]);
    $before = Language::orderBy('id')->pluck('sort', 'id')->all();
    $first = (int) array_key_first($before);

    $placeholder = lazyPlaceholder('lingua::language.sort');
    $call = [livewireCall('updateLanguageOrder', [$first, 2])];

    $this->actingAs(new GenericUser(['id' => 2]));
    assertRejected(postSnapshot($placeholder['snapshot'], $call));

    $this->actingAs(new GenericUser(['id' => 1]));
    assertRejected(postSnapshot($placeholder['snapshot'], $call));

    expect(Language::orderBy('id')->pluck('sort', 'id')->all())->toBe($before);
});

test('a lazy placeholder replayed with a property update or with nothing is rejected', function (): void {
    $placeholder = lazyPlaceholder('lingua::language.table');

    foreach ([2, 1] as $userId) {
        $this->actingAs(new GenericUser(['id' => $userId]));

        assertRejected(postSnapshot($placeholder['snapshot'], [], ['search' => 'it']));
        assertRejected(postSnapshot($placeholder['snapshot']));
    }
});

test('a loaded lazy page component refuses the sync action to a denied user', function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    $loaded = loadLazy(lazyPlaceholder('lingua::languages'))->assertOk()->json('components.0.snapshot');

    $this->actingAs(new GenericUser(['id' => 2]));
    postSnapshot($loaded, [livewireCall('syncToDatabase')])->assertForbidden();

    $this->actingAs(new GenericUser(['id' => 1]));
    postSnapshot($loaded, [livewireCall('syncToDatabase')])->assertOk();
});

test('a loaded lazy component refuses a property update to a denied user', function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    $loaded = loadLazy(lazyPlaceholder('lingua::language.table'))->assertOk()->json('components.0.snapshot');

    $this->actingAs(new GenericUser(['id' => 2]));
    postSnapshot($loaded, [], ['search' => 'it'])->assertForbidden();

    $this->actingAs(new GenericUser(['id' => 1]));
    postSnapshot($loaded, [], ['search' => 'it'])->assertOk();
});
