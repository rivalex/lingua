<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Rivalex\Lingua\Models\Language;
use Rivalex\Lingua\Tests\Fixtures\LocalizedPageController;

beforeEach(function (): void {
    Language::factory()->create(['code' => 'it', 'regional' => 'it_IT', 'name' => 'Italian', 'native' => 'Italiano']);

    Route::lingua(['middleware' => 'web'], function (): void {
        Route::get('/', [LocalizedPageController::class, 'show']);
        Route::get('about', [LocalizedPageController::class, 'show']);
        Route::post('contact', [LocalizedPageController::class, 'store']);
        Route::get('items/{item}', [LocalizedPageController::class, 'item'])->name('items.show');
    });
});

function localizedSessionLocale(): mixed
{
    return app('session.store')->get(config('lingua.session_variable'));
}

describe('localized variant', function (): void {
    it('serves an installed locale and stores it in the session', function (): void {
        $this->get('/it/about')->assertOk()->assertSee('it|', false);

        expect(localizedSessionLocale())->toBe('it');
    });

    it('answers 404 for a dataset code that is not installed', function (): void {
        $this->get('/de/about')->assertNotFound();
    });

    it('does not swallow the first segment of another route', function (): void {
        // The group is registered before the admin routes, as a host route file is.
        Route::lingua(['middleware' => 'web'], function (): void {
            Route::get('translations', [LocalizedPageController::class, 'show']);
        });

        View::addNamespace('linguatest', __DIR__.'/../Security/fixtures');
        config(['lingua.layout' => 'linguatest::test-layout', 'lingua.routes_prefix' => 'lingua_admin']);

        require __DIR__.'/../../../routes/web.php';
        app('router')->getRoutes()->refreshNameLookups();

        $this->actingAs(new GenericUser(['id' => 1]));

        $this->get('/lingua_admin/translations')->assertOk()->assertDontSee('en|', false);
    });

    it('serves a language added after the routes were registered', function (): void {
        Language::factory()->create(['code' => 'fr', 'regional' => 'fr_FR']);
        app()->forgetScopedInstances();

        $this->get('/fr/about')->assertOk()->assertSee('fr|', false);
    });

    it('builds named URLs in the current locale without passing it', function (): void {
        $this->get('/it/items/x')->assertOk()->assertSee('it|x|', false)->assertSee('/it/items/x', false);

        expect(route('items.show', ['item' => 'y'], false))->toBe('/it/items/y');
    });

    it('lets the URL win over the session', function (): void {
        $this->withSession([config('lingua.session_variable') => 'fr'])
            ->get('/it/about')
            ->assertOk()
            ->assertSee('it|', false);

        expect(localizedSessionLocale())->toBe('it');
    });
});

describe('unprefixed variant', function (): void {
    it('redirects to the session locale', function (): void {
        $this->withSession([config('lingua.session_variable') => 'it'])
            ->get('/about')
            ->assertRedirect('/it/about');
    });

    it('redirects to the browser language when the session is empty', function (): void {
        $this->withHeader('Accept-Language', 'it-IT,it;q=0.9')
            ->get('/about')
            ->assertRedirect('/it/about');
    });

    it('redirects to the default locale for a browser language that is not installed', function (): void {
        $this->withHeader('Accept-Language', 'fr')
            ->get('/about')
            ->assertRedirect('/en/about');
    });

    it('keeps the query string', function (): void {
        $this->withSession([config('lingua.session_variable') => 'it'])
            ->get('/about?tab=2&x=1')
            ->assertRedirect('/it/about?tab=2&x=1');
    });

    it('redirects the root to the locale root', function (): void {
        $this->withSession([config('lingua.session_variable') => 'it'])
            ->get('/')
            ->assertRedirect('/it');
    });

    it('ignores the browser language when accept_language is off', function (): void {
        config(['lingua.routes.localized.accept_language' => false]);

        $this->withHeader('Accept-Language', 'it-IT,it;q=0.9')
            ->get('/about')
            ->assertRedirect('/en/about');
    });

    it('serves a POST in the session locale and never redirects it', function (): void {
        $this->withSession([config('lingua.session_variable') => 'it'])
            ->post('/contact')
            ->assertOk()
            ->assertSee('it');
    });

    it('redirects a HEAD request', function (): void {
        $this->withSession([config('lingua.session_variable') => 'it'])
            ->call('HEAD', '/about')
            ->assertRedirect('/it/about');
    });

    it('never redirects a route outside the group', function (): void {
        View::addNamespace('linguatest', __DIR__.'/../Security/fixtures');
        config(['lingua.layout' => 'linguatest::test-layout']);
        $this->actingAs(new GenericUser(['id' => 1]));

        $this->get('/lingua/languages')->assertOk();

        $update = Route::getRoutes()->match(Request::create(app('livewire')->getUpdateUri(), 'POST'));

        expect($update->getAction('lingua'))->toBeNull();
    });
});

describe('hide_default_locale', function (): void {
    beforeEach(function (): void {
        config(['lingua.routes.localized.hide_default_locale' => true]);
    });

    it('serves the default locale without a prefix', function (): void {
        $this->get('/about')->assertOk()->assertSee('en|', false);
    });

    it('redirects the prefixed default locale to the unprefixed URL', function (): void {
        $this->get('/en/about?tab=2')->assertStatus(301)->assertRedirect('/about?tab=2');
    });

    it('keeps serving another locale with its prefix', function (): void {
        $this->get('/it/about')->assertOk()->assertSee('it|', false);
    });

    it('keeps the route defaults on the unprefixed variant', function (): void {
        Route::lingua(['middleware' => 'web'], function (): void {
            Route::get('flavor', [LocalizedPageController::class, 'flavor'])->defaults('flavor', 'vanilla');
        });

        $this->get('/flavor')->assertOk()->assertSee('en|vanilla', false);
    });

    it('never turns a doubled slash into a redirect to another host', function (string $path): void {
        Route::lingua(['middleware' => 'web'], function (): void {
            Route::get('{any}', [LocalizedPageController::class, 'show'])->where('any', '.*');
        });

        $location = $this->get($path)->assertStatus(301)->headers->get('Location');

        expect($location)->toStartWith('http://localhost/')
            ->and($location)->not->toContain('//evil.com');
    })->with(['/en//evil.com', '/en///evil.com']);

    it('never turns an absolute URL remainder into a redirect to another host', function (string $path): void {
        Route::lingua(['middleware' => 'web'], function (): void {
            Route::get('{any}', [LocalizedPageController::class, 'show'])->where('any', '.*');
        });

        $location = $this->get($path)->assertStatus(301)->headers->get('Location');

        expect($location)->toStartWith('http://localhost/')
            ->and(parse_url($location, PHP_URL_HOST))->toBe('localhost');

        URL::forceScheme('https');

        $forced = $this->get($path)->assertStatus(301)->headers->get('Location');

        expect($forced)->toStartWith('https://localhost/')
            ->and(parse_url($forced, PHP_URL_HOST))->toBe('localhost');
    })->with([
        '/en/https://evil.com',
        '/en/http://evil.com',
        '/en/ftp://evil.com',
        '/en/mailto:x@evil.com',
        '/en///evil.com',
    ]);
});

describe('redirect targets', function (): void {
    it('follow a forced scheme', function (): void {
        URL::forceScheme('https');

        $this->withSession([config('lingua.session_variable') => 'it'])
            ->get('/about')
            ->assertRedirect('https://localhost/it/about');

        config(['lingua.routes.localized.hide_default_locale' => true]);

        expect($this->get('/en/about')->headers->get('Location'))->toBe('https://localhost/about');
    });
});

describe('route cache', function (): void {
    it('serves the compiled routes the same way', function (): void {
        $collection = new RouteCollection;

        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if ($route instanceof RoutingRoute && is_array($route->getAction('lingua'))) {
                $collection->add($route);
            }
        }

        app('router')->setCompiledRoutes($collection->compile());

        $this->get('/it/about')->assertOk()->assertSee('it|', false);
        $this->get('/de/about')->assertNotFound();
        $this->withSession([config('lingua.session_variable') => 'it'])
            ->get('/about')
            ->assertRedirect('/it/about');
    });
});

describe('before release', function (): void {
    it('marks the unprefixed redirect as varying by cookie and Accept-Language', function (): void {
        $vary = $this->withSession([config('lingua.session_variable') => 'it'])
            ->get('/about')
            ->assertRedirect('/it/about')
            ->headers->all('vary');

        expect(implode(',', $vary))->toContain('Accept-Language')->toContain('Cookie');
    });

    it('refuses a group nested in a prefixed or named outer group', function (array $outer): void {
        expect(fn () => Route::group($outer, function (): void {
            Route::lingua(['middleware' => 'web'], function (): void {
                Route::get('nested', [LocalizedPageController::class, 'show']);
            });
        }))->toThrow(InvalidArgumentException::class, 'cannot be nested');
    })->with([
        'prefix' => [['prefix' => 'shop']],
        'name prefix' => [['as' => 'shop.']],
    ]);

    it('accepts a group nested in an outer group with middleware only', function (): void {
        Route::middleware('web')->group(function (): void {
            Route::lingua(function (): void {
                Route::get('outer', [LocalizedPageController::class, 'show'])->name('outer');
            });
        });
        app('router')->getRoutes()->refreshNameLookups();

        $this->get('/it/outer')->assertOk()->assertSee('it|', false);
        $this->withSession([config('lingua.session_variable') => 'it'])->get('/outer')->assertRedirect('/it/outer');

        expect(app('router')->getRoutes()->getByName('outer')?->uri())->toBe('{locale}/outer')
            ->and(app('router')->getRoutes()->getByName('outer.lingua-unprefixed')?->uri())->toBe('outer');
    });
});
