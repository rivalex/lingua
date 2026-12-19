<?php

declare(strict_types=1);

/**
 * Class Lingua
 *
 * Provides a set of methods for managing and interacting with application locales, languages,
 * translations, and their respective configurations.
 */

namespace Rivalex\Lingua;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Rivalex\Lingua\Contracts\TranslationRepository;
use Rivalex\Lingua\Exceptions\VendorTranslationProtectedException;
use Rivalex\Lingua\Locales\LocaleInfo;
use Rivalex\Lingua\Locales\LocaleRegistry;
use Rivalex\Lingua\Locales\NotificationProjector;
use Rivalex\Lingua\Models\Language;
use Rivalex\Lingua\Models\LinguaSetting;
use Rivalex\Lingua\Models\Translation;
use Rivalex\Lingua\Routing\LocalizedPathFormatter;
use Rivalex\Lingua\Routing\LocalizedRequest;
use Rivalex\Lingua\Routing\LocalizedRouteRegistrar;
use Rivalex\Lingua\Support\InstalledLocales;

class Lingua
{
    /**
     * Resolve the authorization gate ability for the admin UI.
     *
     * A null config value (configs published before 2.2) means the default ability
     * 'manage-lingua'. An empty string or false is the explicit opt-out and returns null.
     *
     * @return string|null The ability name, or null when authorization is disabled
     */
    public static function gate(): ?string
    {
        $gate = config('lingua.gate');

        if ($gate === null) {
            return 'manage-lingua';
        }

        if ($gate === '' || $gate === false) {
            return null;
        }

        return (string) $gate;
    }

    /**
     * Resolve the optional per-locale authorization ability.
     *
     * The ability receives the language code. A non-empty string config value is the
     * ability name; null, an empty string, false or any other type disables the check.
     *
     * @return string|null The ability name, or null when per-locale authorization is disabled
     */
    public static function localeGate(): ?string
    {
        $gate = config('lingua.locale_gate', 'manage-lingua-locale');

        return is_string($gate) && $gate !== '' ? $gate : null;
    }

    /**
     * Get the current application locale.
     *
     * Retrieves the currently active locale code from the Laravel application instance.
     * This method wraps the Laravel app()->getLocale() functionality.
     *
     * @return string The current locale code (e.g., 'en', 'fr', 'de')
     *
     * @example
     * $currentLocale = Lingua::getLocale();
     * // Returns: 'en'
     */
    public static function getLocale(): string
    {
        return app()->getLocale();
    }

    /**
     * Get a language query builder for the specified locale.
     *
     * Creates an Eloquent query builder to fetch a Language model by its code or regional code.
     * The locale parameter is normalized by removing extra whitespace, trimming, and converting to lowercase.
     *
     * @param  string  $locale  The locale code to search for (e.g., 'en', 'en-US', 'fr-CA')
     * @return Builder|null Query builder instance or null
     *
     * @example
     * $languageQuery = Lingua::language('en-US');
     * $language = $languageQuery->first();
     */
    protected static function language(string $locale)
    {
        $locale = Str::of($locale)->squish()->trim();

        return Language::query()->where('code', '=', $locale)
            ->orWhere('regional', '=', $locale);
    }

    /**
     * Validate that a locale string is a safe ISO-format code before passing to Artisan.
     * Prevents argument injection when the locale is concatenated into a command string.
     *
     * @throws \InvalidArgumentException if the locale does not match the expected format
     */
    private static function validateLocale(string $locale): void
    {
        if (! preg_match('/^[a-zA-Z]{2,8}([_-][a-zA-Z0-9]{1,8})*\z/', $locale)) {
            throw new \InvalidArgumentException("[Lingua] Invalid locale format: {$locale}");
        }
    }

    /**
     * Optimize and clear cached files for the application.
     *
     * Executes the 'optimize:clear' artisan command to clear and rebuild
     * various caches, ensuring the application is optimized for the latest changes.
     *
     * @deprecated Translation cache is invalidated per-(locale,group) by model
     *             hooks and the sync finally-block. Calling optimize:clear wipes
     *             the entire host-app cache and is no longer invoked internally.
     *             This method is retained for backward compatibility only.
     */
    public static function optimize(): void
    {
        Artisan::call('optimize:clear');
    }

    /**
     * Sync translations for all installed languages from the filesystem to the database.
     *
     * Returns early without running any sync when no languages are installed.
     */
    public static function updateLanguages(): void
    {
        $dbLocales = Language::all()->pluck('code')->toArray();

        if (empty($dbLocales)) {
            return;
        }

        app(Translation::class)->syncToDatabase();
    }

    /**
     * Add a new language by creating its DB record and seeding its storage.
     *
     * Database-mode: creates the Language row and syncs translations to DB.
     * File-mode: creates the Language row and writes lang/{locale} files.
     *
     * @param  string  $locale  Locale code to add (e.g., 'it', 'fr', 'de')
     *
     * @throws \InvalidArgumentException When the locale is not in the registry
     */
    public static function addLanguage(string $locale): void
    {
        self::validateLocale($locale);

        $info = app(LocaleRegistry::class)->info($locale);

        if ($info === null) {
            throw new \InvalidArgumentException("[Lingua] Unknown locale: {$locale}");
        }

        $existing = Language::where('code', $info->code)->where('regional', $info->regional)->first();

        Language::updateOrCreate(
            ['code' => $info->code, 'regional' => $info->regional],
            [
                'type' => $info->type,
                'name' => $info->name,
                'native' => $info->native,
                'direction' => $info->direction,
                'is_default' => $existing?->is_default ?? false,
            ]
        );

        LinguaSetting::forgetRemovedLocale($info->code);
        app(NotificationProjector::class)->project($info->code);
        app(TranslationRepository::class)->installLocale($info->code);
    }

    /**
     * Install the default language and seed its storage backend.
     *
     * Creates or updates the default Language record (is_default = true) and
     * seeds its storage: database-mode → syncToDatabase; file-mode → writes lang/ files.
     *
     * Used by lingua:install (file-mode branch) and the Languages Livewire component
     * when it mounts in file mode with no languages configured.
     */
    public static function installDefaultLanguage(): void
    {
        $locale = linguaDefaultLocale();
        $registry = app(LocaleRegistry::class);
        $info = $registry->info($locale);
        $code = $info?->code ?? $locale;
        $isDefault = Language::where('is_default', true)->doesntExist()
            || Language::where('is_default', true)->where('code', $code)->exists();

        Language::updateOrCreate(
            [
                'code' => $code,
                'regional' => $info?->regional ?? null,
            ],
            [
                'type' => $info?->type ?? 'Latn',
                'name' => $info?->name ?? $locale,
                'native' => $info?->native ?? $locale,
                'direction' => $info?->direction ?? 'ltr',
                'is_default' => $isDefault,
            ]
        );

        LinguaSetting::forgetRemovedLocale($code);
        app(NotificationProjector::class)->project($locale);
        app(TranslationRepository::class)->installLocale($locale);
    }

    /**
     * Remove a language by deleting its DB record (DB-native, no filesystem writes).
     *
     * @param  string  $locale  Locale code to remove (e.g., 'it', 'fr', 'de')
     *
     * @throws \InvalidArgumentException when the locale is the default language
     */
    public static function removeLanguage(string $locale): void
    {
        self::validateLocale($locale);

        if (self::isDefaultLocale($locale)) {
            throw new \InvalidArgumentException('[Lingua] The default language cannot be removed');
        }

        Language::where('code', $locale)->delete();

        // The query delete bypasses model events: drop the cached list by hand, now and after commit.
        app(InstalledLocales::class)->forget();
        // On the languages connection, like the model listeners: a host may keep it apart from the default one.
        (new Language)->getConnection()->afterCommit(fn () => app(InstalledLocales::class)->forget());

        LinguaSetting::markLocaleRemoved($locale);

        // Inside a transaction the lang files change only after the commit.
        DB::afterCommit(fn () => app(NotificationProjector::class)->unproject($locale));
    }

    /**
     * Check if the specified locale is the default locale.
     *
     * Determines whether the given locale (or current locale if not specified) is marked
     * as the default language in the system.
     *
     * @param  string|null  $locale  The locale code to check. If null, uses the current application locale
     * @return bool True if the locale is the default locale, false otherwise
     *
     * @example
     * if (Lingua::isDefaultLocale('en')) {
     *     // 'en' is the default locale
     * }
     * @example
     * if (Lingua::isDefaultLocale()) {
     *     // Current locale is the default locale
     * }
     */
    public static function isDefaultLocale(?string $locale = null): bool
    {
        $locale = $locale ?? app()->getLocale();

        $installed = app(InstalledLocales::class);
        $info = $installed->info($locale);

        return $info !== null && $info->code === $installed->default();
    }

    /**
     * Get the display name of the specified locale.
     *
     * Retrieves the human-readable name of the language for the given locale code
     * (or current locale if not specified). Returns an empty string if not found.
     *
     * @param  string|null  $locale  The locale code. If null, uses the current application locale
     * @return string The language display name (e.g., 'English', 'French') or empty string
     *
     * @example
     * $name = Lingua::getLocaleName('en');
     * // Returns: 'English'
     * @example
     * $currentName = Lingua::getLocaleName();
     * // Returns the name of the current locale
     */
    public static function getLocaleName(?string $locale = null): string
    {
        $locale = $locale ?? app()->getLocale();

        return app(InstalledLocales::class)->info($locale)?->name ?? '';
    }

    /**
     * Get the native name of the specified locale.
     *
     * Retrieves the native language name (in its own language) for the given locale code
     * (or current locale if not specified). Returns an empty string if not found.
     *
     * @param  string|null  $locale  The locale code. If null, uses the current application locale
     * @return string The native language name (e.g., 'English', 'Français', 'Deutsch') or empty string
     *
     * @example
     * $native = Lingua::getLocaleNative('fr');
     * // Returns: 'Français'
     * @example
     * $currentNative = Lingua::getLocaleNative();
     * // Returns the native name of the current locale
     */
    public static function getLocaleNative(?string $locale = null): string
    {
        $locale = $locale ?? app()->getLocale();

        return app(InstalledLocales::class)->info($locale)?->native ?? '';
    }

    /**
     * Get the text direction for the specified locale.
     *
     * Retrieves the writing direction (left-to-right or right-to-left) for the given locale code
     * (or current locale if not specified). Defaults to 'ltr' if not found.
     *
     * @param  string|null  $locale  The locale code. If null, uses the current application locale
     * @return string The text direction: 'ltr' (left-to-right) or 'rtl' (right-to-left)
     *
     * @example
     * $direction = Lingua::getDirection('ar');
     * // Returns: 'rtl'
     * @example
     * $direction = Lingua::getDirection('en');
     * // Returns: 'ltr'
     */
    public static function getDirection(?string $locale = null): string
    {
        $locale = $locale ?? app()->getLocale();

        return app(InstalledLocales::class)->info($locale)?->direction ?? 'ltr';
    }

    /**
     * Synchronize translations from local filesystem to database.
     *
     * Reads all translation files from the local filesystem (lang directory) and
     * syncs them to the database, updating or creating translation records as needed.
     *
     *
     * @example
     * Lingua::syncToDatabase();
     * // All local translation files are now synced to the database
     */
    public static function syncToDatabase(): void
    {
        Translation::syncToDatabase();
    }

    /**
     * Synchronize translations from database to local filesystem.
     *
     * Exports all translation records from the database and writes them to
     * translation files in the local filesystem (lang directory).
     *
     *
     * @example
     * Lingua::syncToLocal();
     * // All database translations are now synced to local files
     */
    public static function syncToLocal(): void
    {
        Translation::syncToLocal();
    }

    /**
     * Get all installed languages.
     *
     * Retrieves a collection of all Language models that are currently installed
     * in the system.
     *
     * @return Collection|array Collection of Language models
     *
     * @example
     * $languages = Lingua::languages();
     * foreach ($languages as $language) {
     *     echo $language->name;
     * }
     */
    public static function languages(): Collection|array
    {
        return Language::all();
    }

    /**
     * Get all available locale codes.
     *
     * Retrieves an array of all locale codes that are available in the system,
     * regardless of whether they are installed or not.
     *
     * @return array Array of available locale codes (e.g., ['en', 'fr', 'de', 'es', ...])
     *
     * @example
     * $available = Lingua::available();
     * // Returns: ['en', 'fr', 'de', 'es', 'it', ...]
     */
    public static function available(): array
    {
        return app(LocaleRegistry::class)->availableCodes();
    }

    /**
     * Get all installed locale codes.
     *
     * Retrieves an array of locale codes for all languages that are currently
     * installed in the system.
     *
     * @return array Array of installed locale codes (e.g., ['en', 'fr', 'de'])
     *
     * @example
     * $installed = Lingua::installed();
     * // Returns: ['en', 'fr']
     */
    public static function installed(): array
    {
        return app(InstalledLocales::class)->codes();
    }

    /**
     * Get all locale codes that are available but not installed.
     *
     * Compares available locales with installed locales and returns the difference,
     * sorted alphabetically. These are locales that can be installed.
     *
     * @return array Array of non-installed locale codes (e.g., ['de', 'es', 'it'])
     *
     * @example
     * $notInstalled = Lingua::notInstalled();
     * // Returns: ['de', 'es', 'it', ...]
     */
    public static function notInstalled(): array
    {
        $installed = self::installed();
        $available = array_diff(app(LocaleRegistry::class)->availableCodes(), $installed);
        asort($available);

        return array_values($available);
    }

    /**
     * Check if a locale is available but not installed.
     *
     * Determines whether the specified locale code exists in the list of available
     * locales that are not yet installed in the system.
     *
     * @param  string|null  $locale  The locale code to check
     * @return bool True if the locale is available but not installed, false otherwise
     *
     * @example
     * if (Lingua::isAvailable('de')) {
     *     // German is available and can be installed
     * }
     */
    public static function isAvailable(?string $locale = null): bool
    {
        return ! empty($locale) && in_array($locale, self::notInstalled());
    }

    /**
     * Check if a locale is installed.
     *
     * Determines whether the specified locale code exists in the list of
     * installed languages in the system.
     *
     * @param  string|null  $locale  The locale code to check
     * @return bool True if the locale is installed, false otherwise
     *
     * @example
     * if (Lingua::isInstalled('fr')) {
     *     // French is installed
     * }
     */
    public static function isInstalled(?string $locale = null): bool
    {
        return ! empty($locale) && in_array($locale, self::installed());
    }

    /**
     * Get a Language model by locale code.
     *
     * Retrieves the Language model for the specified locale code.
     * Returns null if the language is not found.
     *
     * @param  string|null  $locale  The locale code to retrieve
     * @return Language|null Language model instance or null
     *
     * @example
     * $language = Lingua::get('en');
     * if ($language) {
     *     echo $language->name;
     * }
     */
    public static function get(?string $locale = null): ?Language
    {
        return Language::where('code', $locale)->first();
    }

    /**
     * Get the default Language model.
     *
     * Retrieves the Language model that is marked as the default language
     * in the system. Returns null if no default language is set.
     *
     * @return Language|null Default Language model instance or null
     *
     * @example
     * $defaultLanguage = Lingua::getDefault();
     * echo $defaultLanguage->code; // e.g., 'en'
     */
    public static function getDefault(): ?Language
    {
        return Language::where('is_default', true)->first();
    }

    /**
     * Get detailed information about a locale.
     *
     * Retrieves LocaleInfo for the specified locale from the static registry,
     * resolving both code ('en') and regional ('en_US') forms.
     *
     * @param  mixed  $locale  The locale code to get information for
     * @return LocaleInfo|null LocaleInfo object, or null when unknown
     *
     * @example
     * $info = Lingua::info('en-US');
     * echo $info->native; // 'English'
     */
    public static function info(mixed $locale): ?LocaleInfo
    {
        return app(LocaleRegistry::class)->info((string) $locale);
    }

    /**
     * Get the fallback Language model.
     *
     * Retrieves the Language model for the application's fallback locale.
     * The fallback locale is used when a translation is not available in the current locale.
     * Returns null if the fallback language is not found.
     *
     * @return Language|null Fallback Language model instance or null
     *
     * @example
     * $fallback = Lingua::getFallback();
     * echo $fallback->code; // e.g., 'en'
     */
    public static function getFallback(): ?Language
    {
        return Language::where('code', app()->getFallbackLocale())->first();
    }

    /**
     * Get all translations.
     *
     * Retrieves a collection of all Translation models stored in the database,
     * regardless of locale or group.
     *
     * @return Collection|array Collection of Translation models
     *
     * @example
     * $translations = Lingua::translations();
     * foreach ($translations as $translation) {
     *     echo $translation->key;
     * }
     */
    public static function translations(): Collection|array
    {
        return app(TranslationRepository::class)->all(includeVendor: true);
    }

    /**
     * Get all translations for a specific key across all locales.
     *
     * Retrieves an associative array of all translations for the given key,
     * where keys are locale codes and values are translated strings.
     * Returns null if the translation key is not found.
     *
     * @param  string|null  $key  The translation key (e.g., 'welcome.message')
     * @return array Associative array of translations (e.g., ['en' => 'Hello', 'fr' => 'Bonjour']) or empty array
     *
     * @example
     * $translations = Lingua::getTranslations('welcome.message');
     * // Returns: ['en' => 'Welcome', 'fr' => 'Bienvenue', 'de' => 'Willkommen']
     */
    public static function getTranslations(?string $key): array
    {
        return app(TranslationRepository::class)->findByKey((string) $key)?->text ?? [];
    }

    /**
     * Get a translation for a specific key and locale.
     *
     * Retrieves the translated string for the given key in the specified locale
     * (or current locale if not specified). Returns an empty string if not found.
     *
     * @param  string|null  $key  The translation key (e.g., 'welcome.message')
     * @param  string|null  $locale  The locale code. If null, uses the current application locale
     * @return string The translated string or empty string if not found
     *
     * @example
     * $welcome = Lingua::getTranslation('welcome.message', 'fr');
     * // Returns: 'Bienvenue'
     * @example
     * $currentWelcome = Lingua::getTranslation('welcome.message');
     * // Returns translation in current locale
     */
    public static function getTranslation(?string $key, ?string $locale = null): string
    {
        $locale = $locale ?? app()->getLocale();

        return app(TranslationRepository::class)->findByKey((string) $key)?->value($locale) ?? '';
    }

    /**
     * Set a translation for a specific key and locale.
     *
     * Updates or creates a translation for the given key in the specified locale
     * (or current locale if not specified). The translation is saved to the database.
     *
     * @param  string|null  $key  The translation key (e.g., 'welcome.message')
     * @param  string  $value  The translated string value
     * @param  string|null  $locale  The locale code. If null, uses the current application locale
     *
     * @example
     * Lingua::setTranslation('welcome.message', 'Bienvenue', 'fr');
     * // Sets French translation for 'welcome.message'
     * @example
     * Lingua::setTranslation('welcome.message', 'Welcome');
     * // Sets translation for current locale
     */
    public static function setTranslation(?string $key, string $value, ?string $locale = null): void
    {
        $locale = $locale ?? app()->getLocale();
        $line = app(TranslationRepository::class)->findByKey((string) $key);
        if (! $line) {
            return;
        }
        app(TranslationRepository::class)->setValue($line, $locale, $value);
    }

    /**
     * Remove a translation for a specific key and locale.
     *
     * Deletes the translation for the given key in the specified locale
     * (or current locale if not specified). If the locale is the default locale,
     * the entire translation record is deleted. Vendor translations cannot be deleted.
     *
     * @param  string|null  $key  The translation key (e.g., 'welcome.message')
     * @param  string|null  $locale  The locale code. If null, uses the current application locale
     *
     * @throws VendorTranslationProtectedException If attempting to delete a vendor translation
     *
     * @example
     * Lingua::forgetTranslation('welcome.message', 'fr');
     * // Removes French translation for 'welcome.message'
     * @example
     * Lingua::forgetTranslation('welcome.message');
     * // Removes translation for current locale
     */
    public static function forgetTranslation(?string $key, ?string $locale = null): void
    {
        $locale = $locale ?? app()->getLocale();
        $repo = app(TranslationRepository::class);
        $line = $repo->findByKey((string) $key);
        if (! $line) {
            return;
        }
        if (self::isDefaultLocale($locale)) {
            $repo->deleteKey($line);
        } else {
            $repo->forgetLocale($line, $locale);
        }
    }

    /**
     * Get translations by group.
     *
     * Retrieves a collection of Translation lines that belong to the specified group.
     * Optionally filters to only include translations that have a value for the specified locale.
     *
     * @param  string  $group  The translation group name (e.g., 'messages', 'validation')
     * @param  string|null  $locale  Optional locale code to filter translations
     * @return Collection|array Collection of TranslationLine objects
     *
     * @example
     * $messages = Lingua::getTranslationByGroup('messages');
     * // Returns all translations in the 'messages' group
     * @example
     * $frenchMessages = Lingua::getTranslationByGroup('messages', 'fr');
     * // Returns translations in 'messages' group that have French translations
     */
    public static function getTranslationByGroup(string $group, ?string $locale = null): Collection|array
    {
        if ($locale !== null) {
            self::validateLocale($locale);
        }

        return app(TranslationRepository::class)->byGroup(
            Str::of($group)->squish()->trim()->toString(),
            $locale,
        );
    }

    /**
     * Get the default locale code.
     *
     * Retrieves the locale code of the default language. Falls back to the
     * configuration value 'lingua.default_locale' or 'en' if no default is set.
     *
     * @return string The default locale code (e.g., 'en', 'fr')
     *
     * @example
     * $default = Lingua::getDefaultLocale();
     * // Returns: 'en'
     */
    public static function getDefaultLocale(): string
    {
        return app(InstalledLocales::class)->default() ?? config('lingua.default_locale', 'en');
    }

    /**
     * Get the default locale's slug for a translated route.
     *
     * Use it as the URI of a route declared inside `Route::lingua()`: the route then also
     * answers under the slug each installed locale has for the key. Outside a
     * `Route::lingua()` callback it only returns the slug. A missing translation
     * falls back to the key itself.
     *
     * @param  string  $key  The translation key (e.g., 'routes.courses')
     * @return string The default locale's slug (e.g., 'courses')
     *
     * @example
     * Route::lingua(function () {
     *     Route::get(Lingua::transRoute('routes.courses'), CoursesController::class)->name('courses');
     * });
     */
    public static function transRoute(string $key): string
    {
        return app(LocalizedRouteRegistrar::class)->slug($key);
    }

    /**
     * Get the URL of a page in another locale.
     *
     * Without `$url` it is the page being served by a `Route::lingua()` route (route,
     * parameters and query string; inside a Livewire update the query string comes from the
     * referer). With `$url` it is the Lingua route matching that internal URL (matched as a
     * GET request). The result is the same route and parameters in `$locale`, with the
     * translated slug of that locale and the query string kept; the fragment is dropped.
     *
     * A locale that is not installed is replaced by the current locale. An internal URL that
     * matches no Lingua route is returned unchanged. A URL that is not an internal path (another
     * host, `//host`, another scheme, a backslash or control character, no leading slash) is never
     * rewritten into an application URL: the application root URL is returned instead. The result
     * is always safe as a navigation target, and must still be escaped when it is printed.
     *
     * @param  string|null  $locale  The target locale code (null: the current locale)
     * @param  string|null  $url  An internal path or an absolute URL of this application (null: the current page)
     * @return string The absolute URL of the page in the locale; outside a Lingua page the current URL
     *                (`url()->full()`); an internal URL that matches no Lingua route unchanged (it can be
     *                relative, e.g. '/lingua/languages'); the application root for a URL that is not internal
     *
     * @example
     * // On /it/corsi/5?tab=2
     * Lingua::localizedUrl('en');
     * // Returns: 'https://example.com/en/courses/5?tab=2'
     */
    public static function localizedUrl(?string $locale = null, ?string $url = null): string
    {
        $page = self::localizedPage($url);

        if ($page === null) {
            return self::unchangedUrl($url);
        }

        [$route, $parameters, $query] = $page;

        $code = ($locale === null ? null : app(InstalledLocales::class)->info($locale)?->code) ?? self::currentLocale();
        $formatter = app(LocalizedPathFormatter::class);
        $relative = trim($formatter->fill(self::defaultUri($route), $parameters), '/');
        $path = $formatter('/'.$code.($relative === '' ? '' : '/'.$relative), $route);

        return self::appUrl($path, $query);
    }

    /**
     * Get the URL of a page without the locale segment.
     *
     * The unprefixed variant of the route, with the default locale's slug and the query
     * string kept. Without `$url` it is the page being served by a `Route::lingua()` route.
     * The rules for `$url` are those of `localizedUrl()`.
     *
     * @param  string|null  $url  An internal path or an absolute URL of this application (null: the current page)
     * @return string The absolute URL of the unprefixed page; outside a Lingua page the current URL
     *                (`url()->full()`); an internal URL that matches no Lingua route unchanged (it can be
     *                relative, e.g. '/lingua/languages'); the application root for a URL that is not internal
     *
     * @example
     * // On /it/corsi/5
     * Lingua::nonLocalizedUrl();
     * // Returns: 'https://example.com/courses/5'
     */
    public static function nonLocalizedUrl(?string $url = null): string
    {
        $page = self::localizedPage($url);

        if ($page === null) {
            return self::unchangedUrl($url);
        }

        [$route, $parameters, $query] = $page;

        return self::appUrl('/'.trim(app(LocalizedPathFormatter::class)->fill(self::defaultUri($route), $parameters), '/'), $query);
    }

    /**
     * Get the installed locales, ordered by their sort value.
     *
     * @return array<string, LocaleInfo> Locale metadata keyed by locale code
     *
     * @example
     * foreach (Lingua::supportedLocales() as $code => $info) {
     *     echo $info->native;
     * }
     */
    public static function supportedLocales(): array
    {
        return app(InstalledLocales::class)->all();
    }

    /**
     * Get the codes of the installed locales, ordered by their sort value.
     *
     * @return list<string>
     *
     * @example
     * $codes = Lingua::localesOrder();
     * // Returns: ['en', 'it']
     */
    public static function localesOrder(): array
    {
        return app(InstalledLocales::class)->codes();
    }

    /**
     * Get the locale of the current request.
     *
     * @return string The application locale code (e.g., 'it')
     *
     * @example
     * $locale = Lingua::currentLocale();
     */
    public static function currentLocale(): string
    {
        return app()->getLocale();
    }

    /**
     * Get the text direction of the current locale.
     *
     * @return string 'ltr' or 'rtl'; 'ltr' when the locale is not installed
     *
     * @example
     * $direction = Lingua::currentDirection();
     * // Returns: 'rtl' for Arabic
     */
    public static function currentDirection(): string
    {
        return app(InstalledLocales::class)->info(self::currentLocale())?->direction ?? 'ltr';
    }

    /**
     * The Lingua page a URL helper works on: the localized variant of its route, the route
     * parameters without the locale and the query string. Null when there is none.
     *
     * @return array{0: Route, 1: array<string, mixed>, 2: ?string}|null
     */
    private static function localizedPage(?string $url): ?array
    {
        if ($url === null) {
            $current = app(LocalizedRequest::class);
            $route = $current->route();

            if ($route === null) {
                return null;
            }

            $query = $current->query();
        } else {
            $target = self::internalTarget($url);

            if ($target === null) {
                return null;
            }

            [$path, $query] = $target;
            $request = Request::create($path.($query === null ? '' : '?'.$query));
            $route = null;

            foreach (app('router')->getRoutes()->getRoutes() as $candidate) {
                if (is_array($candidate->getAction('lingua')) && $candidate->matches($request)) {
                    // Bind a copy: the matched route may be the one handling the current request.
                    $route = clone $candidate;
                    $route->bind($request);

                    break;
                }
            }

            if ($route === null) {
                return null;
            }
        }

        $localized = self::localizedVariant($route);

        if ($localized === null) {
            return null;
        }

        return [$localized, Arr::except($route->originalParameters(), 'locale'), $query];
    }

    /**
     * The `{locale}` variant of a Lingua route: the route itself, or the sibling of an
     * unprefixed or translated-slug variant.
     */
    private static function localizedVariant(Route $route): ?Route
    {
        $lingua = $route->getAction('lingua');
        $variant = is_array($lingua) ? ($lingua['variant'] ?? null) : null;

        if ($variant === 'localized') {
            return $route;
        }

        if ($variant !== 'unprefixed' && $variant !== 'slug') {
            return null;
        }

        $locale = (string) ($lingua['locale'] ?? '');
        $relative = trim($variant === 'slug' ? substr($route->uri(), strlen($locale)) : $route->uri(), '/');
        $routes = app('router')->getRoutes();

        // A named variant is `<name>.lingua-unprefixed` or `<name>.lingua-<locale>`: one lookup by
        // name. A cached route collection builds every Route again on getRoutes(), so the scan
        // below is only for unnamed routes.
        $name = $route->getName();

        if ($name !== null && preg_match('/^(.+)\.lingua-[^.]+$/', $name, $matches) === 1) {
            $candidate = $routes->getByName($matches[1]);

            if ($candidate !== null && self::isLocalizedSiblingOf($candidate, $route, $variant, $locale, $relative)) {
                return $candidate;
            }
        }

        foreach ($routes->getRoutes() as $candidate) {
            if (self::isLocalizedSiblingOf($candidate, $route, $variant, $locale, $relative)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Whether a route is the `{locale}` variant an unprefixed or translated-slug variant was copied from.
     */
    private static function isLocalizedSiblingOf(Route $candidate, Route $route, string $variant, string $locale, string $relative): bool
    {
        $other = $candidate->getAction('lingua');

        if (! is_array($other) || ($other['variant'] ?? null) !== 'localized') {
            return false;
        }

        if ($candidate->methods() !== $route->methods()
            || $candidate->getAction('uses') !== $route->getAction('uses')
            || $candidate->getDomain() !== $route->getDomain()) {
            return false;
        }

        $own = $variant === 'slug' ? ($other['slugs'][$locale] ?? null) : self::defaultUri($candidate);

        return $own === $relative;
    }

    /**
     * The URI of a localized variant without the `{locale}` segment (the default slug).
     */
    private static function defaultUri(Route $route): string
    {
        return trim(LocalizedRouteRegistrar::withoutLocaleSegment($route->uri()), '/');
    }

    /**
     * The path and query string of a URL that points into this application, or null.
     *
     * Accepts an absolute path (`/x`, never `//x`) and an absolute URL on the application host.
     * Anything else (another host, another scheme, a backslash, a control character) is null.
     *
     * @return array{0: string, 1: ?string}|null
     */
    private static function internalTarget(string $url): ?array
    {
        if (preg_match('/[\x00-\x1f\x7f\\\\]/', $url) === 1) {
            return null;
        }

        $parts = parse_url($url);

        // Userinfo (`http://evil.example@host/`) has no place in an internal URL.
        if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        if (isset($parts['scheme']) || isset($parts['host'])) {
            $root = parse_url(url()->to('/'));
            $scheme = strtolower($parts['scheme'] ?? '');

            if (! is_array($root) || ($scheme !== '' && $scheme !== 'http' && $scheme !== 'https')
                || strcasecmp($parts['host'] ?? '', $root['host'] ?? '') !== 0
                || ($parts['port'] ?? null) !== ($root['port'] ?? null)) {
                return null;
            }
        } elseif (! str_starts_with($url, '/')) {
            return null;
        }

        $path = $parts['path'] ?? '/';
        $query = $parts['query'] ?? null;

        return [str_starts_with($path, '/') ? $path : '/'.$path, $query === '' ? null : $query];
    }

    /**
     * What a URL helper returns when the URL is no Lingua page: the current URL, the given
     * internal URL unchanged, or the application root for a URL that is not internal.
     */
    private static function unchangedUrl(?string $url): string
    {
        if ($url === null) {
            return url()->full();
        }

        return self::internalTarget($url) === null ? url()->to('/') : $url;
    }

    /**
     * An absolute URL built from the application root and a rebuilt path, never from request input
     * alone, so the host can only be the application's.
     */
    private static function appUrl(string $path, ?string $query): string
    {
        return rtrim(url()->to('/'), '/').$path.($query === null || $query === '' ? '' : '?'.$query);
    }

    /**
     * Check if a locale exists in the system.
     *
     * Determines whether a Language record exists for the specified locale code
     * (by either code or regional code).
     *
     * @param  string  $locale  The locale code to check
     * @return bool True if the locale exists, false otherwise
     *
     * @example
     * if (Lingua::hasLocale('en-US')) {
     *     // Language exists
     * }
     */
    public static function hasLocale(string $locale): bool
    {
        return app(InstalledLocales::class)->has($locale);
    }

    /**
     * Set the default locale for the application.
     *
     * Marks the specified locale as the default language in the system.
     * All other languages will have their is_default flag set to false.
     *
     * @param  string  $locale  The locale code to set as default
     *
     * @throws ModelNotFoundException If the locale is not found
     *
     * @example
     * Lingua::setDefaultLocale('fr');
     * // French is now the default language
     */
    public static function setDefaultLocale(string $locale): void
    {
        $language = self::language($locale)->firstOrFail();
        Language::setDefault($language);
    }

    /**
     * Get translation statistics for a locale.
     *
     * Retrieves statistical information about translations for the specified locale
     * (or current locale if not specified), such as total translations, completed,
     * and missing translations.
     *
     * @param  string|null  $locale  The locale code. If null, uses the current application locale
     * @return array Associative array containing translation statistics
     *
     * @example
     * $stats = Lingua::getLocaleStats('fr');
     * // Returns: ['total' => 100, 'translated' => 85, 'missing' => 15, ...]
     * @example
     * $currentStats = Lingua::getLocaleStats();
     * // Returns statistics for current locale
     */
    public static function getLocaleStats(?string $locale = null): array
    {
        $locale = $locale ?? app()->getLocale();

        return app(TranslationRepository::class)->localeStats($locale);
    }

    /**
     * Get all languages with translation statistics.
     *
     * Retrieves a collection of all Language models enriched with translation
     * statistics (e.g., total translations, completion percentage, etc.).
     *
     * @return Collection|array Collection of Language models with statistics
     *
     * @example
     * $languages = Lingua::languagesWithStatistics();
     * foreach ($languages as $language) {
     *     echo "{$language->name}: {$language->completion_percentage}%";
     * }
     */
    public static function languagesWithStatistics(): Collection|array
    {
        return Language::withStatistics()->get();
    }

    /**
     * Get vendor translations.
     *
     * Retrieves a collection of Translation models for a specific vendor package.
     * Optionally filters to only include translations that have a value for the specified locale.
     *
     * @param  string  $vendor  The vendor package name (e.g., 'laravel', 'spatie')
     * @param  string|null  $locale  Optional locale code to filter translations
     * @return Collection|array Collection of Translation models
     *
     * @example
     * $laravelTranslations = Lingua::getVendorTranslations('laravel');
     * // Returns all Laravel vendor translations
     * @example
     * $laravelFrench = Lingua::getVendorTranslations('laravel', 'fr');
     * // Returns Laravel vendor translations that have French translations
     */
    public static function getVendorTranslations(string $vendor, ?string $locale = null): Collection|array
    {
        if ($locale !== null) {
            self::validateLocale($locale);
        }

        return app(TranslationRepository::class)->vendor(
            Str::of($vendor)->squish()->trim()->toString(),
            $locale,
        );
    }

    /**
     * Set a vendor translation.
     *
     * Updates a translation for a specific vendor package, group, and key in the specified locale
     * (or current locale if not specified). The translation is saved to the database.
     *
     * @param  string  $vendor  The vendor package name (e.g., 'laravel', 'spatie')
     * @param  string  $group  The translation group name (e.g., 'validation', 'passwords')
     * @param  string  $key  The translation key (e.g., 'required', 'min.string')
     * @param  string  $value  The translated string value
     * @param  string|null  $locale  The locale code. If null, uses the current application locale
     *
     * @throws ModelNotFoundException If the vendor translation is not found
     *
     * @example
     * Lingua::setVendorTranslation('laravel', 'validation', 'required', 'Ce champ est requis', 'fr');
     * // Sets French translation for Laravel's validation.required message
     * @example
     * Lingua::setVendorTranslation('laravel', 'passwords', 'reset', 'Password has been reset');
     * // Sets translation for current locale
     */
    public static function setVendorTranslation(string $vendor, string $group, string $key, string $value,
        ?string $locale = null): void
    {
        $locale = $locale ?? app()->getLocale();
        $repo = app(TranslationRepository::class);
        $line = $repo->find(
            group: Str::of($group)->squish()->trim()->toString(),
            key: Str::of($key)->squish()->trim()->toString(),
            isVendor: true,
            vendor: Str::of($vendor)->squish()->trim()->toString(),
        );
        if (! $line) {
            throw new ModelNotFoundException;
        }
        $repo->setValue($line, $locale, $value);
    }
}
