<?php

declare(strict_types=1);

use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Rivalex\Lingua\Lingua;
use Rivalex\Lingua\Models\Language;
use Rivalex\Lingua\Support\InstalledLocales;

/**
 * Cache store double whose reads fail.
 */
final class InstalledLocalesFailingStore implements Store
{
    public function get($key)
    {
        throw new RuntimeException('cache down');
    }

    public function many(array $keys)
    {
        return array_fill_keys($keys, null);
    }

    public function put($key, $value, $seconds)
    {
        return true;
    }

    public function putMany(array $values, $seconds)
    {
        return true;
    }

    public function increment($key, $value = 1)
    {
        return false;
    }

    public function decrement($key, $value = 1)
    {
        return false;
    }

    public function forever($key, $value)
    {
        return true;
    }

    public function touch($key, $seconds)
    {
        return true;
    }

    public function forget($key)
    {
        return true;
    }

    public function flush()
    {
        return true;
    }

    public function getPrefix()
    {
        return '';
    }
}

it('lists the installed languages keyed by code and ordered by sort', function (): void {
    $it = Language::factory()->create(['code' => 'it', 'regional' => 'it_IT']);
    $fr = Language::factory()->create(['code' => 'fr', 'regional' => 'fr_FR']);
    $fr->update(['sort' => 0]);

    app()->forgetScopedInstances();

    $locales = app(InstalledLocales::class);

    expect(array_keys($locales->all()))->toBe(['fr', 'en', 'it'])
        ->and($locales->codes())->toBe(['fr', 'en', 'it'])
        ->and($locales->default())->toBe('en')
        ->and($locales->all()['it']->native)->toBe($it->native);
});

it('resolves a locale by code or regional code', function (): void {
    Language::factory()->create(['code' => 'it', 'regional' => 'it_IT']);

    app()->forgetScopedInstances();

    $locales = app(InstalledLocales::class);

    expect($locales->has('it'))->toBeTrue()
        ->and($locales->has('it_IT'))->toBeTrue()
        ->and($locales->has('de'))->toBeFalse()
        ->and($locales->info('it_IT')?->code)->toBe('it')
        ->and($locales->info('de'))->toBeNull();
});

it('serves the default locale without queries after the first read', function (): void {
    expect(Lingua::getDefaultLocale())->toBe('en');

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    expect(Lingua::getDefaultLocale())->toBe('en')
        ->and($queries)->toBe(0);

    app()->forgetScopedInstances();

    expect(Lingua::getDefaultLocale())->toBe('en')
        ->and($queries)->toBe(0);
});

it('shows a created language on the next read', function (): void {
    expect(Lingua::installed())->toBe(['en']);

    Language::factory()->create(['code' => 'it', 'regional' => 'it_IT']);
    app()->forgetScopedInstances();

    expect(Lingua::installed())->toBe(['en', 'it']);
});

it('shows a changed sort on the next read', function (): void {
    $it = Language::factory()->create(['code' => 'it', 'regional' => 'it_IT']);
    app()->forgetScopedInstances();

    expect(Lingua::installed())->toBe(['en', 'it']);

    $it->update(['sort' => 0]);
    app()->forgetScopedInstances();

    expect(Lingua::installed())->toBe(['it', 'en']);
});

it('shows a new default on the next read', function (): void {
    $it = Language::factory()->create(['code' => 'it', 'regional' => 'it_IT']);
    app()->forgetScopedInstances();

    expect(Lingua::getDefaultLocale())->toBe('en');

    Language::setDefault($it);
    app()->forgetScopedInstances();

    expect(Lingua::getDefaultLocale())->toBe('it')
        ->and(Lingua::isDefaultLocale('it'))->toBeTrue()
        ->and(Lingua::isDefaultLocale('en'))->toBeFalse();
});

it('shows a deleted model on the next read', function (): void {
    $it = Language::factory()->create(['code' => 'it', 'regional' => 'it_IT']);
    app()->forgetScopedInstances();

    expect(Lingua::hasLocale('it'))->toBeTrue();

    $it->delete();
    app()->forgetScopedInstances();

    expect(Lingua::hasLocale('it'))->toBeFalse();
});

it('shows a language removed through Lingua on the next read', function (): void {
    Language::factory()->create(['code' => 'it', 'regional' => 'it_IT']);
    app()->forgetScopedInstances();

    expect(Lingua::installed())->toBe(['en', 'it']);

    Lingua::removeLanguage('it');
    app()->forgetScopedInstances();

    expect(Lingua::installed())->toBe(['en']);
});

it('degrades to an empty list when the languages table is missing', function (): void {
    app(InstalledLocales::class)->forget();
    Schema::drop('languages');
    app()->forgetScopedInstances();

    $locales = app(InstalledLocales::class);

    expect($locales->codes())->toBe([])
        ->and($locales->default())->toBeNull()
        ->and(Lingua::getDefaultLocale())->toBe(config('lingua.default_locale', 'en'));
});

it('returns the database values when the cache read throws', function (): void {
    Cache::extend('installed-locales-failing', fn () => Cache::repository(new InstalledLocalesFailingStore));
    config([
        'cache.stores.installed-locales-failing' => ['driver' => 'installed-locales-failing'],
        'lingua.cache.store' => 'installed-locales-failing',
    ]);
    Exceptions::fake();

    Language::factory()->create(['code' => 'it', 'regional' => 'it_IT']);
    app()->forgetScopedInstances();

    expect(Lingua::installed())->toBe(['en', 'it'])
        ->and(Lingua::getDefaultLocale())->toBe('en')
        ->and(Lingua::hasLocale('it_IT'))->toBeTrue();

    Exceptions::assertReported(RuntimeException::class);
});

describe('invalidation', function (): void {
    it('reads the database inside a transaction and keeps nothing after a rollback', function (): void {
        $it = Language::factory()->create(['code' => 'it', 'regional' => 'it_IT']);
        app()->forgetScopedInstances();

        expect(Lingua::getDefaultLocale())->toBe('en');

        try {
            DB::transaction(function () use ($it): void {
                Language::setDefault($it);

                expect(Lingua::getDefaultLocale())->toBe('it');

                throw new RuntimeException('force a rollback');
            });
        } catch (RuntimeException) {
            // expected
        }

        app()->forgetScopedInstances();

        $entry = Cache::store(config('lingua.cache.store'))->get(config('lingua.cache.prefix', 'lingua.trans').'.languages');

        expect(Lingua::getDefaultLocale())->toBe('en');

        if (is_array($entry)) {
            $defaults = array_column(array_filter($entry, fn (array $row): bool => $row['is_default']), 'code');

            expect($defaults)->not->toContain('it');
        }
    });

    it('stores the committed state after a save', function (): void {
        expect(Lingua::installed())->toBe(['en']);

        Language::factory()->create(['code' => 'it', 'regional' => 'it_IT']);

        $entry = Cache::store(config('lingua.cache.store'))->get(config('lingua.cache.prefix', 'lingua.trans').'.languages');

        expect($entry === null || in_array('it', array_column($entry, 'code'), true))->toBeTrue();

        app()->forgetScopedInstances();

        expect(Lingua::installed())->toBe(['en', 'it']);

        $entry = Cache::store(config('lingua.cache.store'))->get(config('lingua.cache.prefix', 'lingua.trans').'.languages');

        expect(array_column($entry, 'code'))->toBe(['en', 'it']);
    });

    it('matches a code or regional code case-insensitively', function (): void {
        Language::factory()->create(['code' => 'it', 'regional' => 'it_IT']);
        app()->forgetScopedInstances();

        expect(Lingua::hasLocale('IT'))->toBeTrue()
            ->and(Lingua::hasLocale('it_it'))->toBeTrue()
            ->and(app(InstalledLocales::class)->info('IT_it')?->regional)->toBe('it_IT')
            ->and(app(InstalledLocales::class)->info('IT')?->code)->toBe('it');
    });
});
