<?php

use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Rivalex\Lingua\Livewire\Translation\Update;
use Rivalex\Lingua\Models\Language;
use Rivalex\Lingua\Models\Translation;

function makeTextTranslation(): Translation
{
    return Translation::create([
        'group' => 'test',
        'key' => 'update_test_'.uniqid(),
        'type' => 'text',
        'text' => ['en' => 'Original text'],
        'is_vendor' => false,
        'vendor' => null,
    ]);
}

it('can render `UPDATE translation` component', function () {
    $translation = makeTextTranslation();
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Update::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'en',
    ])->assertStatus(200);

    $translation->delete();
});

it('populates defaults from `translation` on mount', function () {
    $translation = makeTextTranslation();
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Update::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'en',
    ])
        ->assertSet('group', $translation->group)
        ->assertSet('key', $translation->key)
        ->assertSet('textValue', 'Original text')
        ->assertSet('translationType', 'text');

    $translation->delete();
});

it('sets `required` to true for default locale', function () {
    $translation = makeTextTranslation();
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Update::class, [
        'translationIdentity' => $identity,
        'currentLocale' => linguaDefaultLocale(),
    ])->assertSet('required', true)
        ->assertSet('locked', false);

    $translation->delete();
});

it('sets `locked` to true for non-default locale', function () {
    Language::factory()->create(['code' => 'it', 'is_default' => false]);
    $translation = makeTextTranslation();
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Update::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'it',
    ])->assertSet('locked', true)
        ->assertSet('required', false);

    $translation->delete();
    Language::where('code', 'it')->delete();
});

it('can `UPDATE` a text translation value', function () {
    $translation = makeTextTranslation();
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Update::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'en',
    ])
        ->set('textValue', 'Updated text value')
        ->call('updateTranslation')
        ->assertHasNoErrors()
        ->assertDispatched('translation_updated')
        ->assertDispatched('refreshTranslationRow.'.$identity);

    $translation->refresh();
    expect($translation->text['en'])->toBe('Updated text value');

    $translation->delete();
});

it('can `UPDATE` an HTML translation value', function () {
    $translation = Translation::create([
        'group' => 'test',
        'key' => 'update_html_'.uniqid(),
        'type' => 'html',
        'text' => ['en' => '<p>Original</p>'],
        'is_vendor' => false,
        'vendor' => null,
    ]);
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Update::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'en',
    ])
        ->set('translationType', 'html')
        ->set('htmlValue', '<p>Updated HTML</p>')
        ->call('updateTranslation')
        ->assertHasNoErrors()
        ->assertDispatched('translation_updated');

    $translation->refresh();
    expect($translation->text['en'])->toBe('<p>Updated HTML</p>');

    $translation->delete();
});

it('can `UPDATE` a Markdown translation value', function () {
    $translation = Translation::create([
        'group' => 'test',
        'key' => 'update_md_'.uniqid(),
        'type' => 'markdown',
        'text' => ['en' => '**Original**'],
        'is_vendor' => false,
        'vendor' => null,
    ]);
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Update::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'en',
    ])
        ->set('translationType', 'markdown')
        ->set('mdValue', '**Updated MD**')
        ->call('updateTranslation')
        ->assertHasNoErrors()
        ->assertDispatched('translation_updated');

    $translation->refresh();
    expect($translation->text['en'])->toBe('**Updated MD**');

    $translation->delete();
});

it('catches `Validation ERRORS` for missing `group` on update', function () {
    $translation = makeTextTranslation();
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Update::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'en',
    ])
        ->set('group', '')
        ->set('textValue', 'Some value')
        ->call('updateTranslation')
        ->assertHasErrors(['group']);

    $translation->delete();
});

it('catches `Validation ERRORS` for missing `key` on update', function () {
    $translation = makeTextTranslation();
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Update::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'en',
    ])
        ->set('key', '')
        ->set('textValue', 'Some value')
        ->call('updateTranslation')
        ->assertHasErrors(['key']);

    $translation->delete();
});

it('does not allow updating `key` to less than 2 characters', function () {
    $translation = makeTextTranslation();
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Update::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'en',
    ])
        ->set('key', 'x')
        ->set('textValue', 'Some value')
        ->call('updateTranslation')
        ->assertHasErrors(['key']);

    $translation->delete();
});

it('dispatches `translation_updated` after a successful update', function () {
    $translation = makeTextTranslation();
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Update::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'en',
    ])
        ->set('textValue', 'Dispatched successfully')
        ->call('updateTranslation')
        ->assertDispatched('translation_updated');

    $translation->delete();
});

it('normalizes extra whitespace in `group` and `key` before saving', function () {
    $translation = makeTextTranslation();
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Update::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'en',
    ])
        ->set('group', '  actions  ')
        ->set('key', '  my   spaced   key  ')
        ->set('textValue', 'Updated text')
        ->call('updateTranslation')
        ->assertHasNoErrors()
        ->assertDispatched('translation_updated');

    $translation->refresh();
    expect($translation->group)->toBe('actions')
        ->and($translation->key)->toBe('my spaced key');

    $translation->delete();
});

it('does NOT update `group` and `key` for vendor translations', function () {
    $vendor = Translation::create([
        'group' => 'messages',
        'key' => 'vendor_key_'.uniqid(),
        'type' => 'text',
        'text' => ['en' => 'Vendor text'],
        'is_vendor' => true,
        'vendor' => 'acme',
    ]);
    $identity = $vendor->group.'|'.$vendor->key.'|1|'.$vendor->vendor;

    $originalGroup = $vendor->group;
    $originalKey = $vendor->key;

    Livewire::test(Update::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'en',
    ])
        ->set('group', 'hacked_group')
        ->set('key', 'hacked_key')
        ->set('textValue', 'Updated vendor text')
        ->call('updateTranslation')
        ->assertHasNoErrors()
        ->assertDispatched('translation_updated');

    $vendor->refresh();
    expect($vendor->group)->toBe($originalGroup)
        ->and($vendor->key)->toBe($originalKey)
        ->and($vendor->text['en'])->toBe('Updated vendor text');

    $vendor->delete();
});

it('responds to `updateTranslationModal.{identity}` event by refreshing defaults', function () {
    $translation = makeTextTranslation();
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Update::class, [
        'translationIdentity' => $identity,
        'currentLocale' => 'en',
    ])
        ->set('group', 'changed_group')
        ->dispatch('updateTranslationModal.'.$identity)
        ->assertSet('group', $translation->group);

    $translation->delete();
});

it('mounts without an identity, renders the empty modal and runs no `language_lines` query', function () {
    Livewire::test(Update::class, ['currentLocale' => 'en'])->assertOk();

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        if (str_contains(strtolower($query->sql), 'language_lines')) {
            $queries[] = $query->sql;
        }
    });

    Livewire::test(Update::class, ['currentLocale' => 'en'])
        ->assertOk()
        ->assertSet('translationIdentity', '')
        ->assertSet('modalName', 'translation-update-modal');

    expect($queries)->toBe([]);
});

it('opens on `lingua-translation-edit`: sets the identity, the form values and shows the modal', function () {
    $translation = Translation::factory()->core()->create([
        'group' => 'test', 'key' => 'update_open_'.uniqid(), 'type' => 'text', 'text' => ['en' => 'Opened text'],
    ]);
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Update::class, ['currentLocale' => 'en'])
        ->dispatch('lingua-translation-edit', identity: $identity)
        ->assertSet('translationIdentity', $identity)
        ->assertSet('group', $translation->group)
        ->assertSet('key', $translation->key)
        ->assertSet('textValue', 'Opened text')
        ->assertSet('translationType', 'text')
        ->assertDispatched('modal-show', name: 'translation-update-modal');
});

it('aborts 404 on `lingua-translation-edit` for an unknown identity and keeps the identity empty', function () {
    Livewire::test(Update::class, ['currentLocale' => 'en'])
        ->dispatch('lingua-translation-edit', identity: 'ghost|missing_key|0|')
        ->assertNotFound()
        ->assertSet('translationIdentity', '');
});

it('updates the opened line after `lingua-translation-edit`', function () {
    $translation = Translation::factory()->core()->create([
        'group' => 'test', 'key' => 'update_after_open_'.uniqid(), 'type' => 'text', 'text' => ['en' => 'Before'],
    ]);
    $identity = $translation->group.'|'.$translation->key.'|0|';

    Livewire::test(Update::class, ['currentLocale' => 'en'])
        ->dispatch('lingua-translation-edit', identity: $identity)
        ->set('textValue', 'After open')
        ->call('updateTranslation')
        ->assertHasNoErrors()
        ->assertDispatched('translation_updated');

    expect($translation->refresh()->text['en'])->toBe('After open');
});
