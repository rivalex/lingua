<?php

declare(strict_types=1);

namespace Rivalex\Lingua\Support;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Rivalex\Lingua\Locales\LocaleInfo;
use Rivalex\Lingua\Models\Language;
use Throwable;

/**
 * Request-scoped, cached list of the installed languages.
 *
 * One entry in the Lingua cache store holds every installed language ordered by
 * `sort`; a copy lives in memory for the rest of the request. A failing store opens
 * the CacheCircuit and the list is read from the database, like the translation
 * groups. A missing table or database yields an empty list and is never cached.
 *
 * Bound as a scoped instance, so it resets between Octane requests and queue jobs.
 */
final class InstalledLocales
{
    /** @var array{locales: array<string, LocaleInfo>, default: ?string}|null */
    private ?array $memo = null;

    public function __construct(
        private readonly CacheFactory $cache,
        private readonly ConfigRepository $config,
        private readonly CacheCircuit $circuit,
    ) {}

    /**
     * Installed languages keyed by code, ordered by `sort`.
     *
     * @return array<string, LocaleInfo>
     */
    public function all(): array
    {
        return $this->resolve()['locales'];
    }

    /**
     * Installed language codes, ordered by `sort`.
     *
     * @return list<string>
     */
    public function codes(): array
    {
        return array_keys($this->all());
    }

    /**
     * Code of the default language, or null when none is set or the list is unknown.
     */
    public function default(): ?string
    {
        return $this->resolve()['default'];
    }

    /**
     * Whether a language is installed, by code or regional code.
     */
    public function has(string $locale): bool
    {
        return $this->info($locale) !== null;
    }

    /**
     * Installed language by code or regional code.
     */
    public function info(string $locale): ?LocaleInfo
    {
        $locale = mb_strtolower(Str::squish($locale));

        foreach ($this->all() as $info) {
            if (mb_strtolower($info->code) === $locale || ($info->regional !== null && mb_strtolower($info->regional) === $locale)) {
                return $info;
            }
        }

        return null;
    }

    /**
     * Drop the request copy and the cached entry.
     *
     * A forget stays loud: a failing store propagates.
     */
    public function forget(): void
    {
        $this->memo = null;

        $this->cache->store($this->config->get('lingua.cache.store'))->forget($this->key());
    }

    /**
     * @return array{locales: array<string, LocaleInfo>, default: ?string}
     */
    private function resolve(): array
    {
        // Inside a transaction the rows may still be rolled back: read them, keep nothing.
        if ($this->inTransaction()) {
            $rows = $this->rows();

            return $rows === null ? $this->empty() : $this->hydrate($rows);
        }

        if ($this->memo !== null) {
            return $this->memo;
        }

        $store = $this->cache->store($this->config->get('lingua.cache.store'));

        if ($this->circuit->isOpen()) {
            return $this->fromDatabase();
        }

        try {
            $cached = $store->get($this->key());
        } catch (Throwable $e) {
            $this->circuit->open();
            report($e);

            return $this->fromDatabase();
        }

        if (is_array($cached)) {
            return $this->memo = $this->hydrate($cached);
        }

        $rows = $this->rows();

        if ($rows === null) {
            return $this->empty();
        }

        if ($rows !== []) {
            try {
                $store->forever($this->key(), $rows);
            } catch (Throwable $e) {
                $this->circuit->open();
                report($e);
            }
        }

        return $this->memo = $this->hydrate($rows);
    }

    /**
     * Whether a transaction that can still roll back is open.
     *
     * An after-commit callback runs at once when no such transaction is open, which
     * also covers the wrapping transaction of the test suite; the transaction level
     * would count it as a real one.
     */
    private function inTransaction(): bool
    {
        $committed = false;

        (new Language)->getConnection()->afterCommit(function () use (&$committed): void {
            $committed = true;
        });

        return ! $committed;
    }

    /**
     * Read the list straight from the database, keeping the request copy.
     *
     * @return array{locales: array<string, LocaleInfo>, default: ?string}
     */
    private function fromDatabase(): array
    {
        $rows = $this->rows();

        return $rows === null ? $this->empty() : $this->memo = $this->hydrate($rows);
    }

    /**
     * Installed languages as plain rows, or null when the table or database is unavailable.
     *
     * @return list<array{code: string, regional: ?string, type: string, name: string, native: string, direction: string, is_default: bool}>|null
     */
    private function rows(): ?array
    {
        try {
            return Language::query()
                ->orderBy('sort')
                ->orderBy('id')
                ->get()
                ->map(fn (Language $language): array => [
                    'code' => (string) $language->code,
                    'regional' => $language->regional === null ? null : (string) $language->regional,
                    'type' => (string) $language->type,
                    'name' => (string) $language->name,
                    'native' => (string) $language->native,
                    'direction' => (string) $language->direction,
                    'is_default' => (bool) $language->is_default,
                ])
                ->all();
        } catch (QueryException) {
            return null;
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{locales: array<string, LocaleInfo>, default: ?string}
     */
    private function hydrate(array $rows): array
    {
        $locales = [];
        $default = null;

        foreach ($rows as $row) {
            $locales[$row['code']] = new LocaleInfo(
                code: $row['code'],
                regional: $row['regional'],
                type: $row['type'],
                name: $row['name'],
                native: $row['native'],
                direction: $row['direction'],
            );

            if ($default === null && $row['is_default']) {
                $default = $row['code'];
            }
        }

        return ['locales' => $locales, 'default' => $default];
    }

    /**
     * @return array{locales: array<string, LocaleInfo>, default: ?string}
     */
    private function empty(): array
    {
        return ['locales' => [], 'default' => null];
    }

    private function key(): string
    {
        return $this->config->get('lingua.cache.prefix', 'lingua.trans').'.languages';
    }
}
