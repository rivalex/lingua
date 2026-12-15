<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Js;
use Livewire\Livewire;
use Rivalex\Lingua\Enums\LinguaType;
use Rivalex\Lingua\Livewire\Translation\Row;
use Rivalex\Lingua\Models\Language;
use Rivalex\Lingua\Models\Translation;
use Rivalex\Lingua\Support\TranslationLine;

function makeRowTranslation(): Translation
{
    return Translation::create([
        'group' => 'test',
        'key' => 'row_test_'.uniqid(),
        'type' => 'text',
        'text' => ['en' => 'Default English value'],
        'is_vendor' => false,
        'vendor' => null,
    ]);
}

it('can render `TRANSLATION ROW` component', function () {
    $translation = makeRowTranslation();
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Row::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'en',
    ])->assertStatus(200);

    $translation->delete();
});

it('shows the `default value` for the default locale', function () {
    $translation = makeRowTranslation();
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Row::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'en',
    ])
        ->assertSet('defaultValue', 'Default English value')
        ->assertSet('value', 'Default English value');

    $translation->delete();
});

it('shows empty `value` when locale translation is missing', function () {
    Language::factory()->create(['code' => 'it', 'is_default' => false]);
    $translation = makeRowTranslation();
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Row::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'it',
    ])
        ->assertSet('value', '')
        ->assertSet('defaultValue', 'Default English value');

    $translation->delete();
    Language::where('code', 'it')->delete();
});

it('shows `locale value` when locale translation exists', function () {
    Language::factory()->create(['code' => 'it', 'is_default' => false]);

    $translation = Translation::create([
        'group' => 'test',
        'key' => 'row_it_'.uniqid(),
        'type' => 'text',
        'text' => ['en' => 'English', 'it' => 'Italiano'],
        'is_vendor' => false,
        'vendor' => null,
    ]);
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Row::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'it',
    ])
        ->assertSet('value', 'Italiano')
        ->assertSet('defaultValue', 'English');

    $translation->delete();
    Language::where('code', 'it')->delete();
});

it('`updatedValue` saves translation when value is not empty', function () {
    $translation = makeRowTranslation();
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Row::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'en',
    ])->set('value', 'New saved value');

    $translation->refresh();
    expect($translation->text['en'])->toBe('New saved value');

    $translation->delete();
});

it('`updatedValue` dispatches `updateTranslationModal.{identity}` after saving', function () {
    $translation = makeRowTranslation();
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Row::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'en',
    ])
        ->set('value', 'Updated via row')
        ->assertDispatched('updateTranslationModal.'.$identity);

    $translation->delete();
});

it('`syncFromDefault` copies default value to current locale', function () {
    Language::factory()->create(['code' => 'it', 'is_default' => false]);
    $translation = makeRowTranslation();
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Row::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'it',
    ])
        ->call('syncFromDefault')
        ->assertSet('value', 'Default English value');

    $translation->refresh();
    expect($translation->text['it'])->toBe('Default English value');

    $translation->delete();
    Language::where('code', 'it')->delete();
});

it('`refreshTranslationRow.{identity}` event refreshes the row', function () {
    Language::factory()->create(['code' => 'it', 'is_default' => false]);

    $translation = Translation::create([
        'group' => 'test',
        'key' => 'row_refresh_'.uniqid(),
        'type' => 'text',
        'text' => ['en' => 'Old value', 'it' => 'Old IT value'],
        'is_vendor' => false,
        'vendor' => null,
    ]);
    $identity = $translation->group.'|'.$translation->key.'|0|';

    $component = Livewire::test(Row::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'it',
    ]);

    $component->assertSet('value', 'Old IT value');

    // Update translation externally
    $text = $translation->text;
    $text['it'] = 'New IT value';
    $translation->text = $text;
    $translation->save();

    $component->dispatch('refreshTranslationRow.'.$identity)
        ->assertSet('value', 'New IT value');

    $translation->delete();
    Language::where('code', 'it')->delete();
});

it('renders edit and delete buttons that dispatch the row identity', function () {
    $translation = makeRowTranslation();
    $identity = $translation->group.'|'.$translation->key.'|0|';

    $html = Livewire::test(Row::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'en',
    ])->html();

    $payload = Js::from($identity)->toHtml();

    expect($html)->toContain("\$dispatch('lingua-translation-edit', { identity: ".$payload.' })')
        ->and($html)->toContain("\$dispatch('lingua-translation-delete', { identity: ".$payload.' })');

    $translation->delete();
});

it('mounts a non-vendor default-locale row with a `line` without a find() query', function () {
    $translation = makeRowTranslation();
    $identity = $translation->group.'|'.$translation->key.'|0|';
    $line = new TranslationLine(
        group: $translation->group,
        key: $translation->key,
        groupKey: $translation->group.'.'.$translation->key,
        type: LinguaType::text,
        text: ['en' => 'Default English value'],
        isVendor: false,
        vendor: null,
    );

    $finds = 0;
    DB::listen(function ($query) use (&$finds): void {
        $sql = strtolower($query->sql);

        if (str_contains($sql, 'language_lines') && preg_match('/[`"]key[`"]\s*=\s*\?/', $sql) === 1) {
            $finds++;
        }
    });

    Livewire::test(Row::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'en',
        'line' => $line,
    ])->assertSet('value', 'Default English value');

    expect($finds)->toBe(0);

    $translation->delete();
});

it('mounts with a `line` without a find() query and shows its values', function () {
    Language::factory()->create(['code' => 'it', 'is_default' => false]);
    $translation = Translation::factory()->vendor('acme')->create([
        'group' => 'test', 'key' => 'row_line_'.uniqid(), 'type' => 'text', 'text' => ['en' => 'Value from the page'],
    ]);
    $identity = $translation->group.'|'.$translation->key.'|1|acme';
    $line = new TranslationLine(
        group: $translation->group,
        key: $translation->key,
        groupKey: $translation->group.'.'.$translation->key,
        type: LinguaType::text,
        text: ['en' => 'Value from the page'],
        isVendor: true,
        vendor: 'acme',
    );

    $finds = 0;
    DB::listen(function ($query) use (&$finds): void {
        $sql = strtolower($query->sql);

        if (str_contains($sql, 'language_lines') && preg_match('/[`"]key[`"]\s*=\s*\?/', $sql) === 1) {
            $finds++;
        }
    });

    Livewire::test(Row::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'it',
        'line' => $line,
    ])
        ->assertSet('value', '')
        ->assertSet('defaultValue', 'Value from the page');

    expect($finds)->toBe(0);

    $translation->delete();
    Language::where('code', 'it')->delete();
});

it('validates `value` is required when current locale is default', function () {
    $translation = makeRowTranslation();
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Row::class, [
        'translationIdentity' => $identity,
        'currentLocale' => linguaDefaultLocale(),
    ])
        ->set('value', '')
        ->assertHasErrors(['value']);

    $translation->delete();
});
