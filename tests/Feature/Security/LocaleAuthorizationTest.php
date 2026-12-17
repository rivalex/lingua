<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Rivalex\Lingua\Livewire\Export;
use Rivalex\Lingua\Livewire\Import;
use Rivalex\Lingua\Livewire\Language\Create as LanguageCreate;
use Rivalex\Lingua\Livewire\Language\Delete as LanguageDelete;
use Rivalex\Lingua\Livewire\Language\Row as LanguageRow;
use Rivalex\Lingua\Livewire\Language\SetDefault as LanguageSetDefault;
use Rivalex\Lingua\Livewire\Language\Sort as LanguageSort;
use Rivalex\Lingua\Livewire\Language\Table as LanguageTable;
use Rivalex\Lingua\Livewire\Languages;
use Rivalex\Lingua\Livewire\Settings;
use Rivalex\Lingua\Livewire\Statistics;
use Rivalex\Lingua\Livewire\Translation\Create;
use Rivalex\Lingua\Livewire\Translation\Delete;
use Rivalex\Lingua\Livewire\Translation\Row;
use Rivalex\Lingua\Livewire\Translation\Update;
use Rivalex\Lingua\Livewire\Translations;
use Rivalex\Lingua\Models\Language;
use Rivalex\Lingua\Models\Translation;
use Rivalex\Lingua\Support\LocaleAuthorizer;
use Rivalex\Lingua\Transfer\TransferSchema;

/*
 * Optional per-locale authorization.
 *
 * The suite TestCase defines 'manage-lingua' as allow-all and seeds 'en' as the
 * default language. Cases add 'fr' and 'it' and define the per-locale ability with
 * a callback that allows the codes held in $this->allowed.
 */

beforeEach(function (): void {
    Language::factory()->create(['code' => 'fr', 'is_default' => false]);
    Language::factory()->create(['code' => 'it', 'is_default' => false]);
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->allowed = [];
});

/**
 * Define the per-locale ability so it allows the codes held in the test list.
 */
function defineLocaleAbility(object $test, string $name = 'manage-lingua-locale'): void
{
    Gate::define($name, fn (GenericUser $user, string $locale): bool => in_array($locale, $test->allowed, true));
}

describe('authorizer', function (): void {
    it('allows everything when the ability is not defined', function (): void {
        $authorizer = app(LocaleAuthorizer::class);

        expect($authorizer->enabled())->toBeFalse()
            ->and($authorizer->allows('it'))->toBeTrue()
            ->and($authorizer->allowsAll())->toBeTrue();
    });

    it('is disabled by a null or empty config value', function (mixed $value): void {
        defineLocaleAbility($this);
        config(['lingua.locale_gate' => $value]);

        $authorizer = app(LocaleAuthorizer::class);

        expect($authorizer->enabled())->toBeFalse()
            ->and($authorizer->allows('it'))->toBeTrue();
    })->with([null, '']);

    it('follows the ability when it is defined', function (): void {
        $this->allowed = ['fr'];
        defineLocaleAbility($this);

        $authorizer = app(LocaleAuthorizer::class);

        expect($authorizer->enabled())->toBeTrue()
            ->and($authorizer->allows('fr'))->toBeTrue()
            ->and($authorizer->allows('it'))->toBeFalse()
            ->and($authorizer->filter(['en', 'fr', 'it']))->toBe(['fr'])
            ->and($authorizer->allowsAll())->toBeFalse();

        expect(fn () => $authorizer->authorize('it'))->toThrow(AuthorizationException::class);
    });

    it('allows all languages when the ability allows every code', function (): void {
        $this->allowed = ['en', 'fr', 'it'];
        defineLocaleAbility($this);

        $authorizer = app(LocaleAuthorizer::class);

        expect($authorizer->allowsAll())->toBeTrue();
        $authorizer->authorizeAll();
    });

    it('throws from authorizeAll when a language is denied', function (): void {
        $this->allowed = ['en'];
        defineLocaleAbility($this);

        expect(fn () => app(LocaleAuthorizer::class)->authorizeAll())->toThrow(AuthorizationException::class);
    });

    it('memoizes answers per acting user and locale', function (): void {
        $calls = 0;
        Gate::define('manage-lingua-locale', function (GenericUser $user, string $locale) use (&$calls): bool {
            $calls++;

            return true;
        });

        $authorizer = app(LocaleAuthorizer::class);
        $authorizer->allows('fr');
        $authorizer->allows('fr');

        expect($calls)->toBe(1);

        $this->actingAs(new GenericUser(['id' => 2]));
        $authorizer->allows('fr');

        expect($calls)->toBe(2);
    });

    it('reads the installed languages once per acting user for allowsAll', function (): void {
        $this->allowed = ['en', 'fr', 'it'];
        defineLocaleAbility($this);
        $authorizer = app(LocaleAuthorizer::class);

        $queries = 0;
        DB::listen(function ($query) use (&$queries): void {
            if (str_contains($query->sql, 'languages')) {
                $queries++;
            }
        });

        expect($authorizer->allowsAll())->toBeTrue()
            ->and($authorizer->allowsAll())->toBeTrue()
            ->and($queries)->toBe(1);

        $this->actingAs(new GenericUser(['id' => 2]));

        expect($authorizer->allowsAll())->toBeTrue()
            ->and($queries)->toBe(2);
    });

    it('denies a guest when the callback requires a user', function (): void {
        Gate::define('manage-lingua-locale', fn (GenericUser $user, string $locale): bool => true);
        auth()->forgetGuards();

        expect(app(LocaleAuthorizer::class)->allows('fr'))->toBeFalse();
    });

    it('follows a custom ability name from the config', function (): void {
        $this->allowed = ['fr'];
        defineLocaleAbility($this, 'translate-locale');
        config(['lingua.locale_gate' => 'translate-locale']);

        $authorizer = app(LocaleAuthorizer::class);

        expect($authorizer->enabled())->toBeTrue()
            ->and($authorizer->allows('fr'))->toBeTrue()
            ->and($authorizer->allows('it'))->toBeFalse();
    });
});

/**
 * Create a text translation holding a value for en, fr and it.
 */
function makeLocaleTranslation(): Translation
{
    return Translation::create([
        'group' => 'test',
        'key' => 'locale_auth_'.uniqid(),
        'type' => 'text',
        'text' => ['en' => 'English value', 'fr' => 'Valeur francaise', 'it' => 'Valore italiano'],
        'is_vendor' => false,
        'vendor' => null,
    ]);
}

describe('translations', function (): void {
    it('forbids the page on a language that is not allowed', function (): void {
        $this->allowed = ['fr'];
        defineLocaleAbility($this);

        Livewire::test(Translations::class, ['locale' => 'it'])->assertForbidden();
    });

    it('offers only the allowed languages and falls back to the first one', function (): void {
        $this->allowed = ['fr'];
        defineLocaleAbility($this);
        $native = Language::where('code', 'fr')->value('native');

        Livewire::test(Translations::class, ['locale' => 'fr'])
            ->assertSet('availableLocale', ['fr' => $native])
            ->assertSet('currentLocale', 'fr');

        Livewire::test(Translations::class)
            ->assertSet('availableLocale', ['fr' => $native])
            ->assertSet('currentLocale', 'fr')
            ->assertSet('canCreateKeys', false)
            ->assertDontSeeLivewire(Create::class);
    });

    it('is forbidden when no language is allowed', function (): void {
        $this->allowed = [];
        defineLocaleAbility($this);

        Livewire::test(Translations::class)->assertForbidden();
    });

    it('keeps the current language when the switch targets a forbidden one', function (): void {
        $this->allowed = ['fr'];
        defineLocaleAbility($this);

        Livewire::test(Translations::class, ['locale' => 'fr'])
            ->set('currentLocale', 'it')
            ->assertSet('currentLocale', 'fr')
            ->assertNoRedirect();
    });

    it('forbids a row write on a language that is not allowed and stores an allowed one', function (): void {
        $this->allowed = ['fr'];
        defineLocaleAbility($this);
        $translation = makeLocaleTranslation();
        $identity = $translation->group.'|'.$translation->key.'|0|';

        Livewire::test(Row::class, ['translationIdentity' => $identity, 'currentLocale' => 'it'])
            ->set('value', 'Nuovo valore')
            ->assertForbidden();

        expect($translation->fresh()->text['it'])->toBe('Valore italiano');

        Livewire::test(Row::class, ['translationIdentity' => $identity, 'currentLocale' => 'fr'])
            ->set('value', 'Nouvelle valeur')
            ->assertHasNoErrors();

        expect($translation->fresh()->text['fr'])->toBe('Nouvelle valeur');
    });

    it('forbids a row write after the permission is revoked', function (): void {
        $this->allowed = ['fr', 'it'];
        defineLocaleAbility($this);
        $translation = makeLocaleTranslation();
        $identity = $translation->group.'|'.$translation->key.'|0|';

        $component = Livewire::test(Row::class, ['translationIdentity' => $identity, 'currentLocale' => 'it']);

        $this->allowed = ['fr'];
        app()->forgetScopedInstances();

        $component->set('value', 'Nuovo valore')->assertForbidden();

        expect($translation->fresh()->text['it'])->toBe('Valore italiano');
    });

    it('needs the ability on the default language to change identity and type', function (): void {
        $this->allowed = ['fr'];
        defineLocaleAbility($this);
        $translation = makeLocaleTranslation();
        $identity = $translation->group.'|'.$translation->key.'|0|';
        $originalKey = $translation->key;

        Livewire::test(Update::class, ['translationIdentity' => $identity, 'currentLocale' => 'en'])
            ->set('key', 'renamed_'.uniqid())
            ->set('translationType', 'html')
            ->call('updateTranslation')
            ->assertForbidden();

        $fresh = $translation->fresh();
        expect($fresh->group)->toBe('test')
            ->and($fresh->key)->toBe($originalKey)
            ->and($fresh->type->value)->toBe('text');

        $this->allowed = ['en'];
        app()->forgetScopedInstances();
        $newKey = 'renamed_'.uniqid();

        Livewire::test(Update::class, ['translationIdentity' => $identity, 'currentLocale' => 'en'])
            ->set('key', $newKey)
            ->call('updateTranslation')
            ->assertHasNoErrors();

        expect($translation->fresh()->key)->toBe($newKey);
    });

    it('forbids a delete on a language that is not allowed', function (): void {
        $this->allowed = ['fr'];
        defineLocaleAbility($this);
        $translation = makeLocaleTranslation();
        $identity = $translation->group.'|'.$translation->key.'|0|';

        Livewire::test(Delete::class, ['translationIdentity' => $identity, 'currentLocale' => 'it'])
            ->call('deleteTranslation')
            ->assertForbidden();

        expect($translation->fresh()->text['it'])->toBe('Valore italiano');

        Livewire::test(Delete::class, ['translationIdentity' => $identity, 'currentLocale' => 'en'])
            ->call('deleteTranslation')
            ->assertForbidden();

        expect(Translation::whereKey($translation->getKey())->exists())->toBeTrue();
    });

    it('needs the ability on the default language to create a key', function (): void {
        $this->allowed = ['fr'];
        defineLocaleAbility($this);
        $group = makeLocaleTranslation()->group;

        Livewire::test(Create::class)
            ->set('group', $group)
            ->set('key', 'locale_created_key')
            ->set('translationType', 'text')
            ->set('textValue', 'Hello')
            ->call('addNewTranslation')
            ->assertForbidden();

        expect(Translation::where('key', 'locale_created_key')->exists())->toBeFalse();

        $this->allowed = ['en'];
        app()->forgetScopedInstances();

        Livewire::test(Create::class)
            ->set('group', $group)
            ->set('key', 'locale_created_key')
            ->set('translationType', 'text')
            ->set('textValue', 'Hello')
            ->call('addNewTranslation')
            ->assertHasNoErrors();

        expect(Translation::where('key', 'locale_created_key')->exists())->toBeTrue();
    });

    it('behaves as before when the ability is not defined', function (): void {
        $translation = makeLocaleTranslation();
        $identity = $translation->group.'|'.$translation->key.'|0|';

        Livewire::test(Translations::class, ['locale' => 'it'])
            ->assertOk()
            ->assertSet('currentLocale', 'it')
            ->assertSet('canCreateKeys', true)
            ->assertSeeLivewire(Create::class);

        Livewire::test(Row::class, ['translationIdentity' => $identity, 'currentLocale' => 'it'])
            ->set('value', 'Nuovo valore')
            ->assertHasNoErrors();

        expect($translation->fresh()->text['it'])->toBe('Nuovo valore');

        Livewire::test(Create::class)
            ->set('group', $translation->group)
            ->set('key', 'locale_default_key')
            ->set('translationType', 'text')
            ->set('textValue', 'Hello')
            ->call('addNewTranslation')
            ->assertHasNoErrors();

        expect(Translation::where('key', 'locale_default_key')->exists())->toBeTrue();
    });

    it('links the missing panel only for an allowed language', function (): void {
        $this->allowed = ['fr'];
        defineLocaleAbility($this);
        $translation = Translation::create([
            'group' => 'test',
            'key' => 'locale_missing_'.uniqid(),
            'type' => 'text',
            'text' => ['en' => 'English value'],
            'is_vendor' => false,
            'vendor' => null,
        ]);
        $url = fn (string $code): string => route('lingua.translations', ['locale' => $code, 'q' => $translation->group.'.'.$translation->key]);

        Livewire::test(Statistics::class)
            ->call('toggleMissingKeys', 'it')
            ->assertSee($translation->key)
            ->assertDontSee($url('it'));

        Livewire::test(Statistics::class)
            ->call('toggleMissingKeys', 'fr')
            ->assertSee($url('fr'));
    });
});

/**
 * Build a bilingual import CSV for the target locale with one existing and one new key.
 */
function makeLocaleImportFile(string $locale, bool $withType = false): UploadedFile
{
    $headers = [TransferSchema::KEY];
    $existing = ['auth.login'];
    $new = ['auth.fresh_key'];

    if ($withType) {
        $headers[] = TransferSchema::TYPE;
        $existing[] = 'html';
        $new[] = 'text';
    }

    $headers[] = TransferSchema::targetHeader($locale);
    $existing[] = 'Valeur importee';
    $new[] = 'Nouvelle cle';

    $content = implode(',', $headers)."\n".implode(',', $existing)."\n".implode(',', $new)."\n";

    return UploadedFile::fake()->createWithContent('import.csv', $content);
}

describe('transfer', function (): void {
    beforeEach(function (): void {
        $this->existing = Translation::create([
            'group' => 'auth',
            'key' => 'login',
            'type' => 'text',
            'text' => ['en' => 'Login', 'fr' => 'Connexion', 'it' => 'Accedi'],
            'is_vendor' => false,
            'vendor' => null,
        ]);
    });

    it('lists only the allowed languages in Import and forbids a target that is not allowed', function (): void {
        $this->allowed = ['fr'];
        defineLocaleAbility($this);

        $codes = Livewire::test(Import::class)->instance()->languages()->pluck('code')->all();
        expect($codes)->toBe(['fr']);

        Livewire::test(Import::class)
            ->set('targetLocale', 'it')
            ->set('file', makeLocaleImportFile('it'))
            ->call('preview')
            ->assertForbidden();

        Livewire::test(Import::class)
            ->set('targetLocale', 'fr')
            ->set('file', makeLocaleImportFile('fr'))
            ->call('preview')
            ->assertSet('previewed', true)
            ->set('targetLocale', 'it')
            ->call('confirm')
            ->assertForbidden();

        expect($this->existing->fresh()->text['it'])->toBe('Accedi')
            ->and(Translation::where('key', 'fresh_key')->exists())->toBeFalse();
    });

    it('updates existing keys and creates none without access to the default language', function (): void {
        $this->allowed = ['fr'];
        defineLocaleAbility($this);

        Livewire::test(Import::class)
            ->set('targetLocale', 'fr')
            ->set('file', makeLocaleImportFile('fr'))
            ->call('preview')
            ->assertSet('updateCount', 1)
            ->assertSet('createCount', 0)
            ->assertSet('skipCount', 1)
            ->assertSet('skipped', [[
                'key' => 'auth.fresh_key',
                'reason' => 'new key (creating keys needs access to the default language)',
            ]])
            ->call('confirm')
            ->assertHasNoErrors();

        expect($this->existing->fresh()->text['fr'])->toBe('Valeur importee')
            ->and(Translation::where('key', 'fresh_key')->exists())->toBeFalse();
    });

    it('leaves the type of an existing key unchanged without access to the default language', function (): void {
        $this->allowed = ['fr'];
        defineLocaleAbility($this);

        Livewire::test(Import::class)
            ->set('targetLocale', 'fr')
            ->set('file', makeLocaleImportFile('fr', withType: true))
            ->call('preview')
            ->call('confirm');

        $fresh = $this->existing->fresh();

        expect($fresh->text['fr'])->toBe('Valeur importee')
            ->and($fresh->type->value)->toBe('text');
    });

    it('creates the key when the default language is allowed too', function (): void {
        $this->allowed = ['en', 'fr'];
        defineLocaleAbility($this);

        Livewire::test(Import::class)
            ->set('targetLocale', 'fr')
            ->set('file', makeLocaleImportFile('fr'))
            ->call('preview')
            ->assertSet('updateCount', 1)
            ->assertSet('createCount', 1)
            ->call('confirm');

        expect($this->existing->fresh()->text['fr'])->toBe('Valeur importee')
            ->and(Translation::where('group', 'auth')->where('key', 'fresh_key')->exists())->toBeTrue();
    });

    it('lists only the allowed languages in Export and hides the native JSON option', function (): void {
        $this->allowed = ['fr'];
        defineLocaleAbility($this);

        expect(Livewire::test(Export::class)->instance()->languages()->pluck('code')->all())->toBe(['fr']);

        Livewire::test(Export::class)
            ->assertSet('scope', 'bilingual')
            ->assertDontSeeHtml('value="json_native"');

        $this->allowed = ['en', 'fr', 'it'];
        app()->forgetScopedInstances();

        Livewire::test(Export::class)->assertSeeHtml('value="json_native"');
    });

    it('guards the export download route', function (): void {
        $this->allowed = ['fr'];
        defineLocaleAbility($this);
        $route = fn (string $scope, string $target = ''): string => route('lingua.transfer.export', [
            'scope' => $scope,
            'filter' => 'all',
            'format' => 'csv',
            'targetLocale' => $target,
            'includeVendor' => '0',
        ]);

        $this->get($route('bilingual', 'it'))->assertForbidden();
        $this->get($route('bilingual', 'fr'))->assertOk();
        $this->get($route('json_native'))->assertForbidden();

        $header = strtok($this->get($route('multi_locale'))->streamedContent(), "\n");

        expect($header)->toContain('en - ')
            ->and($header)->toContain('fr - ')
            ->and($header)->not->toContain('it - ');
    });

    it('behaves as before on the export route when the ability is not defined', function (): void {
        $route = fn (string $scope, string $target = ''): string => route('lingua.transfer.export', [
            'scope' => $scope,
            'filter' => 'all',
            'format' => 'csv',
            'targetLocale' => $target,
            'includeVendor' => '0',
        ]);

        $this->get($route('bilingual', 'it'))->assertOk();
        $this->get(str_replace('format=csv', 'format=json', $route('json_native')))->assertOk();

        $header = strtok($this->get($route('multi_locale'))->streamedContent(), "\n");

        expect($header)->toContain('en - ')
            ->and($header)->toContain('fr - ')
            ->and($header)->toContain('it - ');
    });
});

describe('administration', function (): void {
    /**
     * Mount one of the eight administration components with the arguments its own tests use.
     */
    function mountAdministrationComponent(string $component)
    {
        return match ($component) {
            'languages' => Livewire::test(Languages::class),
            'settings' => Livewire::test(Settings::class),
            'language-create' => Livewire::test(LanguageCreate::class),
            'language-delete' => Livewire::test(LanguageDelete::class, ['language' => Language::where('code', 'fr')->first()]),
            'language-row' => Livewire::test(LanguageRow::class, ['languageId' => Language::where('code', 'fr')->first()->id]),
            'language-set-default' => Livewire::test(LanguageSetDefault::class, ['language' => Language::where('code', 'fr')->first()]),
            'language-sort' => Livewire::test(LanguageSort::class),
            'language-table' => Livewire::test(LanguageTable::class),
        };
    }

    $components = [
        'languages',
        'settings',
        'language-create',
        'language-delete',
        'language-row',
        'language-set-default',
        'language-sort',
        'language-table',
    ];

    it('forbids each administration component when a language is not allowed', function (string $component): void {
        $this->allowed = ['fr'];
        defineLocaleAbility($this);

        mountAdministrationComponent($component)->assertForbidden();
    })->with($components);

    it('mounts each administration component when every language is allowed', function (string $component): void {
        $this->allowed = ['en', 'fr', 'it'];
        defineLocaleAbility($this);

        mountAdministrationComponent($component)->assertOk();
    })->with($components);

    it('forbids the sync to the database', function (): void {
        $this->allowed = ['en', 'fr', 'it'];
        defineLocaleAbility($this);

        $component = Livewire::test(Languages::class)->assertOk();

        $this->allowed = ['fr'];
        app()->forgetScopedInstances();

        $component->call('syncToDatabase')->assertForbidden();
    });

    it('hides the Languages and Settings links from the navigation and keeps the others', function (): void {
        $this->allowed = ['fr'];
        defineLocaleAbility($this);

        Livewire::test(Translations::class, ['locale' => 'fr'])
            ->assertOk()
            ->assertDontSeeHtml(route('lingua.languages'))
            ->assertDontSeeHtml(route('lingua.settings'))
            ->assertSeeHtml(route('lingua.statistics'));
    });

    it('shows the Languages and Settings links when every language is allowed', function (): void {
        $this->allowed = ['en', 'fr', 'it'];
        defineLocaleAbility($this);

        Livewire::test(Translations::class, ['locale' => 'fr'])
            ->assertOk()
            ->assertSeeHtml(route('lingua.languages'))
            ->assertSeeHtml(route('lingua.settings'));
    });

    it('forbids adding a language the user may not manage and creates nothing', function (): void {
        $this->allowed = ['en', 'fr', 'it'];
        defineLocaleAbility($this);

        Livewire::test(LanguageCreate::class)
            ->set('language', 'de')
            ->call('addNewLanguage')
            ->assertForbidden();

        expect(Language::where('code', 'de')->exists())->toBeFalse();
    });

    it('authorizes the stored code, not the regional code that was typed', function (): void {
        Gate::define('manage-lingua-locale', fn (GenericUser $user, string $locale): bool => $locale !== 'de');

        Livewire::test(LanguageCreate::class)
            ->set('language', 'de_DE')
            ->call('addNewLanguage')
            ->assertForbidden();

        expect(Language::where('code', 'de')->exists())->toBeFalse();
    });

    it('mounts Languages and Settings as before when the ability is not defined', function (): void {
        Livewire::test(Languages::class)->assertOk();
        Livewire::test(Settings::class)->assertOk();
    });
});
