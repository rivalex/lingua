<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Rivalex\Lingua\Facades\Lingua;
use Rivalex\Lingua\Models\Language;
use Rivalex\Lingua\Models\Translation;
use Rivalex\Lingua\Routing\LocalizedRequest;
use Rivalex\Lingua\Tests\Fixtures\LocaleProbeComponent;
use Rivalex\Lingua\Tests\Fixtures\LocalizedPageController;

/**
 * @param  array<string, string>  $text
 */
function seedUrlSlug(string $key, array $text): void
{
    Translation::factory()->core()->create([
        'group' => 'routes',
        'key' => $key,
        'type' => 'text',
        'text' => $text,
    ]);
}

beforeEach(function (): void {
    View::addNamespace('linguatest', __DIR__.'/../Security/fixtures');
    config(['livewire.component_layout' => 'linguatest::test-layout']);

    Language::factory()->create(['code' => 'it', 'regional' => 'it_IT', 'name' => 'Italian', 'native' => 'Italiano', 'direction' => 'ltr']);
    Language::factory()->create(['code' => 'ar', 'regional' => 'ar_SA', 'name' => 'Arabic', 'native' => 'العربية', 'direction' => 'rtl']);

    seedUrlSlug('courses', ['en' => 'courses', 'it' => 'corsi']);
    seedUrlSlug('course', ['en' => 'courses/{course}', 'it' => 'corsi/{course}']);

    Route::lingua(['middleware' => 'web'], function (): void {
        Route::get('about', [LocalizedPageController::class, 'show']);
        Route::get('items/{item}', [LocalizedPageController::class, 'item'])->name('items.show');
        Route::get(Lingua::transRoute('routes.courses'), [LocalizedPageController::class, 'show'])->name('courses');
        Route::livewire(Lingua::transRoute('routes.course'), LocaleProbeComponent::class)->name('course');
    });

    app()->forgetScopedInstances();
});

describe('localizedUrl', function (): void {
    it('keeps parameters and query string for another locale', function (): void {
        $this->get('/it/items/x?tab=2')->assertOk();

        expect(Lingua::localizedUrl('en'))->toBe('http://localhost/en/items/x?tab=2')
            ->and(Lingua::localizedUrl('ar'))->toBe('http://localhost/ar/items/x?tab=2');
    });

    it('defaults to the current locale and ignores a locale that is not installed', function (): void {
        $this->get('/it/about?x=1')->assertOk();

        expect(Lingua::localizedUrl())->toBe('http://localhost/it/about?x=1')
            ->and(Lingua::localizedUrl('zz'))->toBe('http://localhost/it/about?x=1')
            ->and(Lingua::localizedUrl('it_IT'))->toBe('http://localhost/it/about?x=1');
    });

    it('translates slugs both ways', function (): void {
        $this->get('/it/corsi/5')->assertOk();

        expect(Lingua::localizedUrl('en'))->toBe('http://localhost/en/courses/5')
            ->and(Lingua::localizedUrl('ar'))->toBe('http://localhost/ar/courses/5');

        $this->get('/en/courses/5')->assertOk();

        expect(Lingua::localizedUrl('it'))->toBe('http://localhost/it/corsi/5');
    });

    it('builds the URL of a given internal URL in another locale', function (): void {
        expect(Lingua::localizedUrl('it', '/en/courses/5'))->toBe('http://localhost/it/corsi/5')
            ->and(Lingua::localizedUrl('en', '/it/corsi/5?tab=2'))->toBe('http://localhost/en/courses/5?tab=2')
            ->and(Lingua::localizedUrl('en', '/it/about'))->toBe('http://localhost/en/about')
            ->and(Lingua::localizedUrl('it', '/about'))->toBe('http://localhost/it/about')
            ->and(Lingua::localizedUrl('it', '/courses'))->toBe('http://localhost/it/corsi')
            ->and(Lingua::localizedUrl('it', 'http://localhost/en/courses/5?a=b'))->toBe('http://localhost/it/corsi/5?a=b');
    });

    it('does not disturb the route handling the current request', function (): void {
        $this->get('/it/corsi/7')->assertOk();

        Lingua::localizedUrl('en', '/it/corsi/5');
        Lingua::nonLocalizedUrl('/it/corsi/5');

        expect(app('router')->current()->originalParameters())->toBe(['course' => '7'])
            ->and(Lingua::localizedUrl('en'))->toBe('http://localhost/en/courses/7');
    });

    it('uses the unprefixed default of the locale when the default locale is hidden', function (): void {
        config(['lingua.routes.localized.hide_default_locale' => true]);

        $this->get('/it/corsi/5')->assertOk();

        expect(Lingua::localizedUrl('en'))->toBe('http://localhost/courses/5')
            ->and(Lingua::localizedUrl('it'))->toBe('http://localhost/it/corsi/5');
    });

    it('returns an internal URL that matches no Lingua route unchanged', function (): void {
        expect(Lingua::localizedUrl('en', '/lingua/languages'))->toBe('/lingua/languages')
            ->and(Lingua::localizedUrl('en', '/nothing/here?x=1'))->toBe('/nothing/here?x=1')
            ->and(Lingua::nonLocalizedUrl('/lingua/languages'))->toBe('/lingua/languages');
    });

    it('returns the current URL outside a localized page', function (): void {
        expect(Lingua::localizedUrl('en'))->toBe(url()->full());
    });
});

describe('url safety', function (): void {
    it('never turns a URL on another host into a navigation target', function (string $url): void {
        // Not an internal path: neither echoed nor rewritten, the application root is returned.
        expect(Lingua::localizedUrl('en', $url))->toBe('http://localhost')
            ->and(Lingua::nonLocalizedUrl($url))->toBe('http://localhost');
    })->with([
        'scheme-relative host' => '//evil.com/x',
        'absolute external URL' => 'https://evil.com/it/about',
        'absolute external URL, no Lingua path' => 'https://evil.com/x',
        'user info trick' => 'http://localhost@evil.com/it/about',
        'backslash' => '/\\evil.com/it/about',
        'backslash after host' => 'https://evil.com\\@localhost/it/about',
        'script scheme' => 'javascript:alert(1)',
        'mail scheme' => 'mailto:x@evil.com',
        'triple slash' => '///evil.com/x',
        'no leading slash' => 'it/about',
        'control character' => "/it/about\r\nLocation: https://evil.com",
        'other port' => 'http://localhost:8080/it/about',
    ]);

    it('never builds a URL on another host from a parameter value', function (): void {
        Route::lingua(['middleware' => 'web'], function (): void {
            Route::get('files/{flavor}', [LocalizedPageController::class, 'flavor'])->where('flavor', '.*');
        });

        foreach (['https://evil.com', '//evil.com', '/evil.com'] as $value) {
            $url = Lingua::localizedUrl('en', '/it/files/'.$value);

            expect(parse_url($url, PHP_URL_HOST))->toBe('localhost')
                ->and($url)->toStartWith('http://localhost/en/files/');
        }
    });

    it('escapes every attribute of the hreflang links', function (): void {
        $this->get('/it/about?x='.rawurlencode('"><script>alert(1)</script>'))->assertOk();

        $html = Blade::render('<x-lingua::hreflang />');

        expect($html)->not->toContain('<script')
            ->and(substr_count($html, '<link '))->toBe(4);
    });
});

describe('nonLocalizedUrl', function (): void {
    it('is the unprefixed default slug with the query kept', function (): void {
        $this->get('/it/corsi/5?tab=2')->assertOk();

        expect(Lingua::nonLocalizedUrl())->toBe('http://localhost/courses/5?tab=2');

        $this->get('/it/about')->assertOk();

        expect(Lingua::nonLocalizedUrl())->toBe('http://localhost/about')
            ->and(Lingua::nonLocalizedUrl('/it/corsi/5'))->toBe('http://localhost/courses/5')
            ->and(Lingua::nonLocalizedUrl('/it/corsi'))->toBe('http://localhost/courses');
    });
});

describe('inside a Livewire update', function (): void {
    /**
     * Loads the page, then posts a Livewire update for its component, as the browser would.
     *
     * @param  array<string, string>  $headers
     */
    function localizedUrlsUpdate(string $page, array $headers = []): void
    {
        $html = test()->get($page)->assertOk()->getContent();

        preg_match('/wire:snapshot="([^"]*)"/', (string) $html, $matches);
        $snapshot = html_entity_decode($matches[1] ?? '', ENT_QUOTES);

        // The update is a new request: nothing of the page request is left.
        app()->setLocale('en');
        app()->forgetInstance(LocalizedRequest::class);

        test()
            ->postJson(app('livewire')->getUpdateUri(), [
                'components' => [[
                    'snapshot' => $snapshot,
                    'updates' => [],
                    'calls' => [['method' => 'ping', 'params' => [], 'metadata' => []]],
                ]],
            ], ['X-Livewire' => '1', ...$headers])
            ->assertOk();
    }

    it('keeps the query string of the referer', function (): void {
        localizedUrlsUpdate('/it/corsi/5?tab=2', ['Referer' => 'http://localhost/it/corsi/5?tab=2']);

        expect(Lingua::localizedUrl('en'))->toBe('http://localhost/en/courses/5?tab=2')
            ->and(Lingua::nonLocalizedUrl())->toBe('http://localhost/courses/5?tab=2');
    });

    it('drops the query string when the referer is another page', function (): void {
        localizedUrlsUpdate('/it/corsi/5?tab=2', ['Referer' => 'http://localhost/it/corsi/6?tab=2']);

        expect(Lingua::localizedUrl('en'))->toBe('http://localhost/en/courses/5');
    });
});

describe('locale data', function (): void {
    it('lists the supported locales in sort order', function (): void {
        Language::where('code', 'ar')->firstOrFail()->update(['sort' => 0]);
        app()->forgetScopedInstances();

        $codes = Lingua::localesOrder();

        expect($codes[0])->toBe('ar')
            ->and(array_keys(Lingua::supportedLocales()))->toBe($codes)
            ->and($codes)->toContain('en', 'it')
            ->and(Lingua::supportedLocales()['it']->native)->toBe('Italiano');
    });

    it('reports the current locale and its direction', function (): void {
        $this->get('/ar/about')->assertOk();

        expect(Lingua::currentLocale())->toBe('ar')
            ->and(Lingua::currentDirection())->toBe('rtl');

        $this->get('/it/about')->assertOk();

        expect(Lingua::currentLocale())->toBe('it')
            ->and(Lingua::currentDirection())->toBe('ltr');
    });

    it('reports ltr for a locale that is not installed', function (): void {
        app()->setLocale('zz');

        expect(Lingua::currentDirection())->toBe('ltr');
    });
});

describe('hreflang component', function (): void {
    it('renders one link per installed locale plus x-default on a localized page', function (): void {
        $this->get('/it/about')->assertOk();

        $html = Blade::render('<x-lingua::hreflang />');

        expect(substr_count($html, '<link rel="alternate"'))->toBe(4)
            ->and($html)->toContain('hreflang="en" href="http://localhost/en/about"')
            ->and($html)->toContain('hreflang="it" href="http://localhost/it/about"')
            ->and($html)->toContain('hreflang="ar" href="http://localhost/ar/about"')
            ->and($html)->toContain('hreflang="x-default" href="http://localhost/en/about"');
    });

    it('renders three links with en and it installed', function (): void {
        Language::where('code', 'ar')->firstOrFail()->delete();
        app()->forgetScopedInstances();

        $this->get('/it/about')->assertOk();

        $html = Blade::render('<x-lingua::hreflang />');

        expect(substr_count($html, '<link rel="alternate"'))->toBe(3)
            ->and($html)->toContain('hreflang="x-default"');
    });

    it('prints a valid language tag for an underscore code', function (): void {
        Language::factory()->create(['code' => 'pt_BR', 'regional' => 'pt_BR', 'name' => 'Portuguese (Brazil)', 'native' => 'Português (Brasil)', 'direction' => 'ltr']);
        app()->forgetScopedInstances();

        $this->get('/it/about')->assertOk();

        $html = Blade::render('<x-lingua::hreflang />');

        expect($html)->toContain('hreflang="pt-BR" href="http://localhost/pt_BR/about"')
            ->and($html)->not->toContain('hreflang="pt_BR"');
    });

    it('translates the slug in each link', function (): void {
        $this->get('/it/corsi/5')->assertOk();

        $html = Blade::render('<x-lingua::hreflang />');

        expect($html)->toContain('hreflang="en" href="http://localhost/en/courses/5"')
            ->and($html)->toContain('hreflang="it" href="http://localhost/it/corsi/5"');
    });

    it('renders nothing outside a localized page', function (): void {
        config(['lingua.layout' => 'linguatest::test-layout']);
        $this->actingAs(new GenericUser(['id' => 1]));

        $this->get('/lingua/languages')->assertOk();

        expect(trim(Blade::render('<x-lingua::hreflang />')))->toBe('');
    });
});

describe('before release', function (): void {
    it('rejects userinfo even on the application host', function (string $url): void {
        expect(Lingua::localizedUrl('it', $url))->toBe('http://localhost')
            ->and(Lingua::nonLocalizedUrl($url))->toBe('http://localhost');
    })->with([
        'user on the app host' => 'http://evil.example@localhost/x',
        'user and password on the app host' => 'http://a:b@localhost/en/about',
    ]);

    it('finds the localized route of a named slug variant under a route cache', function (): void {
        $collection = new RouteCollection;

        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if (is_array($route->getAction('lingua'))) {
                $collection->add($route);
            }
        }

        app('router')->setCompiledRoutes($collection->compile());

        $this->get('/it/corsi')->assertOk();

        expect(Lingua::localizedUrl('en'))->toBe('http://localhost/en/courses')
            ->and(Lingua::nonLocalizedUrl())->toBe('http://localhost/courses');
    });
});
