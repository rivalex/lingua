<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Rivalex\Lingua\Facades\Lingua;
use Rivalex\Lingua\Models\Language;
use Rivalex\Lingua\Models\Translation;
use Rivalex\Lingua\Routing\LocalizedPathFormatter;
use Rivalex\Lingua\Tests\Fixtures\LocalizedPageController;

/**
 * @param  array<string, string>  $text
 */
function seedSlug(string $key, array $text): void
{
    Translation::factory()->core()->create([
        'group' => 'routes',
        'key' => $key,
        'type' => 'text',
        'text' => $text,
    ]);
}

function registerSlugRoutes(): void
{
    Route::lingua(['middleware' => 'web'], function (): void {
        Route::get(Lingua::transRoute('routes.courses'), [LocalizedPageController::class, 'show'])->name('courses');
        Route::get(Lingua::transRoute('routes.course'), [LocalizedPageController::class, 'show'])->name('course');
    });
}

beforeEach(function (): void {
    Language::factory()->create(['code' => 'it', 'regional' => 'it_IT', 'name' => 'Italian', 'native' => 'Italiano']);
    Language::factory()->create(['code' => 'de', 'regional' => 'de_DE', 'name' => 'German', 'native' => 'Deutsch']);

    seedSlug('courses', ['en' => 'courses', 'it' => 'corsi']);
    seedSlug('course', ['en' => 'courses/{course}', 'it' => 'corsi/{course}']);
});

describe('slug variants', function (): void {
    beforeEach(function (): void {
        registerSlugRoutes();
    });

    it('serves each locale under its own slug', function (): void {
        $this->get('/it/corsi')->assertOk()->assertSee('it|', false);
        expect(app('router')->current()->getActionName())->toBe(LocalizedPageController::class.'@show');

        $this->get('/en/courses')->assertOk()->assertSee('en|', false);
        expect(app('router')->current()->getActionName())->toBe(LocalizedPageController::class.'@show');

        $this->get('/it/corsi/5')->assertOk()->assertSee('it|', false);
    });

    it('serves a locale without its own slug under the default slug', function (): void {
        $this->get('/de/courses')->assertOk()->assertSee('de|', false);
        $this->get('/de/courses/5')->assertOk()->assertSee('de|', false);
    });

    it('redirects the default slug of a locale with its own slug', function (): void {
        $this->get('/it/courses')->assertStatus(301)->assertRedirect('/it/corsi');
        $this->get('/it/courses/5?tab=2')->assertStatus(301)->assertRedirect('/it/corsi/5?tab=2');
    });

    it('does not redirect a request that is not GET or HEAD', function (): void {
        Route::lingua(['middleware' => 'web'], function (): void {
            Route::post(Lingua::transRoute('routes.courses'), [LocalizedPageController::class, 'store']);
        });

        $this->post('/it/courses')->assertOk()->assertSee('it', false);
    });

    it('never turns a parameter value into a redirect to another host', function (string $value): void {
        seedSlug('files', ['en' => 'files/{flavor}', 'it' => 'file/{flavor}']);

        Route::lingua(['middleware' => 'web'], function (): void {
            Route::get(Lingua::transRoute('routes.files'), [LocalizedPageController::class, 'flavor'])->where('flavor', '.*');
        });

        $location = $this->get('/it/files/'.$value)->assertStatus(301)->headers->get('Location');

        expect($location)->toStartWith('http://localhost/it/file/')
            ->and(parse_url($location, PHP_URL_HOST))->toBe('localhost');

        URL::forceScheme('https');

        $forced = $this->get('/it/files/'.$value)->assertStatus(301)->headers->get('Location');

        expect($forced)->toStartWith('https://localhost/it/file/')
            ->and(parse_url($forced, PHP_URL_HOST))->toBe('localhost');
    })->with([
        'https://evil.com',
        '/evil.com',
        'http://evil.com',
        'ftp://evil.com',
        'mailto:x@evil.com',
    ]);
});

describe('URL formatting', function (): void {
    beforeEach(function (): void {
        registerSlugRoutes();
    });

    it('builds named URLs with the slug of the current locale', function (): void {
        $this->get('/it/corsi')->assertOk();

        expect(route('courses', [], false))->toBe('/it/corsi')
            ->and(route('course', ['course' => 5], false))->toBe('/it/corsi/5')
            ->and(route('course', ['course' => 'a b'], false))->toBe('/it/corsi/a%20b')
            ->and(route('courses'))->toBe('http://localhost/it/corsi');
    });

    it('builds named URLs from the route that is handling the request', function (): void {
        $this->get('/it/corsi/7')->assertOk();

        expect(route('course', ['course' => 5], false))->toBe('/it/corsi/5');
        // The formatter binds a copy: the matched route keeps its own parameters.
        expect(app('router')->current()->originalParameters())->toBe(['course' => '7']);
    });

    it('keeps the default slug for a locale without its own', function (): void {
        $this->get('/de/courses')->assertOk();

        expect(route('courses', [], false))->toBe('/de/courses')
            ->and(route('course', ['course' => 5], false))->toBe('/de/courses/5');

        $this->get('/en/courses')->assertOk();

        expect(route('courses', [], false))->toBe('/en/courses');
    });

    it('builds a URL for another locale with that locale slug', function (): void {
        $this->get('/en/courses')->assertOk();

        expect(route('courses', ['locale' => 'it'], false))->toBe('/it/corsi');
    });

    it('drops the default locale segment with hide_default_locale', function (): void {
        config(['lingua.routes.localized.hide_default_locale' => true]);

        $this->get('/courses')->assertOk()->assertSee('en|', false);

        expect(route('courses', [], false))->toBe('/courses')
            ->and(route('course', ['course' => 5], false))->toBe('/courses/5');

        $this->get('/it/corsi')->assertOk();

        expect(route('courses', [], false))->toBe('/it/corsi');
    });

    it('keeps an application formatter for routes outside the group', function (): void {
        Route::get('plain/{x}', [LocalizedPageController::class, 'show'])->name('plain');
        app('router')->getRoutes()->refreshNameLookups();

        URL::formatPathUsing(fn (string $path, $route = null): string => $route?->getName() === 'plain' ? '/app'.$path : $path);
        LocalizedPathFormatter::install(app('url'), app());

        $this->get('/it/corsi')->assertOk();

        expect(route('plain', ['x' => 1], false))->toBe('/app/plain/1')
            ->and(route('courses', [], false))->toBe('/it/corsi')
            ->and(url('/free'))->toBe('http://localhost/free');
    });
});

describe('registration', function (): void {
    it('uses a slug edited after registration once the routes are registered again', function (): void {
        registerSlugRoutes();

        $this->get('/it/percorsi')->assertNotFound();

        Lingua::setTranslation('routes.courses', 'percorsi', 'it');
        app('router')->setRoutes(new RouteCollection);
        registerSlugRoutes();

        $this->get('/it/percorsi')->assertOk()->assertSee('it|', false);
        $this->get('/it/corsi')->assertNotFound();
        $this->get('/it/courses')->assertStatus(301)->assertRedirect('/it/percorsi');
    });

    it('skips a translation whose parameter names differ and logs it', function (): void {
        Lingua::setTranslation('routes.course', 'corsi/{corso}', 'it');
        Log::spy();

        registerSlugRoutes();

        Log::shouldHaveReceived('warning')->once();

        $this->get('/it/corsi/5')->assertNotFound();
        $this->get('/it/courses/5')->assertOk()->assertSee('it|', false);
    });

    it('returns only the slug outside a Route::lingua callback', function (): void {
        expect(Lingua::transRoute('routes.courses'))->toBe('courses')
            ->and(Lingua::transRoute('routes.missing'))->toBe('routes.missing');

        Route::lingua(['middleware' => 'web'], function (): void {
            Route::get('plain', [LocalizedPageController::class, 'show']);
        });

        expect(array_filter(
            app('router')->getRoutes()->getRoutes(),
            static fn (RoutingRoute $route): bool => ($route->getAction('lingua')['variant'] ?? null) === 'slug',
        ))->toBe([]);
    });

    it('registers without slugs when the translations table is missing', function (): void {
        Schema::drop('language_lines');

        registerSlugRoutes();

        expect(Lingua::transRoute('routes.courses'))->toBe('routes.courses')
            ->and(array_filter(
                app('router')->getRoutes()->getRoutes(),
                static fn (RoutingRoute $route): bool => ($route->getAction('lingua')['variant'] ?? null) === 'slug',
            ))->toBe([]);
    });

    it('keeps the translated slugs in a group prefix', function (): void {
        Route::lingua(['middleware' => 'web', 'prefix' => 'shop'], function (): void {
            Route::get(Lingua::transRoute('routes.courses'), [LocalizedPageController::class, 'show'])->name('shop.courses');
        });

        $this->get('/it/shop/corsi')->assertOk()->assertSee('it|', false);
        $this->get('/it/shop/courses')->assertStatus(301)->assertRedirect('/it/shop/corsi');

        expect(route('shop.courses', [], false))->toBe('/it/shop/corsi');
    });
});

describe('route cache', function (): void {
    it('serves the compiled routes the same way', function (): void {
        registerSlugRoutes();

        $collection = new RouteCollection;

        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if ($route instanceof RoutingRoute && is_array($route->getAction('lingua'))) {
                $collection->add($route);
            }
        }

        app('router')->setCompiledRoutes($collection->compile());

        $this->get('/it/corsi')->assertOk()->assertSee('it|', false);
        $this->get('/en/courses')->assertOk()->assertSee('en|', false);
        $this->get('/it/courses')->assertStatus(301)->assertRedirect('/it/corsi');
        $this->get('/it/corsi')->assertOk();

        expect(route('courses', [], false))->toBe('/it/corsi');
    });
});

describe('catch-all in the group', function (): void {
    beforeEach(function (): void {
        Route::lingua(['middleware' => 'web'], function (): void {
            Route::get(Lingua::transRoute('routes.courses'), [LocalizedPageController::class, 'show'])->name('courses');
            Route::get('{flavor}', [LocalizedPageController::class, 'flavor'])->name('page');
        });
    });

    it('serves the slug of a locale before a catch-all declared after it', function (): void {
        $this->get('/it/corsi')->assertOk()->assertSee('it|http://localhost/it/corsi', false);
        $this->get('/en/courses')->assertOk()->assertSee('en|http://localhost/en/courses', false);
        $this->get('/it/courses')->assertStatus(301)->assertRedirect('/it/corsi');
        $this->get('/it/chi-siamo')->assertOk()->assertSee('it|chi-siamo', false);
    });

    it('keeps names and URLs working after the routes are reordered', function (): void {
        expect(route('courses', ['locale' => 'it'], false))->toBe('/it/corsi')
            ->and(route('courses', ['locale' => 'en'], false))->toBe('/en/courses')
            ->and(route('page', ['locale' => 'it', 'flavor' => 'chi-siamo'], false))->toBe('/it/chi-siamo');

        // The URL generator follows the rebuilt collection: a route added afterwards is found by name.
        Route::get('later', [LocalizedPageController::class, 'show'])->name('later');
        app('router')->getRoutes()->refreshNameLookups();

        expect(route('later', [], false))->toBe('/later')
            ->and(app('routes'))->toBe(app('router')->getRoutes());
    });

    it('serves the slug before the catch-all under a route cache', function (): void {
        $collection = new RouteCollection;

        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if ($route instanceof RoutingRoute && is_array($route->getAction('lingua'))) {
                $collection->add($route);
            }
        }

        app('router')->setCompiledRoutes($collection->compile());

        $this->get('/it/corsi')->assertOk()->assertSee('it|http://localhost/it/corsi', false);
        $this->get('/it/chi-siamo')->assertOk()->assertSee('it|chi-siamo', false);
    });
});

describe('unprefixed redirect', function (): void {
    beforeEach(function (): void {
        registerSlugRoutes();
    });

    it('goes straight to the slug of the negotiated locale', function (): void {
        $this->withSession([config('lingua.session_variable') => 'it'])
            ->get('/courses/5?tab=2')
            ->assertStatus(302)
            ->assertRedirect('/it/corsi/5?tab=2');
    });

    it('uses the default slug for a locale without its own', function (): void {
        $this->withSession([config('lingua.session_variable') => 'de'])
            ->get('/courses')
            ->assertStatus(302)
            ->assertRedirect('/de/courses');
    });
});
