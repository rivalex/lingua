<?php

declare(strict_types=1);

namespace Rivalex\Lingua\Support;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Rivalex\Lingua\Lingua;
use Rivalex\Lingua\Models\Language;

/**
 * Per-locale authorization.
 *
 * This is the only place that calls the optional per-locale ability. It does not
 * replace the main gate: the caller has already passed it. The ability is enabled
 * only when the host has defined it. Answers are memoized per acting user and
 * locale; the memo lives for one request (scoped binding).
 */
final class LocaleAuthorizer
{
    /** @var array<string, bool> */
    private array $answers = [];

    /** @var array<string, bool> */
    private array $allAnswers = [];

    /**
     * Whether the per-locale ability is configured and defined by the host.
     *
     * Evaluated on every call: the host defines abilities after the package boots.
     */
    public function enabled(): bool
    {
        $name = Lingua::localeGate();

        return $name !== null && Gate::has($name);
    }

    /**
     * Whether the acting user may manage the given language code.
     */
    public function allows(string $locale): bool
    {
        if (! $this->enabled()) {
            return true;
        }

        $name = (string) Lingua::localeGate();
        $key = (Auth::id() ?? '').'|'.$locale;

        return $this->answers[$key] ??= Gate::allows($name, [$locale]);
    }

    /**
     * @throws AuthorizationException When the acting user may not manage the language code
     */
    public function authorize(string $locale): void
    {
        if (! $this->allows($locale)) {
            throw new AuthorizationException;
        }
    }

    /**
     * Keep the language codes the acting user may manage, in the given order.
     *
     * @param  array<int, string>  $locales
     * @return list<string>
     */
    public function filter(array $locales): array
    {
        return array_values(array_filter($locales, fn (string $locale): bool => $this->allows($locale)));
    }

    /**
     * Whether the acting user may manage every installed language.
     */
    public function allowsAll(): bool
    {
        if (! $this->enabled()) {
            return true;
        }

        // Asked by every hook of every administration component: the languages are read once per user and request.
        return $this->allAnswers[(string) (Auth::id() ?? '')] ??= $this->allowsEveryInstalledLanguage();
    }

    private function allowsEveryInstalledLanguage(): bool
    {
        foreach (Language::query()->pluck('code') as $code) {
            if (! $this->allows((string) $code)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @throws AuthorizationException When the acting user may not manage every installed language
     */
    public function authorizeAll(): void
    {
        if (! $this->allowsAll()) {
            throw new AuthorizationException;
        }
    }
}
