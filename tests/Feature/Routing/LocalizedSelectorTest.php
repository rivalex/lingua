<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;
use Rivalex\Lingua\Facades\Lingua;
use Rivalex\Lingua\Livewire\HeadlessLanguageSelector;
use Rivalex\Lingua\Livewire\LanguageSelector;
use Rivalex\Lingua\Models\Language;
use Rivalex\Lingua\Models\Translation;
use Rivalex\Lingua\Routing\LocalizedRequest;
use Rivalex\Lingua\Tests\Fixtures\LocaleSwitchProbe;

beforeEach(function (): void {
    View::addNamespace('linguatest', __DIR__.'/../Security/fixtures');
    config(['livewire.component_layout' => 'linguatest::test-layout']);

    Language::factory()->create(['code' => 'it', 'regional' => 'it_IT', 'name' => 'Italian', 'native' => 'Italiano']);

    foreach (['courses' => ['courses', 'corsi'], 'course' => ['courses/{course}', 'corsi/{course}']] as $key => [$en, $it]) {
        Translation::factory()->core()->create([
            'group' => 'routes',
            'key' => $key,
            'type' => 'text',
            'text' => ['en' => $en, 'it' => $it],
        ]);
    }

    Route::lingua(['middleware' => 'web'], function (): void {
        Route::livewire(Lingua::transRoute('routes.course'), LanguageSelector::class)->name('course');
        Route::livewire('headless/{course}', HeadlessLanguageSelector::class)->name('headless');
    });

    Route::middleware('web')->group(function (): void {
        Route::livewire('plain/{course}', LanguageSelector::class);
        Route::livewire('plain-headless/{course}', HeadlessLanguageSelector::class);
    });

    app()->forgetScopedInstances();
});

/**
 * Loads a page that renders a selector, then posts the Livewire update that switches it to a locale.
 * Returns the redirect target of the update response (null when it does not redirect).
 *
 * @param  array<string, string>  $headers
 */
function selectorRedirect(string $page, string $locale, array $headers = []): ?string
{
    $html = test()->get($page)->assertOk()->getContent();

    preg_match('/wire:snapshot="([^"]*)"/', (string) $html, $matches);
    $snapshot = html_entity_decode($matches[1] ?? '', ENT_QUOTES);

    // The page request changed the locale of this application instance: the update is a new request.
    app()->setLocale('en');
    app()->forgetInstance(LocalizedRequest::class);

    $response = test()
        ->withSession([config('lingua.session_variable') => 'en'])
        ->postJson(app('livewire')->getUpdateUri(), [
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => [],
                'calls' => [['method' => 'changeLocale', 'params' => [$locale], 'metadata' => []]],
            ]],
        ], ['X-Livewire' => '1', ...$headers])
        ->assertOk();

    $redirect = $response->json('components.0.effects.redirect');

    return is_string($redirect) ? $redirect : null;
}

describe('on a localized page', function (): void {
    it('redirects LanguageSelector to the same page in the chosen locale', function (): void {
        expect(selectorRedirect('/it/corsi/5', 'en'))->toBe('/en/courses/5');
    });

    it('redirects HeadlessLanguageSelector to the same page in the chosen locale', function (): void {
        expect(selectorRedirect('/it/headless/5', 'en'))->toBe('/en/headless/5');
    });

    it('keeps the query string of the page', function (): void {
        expect(selectorRedirect('/it/corsi/5?tab=2', 'en', ['Referer' => 'http://localhost/it/corsi/5?tab=2']))
            ->toBe('/en/courses/5?tab=2');
    });

    it('translates the slug back to the other locale', function (): void {
        expect(selectorRedirect('/en/courses/5', 'it'))->toBe('/it/corsi/5');
    });

    it('stores the chosen locale in the session', function (): void {
        selectorRedirect('/it/corsi/5', 'en');

        expect(session(config('lingua.session_variable')))->toBe('en');
    });

    it('ignores an unknown locale', function (): void {
        expect(selectorRedirect('/it/corsi/5', 'xx_FAKE'))->toBeNull();
    });
});

describe('on a page outside Route::lingua()', function (): void {
    it('redirects LanguageSelector to the captured URL', function (): void {
        expect(selectorRedirect('/plain/5?x=1', 'it'))->toBe('/plain/5?x=1');
    });

    it('redirects HeadlessLanguageSelector to the captured URL', function (): void {
        expect(selectorRedirect('/plain-headless/5', 'it'))->toBe('/plain-headless/5');
    });

    it('ignores an unknown locale', function (): void {
        expect(selectorRedirect('/plain/5', 'xx_FAKE'))->toBeNull();
    });
});

describe('redirect host', function (): void {
    it('stays on a relative path whatever the referer says', function (string $referer): void {
        $redirect = selectorRedirect('/it/corsi/5', 'en', ['Referer' => $referer]);

        expect($redirect)->toBeString()
            ->and($redirect)->toStartWith('/en/courses/5')
            ->and($redirect)->not->toStartWith('//')
            ->and($redirect)->not->toContain('evil.example')
            ->and(parse_url((string) $redirect, PHP_URL_HOST))->toBeNull();
    })->with([
        'other host, same path' => ['http://evil.example/it/corsi/5?tab=2'],
        'protocol-relative path' => ['http://localhost//evil.example/it/corsi/5'],
        'userinfo host' => ['http://localhost@evil.example/it/corsi/5'],
        'scheme-less value' => ['//evil.example/it/corsi/5?tab=2'],
    ]);

    it('ignores a hostile currentUrl on a localized page', function (string $hostile): void {
        $this->get('/it/corsi/5')->assertOk();

        Livewire::test(LocaleSwitchProbe::class, ['url' => $hostile])
            ->call('changeLocale', 'en')
            ->assertRedirect('/en/courses/5');
    })->with([
        'absolute URL' => ['https://evil.example/x'],
        'protocol-relative' => ['//evil.example/x'],
    ]);

    it('falls back to the root for a hostile currentUrl outside Route::lingua()', function (): void {
        Livewire::test(LocaleSwitchProbe::class, ['url' => '//evil.example/x'])
            ->call('changeLocale', 'it')
            ->assertRedirect('/');
    });
});

describe('locale code', function (): void {
    it('stores the installed code whatever the letter case', function (): void {
        selectorRedirect('/plain/5', 'IT');

        expect(session(config('lingua.session_variable')))->toBe('it');
    });
});
