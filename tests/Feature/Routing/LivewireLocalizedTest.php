<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Rivalex\Lingua\Models\Language;
use Rivalex\Lingua\Routing\LocalizedRequest;
use Rivalex\Lingua\Tests\Fixtures\LocaleProbeComponent;

beforeEach(function (): void {
    View::addNamespace('linguatest', __DIR__.'/../Security/fixtures');
    config(['livewire.component_layout' => 'linguatest::test-layout']);

    Language::factory()->create(['code' => 'it', 'regional' => 'it_IT', 'name' => 'Italian', 'native' => 'Italiano']);

    Route::lingua(['middleware' => 'web'], function (): void {
        Route::livewire('probe', LocaleProbeComponent::class);
    });

    Route::middleware('web')->group(function (): void {
        Route::livewire('plain-probe', LocaleProbeComponent::class);
    });
});

/**
 * Loads a page, then posts a Livewire update for its component while the session says `en`.
 *
 * @param  array<string, string>  $headers
 * @param  Closure|null  $beforeUpdate  Runs after the page request state is reset, before the update.
 */
function livewireUpdateHtml(string $page, array $headers = [], ?Closure $beforeUpdate = null): string
{
    $html = test()->get($page)->assertOk()->getContent();

    preg_match('/wire:snapshot="([^"]*)"/', (string) $html, $matches);
    $snapshot = html_entity_decode($matches[1] ?? '', ENT_QUOTES);

    // The page request changed the locale of this application instance: the update is a new request.
    app()->setLocale('en');
    app()->forgetInstance(LocalizedRequest::class);

    if ($beforeUpdate !== null) {
        $beforeUpdate();
    }

    $response = test()
        ->withSession([config('lingua.session_variable') => 'en'])
        ->postJson(app('livewire')->getUpdateUri(), [
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => [],
                'calls' => [['method' => 'ping', 'params' => [], 'metadata' => []]],
            ]],
        ], ['X-Livewire' => '1', ...$headers])
        ->assertOk();

    return (string) $response->json('components.0.effects.html');
}

describe('persistent middleware', function (): void {
    it('renders an update in the locale of the localized page, not of the session', function (): void {
        expect(livewireUpdateHtml('/it/probe'))->toContain('locale:it');
    });

    it('records the page request during an update', function (): void {
        // Livewire restores the page locale from the snapshot on its own: the middleware is
        // proven by the state it alone sets, the localized request used by the URL helpers.
        livewireUpdateHtml('/it/probe');

        expect(app(LocalizedRequest::class)->isLocalized())->toBeTrue()
            ->and(app(LocalizedRequest::class)->locale())->toBe('it');
    });

    it('never redirects an update, even where the page request would be redirected', function (): void {
        config(['lingua.routes.localized.hide_default_locale' => true]);

        // The page is served on the unprefixed variant; the replayed request is then
        // redirectable (unprefixed, GET, default locale shown) once the option is off.
        $html = livewireUpdateHtml('/probe', [], fn () => config(['lingua.routes.localized.hide_default_locale' => false]));

        expect($html)->toContain('locale:en');
    });

    it('renders an update of a page outside Route::lingua() in the session locale', function (): void {
        expect(livewireUpdateHtml('/plain-probe'))->toContain('locale:en');
    });

    it('does not prefix the update route', function (): void {
        $uri = app('livewire')->getUpdateUri();

        expect($uri)->not->toContain('{locale}')
            ->and($uri)->not->toMatch('#^/?(en|it)/#');
    });
});

describe('page query string', function (): void {
    it('takes the query string from a referer with the same path', function (): void {
        livewireUpdateHtml('/it/probe', ['Referer' => 'http://localhost/it/probe?tab=2']);

        expect(app(LocalizedRequest::class)->query())->toBe('tab=2');
    });

    it('drops the query string when the referer path differs', function (): void {
        livewireUpdateHtml('/it/probe', ['Referer' => 'http://localhost/it/other?tab=2']);

        expect(app(LocalizedRequest::class)->query())->toBeNull();
    });
});

describe('session during an update', function (): void {
    it('keeps the session locale chosen elsewhere', function (): void {
        // The page was loaded on /it; the visitor then chose `en` in another tab.
        livewireUpdateHtml('/it/probe');

        expect(session(config('lingua.session_variable')))->toBe('en');
    });
});
