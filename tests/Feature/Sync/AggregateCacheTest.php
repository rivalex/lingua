<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Rivalex\Lingua\Contracts\BaseTranslationSource;
use Rivalex\Lingua\Database\DatabaseRepository;
use Rivalex\Lingua\Enums\LinguaType;
use Rivalex\Lingua\Models\Language;
use Rivalex\Lingua\Models\Translation;
use Rivalex\Lingua\Support\CacheCircuit;
use Rivalex\Lingua\Support\RequestMemo;
use Rivalex\Lingua\TranslationManager\CacheKey;

/**
 * Array store whose reads always fail: exercises the degraded read path of the aggregates.
 */
final class AggregateFailingStore extends ArrayStore
{
    public function get($key)
    {
        throw new RuntimeException('cache down');
    }
}

function aggRepository(): DatabaseRepository
{
    return new DatabaseRepository(app(BaseTranslationSource::class));
}

function aggStore(): Repository
{
    return Cache::store(config('lingua.cache.store'));
}

/**
 * Drop the request memo so the next read goes to the cache store.
 */
function aggResetMemo(): void
{
    app()->instance(RequestMemo::class, new RequestMemo);
}

/**
 * Warm both aggregates, then drop the request memo.
 */
function aggPrime(): void
{
    Translation::translationCounts();
    Translation::groupNames();
    aggResetMemo();
}

/**
 * @return array{counts: array{total: int, byLocale: array<string, int>}, groups: list<string>}
 */
function aggFresh(): array
{
    aggResetMemo();

    return ['counts' => Translation::translationCounts(), 'groups' => Translation::groupNames()];
}

beforeEach(function (): void {
    $this->syncDir = sys_get_temp_dir().'/lingua_agg_'.str_replace('.', '_', uniqid('', true));
    mkdir($this->syncDir, 0777, true);
    $this->bundleDir = $this->syncDir.'_bundle';
    mkdir($this->bundleDir, 0777, true);
    config(['lingua.lang_dir' => $this->syncDir, 'lingua.base_translations_path' => $this->bundleDir]);

    Translation::query()->delete();
    aggStore()->forget(CacheKey::counts());
    aggStore()->forget(CacheKey::groups());
    aggResetMemo();

    $this->row = Translation::factory()->core()->create([
        'group' => 'alpha',
        'key' => 'one',
        'type' => 'text',
        'text' => ['en' => 'One', 'it' => 'Uno'],
    ]);
    Translation::factory()->core()->create([
        'group' => 'beta',
        'key' => 'two',
        'type' => 'text',
        'text' => ['en' => 'Two'],
    ]);
});

afterEach(function (): void {
    foreach ([$this->syncDir, $this->bundleDir] as $dir) {
        if (! is_dir($dir)) {
            continue;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getRealPath()) : unlink($item->getRealPath());
        }
        rmdir($dir);
    }
});

it('serves counts and groups from the store with no query on language_lines', function (): void {
    $first = aggFresh();
    expect($first['counts'])->toBe(['total' => 2, 'byLocale' => ['en' => 2, 'it' => 1]])
        ->and($first['groups'])->toBe(['alpha', 'beta'])
        ->and(aggStore()->has(CacheKey::counts()))->toBeTrue()
        ->and(aggStore()->has(CacheKey::groups()))->toBeTrue();

    aggResetMemo();

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    expect(Translation::translationCounts())->toBe($first['counts'])
        ->and(aggRepository()->groups())->toBe($first['groups'])
        ->and(collect($queries)->filter(fn (string $sql) => str_contains($sql, 'language_lines'))->all())->toBe([]);
});

it('reads the counts from the store once per request however many times they are asked', function (): void {
    aggPrime();

    $reads = 0;
    Event::listen(RetrievingKey::class, function (RetrievingKey $event) use (&$reads): void {
        if ($event->key === CacheKey::counts()) {
            $reads++;
        }
    });

    Translation::translationCounts();
    Translation::translationCounts();

    expect($reads)->toBe(1);
});

it('forgets the aggregates when a key is created', function (): void {
    aggPrime();

    aggRepository()->create('gamma', 'three', LinguaType::text, 'en', 'Three');

    $fresh = aggFresh();
    expect($fresh['counts']['total'])->toBe(3)
        ->and($fresh['groups'])->toBe(['alpha', 'beta', 'gamma']);
});

it('forgets the aggregates when a value is set', function (): void {
    aggPrime();

    aggRepository()->setValue(aggRepository()->toLine($this->row), 'fr', 'Un');

    expect(aggFresh()['counts']['byLocale']['fr'])->toBe(1);
});

it('forgets the aggregates when a group is renamed', function (): void {
    aggPrime();

    $repository = aggRepository();
    $repository->updateMeta($repository->toLine($this->row), 'renamed', 'one', LinguaType::text);

    expect(aggFresh()['groups'])->toBe(['beta', 'renamed']);
});

it('forgets the aggregates when a locale is forgotten', function (): void {
    aggPrime();

    $repository = aggRepository();
    $repository->forgetLocale($repository->toLine($this->row), 'it');

    expect(aggFresh()['counts']['byLocale'])->toBe(['en' => 2]);
});

it('forgets the aggregates when a key is deleted', function (): void {
    aggPrime();

    $repository = aggRepository();
    $repository->deleteKey($repository->toLine($this->row));

    $fresh = aggFresh();
    expect($fresh['counts']['total'])->toBe(1)
        ->and($fresh['groups'])->toBe(['beta']);
});

it('forgets the aggregates when a locale is installed', function (): void {
    mkdir($this->bundleDir.'/it', 0777, true);
    file_put_contents($this->bundleDir.'/it/validation.php', '<?php return ["required" => "Obbligatorio", "email" => "Email"];');

    aggPrime();

    aggRepository()->installLocale('it');

    $fresh = aggFresh();
    expect($fresh['counts']['total'])->toBeGreaterThan(2)
        ->and($fresh['counts']['byLocale']['it'])->toBeGreaterThan(1)
        ->and($fresh['groups'])->toContain('validation');
});

it('forgets the aggregates when files are synchronized to the database', function (): void {
    aggPrime();

    mkdir($this->syncDir.'/en', 0777, true);
    file_put_contents($this->syncDir.'/en/synced.php', '<?php return ["hello" => "Hello"];');

    Translation::syncToDatabase();

    expect(aggFresh()['groups'])->toContain('synced');
});

it('forgets each aggregate key at most twice during a sync, not once per row', function (): void {
    mkdir($this->syncDir.'/en', 0777, true);
    file_put_contents(
        $this->syncDir.'/en/bulk.php',
        '<?php return '.var_export(array_combine(range(1, 60), array_map(fn (int $i): string => "Value {$i}", range(1, 60))), true).';'
    );

    aggPrime();

    $forgotten = [];
    Event::listen(KeyForgotten::class, function (KeyForgotten $event) use (&$forgotten): void {
        $forgotten[$event->key] = ($forgotten[$event->key] ?? 0) + 1;
    });

    Translation::syncToDatabase();

    expect(Translation::query()->count())->toBeGreaterThan(50)
        ->and($forgotten[CacheKey::counts()] ?? 0)->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(2)
        ->and($forgotten[CacheKey::groups()] ?? 0)->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(2);
});

it('forgets again after the commit when a read inside the transaction re-cached the aggregates', function (): void {
    aggPrime();

    DB::transaction(function (): void {
        aggRepository()->create('gamma', 'three', LinguaType::text, 'en', 'Three');

        $inside = aggFresh();
        expect($inside['counts']['total'])->toBe(3)
            ->and(aggStore()->has(CacheKey::counts()))->toBeTrue();
    });

    expect(aggStore()->has(CacheKey::counts()))->toBeFalse()
        ->and(aggStore()->has(CacheKey::groups()))->toBeFalse()
        ->and(aggFresh()['counts']['total'])->toBe(3);
});

it('returns the database values when the cache read throws', function (): void {
    Cache::extend('lingua-agg-failing', fn () => Cache::repository(new AggregateFailingStore));
    config([
        'cache.stores.lingua-agg-failing' => ['driver' => 'lingua-agg-failing'],
        'lingua.cache.store' => 'lingua-agg-failing',
    ]);
    app()->forgetInstance(CacheCircuit::class);
    aggResetMemo();

    $fresh = aggFresh();

    expect($fresh['counts'])->toBe(['total' => 2, 'byLocale' => ['en' => 2, 'it' => 1]])
        ->and($fresh['groups'])->toBe(['alpha', 'beta'])
        ->and(app(CacheCircuit::class)->isOpen())->toBeTrue();
});

/**
 * Install the Italian locale so empty known groups may be cached for it.
 */
function aggInstallItalian(): void
{
    Language::factory()->create([
        'code' => 'it', 'regional' => 'it_IT', 'type' => 'locale',
        'name' => 'Italian', 'native' => 'Italiano', 'direction' => 'ltr',
        'is_default' => false, 'sort' => 2,
    ]);
}

/**
 * Count the queries on language_lines run by the callback.
 */
function aggLineQueries(Closure $callback): int
{
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $callback();

    return collect($queries)->filter(fn (string $sql) => str_contains($sql, 'language_lines'))->count();
}

it('caches an installed locale with no value in a known group and serves it without a query', function (): void {
    aggInstallItalian();
    app()->setLocale('it');
    app('translator')->setLoaded([]);

    expect(__('beta.missing'))->toBe('beta.missing')
        ->and(aggStore()->has(CacheKey::forGroup('it', 'beta')))->toBeTrue();

    app('translator')->setLoaded([]);
    aggResetMemo();

    $count = aggLineQueries(function (): void {
        expect(__('beta.missing'))->toBe('beta.missing');
    });

    expect($count)->toBe(0);
});

it('caches the single group of an installed locale when it has no single rows', function (): void {
    aggInstallItalian();
    app()->setLocale('it');
    app('translator')->setLoaded([]);

    // The JSON strings are loaded through the loader with group '*': read it directly so the
    // key-derived group that __() also asks for (unknown, never cached) does not count.
    $loader = app('translator')->getLoader();

    expect($loader->load('it', '*', '*'))->toBe([])
        ->and(aggStore()->has(CacheKey::forGroup('it', 'single')))->toBeTrue();

    aggResetMemo();

    $count = aggLineQueries(function () use ($loader): void {
        expect($loader->load('it', '*', '*'))->toBe([]);
    });

    expect($count)->toBe(0);
});

it('serves a saved value on the next lookup after an empty entry was cached', function (): void {
    aggInstallItalian();
    app()->setLocale('it');
    app('translator')->setLoaded([]);

    expect(__('beta.missing'))->toBe('beta.missing')
        ->and(aggStore()->has(CacheKey::forGroup('it', 'beta')))->toBeTrue();

    aggRepository()->setValue(aggRepository()->toLine(Translation::where('group', 'beta')->first()), 'it', 'Due');

    app('translator')->setLoaded([]);

    expect(__('beta.two'))->toBe('Due');
});

it('stores an empty known group as an empty array, readable by a version that expects an array', function (): void {
    aggInstallItalian();
    app()->setLocale('it');
    app('translator')->setLoaded([]);

    expect(__('beta.missing'))->toBe('beta.missing')
        ->and(aggStore()->get(CacheKey::forGroup('it', 'beta')))->toBe([]);
});

it('does not store an empty entry for a locale that is not installed', function (): void {
    app()->setLocale('xx');
    app('translator')->setLoaded([]);

    expect(__('beta.missing'))->toBe('beta.missing')
        ->and(aggStore()->has(CacheKey::forGroup('xx', 'beta')))->toBeFalse();
});
