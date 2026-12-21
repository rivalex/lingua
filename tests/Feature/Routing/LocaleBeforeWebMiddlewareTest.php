<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Routing\SortedMiddleware;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Rivalex\Lingua\Http\Middleware\LinguaMiddleware;
use Rivalex\Lingua\Http\Middleware\LocalizeFromRoute;
use Rivalex\Lingua\Models\Language;
use Rivalex\Lingua\Tests\Fixtures\LocalizedPageController;
use Rivalex\Lingua\Tests\Fixtures\UrlProbeMiddleware;

beforeEach(function (): void {
    Language::factory()->create(['code' => 'it', 'regional' => 'it_IT', 'name' => 'Italian', 'native' => 'Italiano']);

    Route::lingua(['middleware' => 'web'], function (): void {
        Route::get('login', [LocalizedPageController::class, 'show'])->name('login');
        Route::get('dashboard', [LocalizedPageController::class, 'show'])->middleware('auth')->name('dashboard');
        Route::get('about', [LocalizedPageController::class, 'show'])->name('about');
        Route::post('contact', [LocalizedPageController::class, 'store']);
    });

    app('router')->getRoutes()->refreshNameLookups();
});

describe('middleware order', function (): void {
    it('runs the localizing middleware right after the session starts', function (): void {
        $route = app('router')->getRoutes()->match(request()->create('/it/dashboard'));
        $middleware = app('router')->gatherRouteMiddleware($route);

        $session = array_search(StartSession::class, $middleware, true);

        expect($session)->not->toBeFalse()
            ->and(array_search(LocalizeFromRoute::class, $middleware, true))->toBe($session + 1);
    });

    it('keeps its middleware when the kernel syncs to the router again', function (): void {
        // Any later change to the kernel copies its lists to the router: what Lingua added must be in them.
        app(HttpKernel::class)->prependToMiddlewarePriority('Tests\\SomeOtherMiddleware');

        expect(app('router')->getMiddlewareGroups()['web'])->toContain(LinguaMiddleware::class)
            ->and(app('router')->middlewarePriority)->toContain(LocalizeFromRoute::class);
    });

    it('leaves the middleware of a route outside the group as it was', function (): void {
        $route = Route::middleware('web')->get('plain', [LocalizedPageController::class, 'show']);
        $router = app('router');

        $priority = array_values(array_filter(
            app(HttpKernel::class)->getMiddlewarePriority(),
            static fn (string $middleware): bool => $middleware !== LocalizeFromRoute::class,
        ));

        $expected = (new SortedMiddleware($priority, $router->resolveMiddleware($route->gatherMiddleware())))->all();

        expect($router->gatherRouteMiddleware($route))->toBe($expected)
            ->not->toContain(LocalizeFromRoute::class);
    });
});

describe('auth redirect of a guest', function (): void {
    it('goes to the login page in the URL locale', function (): void {
        $this->get('/it/dashboard')->assertRedirect('/it/login');
    });

    it('goes to the login page in the default locale on a default-locale URL', function (): void {
        $this->get('/en/dashboard')->assertRedirect('/en/login');
    });

    it('sends the unprefixed URL to its locale first', function (): void {
        $this->withSession([config('lingua.session_variable') => 'it'])
            ->get('/dashboard')
            ->assertRedirect('/it/dashboard');
    });
});

describe('web group middleware', function (): void {
    beforeEach(function (): void {
        app(HttpKernel::class)->appendMiddlewareToGroup('web', UrlProbeMiddleware::class);
    });

    it('builds URLs in the URL locale', function (): void {
        $this->withSession([config('lingua.session_variable') => 'en'])
            ->get('/it/about')
            ->assertOk()
            ->assertHeader('X-Url-Probe', 'it|/it/about');
    });

    it('builds URLs in the session locale on the unprefixed variant', function (): void {
        $this->withSession([config('lingua.session_variable') => 'it'])
            ->post('/contact')
            ->assertOk()
            ->assertHeader('X-Url-Probe', 'it|/it/about');
    });

    it('builds URLs in the browser language on the unprefixed variant', function (): void {
        $this->withHeader('Accept-Language', 'it-IT,it;q=0.9')
            ->post('/contact')
            ->assertOk()
            ->assertHeader('X-Url-Probe', 'it|/it/about');
    });

    it('builds URLs in the default locale on the unprefixed variant', function (): void {
        $this->post('/contact')
            ->assertOk()
            ->assertHeader('X-Url-Probe', 'en|/en/about');
    });
});
